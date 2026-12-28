<?php
/**
 * Deploy guard: the plugin only does anything on the exact site URL it was armed on.
 * It arms itself only where the site clearly looks like staging; anywhere else
 * (a mistaken install on a live site, or staging copied over live) it stays off
 * until an admin confirms the site is a copy.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_notices', 'sspw_guard_notice' );
add_action( 'admin_post_sspw_arm', 'sspw_handle_arm' );
add_action( 'admin_post_sspw_dismiss_live', 'sspw_handle_dismiss_live' );
add_action( 'plugins_loaded', 'sspw_auto_arm', 5 );

/**
 * Raw option instead of home_url() so language/CDN plugins filtering the URL
 * can't make the fingerprint drift on every request.
 */
function sspw_site_fingerprint() {
	return sspw_normalize_home( get_option( 'home' ) );
}

/**
 * The address saved in the database, ignoring WP_HOME. Some servers (Bitnami, some Docker
 * images) build WP_HOME from the request's Host header, which any visitor can fake.
 */
function sspw_db_fingerprint() {
	$options = wp_load_alloptions();

	return isset( $options['home'] ) ? sspw_normalize_home( $options['home'] ) : sspw_site_fingerprint();
}

function sspw_normalize_home( $home ) {
	return strtolower( untrailingslashit( preg_replace( '#^https?://#i', '', (string) $home ) ) );
}

/**
 * True when the stored address matches this site, by the address WordPress reports or the
 * one in the database, so a faked Host header can't switch the plugin off on a staging copy.
 *
 * @param string $stored Stored address.
 */
function sspw_matches_site( $stored ) {
	return '' !== $stored && ( sspw_site_fingerprint() === $stored || sspw_db_fingerprint() === $stored );
}

/**
 * Only an explicitly set "production" counts: WordPress defaults to production
 * when nothing is set, and most cloned staging sites never set it.
 */
function sspw_is_production_declared() {
	$declared = defined( 'WP_ENVIRONMENT_TYPE' ) || false !== getenv( 'WP_ENVIRONMENT_TYPE' );

	return $declared && 'production' === wp_get_environment_type();
}

/**
 * Site addresses are stored encoded, never as plain text. Pushing staging to
 * live usually runs a search-replace of the staging address with the live one
 * across the whole database; a plain stored address would be rewritten too and
 * the plugin would turn itself on on the live site.
 */
