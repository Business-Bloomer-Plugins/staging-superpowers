<?php
/**
 * Everything that stops a staging copy from talking to the outside world,
 * plus the visual reminder. Only loaded when the site is armed.
 *
 * Every feature is a runtime filter: nothing in the database (webhook status,
 * gateway settings, scheduled actions) is changed, so disarming restores the
 * site exactly as it was.
 */

defined( 'ABSPATH' ) || exit;

// Emails.
if ( 'redirect' === sspw_email_status() ) {
	add_filter( 'wp_mail', 'sspw_redirect_email', PHP_INT_MAX );
} elseif ( 'off' !== sspw_email_status() ) {
	add_filter( 'pre_wp_mail', 'sspw_block_email', PHP_INT_MAX, 2 );
}

// Safety net for plugins that replace wp_mail() but still hand the email to
// WordPress's mailer: whatever gets that far is readdressed before sending.
if ( 'off' !== sspw_email_status() ) {
	add_action( 'phpmailer_init', 'sspw_phpmailer_safety_net', PHP_INT_MAX );
}

/**
 * A .invalid address can never be delivered (RFC 2606), so a blocked email
 * goes nowhere without throwing errors in plugins that do not expect them.
 */
function sspw_phpmailer_safety_net( $phpmailer ) {
	// Forwarded emails were logged when they were rerouted; anything else got here around the block.
	if ( empty( $GLOBALS['sspw_mail_logged'] ) ) {
		$to     = array_map( 'strtolower', array_column( $phpmailer->getToAddresses(), 0 ) );
		$copies = count( $phpmailer->getCcAddresses() ) + count( $phpmailer->getBccAddresses() );
		$target = 'redirect' === sspw_email_status() ? sanitize_email( sspw_get( 'sspw_email_to' ) ) : '';
		sspw_record_email( $to, $phpmailer->Subject, $copies, $target ? 'forwarded' : 'blocked', $target ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
	}
	$GLOBALS['sspw_mail_logged'] = false;

	$phpmailer->clearAllRecipients();
	$phpmailer->clearReplyTos();
	$phpmailer->addAddress( 'redirect' === sspw_email_status() ? sanitize_email( sspw_get( 'sspw_email_to' ) ) : 'blocked@staging-superpowers.invalid' );
}

// HTTP firewall.
if ( 'yes' === sspw_get( 'sspw_http_firewall' ) ) {
	add_filter( 'pre_http_request', 'sspw_http_firewall', PHP_INT_MAX, 3 );
}

// Requests that went out, recorded only when an add-on asks for it.
add_action( 'http_api_debug', 'sspw_record_allowed_request', 10, 5 );

// Action Scheduler: zero allowed batches means every queue run (WP-Cron, async
// loopback, WP-CLI runner) exits before claiming anything. Running a single
// action from Tools > Scheduled Actions bypasses the queue, so it still works.
// `wp action-scheduler run --force` would skip the limit, see below.
if ( sspw_has_action_scheduler() && 'yes' === sspw_get( 'sspw_freeze_actions' ) ) {
	add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', PHP_INT_MAX );
	add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );

	// Actions piling up is the point while frozen, not a fault worth warning about.
	add_filter( 'action_scheduler_check_pastdue_actions', '__return_false', PHP_INT_MAX );

	// Groups allowed to run anyway (WooCommerce's database update by default) run
	// at the end of admin page loads, a few at a time.
	add_action( 'shutdown', 'sspw_run_allowed_groups' );
}

/**
 * Scheduled action groups that keep running while the rest is frozen.
 *
 * @return string[]
 */
function sspw_allowed_groups() {
	/**
	 * Groups that run while scheduled actions are frozen.
	 *
	 * @param string[] $groups Group slugs.
	 */
	return (array) apply_filters( 'sspw_allowed_action_groups', sspw_list( 'sspw_allowed_groups' ) );
}

/**
 * Runs due actions of the allowed groups one by one, the same way the
 * "Run" link in Tools > Scheduled Actions does, for up to ten seconds.
 */
