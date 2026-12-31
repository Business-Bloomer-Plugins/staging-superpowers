<?php
/**
 * Errors log: PHP errors, warnings, notices and deprecations on the staging site,
 * plus WordPress's own "called incorrectly" and "deprecated" messages, listed in
 * wp-admin and downloadable as a text file. Nothing is written to disk and the
 * site's PHP settings are not changed: errors still go wherever they went before.
 *
 * Repeats of the same error are counted on one row, saved once per page load.
 */

defined( 'ABSPATH' ) || exit;

define( 'SSPW_ERRORS_OPTION', 'sspw_errors' );
define( 'SSPW_ERRORS_LIMIT', 200 );

require_once __DIR__ . '/class-sspw-error-handler.php';

add_action( 'admin_post_sspw_clear_errors', 'sspw_clear_errors' );
add_action( 'admin_post_sspw_download_errors', 'sspw_download_errors' );
add_action( 'admin_enqueue_scripts', 'sspw_errors_style' );

/**
 * Starts listening. Called on staging when "Log PHP errors and warnings" is on.
 */
function sspw_start_error_log() {
	SSPW_Error_Handler::start();

	register_shutdown_function( 'sspw_errors_shutdown' );

	// Query Monitor and similar tools name the plugin an error came from by its backtrace:
	// this handler is left out of it, so errors stay with the plugin that caused them.
	add_filter( 'qm/trace/ignore_class', 'sspw_errors_qm_ignore' );

	// Without WP_DEBUG, WordPress keeps these to itself. With it, they arrive as PHP notices.
	if ( ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
		add_action( 'doing_it_wrong_run', 'sspw_catch_doing_it_wrong', 10, 3 );
		add_action( 'deprecated_function_run', 'sspw_catch_deprecated', 10, 3 );
		add_action( 'deprecated_argument_run', 'sspw_catch_deprecated_argument', 10, 3 );
		add_action( 'deprecated_hook_run', 'sspw_catch_deprecated', 10, 3 );
		add_action( 'deprecated_file_run', 'sspw_catch_deprecated', 10, 3 );
		add_action( 'deprecated_class_run', 'sspw_catch_deprecated', 10, 3 );
	}
}

function sspw_errors_qm_ignore( $classes ) {
	$classes['SSPW_Error_Handler'] = true;

	return $classes;
}

/**
 * A fatal error that stopped the page, then the save.
 */
function sspw_errors_shutdown() {
	$error = error_get_last();
	if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
		sspw_record_fatal( $error );
	}

	sspw_save_errors();
}

function sspw_record_fatal( $error ) {
	static $done = false;

	if ( $done || empty( $error['message'] ) ) {
		return;
	}
	$done = true;

	$trace = array();
	if ( preg_match( '/Stack trace:\s*(.*)$/s', $error['message'], $m ) ) {
		$trace = array_filter( array_map( 'trim', explode( "\n", $m[1] ) ) );
	}

	sspw_record_error( 'Fatal error', $error['message'], isset( $error['file'] ) ? $error['file'] : '', isset( $error['line'] ) ? $error['line'] : 0, $trace );
	sspw_save_errors();
}

function sspw_catch_doing_it_wrong( $function_name, $message, $version ) {
	list( $file, $line ) = sspw_error_caller();
	/* This text is kept in English, like PHP's own messages, so it can be searched for. */
	sspw_record_error( 'Notice', sprintf( 'Function %1$s was called incorrectly. %2$s (WordPress %3$s)', $function_name, wp_strip_all_tags( $message ), $version ), $file, $line );
}

function sspw_catch_deprecated_argument( $function_name, $message, $version ) {
	list( $file, $line ) = sspw_error_caller();
	sspw_record_error( 'Deprecated', sprintf( 'Function %1$s was called with an argument that is deprecated since version %2$s. %3$s', $function_name, $version, wp_strip_all_tags( (string) $message ) ), $file, $line );
}

