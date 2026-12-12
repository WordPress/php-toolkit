<?php

namespace WordPress\Blueprints\DataReference;

use WordPress\Blueprints\Exception\DataResolutionException;
use WordPress\ByteStream\ByteStreamException;
use WordPress\ByteStream\ReadStream\ByteReadStream;
use WordPress\HttpClient\HttpClientException;

/**
 * A file that is backed by a RequestReadStream.
 *
 * When it is given a way to open the request again, a transient failure is
 * retried before any of the response body is consumed: a 5xx, 408 or 429
 * response, or a request that fails before the response headers arrive.
 */
class RemoteFile extends File {

	const DEFAULT_MAX_ATTEMPTS   = 3;
	const INITIAL_RETRY_DELAY_MS = 500;
	const MAX_RETRY_DELAY_MS     = 5000;

	/**
	 * @var callable|null Returns a fresh stream for the same request.
	 */
	private $open_stream;

	/**
	 * @var int
	 */
	private $max_attempts;

	/**
	 * @var callable Sleeps for the given number of milliseconds.
	 */
	private $sleep;

	/**
	 * @param ByteReadStream $stream   The request stream for the first attempt.
	 * @param string         $filename The name of the file.
	 * @param array          $options  {
	 *     Optional. Retry options.
	 *
	 *     @type callable $open_stream  Returns a new stream for the same request. Without it,
	 *                                  nothing is retried.
	 *     @type int      $max_attempts Attempts in total, including the first one. Default 3.
	 *     @type callable $sleep        Receives a delay in milliseconds. Default usleep().
	 * }
	 */
	public function __construct( ByteReadStream $stream, string $filename, array $options = array() ) {
		parent::__construct( $stream, $filename );
		$this->open_stream  = $options['open_stream'] ?? null;
		$this->max_attempts = max( 1, (int) ( $options['max_attempts'] ?? self::DEFAULT_MAX_ATTEMPTS ) );
		$this->sleep        = $options['sleep'] ?? static function ( int $milliseconds ) {
			usleep( $milliseconds * 1000 );
		};
	}

	public function getStream(): ByteReadStream {
		// @TODO: Only accept streams with await_response() and get_url() methods.
		for ( $attempt = 1; ; $attempt++ ) {
			$response = null;
			$failure  = null;
			try {
				$response = $this->stream->await_response();
			} catch ( ByteStreamException | HttpClientException $e ) {
				$failure = $e;
			}

			if ( $response && $response->ok() ) {
				return $this->stream;
			}

			$transient = null === $response || self::is_transient_status( $response->status_code );
			if ( ! $transient || null === $this->open_stream || $attempt >= $this->max_attempts ) {
				break;
			}

			// Nothing of this response has been handed out yet, so the request can start over.
			$this->discard_stream( null !== $response );
			call_user_func( $this->sleep, $this->retry_delay_ms( $attempt, $response ) );
			$this->stream = call_user_func( $this->open_stream );
		}

		$attempts = $attempt > 1 ? sprintf( ' (after %d attempts)', $attempt ) : '';
		if ( null === $response ) {
			throw new DataResolutionException( $failure->getMessage() . $attempts, 0, $failure );
		}
		throw new DataResolutionException(
			sprintf(
				'Failed to load the URL from %s. Server responded with %d %s.%s',
				$response->request->url,
				$response->status_code,
				$response->get_reason_phrase(),
				$attempts
			)
		);
	}

	/**
	 * Closes the failed attempt's stream and removes its cache file. A request can only
	 * be closed once it has settled, so an error response's (typically tiny) body is read
	 * first. A request that failed in transport has settled already, and reading from it
	 * would never return.
	 */
	private function discard_stream( bool $has_response ): void {
		if ( $has_response ) {
			try {
				$this->stream->consume_all();
			} catch ( ByteStreamException | HttpClientException $e ) {
				// The request failed while draining, which settles it as well.
			}
		}
		try {
			$this->stream->close_reading();
		} catch ( ByteStreamException $e ) {
			// Nothing else holds this stream; the retry does not depend on closing it.
		}
	}

	private static function is_transient_status( int $status_code ): bool {
		return ( $status_code >= 500 && $status_code < 600 ) || 408 === $status_code || 429 === $status_code;
	}

	/**
	 * Exponential backoff with jitter, or the server's Retry-After when it asks for longer.
	 * Both are capped so a Blueprint never stalls for long on one resource.
	 */
	private function retry_delay_ms( int $attempt, $response ): int {
		$backoff = (int) ( self::INITIAL_RETRY_DELAY_MS * ( 2 ** ( $attempt - 1 ) ) );
		$delay   = (int) ( $backoff / 2 + mt_rand( 0, (int) ( $backoff / 2 ) ) );

		if ( $response && ( 429 === $response->status_code || 503 === $response->status_code ) ) {
			$retry_after = trim( (string) $response->get_header( 'retry-after' ) );
			if ( ctype_digit( $retry_after ) ) {
				$delay = max( $delay, (int) $retry_after * 1000 );
			} elseif ( '' !== $retry_after && false !== strtotime( $retry_after ) ) {
				$delay = max( $delay, ( strtotime( $retry_after ) - time() ) * 1000 );
			}
		}

		return min( $delay, self::MAX_RETRY_DELAY_MS );
	}
}