function sspw_run_allowed_groups() {
	if ( ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) || get_transient( 'sspw_running_groups' ) ) {
		return;
	}

	$groups = sspw_allowed_groups();

	if ( ! $groups || ! class_exists( 'ActionScheduler_Store' ) ) {
		return;
	}

	set_transient( 'sspw_running_groups', 1, MINUTE_IN_SECONDS );
	$stop = microtime( true ) + 10;

	foreach ( $groups as $group ) {
		$ids = ActionScheduler::store()->query_actions(
			array(
				'group'        => $group,
				'status'       => ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object(),
				'date_compare' => '<=',
				'per_page'     => 25,
				'orderby'      => 'date',
				'order'        => 'ASC',
			)
		);

		foreach ( $ids as $id ) {
			if ( microtime( true ) > $stop ) {
				break 2;
			}
			ActionScheduler::runner()->process_action( $id, 'Staging Superpowers' );
		}
	}

	delete_transient( 'sspw_running_groups' );
}

// WP-Cron: an empty list of due jobs means wp-cron.php runs nothing and never
// spawns. Hosts that run cron from the server instead (GridPane, and others using
// `wp cron event run --due-now`) read the schedule directly, so WP-CLI is checked too.
if ( 'yes' === sspw_get( 'sspw_freeze_cron' ) ) {
	add_filter( 'pre_get_ready_cron_jobs', '__return_empty_array', PHP_INT_MAX );
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	if ( 'yes' === sspw_get( 'sspw_freeze_cron' ) ) {
		WP_CLI::add_hook( 'before_invoke:cron event run', 'sspw_cli_block_cron_run' );
	}
	if ( sspw_has_action_scheduler() && 'yes' === sspw_get( 'sspw_freeze_actions' ) ) {
		WP_CLI::add_hook( 'before_invoke:action-scheduler run', 'sspw_cli_block_queue_run' );
	}
}

/**
 * Running every due task is what the freeze is for; a task named on purpose
 * (`wp cron event run my_hook`) still runs.
 */
function sspw_cli_block_cron_run() {
	$assoc = WP_CLI::get_runner()->assoc_args;

	if ( ! empty( $assoc['due-now'] ) || ! empty( $assoc['all'] ) ) {
		WP_CLI::error( 'Staging Superpowers froze WP-Cron on this staging site, so due tasks were not run. Run a single task by name (wp cron event run <hook>), or untick "WP-Cron" in Tools > Staging Superpowers.' );
	}
}

/**
 * The queue runner skips the freeze when forced, so the whole command is refused;
 * a single action can still be run by ID (wp action-scheduler action run <id>).
 */
function sspw_cli_block_queue_run() {
	$assoc = WP_CLI::get_runner()->assoc_args;

	// One allowed group, named on purpose, may run (wp action-scheduler run --group=woocommerce-db-updates).
	if ( ! empty( $assoc['group'] ) && in_array( $assoc['group'], sspw_allowed_groups(), true ) ) {
		// The freeze sets the batch limit to zero; lift it for this run, which only claims that group.
		add_filter(
			'action_scheduler_queue_runner_concurrent_batches',
			function () {
				return 1;
			},
			PHP_INT_MAX
		);
		return;
	}

	WP_CLI::error( 'Staging Superpowers froze scheduled actions on this staging site, so the queue was not run. Run a single action by ID (wp action-scheduler action run <id>), or untick "Scheduled actions" in Tools > Staging Superpowers.' );
}

// Look and feel.
if ( 'yes' === sspw_get( 'sspw_look' ) ) {
	add_action( 'admin_bar_menu', 'sspw_admin_bar_badge', 0 );
	add_action( 'wp_after_admin_bar_render', 'sspw_status_bar' );
	add_action( 'wp_enqueue_scripts', 'sspw_admin_bar_style' );
	add_action( 'admin_enqueue_scripts', 'sspw_admin_bar_style' );
	add_filter( 'admin_title', 'sspw_admin_title' );
	add_action( 'admin_notices', 'sspw_editing_staging_notice' );
}

if ( 'yes' === sspw_get( 'sspw_debug_log' ) ) {
	sspw_start_error_log();
}

if ( 'yes' === sspw_get( 'sspw_noindex' ) ) {
	add_filter( 'wp_robots', 'sspw_no_robots', PHP_INT_MAX );

	// The same "do not list" instruction as a header, on everything WordPress serves:
	// pages, feeds, files sent through WordPress, the REST API. It works with any SEO plugin, or none.
	if ( ! headers_sent() ) {
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}
}

