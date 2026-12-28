<?php

declare(strict_types=1);

namespace StaticExportWP\Tests\Unit\Utility;

use PHPUnit\Framework\TestCase;
use StaticExportWP\Utility\PathHelper;
use StaticExportWP\Tests\Helpers\WpStubHelpers;

final class PathHelperTest extends TestCase {

	use WpStubHelpers;

	private PathHelper $helper;

	protected function setUp(): void {
		$this->reset_wp_state();
		$this->helper = new PathHelper();
	}

	public function test_url_to_filepath_root(): void {
		$this->assertSame( 'index.html', $this->helper->url_to_filepath( '/' ) );
	}

	public function test_url_to_filepath_decodes_percent_encoded_path(): void {
		$this->assertSame( 'блог/index.html', $this->helper->url_to_filepath( 'https://example.com/%d0%b1%d0%bb%d0%be%d0%b3/' ) );
		$this->assertSame( 'a b.png', $this->helper->url_to_filepath( '/a%20b.png' ) );
	}

	public function test_url_to_filepath_page(): void {
		$this->assertSame( 'about/index.html', $this->helper->url_to_filepath( '/about/' ) );
	}

	public function test_url_to_filepath_nested(): void {
		$this->assertSame( 'blog/2024/hello/index.html', $this->helper->url_to_filepath( '/blog/2024/hello/' ) );
	}

	public function test_url_to_filepath_with_extension(): void {
		$this->assertSame( 'wp-content/themes/style.css', $this->helper->url_to_filepath( '/wp-content/themes/style.css' ) );
	}

	public function test_url_to_filepath_full_url(): void {
		$this->assertSame( 'about/index.html', $this->helper->url_to_filepath( 'https://example.com/about/' ) );
	}

	public function test_url_to_filepath_ignores_query_string(): void {
		$this->assertSame( 'page/index.html', $this->helper->url_to_filepath( '/page/?foo=bar' ) );
	}

	public function test_url_to_filepath_ignores_fragment(): void {
		$this->assertSame( 'page/index.html', $this->helper->url_to_filepath( '/page/#section' ) );
	}

	public function test_resolve_path_removes_dots(): void {
		$this->assertSame( '/var/www/html/file.txt', $this->helper->resolve_path( '/var/www/./html/file.txt' ) );
	}

	public function test_resolve_path_removes_double_dots(): void {
		$this->assertSame( '/var/html/file.txt', $this->helper->resolve_path( '/var/www/../html/file.txt' ) );
	}

	public function test_resolve_path_multiple_double_dots(): void {
		$this->assertSame( '/file.txt', $this->helper->resolve_path( '/var/www/../../file.txt' ) );
	}

	public function test_safe_path_prevents_traversal(): void {
		$result = $this->helper->safe_path( '/var/www/output', '../../etc/passwd' );
		$this->assertFalse( $result );
	}

	public function test_safe_path_allows_valid(): void {
		$result = $this->helper->safe_path( '/var/www/output', 'about/index.html' );
		$this->assertSame( '/var/www/output/about/index.html', $result );
	}

	public function test_safe_path_rejects_symlinks_outside_output(): void {
		$root = sys_get_temp_dir() . '/sewp_symlink_' . uniqid();
		mkdir( $root . '/output', 0755, true );
		mkdir( $root . '/outside', 0755 );
		file_put_contents( $root . '/outside/style.css', 'body{}' );
		symlink( $root . '/outside', $root . '/output/assets' );
		symlink( $root . '/outside/style.css', $root . '/output/style.css' );
		symlink( $root . '/missing', $root . '/output/broken' );

		try {
			$this->assertFalse( $this->helper->safe_path( $root . '/output', 'assets/style.css' ) );
			$this->assertFalse( $this->helper->safe_path( $root . '/output', 'assets/new/index.html' ) );
			$this->assertFalse( $this->helper->safe_path( $root . '/output', 'style.css' ) );
			$this->assertFalse( $this->helper->safe_path( $root . '/output', 'broken/index.html' ) );
		} finally {
			unlink( $root . '/output/assets' );
			unlink( $root . '/output/style.css' );
			unlink( $root . '/output/broken' );
			unlink( $root . '/outside/style.css' );
			rmdir( $root . '/outside' );
			rmdir( $root . '/output' );
			rmdir( $root );
		}
	}

	public function test_safe_path_allows_symlinks_within_output(): void {
		$root = sys_get_temp_dir() . '/sewp_symlink_' . uniqid();
		mkdir( $root . '/assets', 0755, true );
		symlink( $root . '/assets', $root . '/alias' );

		try {
			$this->assertSame(
				realpath( $root ) . '/alias/new.css',
				$this->helper->safe_path( $root, 'alias/new.css' ),
			);
		} finally {
			unlink( $root . '/alias' );
			rmdir( $root . '/assets' );
			rmdir( $root );
		}
	}

	public function test_output_directory_rejects_critical_paths_and_aliases(): void {
		$this->assertFalse( $this->helper->is_safe_output_directory( '/' ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( ABSPATH ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( dirname( rtrim( ABSPATH, '/' ) ) ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( ABSPATH . 'wp-admin/export' ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( ABSPATH . 'wp-content/plugins/export' ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( wp_upload_dir()['basedir'] ) );
		$this->assertFalse( $this->helper->is_safe_output_directory( 'relative/export' ) );
		$this->assertTrue( $this->helper->is_safe_output_directory( wp_upload_dir()['basedir'] . '/static-export' ) );
	}

	public function test_output_directory_resolves_symlinks_before_parent_segments(): void {
		$root = sys_get_temp_dir() . '/sewp_alias_' . uniqid();
		mkdir( $root );
		symlink( ABSPATH . 'wp-admin', $root . '/link' );
		try {
			$this->assertFalse( $this->helper->is_safe_output_directory( $root . '/link/..' ) );
			$this->assertFalse( $this->helper->is_safe_output_directory( $root . '/link/../wp-admin/export' ) );
		} finally {
			unlink( $root . '/link' );
			rmdir( $root );
		}
	}

	public function test_ensure_directory_creates_dir(): void {
		$dir = sys_get_temp_dir() . '/sewp_pathhelper_test_' . uniqid();
		$this->assertFalse( is_dir( $dir ) );

		$result = $this->helper->ensure_directory( $dir );

		$this->assertTrue( $result );
		$this->assertTrue( is_dir( $dir ) );
		rmdir( $dir );
	}
}