function sspw_encode_fingerprint( $fingerprint ) {
	return 'sspw1:' . base64_encode( (string) $fingerprint ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- not obfuscation: keeps search-replace from rewriting the stored address.
}

function sspw_decode_fingerprint( $value ) {
	$value = (string) $value;

	if ( 0 === strpos( $value, 'sspw1:' ) ) {
		return (string) base64_decode( substr( $value, 6 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see sspw_encode_fingerprint().
	}

	return $value;
}

/**
 * Up to 1.2.0 the addresses were stored as plain text. A plain value matching
 * this site may have been search-replaced onto the live site, so it is only
 * trusted where the site looks like staging; elsewhere the admin confirms again.
 */
function sspw_migrate_fingerprints() {
	static $done = false;

	if ( $done ) {
		return;
	}
	$done = true;

	$current = sspw_site_fingerprint();
	$trusted = ! sspw_is_production_declared() && sspw_looks_like_staging();

	foreach ( array( 'sspw_armed_for', 'sspw_production_override' ) as $option ) {
		$value = (string) get_option( $option, '' );
		if ( '' === $value || 0 === strpos( $value, 'sspw1:' ) ) {
			continue;
		}
		if ( $value === $current && ! $trusted && 'sspw_armed_for' === $option ) {
			update_option( $option, '', false );
		} elseif ( $value === $current && 'sspw_production_override' === $option && ! sspw_looks_like_staging() ) {
			delete_option( $option );
		} else {
			update_option( $option, sspw_encode_fingerprint( $value ), false );
		}
	}

	$history = (array) get_option( 'sspw_armed_history', array() );
	$encoded = array_map(
		function ( $entry ) {
			return 0 === strpos( (string) $entry, 'sspw1:' ) ? (string) $entry : sspw_encode_fingerprint( $entry );
		},
		$history
	);
	if ( $encoded !== $history ) {
		update_option( 'sspw_armed_history', $encoded, false );
	}
}

function sspw_armed_for() {
	sspw_migrate_fingerprints();

	return sspw_decode_fingerprint( get_option( 'sspw_armed_for', '' ) );
}

/**
 * Every address the plugin was turned on for, newest first, decoded.
 */
function sspw_armed_history() {
	sspw_migrate_fingerprints();

	return array_values( array_filter( array_map( 'sspw_decode_fingerprint', (array) get_option( 'sspw_armed_history', array() ) ) ) );
}

/**
 * A copied wp-config.php can still say "production" on a staging copy. An admin can
 * confirm the copy anyway, but only for this URL: the override stops applying the
 * moment the database lands anywhere else.
 */
function sspw_production_overridden() {
	sspw_migrate_fingerprints();

	return sspw_matches_site( sspw_decode_fingerprint( get_option( 'sspw_production_override', '' ) ) );
}

function sspw_is_armed() {
	static $armed = null;

	if ( null === $armed ) {
		$armed = sspw_matches_site( sspw_armed_for() ) && ( ! sspw_is_production_declared() || sspw_production_overridden() );
	}

	return $armed;
}

/**
 * Signals that only a staging, development or local copy would have. A live
 * site matches none of them, so installing there by mistake changes nothing.
 */
function sspw_looks_like_staging() {
	$host  = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
	$looks = in_array( wp_get_environment_type(), array( 'staging', 'development', 'local' ), true ) || sspw_host_looks_like_staging( $host );

	/**
	 * Whether this site should count as staging, so the plugin turns itself on.
	 *
	 * @param bool   $looks Result of the built-in checks.
	 * @param string $host  Site host name.
	 */
	return (bool) apply_filters( 'sspw_looks_like_staging', $looks, $host );
}

function sspw_host_looks_like_staging( $host ) {
	if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
		return true;
	}

	if ( preg_match( '/^(staging|stage|stg|dev|develop|test|testing|uat|qa|preview|sandbox)[0-9-]*\./', $host ) || preg_match( '/[.-](staging|stage|stg)[0-9]*[.-]/', $host ) ) {
		return true;
	}

	if ( preg_match( '/\.(local|test|localhost|invalid|example)$/', $host ) ) {
		return true;
	}

	// Temporary and staging domains that hosting companies hand out.
	$hosts = array( 'wpengine.com', 'wpenginepowered.com', 'kinsta.cloud', 'cloudwaysapps.com', 'flywheelstaging.com', 'flywheelsites.com', 'pantheonsite.io', 'instawp.xyz', 'instawp.co', 'instawp.link', 'tastewp.com', 'wpcomstaging.com', 'mystagingwebsite.com', 'myftpupload.com', 'templ.io', 'runcloud.link', 'bigscoots-staging.com', 'closte.com', 'onrocket.site', 'rapydapps.cloud', 'wpdns.site', 'jurassic.ninja' );
	foreach ( $hosts as $suffix ) {
		if ( str_ends_with( $host, '.' . $suffix ) ) {
			return true;
		}
	}

	return false;
}

function sspw_activate() {
	if ( ! sspw_is_production_declared() && sspw_looks_like_staging() ) {
		sspw_arm();
	}
}

/**
 * A staging copy refreshed to another staging address turns itself back on, so
 * nobody has to remember to click. Live-looking addresses never do, and neither does
 * a request whose address differs from the database's (a faked Host header).
 */
function sspw_auto_arm() {
	if ( sspw_armed_for() !== sspw_site_fingerprint() && sspw_site_fingerprint() === sspw_db_fingerprint() && ! sspw_is_production_declared() && sspw_looks_like_staging() ) {
		sspw_arm();
	}
}

/**
 * The time is kept so the changelog can say since when it has been recording.
 */
function sspw_arm() {
	// Every address it was turned on for, kept so a link check on live can know the staging addresses.
	$history = array_slice( array_unique( array_merge( array( sspw_site_fingerprint() ), sspw_armed_history() ) ), 0, 10 );
	update_option( 'sspw_armed_history', array_map( 'sspw_encode_fingerprint', $history ), false );
	update_option( 'sspw_armed_for', sspw_encode_fingerprint( sspw_site_fingerprint() ), false );
	update_option( 'sspw_armed_at', time(), false );

	if ( 'no' !== get_option( 'sspw_no_cache', 'yes' ) ) {
		sspw_purge_page_caches();
	}
}

/**
 * Pages cached before the plugin was on would still be served (and skip the
 * visitor redirect), so the known page caches are emptied once. Each call only
 * runs if that cache plugin is active.
 */
function sspw_purge_page_caches() {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- each cache plugin's own purge hook.
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache();
	}
	if ( function_exists( 'wpfc_clear_all_cache' ) ) {
		wpfc_clear_all_cache( true );
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache();
	}
	if ( function_exists( 'wpo_cache_flush' ) ) {
		wpo_cache_flush();
	}
	if ( class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
		WpeCommon::purge_varnish_cache();
	}
	do_action( 'litespeed_purge_all' );
	do_action( 'cache_enabler_clear_complete_cache' );
	do_action( 'breeze_clear_all_cache' );
	do_action( 'wphb_clear_page_cache' );
	// phpcs:enable
}

function sspw_guard_notice() {
	if ( sspw_is_armed() || ! current_user_can( 'manage_options' ) || ! sspw_is_notice_screen() ) {
		return;
	}

	$stored  = sspw_armed_for();
	$current = sspw_site_fingerprint();

	// On the live site the plugin is meant to stay active and asleep, so the
	// notice can be dismissed there. Dismissing is tied to this address: on a
	// copy (a new address) the notice shows again.
	if ( sspw_live_notice_dismissed() ) {
		return;
	}

	$confirm = ' onclick="return confirm( ' . esc_attr( wp_json_encode( __( 'Only continue if this is NOT your live site. Emails will be blocked, outside services cut off and visitors sent away. Turn Staging Superpowers on?', 'staging-superpowers' ) ) ) . ' );"';

	echo '<div class="notice notice-' . ( '' === $stored ? 'warning' : 'error' ) . '"><p><strong>' . esc_html__( 'Staging Superpowers is not turned on.', 'staging-superpowers' ) . '</strong> ';

	if ( sspw_is_production_declared() && ! sspw_production_overridden() ) {
		esc_html_e( 'This site\'s configuration says it is the live site, so the plugin stays asleep and emails, outside services and scheduled tasks run normally. You can keep it active: it turns itself on in staging copies. If this is a copy of your site (for example one you cloned by hand, which keeps the live configuration), turn it on below.', 'staging-superpowers' );
		echo '</p><p>';
		printf(
			'<a class="button button-primary" href="%1$s"%2$s>%3$s</a>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sspw_arm' ), 'sspw_arm' ) ),
			$confirm, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built above.
			/* translators: %s: current site URL */
			esc_html( sprintf( __( 'This is a copy, not my live site: turn on for %s', 'staging-superpowers' ), $current ) )
		);
		sspw_dismiss_live_link();
		echo '</p></div>';
		return;
	}

	if ( '' === $stored ) {
		esc_html_e( 'This site\'s address does not look like a staging site, so the plugin stays asleep and your site runs normally. If this is your live site, you can keep it active: it turns itself on in staging copies. If this is a staging copy, turn it on below.', 'staging-superpowers' );
	} else {
		printf(
			/* translators: 1: site URL the plugin was armed on, 2: current site URL */
			esc_html__( 'It was turned on for %1$s but this site is now %2$s, so it stays asleep and emails, outside services and scheduled tasks run normally. If this is your live site (for example after pushing staging to live), you can keep it active. If this is another staging copy, turn it on below.', 'staging-superpowers' ),
			'<code>' . esc_html( $stored ) . '</code>',
			'<code>' . esc_html( $current ) . '</code>'
		);
	}

	echo '</p><p>';
	printf(
		'<a class="button button-primary" href="%1$s"%2$s>%3$s</a>',
		esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sspw_arm' ), 'sspw_arm' ) ),
		$confirm, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built above.
		/* translators: %s: current site URL */
		esc_html( sprintf( __( 'This is a staging site: turn on for %s', 'staging-superpowers' ), $current ) )
	);
	sspw_dismiss_live_link();
	echo '</p></div>';
}