// Crawlers and AI bots: robots.txt asks them all to stay away, and the ones that
// come anyway are refused before WordPress builds the page.
if ( 'yes' === sspw_get( 'sspw_block_bots' ) ) {
	add_filter( 'robots_txt', 'sspw_robots_txt', PHP_INT_MAX );
	add_filter( 'wp_sitemaps_enabled', '__return_false', PHP_INT_MAX );
	add_action( 'init', 'sspw_block_bot_requests', 0 );
	add_action( 'init', 'sspw_block_sitemaps', 0 );
}

/**
 * Sitemaps made by SEO plugins (Yoast, Rank Math, All in One SEO, SEOPress and others) are
 * turned off too: any .xml, .xsl or .xml.gz address with "sitemap" in it gets a 404.
 * Their settings are not changed, so the live site keeps its sitemap.
 */
function sspw_block_sitemaps() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}

	$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks if a sitemap is asked for.
	$query = isset( $_GET['sitemap'] ) || isset( $_GET['sitemap_n'] ) || isset( $_GET['aiosp_sitemap_path'] );

	if ( ! $query && ! preg_match( '#sitemap[^/]*\.(xml|xsl)(\.gz)?$#i', $path ) ) {
		return;
	}

	status_header( 404 );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow', true );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Sitemaps are turned off on this staging site.';
	exit;
}

function sspw_robots_txt() {
	return "User-agent: *\nDisallow: /\n";
}

/**
 * User agent names of search and AI crawlers. Google-Extended and
 * Applebot-Extended are robots.txt names only, covered by robots.txt above.
 */
function sspw_blocked_bots() {
	/**
	 * Crawlers refused on staging, matched anywhere in the user agent, ignoring case.
	 *
	 * @param string[] $bots User agent names.
	 */
	return (array) apply_filters(
		'sspw_blocked_bots',
		array( 'GPTBot', 'ChatGPT-User', 'OAI-SearchBot', 'ClaudeBot', 'Claude-User', 'Claude-SearchBot', 'anthropic-ai', 'CCBot', 'PerplexityBot', 'Perplexity-User', 'Bytespider', 'Amazonbot', 'Applebot', 'meta-externalagent', 'cohere-ai', 'Diffbot', 'Googlebot', 'bingbot', 'DuckDuckBot', 'YandexBot', 'Baiduspider' )
	);
}

/**
 * Logged-in users, cron, WP-CLI and robots.txt itself are never refused.
 */
function sspw_block_bot_requests() {
	if ( is_user_logged_in() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}

	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	$path  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';

	if ( '' === $agent || str_ends_with( $path, '/robots.txt' ) ) {
		return;
	}

	foreach ( sspw_blocked_bots() as $bot ) {
		if ( false !== stripos( $agent, $bot ) ) {
			status_header( 403 );
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'This site is not open to crawlers.';
			exit;
		}
	}
}

/**
 * Core's wp_robots_no_robots() keeps "follow" on public sites; staging should
 * not pass link equity anywhere either.
 */
function sspw_no_robots( $robots ) {
	unset( $robots['follow'] );
	$robots['noindex']  = true;
	$robots['nofollow'] = true;

	return $robots;
}

/**
 * Returning true tells wp_mail() the email was sent, so WooCommerce and other
 * plugins carry on as normal instead of logging failures.
 */
function sspw_block_email( $result, $atts = array() ) {
	if ( null !== $result ) {
		return $result;
	}

	sspw_record_email_atts( (array) $atts, 'blocked' );

	return true;
}

function sspw_redirect_email( $atts ) {
	$original = is_array( $atts['to'] ) ? implode( ', ', $atts['to'] ) : (string) $atts['to'];

	sspw_record_email_atts( $atts, 'forwarded', sanitize_email( sspw_get( 'sspw_email_to' ) ) );
	$GLOBALS['sspw_mail_logged'] = true;

	$atts['to']      = sanitize_email( sspw_get( 'sspw_email_to' ) );
	$atts['subject'] = sprintf( '[STAGING to %s] %s', $original, $atts['subject'] );
	$atts['headers'] = sspw_strip_cc_bcc( $atts['headers'] );

	return $atts;
}

function sspw_strip_cc_bcc( $headers ) {
	if ( empty( $headers ) ) {
		return $headers;
	}

	$is_string = ! is_array( $headers );
	$lines     = $is_string ? explode( "\n", str_replace( "\r\n", "\n", $headers ) ) : $headers;

	$lines = array_filter(
		$lines,
		function ( $line ) {
			return ! preg_match( '/^\s*b?cc\s*:/i', (string) $line );
		}
	);

	return $is_string ? implode( "\r\n", $lines ) : array_values( $lines );
}