function sspw_catch_deprecated( $name, $replacement = '', $version = '' ) {
	list( $file, $line ) = sspw_error_caller();
	sspw_record_error( 'Deprecated', sprintf( '%1$s is deprecated since version %2$s%3$s.', $name, $version, $replacement && is_string( $replacement ) ? ', use ' . $replacement . ' instead' : '' ), $file, $line );
}

/**
 * The first file outside WordPress itself and this plugin in the call stack.
 *
 * @return array File and line.
 */
function sspw_error_caller() {
	$content = wp_normalize_path( WP_CONTENT_DIR ) . '/';

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- shows where a message came from, nothing is printed.
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
		if ( empty( $frame['file'] ) ) {
			continue;
		}
		$file = wp_normalize_path( $frame['file'] );
		if ( false === strpos( $file, '/sspw-errors-log.php' ) && false === strpos( $file, '/class-sspw-error-handler.php' ) && ( 0 === strpos( $file, $content ) || 'core' !== sspw_error_source( $frame['file'] ) ) ) {
			return array( $frame['file'], $frame['line'] );
		}
	}

	return array( '', 0 );
}

function sspw_error_type( $errno ) {
	$types = array(
		E_WARNING           => 'Warning',
		E_NOTICE            => 'Notice',
		E_USER_ERROR        => 'Fatal error',
		E_USER_WARNING      => 'Warning',
		E_USER_NOTICE       => 'Notice',
		E_RECOVERABLE_ERROR => 'Fatal error',
		E_DEPRECATED        => 'Deprecated',
		E_USER_DEPRECATED   => 'Deprecated',
	);

	return isset( $types[ $errno ] ) ? $types[ $errno ] : 'Error';
}

/**
 * Notes one error for this page load. Everything is saved once, at the end.
 *
 * @param string     $type    Fatal error, Warning, Notice or Deprecated.
 * @param string     $message The message.
 * @param string     $file    File the error happened in.
 * @param int        $line    Line in that file.
 * @param array|null $trace   Backtrace lines, or null to take it from here.
 */
function sspw_record_error( $type, $message, $file, $line, $trace = null ) {
	$message = wp_strip_all_tags( html_entity_decode( (string) $message, ENT_QUOTES ) );
	// Fatal errors repeat the file and add a stack trace: the file is shown on its own line already.
	$message = preg_replace( '/\s+Stack trace:.*$/s', '', $message );
	$message = preg_replace( '/ in \S+:\d+$/', '', $message );
	$message = str_replace( array( ABSPATH, wp_normalize_path( ABSPATH ) ), '', $message );
	$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 600 ) : substr( $message, 0, 600 );
	$file    = (string) $file;
	$path    = str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $file ) );
	$key     = md5( $type . '|' . $message . '|' . $path . '|' . $line );

	if ( ! isset( $GLOBALS['sspw_error_buffer'] ) ) {
		$GLOBALS['sspw_error_buffer'] = array();
	}

	if ( isset( $GLOBALS['sspw_error_buffer'][ $key ] ) ) {
		++$GLOBALS['sspw_error_buffer'][ $key ]['count'];
		return;
	}

	// Many different errors in one page load: the first ones are enough.
	if ( count( $GLOBALS['sspw_error_buffer'] ) >= SSPW_ERRORS_LIMIT ) {
		return;
	}

	$GLOBALS['sspw_error_buffer'][ $key ] = array(
		'time'    => time(),
		'first'   => time(),
		'type'    => $type,
		'message' => $message,
		'file'    => $path,
		'line'    => (int) $line,
		'source'  => sspw_error_source( $file ),
		'count'   => 1,
		'trace'   => sspw_error_trace( $trace ),
	);
}

/**
 * The calls that led to an error, newest first, as short lines like
 * "#0 wp-content/plugins/foo/foo.php(12): Foo->bar()". Paths start at the
 * site's folder. Up to 15 calls are kept.
 *
 * @param array|null $lines Lines from PHP's own trace (fatal errors), or null to read the current one.
 * @return string[]
 */
