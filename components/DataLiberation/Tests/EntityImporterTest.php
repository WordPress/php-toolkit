<?php

use PHPUnit\Framework\TestCase;
use WordPress\DataLiberation\Importer\EntityImporter;

class EntityImporterTest extends TestCase {
	public function test_attachment_that_was_not_downloaded_is_an_error_and_not_an_exception() {
		$importer = new class() extends EntityImporter {
			public function __construct() {
				// The parent constructor needs a WordPress site.
			}

			public function import_attachment_post( $post ) {
				return $this->process_attachment( $post, array() );
			}
		};

		// import_post() skips posts that return a WP_Error and continues with the next one.
		$result = $importer->import_attachment_post( array( 'local_file_path' => __DIR__ . '/missing.png' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
	}
}