function sspw_blocked_hosts() {
	$hosts = preg_split( '/\s+/', strtolower( (string) sspw_get( 'sspw_blocked_hosts' ) ) );

	return array_filter( array_map( 'trim', $hosts ) );
}

function sspw_http_firewall( $pre, $args, $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

	// The site's own address is never blocked: troubleshooting checks load the site in the background.
	if ( '' === $host || strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host ) {
		return $pre;
	}

	foreach ( sspw_blocked_hosts() as $blocked ) {
		if ( $host === $blocked || str_ends_with( $host, '.' . $blocked ) ) {
			sspw_record_request( $url, $args, 'blocked' );
			/* translators: %s: blocked host name */
			return new WP_Error( 'sspw_blocked', sprintf( __( 'Request to %s blocked by Staging Superpowers.', 'staging-superpowers' ), $host ) );
		}
	}

	return $pre;
}

function sspw_admin_bar_badge( $wp_admin_bar ) {
	$wp_admin_bar->add_node(
		array(
			'id'    => 'sspw-staging',
			'title' => esc_html__( 'STAGING', 'staging-superpowers' ),
			'href'  => current_user_can( 'manage_options' ) ? sspw_admin_links()['settings'] : false,
		)
	);
}

function sspw_can_see_status_bar() {
	return is_admin_bar_showing() && current_user_can( 'manage_options' );
}

/**
 * One entry per protection: is it on, what to call it, where to manage it.
 */
function sspw_status_items() {
	$links         = sspw_admin_links();
	$email         = sspw_email_status();
	$blocked_count = sspw_blocked_request_count();
	$email_count   = sspw_logged_email_count();

	$email_labels = array(
		'block'               => __( 'Emails blocked', 'staging-superpowers' ),
		'redirect'            => __( 'Emails forwarded', 'staging-superpowers' ),
		'redirect-no-address' => __( 'Email forwarding', 'staging-superpowers' ),
		'off'                 => __( 'Emails going to real people', 'staging-superpowers' ),
	);

	$email_tips = array(
		'block'               => __( 'No email leaves this site.', 'staging-superpowers' ),
		/* translators: %s: forwarding email address */
		'redirect'            => sprintf( __( 'Every email goes to %s.', 'staging-superpowers' ), sspw_get( 'sspw_email_to' ) ),
		'redirect-no-address' => __( 'No forwarding address set yet, so emails are blocked for now.', 'staging-superpowers' ),
		'off'                 => __( 'Emails are sent to real recipients.', 'staging-superpowers' ),
	);

	// An email plugin replacing wp_mail() can send around the block, so say so in the label.
	$mail_owner = 'off' !== $email ? sspw_wp_mail_owner() : '';
	if ( $mail_owner ) {
		$email_labels[ $email ] = 'redirect' === $email ? __( 'Emails partially forwarded', 'staging-superpowers' ) : __( 'Emails partially blocked', 'staging-superpowers' );
		/* translators: %s: plugin name */
		$email_tips[ $email ] = sprintf( __( '%s replaces the WordPress email function, so its emails may still go out. See the Emails settings.', 'staging-superpowers' ), $mail_owner );
	}

	$visitors_locked = 'lock' === sspw_get( 'sspw_visitors' );

	$items = array(
		array(
			'on'    => $visitors_locked,
			'label' => $visitors_locked ? __( 'Logged-in only', 'staging-superpowers' ) : __( 'Open to everyone', 'staging-superpowers' ),
			'tip'   => $visitors_locked ? __( 'Logged-out visitors and customers see a message instead of this copy.', 'staging-superpowers' ) : __( 'Anyone can browse this copy, including customers who land here by mistake.', 'staging-superpowers' ),
			'url'   => $links['settings'] . '#sspw_visitors',
		),
		array(
			'on'    => in_array( $email, array( 'block', 'redirect' ), true ),
			'label' => $email_count && in_array( $email, array( 'block', 'redirect' ), true ) ? sprintf( '%1$s (%2$s)', $email_labels[ $email ], number_format_i18n( $email_count ) ) : $email_labels[ $email ],
			'tip'   => $email_tips[ $email ],
			'url'   => $email_count ? sspw_settings_url( 'emails' ) : $links['settings'],
		),
	);

	if ( sspw_has_woocommerce() ) {
		$items[] = array(
			'on'    => 'yes' === sspw_get( 'sspw_gateways' ),
			'label' => __( 'Payments hidden', 'staging-superpowers' ),
			'tip'   => __( 'Only the Staging Test Gateway shows at checkout.', 'staging-superpowers' ),
			'url'   => $links['payments'],
		);
		$items[] = array(
			'on'    => 'yes' === sspw_get( 'sspw_webhooks' ),
			'label' => __( 'Webhooks paused', 'staging-superpowers' ),
			'tip'   => __( 'Other apps are not told about orders on this site.', 'staging-superpowers' ),
			'url'   => $links['webhooks'],
		);
	}

	$items = array_merge(
		$items,
		array(
			array(
				'on'    => 'yes' === sspw_get( 'sspw_http_firewall' ),
				'label' => $blocked_count ? sprintf(
					/* translators: %s: number of blocked requests */
					__( 'Services blocked (%s)', 'staging-superpowers' ),
					number_format_i18n( $blocked_count )
				) : __( 'Services blocked', 'staging-superpowers' ),
				'tip'   => __( 'Payment, email, marketing, shipping and tax services cannot be contacted.', 'staging-superpowers' ),
				'url'   => $blocked_count ? sspw_settings_url( 'requests' ) : $links['settings'],
			),
			sspw_automations_item( $links['actions'] ),
			array(
				'on'    => 'yes' === sspw_get( 'sspw_no_cache' ),
				'label' => __( 'Page cache off', 'staging-superpowers' ),
				'tip'   => __( 'Pages are never served from a cache, so you always see your latest changes.', 'staging-superpowers' ),
				'url'   => $links['settings'],
			),
			array(
				'on'    => 'yes' === sspw_get( 'sspw_noindex' ),
				'label' => __( 'Hidden from Google', 'staging-superpowers' ),
				'tip'   => __( 'Search engines are asked not to list this site.', 'staging-superpowers' ),
				'url'   => $links['settings'],
			),
		)
	);

	return $items;
}

