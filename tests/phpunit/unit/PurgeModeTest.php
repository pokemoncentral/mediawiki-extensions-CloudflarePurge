<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge\Tests\Unit;

use MediaWiki\Extension\CloudflarePurge\PurgeMode;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\CloudflarePurge\PurgeMode
 */
class PurgeModeTest extends TestCase {

	public function testKnownValuesResolve(): void {
		$this->assertSame( PurgeMode::DeviceTriple, PurgeMode::fromConfig( 'device-triple' ) );
		$this->assertSame( PurgeMode::Prefix, PurgeMode::fromConfig( 'prefix' ) );
		$this->assertSame( PurgeMode::Hostname, PurgeMode::fromConfig( 'hostname' ) );
	}

	public function testUnknownValueFallsBackToDeviceTriple(): void {
		$this->assertSame( PurgeMode::DeviceTriple, PurgeMode::fromConfig( 'nonsense' ) );
		$this->assertSame( PurgeMode::DeviceTriple, PurgeMode::fromConfig( '' ) );
	}

	public function testBackingValues(): void {
		$this->assertSame( 'device-triple', PurgeMode::DeviceTriple->value );
		$this->assertSame( 'prefix', PurgeMode::Prefix->value );
		$this->assertSame( 'hostname', PurgeMode::Hostname->value );
	}
}