function sspw_error_trace( $lines = null ) {
	$out = array();

	if ( is_array( $lines ) ) {
		foreach ( $lines as $line ) {
			$line = preg_replace( '/^#\d+\s*/', '', (string) $line );
			if ( '{main}' === $line || 'thrown' === $line ) {
				continue;
			}
			// Arguments can hold paths and values: only the calls are kept, like the other traces.
			$out[] = preg_replace( '/^(.*?\(\d+\): [^(]+)\(.*\)$/', '$1()', $line );
		}
	} else {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the backtrace shown in the staging error log.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );
		$start  = true;

		foreach ( $frames as $frame ) {
			$function = isset( $frame['function'] ) ? $frame['function'] : '';
			$file     = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : '';

			// This plugin's own steps, and WordPress passing the message on, are left out.
			if ( 0 === strpos( $function, 'sspw_catch_' ) || in_array( $function, array( 'sspw_record_error', 'sspw_error_trace' ), true ) || ( isset( $frame['class'] ) && 'SSPW_Error_Handler' === $frame['class'] ) ) {
				continue;
			}
			if ( $start && ( '' === $file || preg_match( '#/wp-includes/(class-wp-hook|plugin|functions)\.php$#', $file ) ) ) {
				continue;
			}
			$start = false;

			$call  = ( isset( $frame['class'] ) ? $frame['class'] . $frame['type'] : '' ) . $function . '()';
			$out[] = ( '' !== $file ? $file . '(' . ( isset( $frame['line'] ) ? $frame['line'] : 0 ) . '): ' : '[internal]: ' ) . $call;
		}
	}

	$out = array_slice( $out, 0, 15 );
	foreach ( $out as $i => $line ) {
		$line      = str_replace( array( ABSPATH, wp_normalize_path( ABSPATH ) ), '', $line );
		$line      = function_exists( 'mb_substr' ) ? mb_substr( $line, 0, 300 ) : substr( $line, 0, 300 );
		$out[ $i ] = '#' . $i . ' ' . $line;
	}

	return $out;
}

/**
 * Which plugin or theme a file belongs to, as sspw_request_source_label() reads it.
 */
function sspw_error_source( $file ) {
	static $cache = array();
	static $links = null;

	$file = (string) $file;
	if ( isset( $cache[ $file ] ) ) {
		return $cache[ $file ];
	}

	$real = wp_normalize_path( (string) realpath( $file ) );
	$path = wp_normalize_path( $file );

	$roots = array(
		'plugin' => WP_PLUGIN_DIR,
		'theme'  => get_theme_root(),
		'mu'     => WPMU_PLUGIN_DIR,
	);
	foreach ( $roots as $type => $root ) {
		foreach ( array_unique( array( wp_normalize_path( $root ), wp_normalize_path( (string) realpath( $root ) ) ) ) as $dir ) {
			foreach ( array( $path, $real ) as $candidate ) {
				if ( '' !== $dir && 0 === strpos( $candidate, $dir . '/' ) ) {
					$cache[ $file ] = $type . ':' . strtok( substr( $candidate, strlen( $dir ) + 1 ), '/' );
					return $cache[ $file ];
				}
			}
		}
	}

	// A plugin folder that is a link to somewhere else: match the folder's real path.
	// Files inside the WordPress folder are core, so the folders are only listed when needed, once.
	$abspath = wp_normalize_path( ABSPATH );
	if ( '' !== $real && 0 !== strpos( $real, $abspath ) ) {
		if ( null === $links ) {
			// Resolving links can be slow on some hosts, so the list is kept for a day.
			$links = get_transient( 'sspw_plugin_links' );
			if ( ! is_array( $links ) ) {
				$links = array();
				foreach ( (array) glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $folder ) {
					if ( is_link( $folder ) ) {
						$links[ wp_normalize_path( (string) realpath( $folder ) ) . '/' ] = basename( $folder );
					}
				}
				set_transient( 'sspw_plugin_links', $links, DAY_IN_SECONDS );
			}
		}
		foreach ( $links as $target => $slug ) {
			if ( '/' !== $target && 0 === strpos( $real, $target ) ) {
				$cache[ $file ] = 'plugin:' . $slug;
				return $cache[ $file ];
			}
		}
	}

	$cache[ $file ] = 'core';
	return $cache[ $file ];
}