function sspw_status_bar() {
	if ( ! sspw_can_see_status_bar() ) {
		return;
	}

	echo '<div id="sspw-status-bar" role="status"><div class="sspw-items">';

	foreach ( sspw_status_items() as $item ) {
		printf(
			'<a class="%1$s" href="%2$s" title="%3$s"><span class="sspw-mark" aria-hidden="true">%4$s</span> %5$s<span class="screen-reader-text"> (%6$s)</span></a>',
			$item['on'] ? 'sspw-on' : 'sspw-off',
			esc_url( $item['url'] ),
			esc_attr( $item['tip'] ),
			$item['on'] ? '&#10003;' : '&#10007;',
			esc_html( $item['label'] ),
			$item['on'] ? esc_html__( 'on', 'staging-superpowers' ) : esc_html__( 'off', 'staging-superpowers' )
		);
	}

	echo '</div>';

	printf(
		'<a class="sspw-gear" href="%1$s" title="%2$s"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><span class="screen-reader-text">%2$s</span></a>',
		esc_url( sspw_admin_links()['settings'] ),
		esc_attr__( 'All settings', 'staging-superpowers' )
	);

	echo '</div>';
}

/**
 * The status bar sits fixed under the admin bar, so the page is pushed down by
 * its height too: html padding in the dashboard, html margin on the front end
 * (both mirror how core makes room for the admin bar itself).
 */
