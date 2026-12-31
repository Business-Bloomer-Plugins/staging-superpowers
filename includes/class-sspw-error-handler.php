<?php
/**
 * PHP error handler, a class so tools like Query Monitor can leave it out of their backtraces.
 * It notes the error, then hands it on unchanged, so it is shown or logged exactly as it
 * would be without this plugin.
 */

defined( 'ABSPATH' ) || exit;

class SSPW_Error_Handler {

	/**
	 * The handler that was there before, if any.
	 *
	 * @var callable|null
	 */
	private static $previous = null;

	public static function start() {
		self::$previous = set_error_handler( array( __CLASS__, 'handle' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the purpose of this staging-only setting.
	}

	public static function handle( $errno, $errstr, $errfile = '', $errline = 0 ) {
		$args = func_get_args();

		// Silenced with @: not an error anyone needs to see. PHP 8 keeps only fatal levels in error_reporting() there.
		$level = error_reporting(); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- only reads the level.
		if ( 0 === ( $level & ~4437 ) ) {
			return self::pass( $args );
		}

		// WordPress's "called incorrectly" and "deprecated" notices: point at the code that caused them.
		if ( in_array( $errno, array( E_USER_NOTICE, E_USER_DEPRECATED, E_USER_WARNING ), true ) && false !== strpos( wp_normalize_path( (string) $errfile ), '/wp-includes/' ) ) {
			list( $file, $line ) = sspw_error_caller();
			if ( '' !== $file ) {
				$errfile = $file;
				$errline = $line;
			}
			$errstr = preg_replace( '/\s*Please see .*? for more information\./s', '', (string) $errstr );
		}

		sspw_record_error( sspw_error_type( $errno ), $errstr, $errfile, $errline );

		return self::pass( $args );
	}

	private static function pass( $args ) {
		return is_callable( self::$previous ) ? call_user_func_array( self::$previous, $args ) : false;
	}
}