/**
 * Merges this page load's errors into the stored log, newest first, capped.
 */
function sspw_save_errors() {
	if ( empty( $GLOBALS['sspw_error_buffer'] ) ) {
		return;
	}

	$buffer                       = $GLOBALS['sspw_error_buffer'];
	$GLOBALS['sspw_error_buffer'] = array();
	$log                          = sspw_errors();

	foreach ( $buffer as $key => $row ) {
		if ( isset( $log[ $key ] ) ) {
			$row['count'] += (int) $log[ $key ]['count'];
			$row['first']  = (int) $log[ $key ]['first'];
			if ( ! empty( $log[ $key ]['trace'] ) ) {
				$row['trace'] = $log[ $key ]['trace'];
			}
		}
		$log[ $key ] = $row;
	}

	uasort(
		$log,
		function ( $a, $b ) {
			return $b['time'] - $a['time'];
		}
	);

	update_option( SSPW_ERRORS_OPTION, array_slice( $log, 0, SSPW_ERRORS_LIMIT, true ), false );
}

/**
 * @return array Key => row (time, first, type, message, file, line, source, count, trace), newest first.
 */
function sspw_errors() {
	return (array) get_option( SSPW_ERRORS_OPTION, array() );
}

function sspw_errors_style() {
	if ( ! sspw_is_settings_page( 'errors' ) ) {
		return;
	}

	wp_register_style( 'sspw-errors', false, array(), SSPW_VERSION );
	wp_enqueue_style( 'sspw-errors' );
	wp_add_inline_style( 'sspw-errors', '.sspw-req-status{display:inline-block;padding:2px 8px;border-radius:3px;font-weight:600;font-size:12px;white-space:nowrap}.sspw-req-status.is-fatal{background:#fcebea;color:#b91c1c}.sspw-req-status.is-warning{background:#fff4e5;color:#9a5b00}.sspw-req-status.is-notice{background:#f0f0f1;color:#50575e}.sspw-errors td{overflow-wrap:anywhere}.sspw-errors code{font-size:12px;background:none;padding:0}.sspw-error-views{margin:0 0 8px}.sspw-errors details{margin-top:4px}.sspw-errors summary{cursor:pointer;color:#2271b1}.sspw-errors pre{font-size:12px;white-space:pre-wrap;margin:6px 0 0;padding:8px;background:#f6f7f7;border:1px solid #dcdcde}' );
}

/**
 * Filters on the Error Log page: slug => type stored in the log.
 */
function sspw_error_filters() {
	return array(
		'fatal'      => 'Fatal error',
		'warning'    => 'Warning',
		'notice'     => 'Notice',
		'deprecated' => 'Deprecated',
	);
}

/**
 * The filter picked on the page (or sent with the download), '' for all.
 */