function sspw_admin_bar_style() {
	if ( ! is_admin_bar_showing() ) {
		return;
	}

	$css = 'html #wpadminbar #wp-admin-bar-sspw-staging>.ab-item,html #wpadminbar #wp-admin-bar-sspw-staging:hover>.ab-item{background:#dc2626;color:#fff;font-weight:700;letter-spacing:.08em}' .
		'@media screen and (max-width:782px){html #wpadminbar li#wp-admin-bar-sspw-staging{display:block}html #wpadminbar #wp-admin-bar-sspw-staging>.ab-item{font-size:14px;padding:0 10px}}';

	if ( sspw_can_see_status_bar() ) {
		$css .= '#sspw-status-bar{position:fixed;top:32px;left:0;right:0;z-index:99998;height:28px;display:flex;align-items:center;gap:2px;padding:0 8px;box-sizing:border-box;background:#b91c1c;font:13px/28px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;white-space:nowrap}' .
			'#sspw-status-bar .sspw-items{display:flex;align-items:center;gap:2px;flex:1;min-width:0;overflow-x:auto;scrollbar-width:none}' .
			'#sspw-status-bar .sspw-items::-webkit-scrollbar{display:none}' .
			'#sspw-status-bar a{color:#fff;text-decoration:none;padding:0 8px;border-radius:3px;box-shadow:none}' .
			'#sspw-status-bar a:hover,#sspw-status-bar a:focus{background:rgba(255,255,255,.15);color:#fff}' .
			'#sspw-status-bar .sspw-mark{font-weight:700}' .
			'#sspw-status-bar .sspw-on .sspw-mark{color:#86efac}' .
			'#sspw-status-bar .sspw-off{color:#fecaca}' .
			'#sspw-status-bar .sspw-off .sspw-mark{color:#fca5a5}' .
			'#sspw-status-bar .sspw-gear{flex-shrink:0;margin-left:4px}' .
			'#sspw-status-bar .dashicons{font-size:18px;width:18px;height:18px;line-height:28px;vertical-align:top}';

		if ( is_admin() ) {
			// ":root" makes these win over core's own rule: since WordPress 7.2 core's stylesheet prints after this one.
			$css .= '@media screen and (min-width:783px){html.wp-toolbar:root{padding-top:60px}}' .
				'@media screen and (max-width:782px){#sspw-status-bar{top:46px}}' .
				'@media screen and (min-width:601px) and (max-width:782px){html.wp-toolbar:root{padding-top:74px}}' .
				'@media screen and (max-width:600px){#sspw-status-bar{position:absolute}html.wp-toolbar{padding-top:0}:root #wpbody{padding-top:74px}}';
			// Up to WooCommerce 11.1 its header is fixed under the admin bar. Later it scrolls with the page, so it needs no offset.
			if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.2', '<' ) ) {
				$css .= 'html.wp-toolbar .woocommerce-layout__header{top:60px}' .
					'@media screen and (max-width:782px){html.wp-toolbar .woocommerce-layout__header{top:74px}}';
			}
		} else {
			$css .= 'html:root{margin-top:60px !important}' .
				'@media screen and (max-width:782px){#sspw-status-bar{top:46px}html:root{margin-top:74px !important}}' .
				'@media screen and (max-width:600px){#sspw-status-bar{position:absolute}}';
		}
	}

	if ( sspw_can_see_status_bar() ) {
		// On phones, core lets the admin bar scroll away but some screens (WooCommerce's
		// own pages) keep it fixed, so the status bar copies whatever the admin bar does.
		// It runs once the page is parsed, because the front-end admin bar is printed last.
		wp_register_script( 'sspw-status-bar', false, array(), SSPW_VERSION, true );
		wp_enqueue_script( 'sspw-status-bar' );
		wp_add_inline_script(
			'sspw-status-bar',
			"( function () {
				function sspwFollowAdminBar() {
					var adminBar = document.getElementById( 'wpadminbar' ), statusBar = document.getElementById( 'sspw-status-bar' );
					if ( ! adminBar || ! statusBar ) {
						return;
					}
					statusBar.style.position = 'fixed' === getComputedStyle( adminBar ).position ? 'fixed' : 'absolute';

					// Too many admin bar items wrap onto a second row that WordPress does not make room for.
					// Grow the admin bar to cover it and move the status bar and the page down by the same amount.
					// On phones the dashboard's admin bar sits inside the page, so there only the content moves.
					var inAdmin = document.body.classList.contains( 'wp-admin' ), offset = inAdmin ? 'padding-top' : 'margin-top';
					var root = inAdmin && 'absolute' === statusBar.style.position && document.getElementById( 'wpbody' ) || document.documentElement;
					adminBar.style.removeProperty( 'height' );
					statusBar.style.removeProperty( 'top' );
					[ document.documentElement, document.getElementById( 'wpbody' ) ].forEach( function ( element ) {
						if ( element ) {
							element.style.removeProperty( offset );
						}
					} );
					var barRect = adminBar.getBoundingClientRect(), bottom = barRect.bottom;
					adminBar.querySelectorAll( '#wp-admin-bar-root-default > li, #wp-admin-bar-top-secondary > li' ).forEach( function ( item ) {
						if ( item.offsetParent ) {
							bottom = Math.max( bottom, item.getBoundingClientRect().bottom );
						}
					} );
					var extra = Math.round( bottom - barRect.bottom );
					if ( extra > 2 ) {
						adminBar.style.height = ( barRect.height + extra ) + 'px';
						statusBar.style.top = ( parseFloat( getComputedStyle( statusBar ).top ) + extra ) + 'px';
						root.style.setProperty( offset, ( parseFloat( getComputedStyle( root )[ 'padding-top' === offset ? 'paddingTop' : 'marginTop' ] ) + extra ) + 'px', 'important' );
					}
				}
				if ( 'loading' === document.readyState ) {
					document.addEventListener( 'DOMContentLoaded', sspwFollowAdminBar );
				} else {
					sspwFollowAdminBar();
				}
				// Some screens apply their admin bar styles late, so check again once everything has loaded.
				window.addEventListener( 'load', sspwFollowAdminBar );
				window.addEventListener( 'resize', sspwFollowAdminBar );
			} )();"
		);
	}

	wp_add_inline_style( 'admin-bar', $css );
}

