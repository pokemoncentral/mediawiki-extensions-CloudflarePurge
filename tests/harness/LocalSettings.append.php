
// === CloudflarePurge integration-test configuration (appended by run-integration.sh) ===
wfLoadExtension( 'CloudflarePurge' );

$wgCloudflarePurgeEnabled = true;
$wgCloudflarePurgeDryRun = false;
$wgCloudflarePurgeZoneId = 'test-zone';
$wgCloudflarePurgeApiToken = 'test-token';
$wgCloudflarePurgeApiBase = 'http://mock-cf';
$wgCloudflarePurgeAllowedHosts = [ 'wiki.test', 'media.test' ];

// Never run jobs inline; the harness drains the queue explicitly via runJobs.
$wgJobRunRate = 0;

// Exercise the file hooks. Serve uploads from an absolute URL on a separate
// host, mirroring production (media.pokemoncentral.it via the AWS S3 repo) so
// File::getUrl()/getThumbUrl() return absolute URLs the allow-list accepts.
$wgEnableUploads = true;
$wgUploadPath = 'http://media.test/images';