/**
 * "This is my live site, hide this" next to the turn-on button.
 */
function sspw_dismiss_live_link() {
	printf(
		' <a class="button" href="%1$s">%2$s</a>',
		esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sspw_dismiss_live' ), 'sspw_dismiss_live' ) ),
		esc_html__( 'This is my live site: hide this message', 'staging-superpowers' )
	);
}

/**
 * Dismissed for this exact address. Stored encoded, like the other site
 * addresses, so a search-replace on a copy doesn't carry it over.
 *
 * @return bool
 */
function sspw_live_notice_dismissed() {
	$dismissed = get_option( 'sspw_live_notice_dismissed', '' );

	return '' !== $dismissed && sspw_decode_fingerprint( $dismissed ) === sspw_site_fingerprint();
}

function sspw_handle_dismiss_live() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'staging-superpowers' ) );
	}

	check_admin_referer( 'sspw_dismiss_live' );

	update_option( 'sspw_live_notice_dismissed', sspw_encode_fingerprint( sspw_site_fingerprint() ), false );

	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
}

/**
 * The "not turned on" notice only appears where it helps: the Dashboard, the
 * Plugins screen and this plugin's own settings.
 */
function sspw_is_notice_screen() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( ! $screen ) {
		return false;
	}

	return in_array( $screen->id, array( 'dashboard', 'plugins', 'tools_page_staging-superpowers' ), true );
}

function sspw_handle_arm() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'staging-superpowers' ) );
	}

	check_admin_referer( 'sspw_arm' );

	sspw_arm();

	if ( sspw_is_production_declared() ) {
		update_option( 'sspw_production_override', sspw_encode_fingerprint( sspw_site_fingerprint() ), false );
	}

	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
}