function sspw_admin_title( $title ) {
	return '[STAGING] ' . $title;
}

/**
 * One entry for everything that runs by itself (Action Scheduler and WP-Cron),
 * so the bar stays on one line. Without Action Scheduler, only WP-Cron counts.
 */
function sspw_automations_item( $url ) {
	$actions = ! sspw_has_action_scheduler() || 'yes' === sspw_get( 'sspw_freeze_actions' );
	$cron    = 'yes' === sspw_get( 'sspw_freeze_cron' );

	if ( $actions && $cron ) {
		$label   = __( 'Automations frozen', 'staging-superpowers' );
		$waiting = sspw_pending_actions_count();
		if ( $waiting ) {
			/* translators: %s: number of waiting scheduled actions */
			$label = sprintf( __( 'Automations frozen (%s)', 'staging-superpowers' ), number_format_i18n( $waiting ) );
		}
	} elseif ( $actions || $cron ) {
		$label = __( 'Automations partly running', 'staging-superpowers' );
	} else {
		$label = __( 'Automations running', 'staging-superpowers' );
	}

	return array(
		'on'    => $actions && $cron,
		'label' => $label,
		'tip'   => __( 'Scheduled tasks (follow-up emails, automation workflows, syncs, backups, renewals) do not run by themselves. The number is how many scheduled actions are waiting.', 'staging-superpowers' ),
		'url'   => $url,
	);
}

/**
 * Counting pending actions is one indexed query, cached briefly because the
 * status bar shows on every admin page.
 */
function sspw_pending_actions_count() {
	if ( ! sspw_has_action_scheduler() ) {
		return 0;
	}

	$waiting = get_transient( 'sspw_pending_actions' );
	if ( false === $waiting ) {
		$waiting = (int) ActionScheduler::store()->query_actions( array( 'status' => ActionScheduler_Store::STATUS_PENDING ), 'count' );
		set_transient( 'sspw_pending_actions', $waiting, MINUTE_IN_SECONDS );
	}

	return (int) $waiting;
}

/**
 * Screens where people change what customers see. On staging those changes are
 * easy to make by mistake and then lose, so each one gets a reminder.
 */
function sspw_is_merchandising_screen( $screen ) {
	if ( ! $screen ) {
		return false;
	}

	if ( in_array( $screen->base, array( 'post', 'edit', 'term', 'edit-tags' ), true ) && in_array( $screen->post_type, array( 'product', 'page', 'post', 'shop_coupon' ), true ) ) {
		return true;
	}

	if ( in_array( $screen->id, array( 'nav-menus', 'widgets', 'customize', 'site-editor', 'appearance_page_gutenberg-edit-site' ), true ) ) {
		return true;
	}

	return 'woocommerce_page_wc-settings' === $screen->id;
}

function sspw_editing_staging_notice() {
	if ( ! sspw_is_merchandising_screen( get_current_screen() ) ) {
		return;
	}

	echo '<div class="notice notice-warning sspw-editing-notice"><p><strong>' . esc_html__( 'You are editing the STAGING site.', 'staging-superpowers' ) . '</strong> ';
	esc_html_e( 'Changes made here do not reach your live site.', 'staging-superpowers' );
	echo '</p></div>';
}
