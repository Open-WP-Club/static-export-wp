<?php
declare(strict_types=1);

namespace StaticExportWP\Tests\Unit\Utility;

use PHPUnit\Framework\TestCase;
use StaticExportWP\Utility\UrlHelper;

final class UrlHelperTest extends TestCase {
	public function test_origin_checks_hostname_scheme_port_and_credentials(): void {
		$this->assertTrue( UrlHelper::same_origin( 'https://EXAMPLE.com:443/a', 'https://example.com' ) );
		$this->assertFalse( UrlHelper::same_origin( 'https://example.com.attacker.test/a', 'https://example.com' ) );
		$this->assertFalse( UrlHelper::same_origin( 'https://example.com@attacker.test/a', 'https://example.com' ) );
		$this->assertFalse( UrlHelper::same_origin( 'https://example.com:8443/a', 'https://example.com' ) );
		$this->assertFalse( UrlHelper::same_origin( 'http://example.com/a', 'https://example.com' ) );
	}
}
