<?php

declare(strict_types=1);

use TranslateWP\Functionality\TemplatePacks;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

wp_test_reset( [] );
new TemplatePacks();

// WordPress hands an action run without arguments one empty string; the scheduled hook must take it.
try {
	do_action( TemplatePacks::HOOK );
} catch ( \TypeError $error ) {
	fwrite( STDERR, 'a bare do_action of the template pack hook throws: ' . $error->getMessage() . "\n" );
	exit( 1 );
}

echo "TemplatePacksHookTest passed\n";
