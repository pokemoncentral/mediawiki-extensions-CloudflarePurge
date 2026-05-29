<?php
/**
 * Test-only maintenance script: perform a real file upload through
 * UploadBase::performUpload() so the UploadComplete hook fires (importImages.php
 * uploads via LocalFile directly and does not trigger the hook).
 *
 * @file
 */

use MediaWiki\Maintenance\Maintenance;

require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

class DoUpload extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addArg( 'src', 'Path to the source image file' );
		$this->addArg( 'dest', 'Destination file name, e.g. Test.png' );
		$this->addOption( 'user', 'Uploader username', false, true );
	}

	public function execute() {
		$src = $this->getArg( 0 );
		$dest = $this->getArg( 1 );
		$userName = $this->getOption( 'user', 'Admin' );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( $userName );
		if ( !$user ) {
			$this->fatalError( "Bad user: $userName" );
		}

		$upload = new UploadFromFile();
		$upload->initializePathInfo( $dest, $src, (int)filesize( $src ), false );

		$verify = $upload->verifyUpload();
		if ( $verify['status'] !== UploadBase::OK ) {
			$this->fatalError( 'verifyUpload failed: ' . var_export( $verify, true ) );
		}

		$status = $upload->performUpload( 'integration test upload', '', false, $user );
		if ( !$status->isGood() ) {
			$this->fatalError( 'performUpload failed: ' . $status->__toString() );
		}

		$this->output( "uploaded $dest\n" );
	}
}

$maintClass = DoUpload::class;
require_once RUN_MAINTENANCE_IF_MAIN;
