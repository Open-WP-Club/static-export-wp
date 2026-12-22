<?php
/**
 * URL origin checks for crawled resources.
 *
 * @package StaticExportWP
 */

declare(strict_types=1);

namespace StaticExportWP\Utility;

/** Compares URL origins. */
final class UrlHelper {
	/**
	 * Compare HTTP origins, including the effective port.
	 *
	 * @param string $url Resource URL.
	 * @param string $site_url Site URL.
	 * @return bool Whether both URLs have the same origin.
	 */
	public static function same_origin( string $url, string $site_url ): bool {
		$a = wp_parse_url( $url );
		$b = wp_parse_url( $site_url );
		if ( ! is_array( $a ) || ! is_array( $b ) || isset( $a['user'] ) || isset( $a['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $a['scheme'] ?? '' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || strtolower( $b['scheme'] ?? '' ) !== $scheme ) {
			return false;
		}
		if ( empty( $a['host'] ) || empty( $b['host'] ) || strtolower( $a['host'] ) !== strtolower( $b['host'] ) ) {
			return false;
		}
		$default = 'https' === $scheme ? 443 : 80;
		return ( $a['port'] ?? $default ) === ( $b['port'] ?? $default );
	}
}
