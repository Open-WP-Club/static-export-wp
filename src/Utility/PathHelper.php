<?php
/**
 * Filesystem path helpers used across the export process.
 *
 * @package StaticExportWP
 */

declare(strict_types=1);

namespace StaticExportWP\Utility;

/**
 * Provides URL-to-filepath conversion, directory-traversal-safe path
 * resolution, and directory creation helpers used by the export writers.
 */
final class PathHelper {

	/**
	 * Reject system roots and WordPress directories as export destinations.
	 *
	 * @param string $path Requested absolute output directory.
	 * @return bool Whether the destination is safe to own and remove.
	 */
	public function is_safe_output_directory( string $path ): bool {
		if ( '' === $path || ! str_starts_with( $path, '/' ) || str_contains( $path, "\0" ) || is_link( rtrim( $path, '/' ) ) ) {
			return false;
		}

		$path = $this->resolve_existing_ancestors( $path );
		if ( false === $path ) {
			return false;
		}

		$uploads   = wp_upload_dir();
		$protected = array( '/', '/etc', '/usr', '/var', '/tmp', '/home', '/Users', '/Volumes', ABSPATH, $uploads['basedir'] );
		foreach ( array( 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR', 'SEWP_PATH' ) as $constant ) {
			if ( defined( $constant ) ) {
				$protected[] = constant( $constant );
			}
		}
		foreach ( $protected as $directory ) {
			$directory = $this->resolve_existing_ancestors( $directory );
			if ( false === $directory ) {
				return false;
			}
			if ( $path === $directory || str_starts_with( $directory, $path . '/' ) ) {
				return false;
			}
		}

		$content   = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
		$forbidden = array( ABSPATH . 'wp-admin', ABSPATH . 'wp-includes', $content . '/plugins', $content . '/mu-plugins', $content . '/themes' );
		foreach ( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR', 'SEWP_PATH' ) as $constant ) {
			if ( defined( $constant ) ) {
				$forbidden[] = constant( $constant );
			}
		}
		foreach ( $forbidden as $directory ) {
			$directory = $this->resolve_existing_ancestors( $directory );
			if ( false === $directory ) {
				return false;
			}
			if ( $path === $directory || str_starts_with( $path, $directory . '/' ) ) {
				return false;
			}
		}

		return '' !== $path;
	}

	/**
	 * Canonicalize a directory, including existing ancestors of a new path.
	 *
	 * @param string $path Absolute directory path.
	 * @return string|false Canonical path without a trailing slash, or false.
	 */
	private function resolve_existing_ancestors( string $path ): string|false {
		$parent = rtrim( str_replace( '\\', '/', $path ), '/' );
		$suffix = '';
		while ( '' !== $parent && ! file_exists( $parent ) && ! is_link( $parent ) ) {
			$suffix = '/' . basename( $parent ) . $suffix;
			$parent = dirname( $parent );
		}
		$real = realpath( '' === $parent ? '/' : $parent );
		return false === $real ? false : rtrim( $this->resolve_path( $real . $suffix ), '/' );
	}

	/**
	 * Convert a URL path to a filesystem path.
	 *
	 * Examples:
	 *   /              -> index.html
	 *   /about/        -> about/index.html
	 *   /style.css     -> style.css
	 *   /feed/         -> feed/index.html
	 *
	 * @param string $url_path The URL path to convert.
	 * @return string The resulting filesystem-relative path.
	 */
	public function url_to_filepath( string $url_path ): string {
		$path = trim( self::decode_url_path( wp_parse_url( $url_path, PHP_URL_PATH ) ?? '/' ), '/' );

		if ( '' === $path ) {
			return 'index.html';
		}

		// If path already has a file extension, keep it as-is.
		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		if ( '' !== $extension ) {
			return $path;
		}

		// Directory-like path: append index.html.
		return rtrim( $path, '/' ) . '/index.html';
	}

	/**
	 * Decode a URL path into the file name a web server looks up for it.
	 * Servers decode %XX before mapping a request to disk, so a page at
	 * /%d0%b1%d0%bb%d0%be%d0%b3/ must be written to блог/, not to a
	 * directory literally named %d0%b1%d0%bb%d0%be%d0%b3.
	 *
	 * @param string $path URL path, possibly percent-encoded.
	 * @return string Decoded path (NUL bytes removed).
	 */
	public static function decode_url_path( string $path ): string {
		return str_replace( "\0", '', rawurldecode( $path ) );
	}

	/**
	 * Ensure a path doesn't escape the output directory (directory traversal prevention).
	 *
	 * @param string $base_dir      Absolute base directory that the result must stay within.
	 * @param string $relative_path Relative path to resolve against the base directory.
	 * @return string|false The resolved absolute path, or false if it escapes the base directory.
	 */
	public function safe_path( string $base_dir, string $relative_path ): string|false {
		$resolved_base = realpath( $base_dir );
		$base_dir      = rtrim( $resolved_base ? $resolved_base : $base_dir, '/' );
		$full          = $base_dir . '/' . $relative_path;

		// Resolve any ../ segments.
		$resolved = $this->resolve_path( $full );

		if ( ! str_starts_with( $resolved, $base_dir . '/' ) && $resolved !== $base_dir ) {
			return false;
		}

		// Existing ancestors can be symlinks, including when the target file is new.
		$current = $base_dir;
		foreach ( explode( '/', substr( $resolved, strlen( $base_dir ) + 1 ) ) as $part ) {
			$current .= '/' . $part;
			if ( ! file_exists( $current ) && ! is_link( $current ) ) {
				continue;
			}

			$real = realpath( $current );
			if ( false === $real || ( $real !== $base_dir && ! str_starts_with( $real, $base_dir . '/' ) ) ) {
				return false;
			}
		}

		return $resolved;
	}

	/**
	 * Resolve a path without requiring the file to exist.
	 *
	 * @param string $path The path to resolve (may contain "." and ".." segments).
	 * @return string The resolved path with "." and ".." segments collapsed.
	 */
	public function resolve_path( string $path ): string {
		$parts    = explode( '/', str_replace( '\\', '/', $path ) );
		$resolved = array();

		foreach ( $parts as $part ) {
			if ( '..' === $part ) {
				array_pop( $resolved );
			} elseif ( '.' !== $part && '' !== $part ) {
				$resolved[] = $part;
			}
		}

		$prefix = str_starts_with( $path, '/' ) ? '/' : '';
		return $prefix . implode( '/', $resolved );
	}

	/**
	 * Ensure a directory exists.
	 *
	 * @param string $path The directory path to check/create.
	 * @return bool True if the directory exists or was successfully created.
	 */
	public function ensure_directory( string $path ): bool {
		if ( is_dir( $path ) ) {
			return true;
		}
		return wp_mkdir_p( $path );
	}
}