function sspw_current_error_filter() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- only picks which rows to show.
	$type = isset( $_REQUEST['sspw_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['sspw_type'] ) ) : '';

	return array_key_exists( $type, sspw_error_filters() ) ? $type : '';
}

/**
 * Log rows of one type, or all.
 */
function sspw_filtered_errors( $filter ) {
	$rows    = sspw_errors();
	$filters = sspw_error_filters();

	if ( '' === $filter ) {
		return $rows;
	}

	return array_filter(
		$rows,
		function ( $row ) use ( $filters, $filter ) {
			return $filters[ $filter ] === $row['type'];
		}
	);
}

function sspw_output_errors() {
	$all    = sspw_errors();
	$filter = sspw_current_error_filter();
	$rows   = sspw_filtered_errors( $filter );
	$on     = 'yes' === sspw_get( 'sspw_debug_log' );

	echo '<h2>' . esc_html__( 'Error Log', 'staging-superpowers' ) . '</h2>';
	echo '<p>' . esc_html__( 'PHP errors, warnings and notices on your staging site, with the plugin or theme they came from. Handy after updating plugins or your theme, before doing the same on live.', 'staging-superpowers' ) . '</p>';

	if ( ! $on ) {
		printf(
			'<div class="notice notice-warning inline"><p>%s</p></div>',
			wp_kses_post(
				sprintf(
					/* translators: %s: link to the Protection settings */
					__( 'Errors are not being logged: turn on "Log PHP errors and warnings" in %s.', 'staging-superpowers' ),
					'<a href="' . esc_url( sspw_settings_url( '' ) ) . '">' . esc_html__( 'Protection', 'staging-superpowers' ) . '</a>'
				)
			)
		);
	}

	if ( ! $all ) {
		echo '<p><strong>' . esc_html__( 'Nothing yet.', 'staging-superpowers' ) . '</strong> ' . esc_html__( 'When a plugin, your theme or WordPress reports a problem, it shows up here.', 'staging-superpowers' ) . '</p>';
		return;
	}

	// Filter links, with how many rows each has. Types with no rows are left out.
	$views = array(
		'' => array( __( 'All', 'staging-superpowers' ), count( $all ) ),
	);
	$names = array(
		'fatal'      => __( 'Fatal errors', 'staging-superpowers' ),
		'warning'    => __( 'Warnings', 'staging-superpowers' ),
		'notice'     => __( 'Notices', 'staging-superpowers' ),
		'deprecated' => __( 'Deprecated', 'staging-superpowers' ),
	);
	foreach ( $names as $slug => $name ) {
		$count = count( sspw_filtered_errors( $slug ) );
		if ( $count || $slug === $filter ) {
			$views[ $slug ] = array( $name, $count );
		}
	}

	$links = array();
	foreach ( $views as $slug => $view ) {
		$links[] = sprintf(
			'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
			esc_url( '' === $slug ? sspw_settings_url( 'errors' ) : add_query_arg( 'sspw_type', $slug, sspw_settings_url( 'errors' ) ) ),
			$slug === $filter ? ' class="current" aria-current="page"' : '',
			esc_html( $view[0] ),
			esc_html( number_format_i18n( $view[1] ) )
		);
	}
	echo '<ul class="subsubsub sspw-error-views">' . implode( ' | ', $links ) . '</ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

	if ( '' !== $filter ) {
		printf( '<input type="hidden" name="sspw_type" value="%s">', esc_attr( $filter ) );
	}

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'None of this type.', 'staging-superpowers' ) . '</p>';
	}

	$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	$labels = array(
		'Fatal error' => __( 'Fatal error', 'staging-superpowers' ),
		'Warning'     => __( 'Warning', 'staging-superpowers' ),
		'Notice'      => __( 'Notice', 'staging-superpowers' ),
		'Deprecated'  => __( 'Deprecated', 'staging-superpowers' ),
		'Error'       => __( 'Error', 'staging-superpowers' ),
	);

	if ( $rows ) {
		echo '<table class="wp-list-table widefat fixed striped sspw-table sspw-errors">';
		sspw_table_head(
			array(
				__( 'Last seen', 'staging-superpowers' ) => '11%',
				__( 'Type', 'staging-superpowers' )      => '10%',
				__( 'Message', 'staging-superpowers' )   => '',
				__( 'Plugin', 'staging-superpowers' )    => '14%',
				__( 'Count', 'staging-superpowers' )     => '6%',
			)
		);
		echo '<tbody>';
		foreach ( $rows as $row ) {
			$class = 'Fatal error' === $row['type'] ? 'is-fatal' : ( 'Warning' === $row['type'] ? 'is-warning' : 'is-notice' );
			$where = '' !== $row['file'] ? $row['file'] . ( $row['line'] ? ':' . $row['line'] : '' ) : '';

			printf(
				'<tr><td title="%1$s">%2$s</td><td><span class="sspw-req-status %3$s">%4$s</span></td><td>%5$s%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
				esc_attr( wp_date( $format, (int) $row['time'] ) ),
				/* translators: %s: time difference, e.g. "5 mins" */
				esc_html( sprintf( __( '%s ago', 'staging-superpowers' ), human_time_diff( (int) $row['time'] ) ) ),
				esc_attr( $class ),
				esc_html( isset( $labels[ $row['type'] ] ) ? $labels[ $row['type'] ] : $row['type'] ),
				esc_html( $row['message'] ),
				( $where ? '<br><code>' . esc_html( $where ) . '</code>' : '' ) . ( empty( $row['trace'] ) ? '' : '<details><summary>' . esc_html__( 'Show backtrace', 'staging-superpowers' ) . '</summary><pre>' . esc_html( implode( "\n", $row['trace'] ) ) . '</pre></details>' ),
				esc_html( 'core' === $row['source'] ? 'WordPress' : sspw_request_source_label( $row['source'] ) ),
				esc_html( number_format_i18n( (int) $row['count'] ) )
			);
		}
		echo '</tbody></table>';
	}

	/* translators: %s: number of rows */
	echo '<p class="description">' . esc_html( sprintf( __( 'Newest first. Repeats of the same error are counted on one row. The latest %s rows are kept.', 'staging-superpowers' ), number_format_i18n( SSPW_ERRORS_LIMIT ) ) ) . '</p><p>';
	wp_nonce_field( 'sspw_errors', 'sspw_errors_nonce' );
	printf(
		'<button type="submit" class="button" formaction="%1$s" formmethod="post">%2$s</button> ',
		esc_url( admin_url( 'admin-post.php?action=sspw_download_errors' ) ),
		esc_html__( 'Download as a text file', 'staging-superpowers' )
	);
	printf(
		'<button type="submit" class="button" formaction="%1$s" formmethod="post" onclick="return confirm( %2$s );">%3$s</button>',
		esc_url( admin_url( 'admin-post.php?action=sspw_clear_errors' ) ),
		esc_attr( wp_json_encode( __( 'Delete every row in the errors log?', 'staging-superpowers' ) ) ),
		esc_html__( 'Clear the log', 'staging-superpowers' )
	);
	echo '</p>';
}

