<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge\Tests\Unit;

use MediaWiki\Extension\CloudflarePurge\PurgeMode;
use MediaWiki\Extension\CloudflarePurge\PurgeUrlExpander;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\CloudflarePurge\PurgeUrlExpander
 */
class PurgeUrlExpanderTest extends TestCase {

	private const HOSTS = [ 'wiki.pokemoncentral.it', 'media.pokemoncentral.it' ];
	private const DEVICES = [ 'desktop', 'mobile', 'tablet' ];

	private function expander(
		PurgeMode $mode = PurgeMode::DeviceTriple,
		int $maxBatch = 30
	): PurgeUrlExpander {
		return new PurgeUrlExpander( $mode, self::DEVICES, self::HOSTS, $maxBatch );
	}

	public function testHtmlUrlExpandsToThreeDeviceVariants(): void {
		$url = 'https://wiki.pokemoncentral.it/Pikachu';
		$bodies = $this->expander()->buildBodies( [ $url ] );

		$this->assertCount( 1, $bodies );
		$this->assertArrayHasKey( 'files', $bodies[0] );
		$this->assertSame( [
			[ 'url' => $url, 'headers' => [ 'CF-Device-Type' => 'desktop' ] ],
			[ 'url' => $url, 'headers' => [ 'CF-Device-Type' => 'mobile' ] ],
			[ 'url' => $url, 'headers' => [ 'CF-Device-Type' => 'tablet' ] ],
		], $bodies[0]['files'] );
	}

	public function testDisallowedHostIsDropped(): void {
		$bodies = $this->expander()->buildBodies( [ 'https://evil.example.com/x' ] );
		$this->assertSame( [], $bodies );
	}

	public function testMediaFilesAreNotDeviceExpanded(): void {
		$original = 'https://media.pokemoncentral.it/wiki/a/ab/Foo.png';
		$thumbDir = 'https://media.pokemoncentral.it/wiki/thumb/a/ab/Foo.png/';

		$bodies = $this->expander()->buildBodies( [], [ $original ], [ $thumbDir ] );

		$files = $this->bodyFor( $bodies, 'files' );
		$prefixes = $this->bodyFor( $bodies, 'prefixes' );
		$this->assertSame( [ $original ], $files, 'original is a plain exact URL, no device headers' );
		// `files` keeps the full URL; `prefixes` must be scheme-less.
		$this->assertSame( [ 'media.pokemoncentral.it/wiki/thumb/a/ab/Foo.png/' ], $prefixes );
	}

	public function testPrefixesDropTheUriScheme(): void {
		// Cloudflare rejects a prefix that includes a scheme (API error 1119);
		// host + path (and any percent-encoding) must survive verbatim.
		$thumbDir = 'https://media.pokemoncentral.it/wiki/thumb/1/19/DVD_Pok%C3%A9mon.png/';

		$bodies = $this->expander()->buildBodies( [], [], [ $thumbDir ] );

		$this->assertSame(
			[ 'media.pokemoncentral.it/wiki/thumb/1/19/DVD_Pok%C3%A9mon.png/' ],
			$this->bodyFor( $bodies, 'prefixes' )
		);
	}

	public function testHtmlAndMediaShareTheFilesBody(): void {
		$html = 'https://wiki.pokemoncentral.it/File:Foo.png';
		$original = 'https://media.pokemoncentral.it/wiki/a/ab/Foo.png';

		$bodies = $this->expander()->buildBodies( [ $html ], [ $original ] );

		$files = $this->bodyFor( $bodies, 'files' );
		// 3 device-typed HTML entries + 1 plain media entry.
		$this->assertCount( 4, $files );
		$this->assertSame( $original, $files[3] );
	}

	public function testDuplicateHtmlUrlsAreDeduped(): void {
		$url = 'https://wiki.pokemoncentral.it/Pikachu';
		$bodies = $this->expander()->buildBodies( [ $url, $url ] );
		$this->assertCount( 3, $this->bodyFor( $bodies, 'files' ) );
	}

	public function testBatchingRespectsMaxBatch(): void {
		// 11 URLs x 3 device variants = 33 entries -> two files requests (30 + 3).
		$urls = [];
		for ( $i = 0; $i < 11; $i++ ) {
			$urls[] = "https://wiki.pokemoncentral.it/Page$i";
		}
		$bodies = $this->expander()->buildBodies( $urls );

		$fileBodies = array_values( array_filter(
			$bodies,
			static fn ( array $b ): bool => isset( $b['files'] )
		) );
		$this->assertCount( 2, $fileBodies );
		$this->assertCount( 30, $fileBodies[0]['files'] );
		$this->assertCount( 3, $fileBodies[1]['files'] );
	}

	public function testPrefixModeUsesPrefixesNotDeviceExpansion(): void {
		$url = 'https://wiki.pokemoncentral.it/Pikachu';
		$bodies = $this->expander( PurgeMode::Prefix )->buildBodies( [ $url ] );

		$this->assertCount( 1, $bodies );
		$this->assertSame( [ 'prefixes' => [ 'wiki.pokemoncentral.it/Pikachu' ] ], $bodies[0] );
	}

	public function testHostnameModeCollapsesToUniqueHosts(): void {
		$bodies = $this->expander( PurgeMode::Hostname )->buildBodies( [
			'https://wiki.pokemoncentral.it/A',
			'https://wiki.pokemoncentral.it/B',
		] );

		$this->assertSame( [ [ 'hosts' => [ 'wiki.pokemoncentral.it' ] ] ], $bodies );
	}

	public function testEmptyInputProducesNoBodies(): void {
		$this->assertSame( [], $this->expander()->buildBodies( [] ) );
	}

	/**
	 * @param array<int,array<string,list<mixed>>> $bodies
	 * @param string $key
	 * @return list<mixed>
	 */
	private function bodyFor( array $bodies, string $key ): array {
		foreach ( $bodies as $body ) {
			if ( isset( $body[$key] ) ) {
				return $body[$key];
			}
		}
		$this->fail( "No body with key '$key' was produced" );
	}
}
