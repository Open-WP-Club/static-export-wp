<?php

declare(strict_types=1);

namespace StaticExportWP\Tests\Unit\Deploy;

use PHPUnit\Framework\TestCase;
use StaticExportWP\Core\Settings;
use StaticExportWP\Deploy\NetlifyDeployer;
use StaticExportWP\Export\ExportJob;
use StaticExportWP\Utility\Logger;
use StaticExportWP\Tests\Helpers\WpStubHelpers;

final class NetlifyDeployerTest extends TestCase {

	use WpStubHelpers;

	protected function setUp(): void {
		$this->reset_wp_state();
	}

	public function test_fails_when_no_token(): void {
		$this->set_option( 'sewp_settings', [
			'deploy_netlify_token'   => '',
			'deploy_netlify_site_id' => 'site-123',
		] );

		$settings = new Settings();
		$logger   = new Logger();
		$deployer = new NetlifyDeployer( $settings, $logger );

		$job    = new ExportJob( 'exp-1', '/tmp/export', 'relative', '', [] );
		$result = $deployer->deploy( $job );

		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'No Netlify access token', $result->message );
	}

	public function test_fails_when_no_site_id(): void {
		$this->set_option( 'sewp_settings', [
			'deploy_netlify_token'   => 'token-123',
			'deploy_netlify_site_id' => '',
		] );

		$settings = new Settings();
		$logger   = new Logger();
		$deployer = new NetlifyDeployer( $settings, $logger );

		$job    = new ExportJob( 'exp-1', '/tmp/export', 'relative', '', [] );
		$result = $deployer->deploy( $job );

		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'No Netlify site ID', $result->message );
	}

	public function test_fails_when_output_dir_missing(): void {
		$this->set_option( 'sewp_settings', [
			'deploy_netlify_token'   => 'token-123',
			'deploy_netlify_site_id' => 'site-123',
		] );

		$settings = new Settings();
		$logger   = new Logger();
		$deployer = new NetlifyDeployer( $settings, $logger );

		$job    = new ExportJob( 'exp-1', '/nonexistent/path/12345', 'relative', '', [] );
		$result = $deployer->deploy( $job );

		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'Output directory', $result->message );
	}

	public function test_partial_upload_failure_is_not_success(): void {
		$this->settings_for_deploy();
		$dir = sys_get_temp_dir() . '/sewp_netlify_' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/a.html', 'a' );
		file_put_contents( $dir . '/b.html', 'b' );
		$this->set_remote_response( 'https://api.netlify.com/api/v1/sites/site-123/deploys', [
			'response' => [ 'code' => 201 ],
			'body' => json_encode( [ 'id' => 'deploy-1', 'required' => [ sha1( 'a' ), sha1( 'b' ) ] ] ),
		] );
		$this->set_remote_response( 'https://api.netlify.com/api/v1/deploys/deploy-1/files/b.html', new \WP_Error( 'upload_failed', 'Upload failed' ) );
		try {
			$result = ( new NetlifyDeployer( new Settings(), new Logger() ) )->deploy( new ExportJob( 'exp-1', $dir, 'relative', '', [] ) );
			$this->assertFalse( $result->success );
			$this->assertStringContainsString( '1 upload errors', $result->message );
		} finally {
			unlink( $dir . '/a.html' );
			unlink( $dir . '/b.html' );
			rmdir( $dir );
		}
	}

	private function settings_for_deploy(): void {
		$this->set_option( 'sewp_settings', [ 'deploy_netlify_token' => 'token', 'deploy_netlify_site_id' => 'site-123' ] );
	}

	public function test_label_returns_netlify_api(): void {
		$this->set_option( 'sewp_settings', [] );

		$settings = new Settings();
		$logger   = new Logger();
		$deployer = new NetlifyDeployer( $settings, $logger );

		$this->assertSame( 'Netlify API', $deployer->label() );
	}
}