function sspw_errors_check_request() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'staging-superpowers' ) );
	}

	check_admin_referer( 'sspw_errors', 'sspw_errors_nonce' );
}

/**
 * The log as a plain text file, like a PHP error log, to send to a developer.
 */
function sspw_download_errors() {
	sspw_errors_check_request();

	$lines  = array(
		'# ' . home_url() . ' - ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC',
		'# WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION,
		'',
	);
	$filter = sspw_current_error_filter();
	foreach ( sspw_filtered_errors( $filter ) as $row ) {
		$where = '' !== $row['file'] ? ' in ' . $row['file'] . ( $row['line'] ? ' on line ' . $row['line'] : '' ) : '';
		$times = (int) $row['count'] > 1 ? sprintf( ' (%d times since %s UTC)', (int) $row['count'], gmdate( 'Y-m-d H:i:s', (int) $row['first'] ) ) : '';

		$lines[] = sprintf( '[%1$s UTC] PHP %2$s: %3$s%4$s%5$s', gmdate( 'd-M-Y H:i:s', (int) $row['time'] ), $row['type'], $row['message'], $where, $times );
		if ( ! empty( $row['trace'] ) ) {
			$lines[] = 'Stack trace:';
			foreach ( $row['trace'] as $call ) {
				$lines[] = '  ' . $call;
			}
		}
	}

	nocache_headers();
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="staging-errors-' . ( $filter ? $filter . '-' : '' ) . gmdate( 'Y-m-d' ) . '.log"' );
	echo implode( "\n", $lines ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain text download, not HTML.
	exit;
}

function sspw_clear_errors() {
	sspw_errors_check_request();
	delete_option( SSPW_ERRORS_OPTION );

	wp_safe_redirect( sspw_settings_url( 'errors' ) );
	exit;
}
