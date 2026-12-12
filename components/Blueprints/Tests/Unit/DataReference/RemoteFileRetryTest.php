<?php

namespace WordPress\Blueprints\Tests\Unit\DataReference;

use PHPUnit\Framework\TestCase;
use WordPress\Blueprints\DataReference\DataReferenceResolver;
use WordPress\Blueprints\DataReference\RemoteFile;
use WordPress\Blueprints\DataReference\URLReference;
use WordPress\Blueprints\Exception\DataResolutionException;
use WordPress\HttpClient\ByteStream\SeekableRequestReadStream;
use WordPress\HttpClient\Client;
use WordPress\HttpClient\Tests\WithServerTrait;

require_once __DIR__ . '/../../../../HttpClient/Tests/WithServerTrait.php';

/**
 * Remote Blueprint resources are retried when the server fails transiently, such as
 * the intermittent 502s downloads.wordpress.org sometimes answers with.
 */
class RemoteFileRetryTest extends TestCase {

	use WithServerTrait;

	const PORT = 8961;

	/** @var int[] */
	private $sleeps = array();

	private function remote_file( string $url, Client $client ): RemoteFile {
		$open_stream = static function () use ( $url, $client ) {
			return new SeekableRequestReadStream( $url, array( 'client' => $client ) );
		};

		return new RemoteFile(
			$open_stream(),
			basename( $url ),
			array(
				'open_stream' => $open_stream,
				'sleep'       => function ( int $milliseconds ) {
					$this->sleeps[] = $milliseconds;
				},
			)
		);
	}

	private function hits( string $base_url, string $key ): int {
		return (int) file_get_contents( "$base_url/flaky-hits/$key" );
	}

	public function test_resolver_retries_a_502_and_returns_the_file() {
		$this->withServer(
			function ( $url ) {
				$resolver = new DataReferenceResolver( new Client() );
				$file     = $resolver->resolve( new URLReference( "$url/flaky/1/502/resolver" ) );

				$this->assertSame( 'OK resolver', $file->getStream()->consume_all() );
				$this->assertSame( 2, $this->hits( $url, 'resolver' ) );
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}

	public function test_retries_transient_statuses_until_success() {
		$this->withServer(
			function ( $url ) {
				$file = $this->remote_file( "$url/flaky/2/503/two-failures", new Client() );

				$this->assertSame( 'OK two-failures', $file->getStream()->consume_all() );
				$this->assertSame( 3, $this->hits( $url, 'two-failures' ) );
				$this->assertCount( 2, $this->sleeps );
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}

	public function test_gives_up_after_the_attempt_limit() {
		$this->withServer(
			function ( $url ) {
				$file = $this->remote_file( "$url/flaky/9/502/persistent", new Client() );

				try {
					$file->getStream();
					$this->fail( 'Expected a DataResolutionException.' );
				} catch ( DataResolutionException $e ) {
					$this->assertSame(
						"Failed to load the URL from $url/flaky/9/502/persistent. Server responded with 502 Bad Gateway. (after 3 attempts)",
						$e->getMessage()
					);
				}
				$this->assertSame( 3, $this->hits( $url, 'persistent' ) );
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}

	public function test_does_not_retry_a_404() {
		$this->withServer(
			function ( $url ) {
				$file = $this->remote_file( "$url/flaky/9/404/missing", new Client() );

				try {
					$file->getStream();
					$this->fail( 'Expected a DataResolutionException.' );
				} catch ( DataResolutionException $e ) {
					$this->assertSame(
						"Failed to load the URL from $url/flaky/9/404/missing. Server responded with 404 Not Found.",
						$e->getMessage()
					);
				}
				$this->assertSame( 1, $this->hits( $url, 'missing' ) );
				$this->assertSame( array(), $this->sleeps );
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}

	public function test_retries_a_dropped_connection() {
		$this->withServer(
			function ( $url ) {
				$file = $this->remote_file( "$url/flaky/1/200/dropped?failure=drop", new Client() );

				$this->assertSame( 'OK dropped', $file->getStream()->consume_all() );
				$this->assertSame( 2, $this->hits( $url, 'dropped' ) );
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}

	public function test_does_not_retry_without_a_way_to_reopen_the_request() {
		$this->withServer(
			function ( $url ) {
				$file = new RemoteFile(
					new SeekableRequestReadStream( "$url/flaky/1/502/no-factory", array( 'client' => new Client() ) ),
					'no-factory'
				);

				$this->expectException( DataResolutionException::class );
				$this->expectExceptionMessage( 'Server responded with 502 Bad Gateway.' );
				$file->getStream();
			},
			'default',
			'127.0.0.1',
			self::PORT
		);
	}
}
