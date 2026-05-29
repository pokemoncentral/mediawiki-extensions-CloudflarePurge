<?php
/**
 * Minimal stand-in for the Cloudflare API used by the integration harness.
 *
 * - POST /zones/{id}/purge_cache  -> records the raw body, returns CF success JSON
 * - GET  /__dump                  -> returns all recorded requests (JSON lines)
 * - GET  /__reset                 -> clears the recording
 */

$recordFile = getenv( 'CF_RECORD_FILE' ) ?: '/recordings/requests.jsonl';
$path = parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );

if ( $path === '/__reset' ) {
	@unlink( $recordFile );
	header( 'Content-Type: application/json' );
	echo json_encode( [ 'reset' => true ] );
	return;
}

if ( $path === '/__dump' ) {
	header( 'Content-Type: text/plain' );
	echo is_file( $recordFile ) ? file_get_contents( $recordFile ) : '';
	return;
}

// Record the purge request. The body is written verbatim (it is already valid
// JSON) so assertions can grep it without fighting double-escaping.
$record = $path . ' ' . file_get_contents( 'php://input' ) . "\n";
file_put_contents( $recordFile, $record, FILE_APPEND | LOCK_EX );

// Mimic a successful Cloudflare purge_cache response.
header( 'Content-Type: application/json' );
echo json_encode( [
	'success' => true,
	'errors' => [],
	'messages' => [],
	'result' => [ 'id' => 'mock-purge-id' ],
] );
