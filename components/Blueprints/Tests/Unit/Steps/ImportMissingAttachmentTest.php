<?php

namespace WordPress\Blueprints\Tests\Unit\Steps;

require_once __DIR__ . '/StepTestCase.php';

class ImportMissingAttachmentTest extends StepTestCase {
	public function test_import_continues_when_an_attachment_was_not_downloaded() {
		$result = $this->runtime->eval_php_code_in_subprocess(
			<<<'PHP'
<?php
require_once getenv( 'WP_CORE_DIR' ) . '/wp-load.php';
require_once getenv( 'TOOLKIT_BOOTSTRAP' );

use WordPress\DataLiberation\Importer\EntityImporter;
use WordPress\DataLiberation\ImportEntity;

$importer = new EntityImporter();
$imported = array();
foreach (
	array(
		array(
			'post_id'         => 1001,
			'post_type'       => 'attachment',
			'post_title'      => 'Missing image',
			'local_file_path' => '/does/not/exist.png',
		),
		array(
			'post_id'      => 1002,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'After the image',
			'post_content' => 'Hello',
		),
	) as $post
) {
	$imported[] = (bool) $importer->import_entity( new ImportEntity( 'post', $post ) );
}
append_output( json_encode( $imported ) );
PHP
			,
			array( 'TOOLKIT_BOOTSTRAP' => dirname( __DIR__, 5 ) . '/bootstrap.php' )
		);

		$this->assertSame( '[false,true]', $result->output_file_content );
	}
}
