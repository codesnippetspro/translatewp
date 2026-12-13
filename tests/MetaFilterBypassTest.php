<?php
/**
 * The queue counts read the meta table directly, past get_post_metadata filters, so the
 * plugin must register no such filter of its own: its counts then match its row reads.
 *
 * @package TranslateWP
 */

declare(strict_types=1);

$repo     = dirname( __DIR__ );
$pattern  = '/add_filter\s*\(\s*[\'"](get|default)_post_metadata[\'"]/';
$failures = 0;

$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		++$failures;
		fwrite( STDERR, "FAIL: $message\n" );
	}
};

$check( 1 === preg_match( $pattern, "add_filter( 'get_post_metadata', 'cb', 10, 4 );" ), 'the check finds a get_post_metadata filter' );
$check( 1 === preg_match( $pattern, 'add_filter("default_post_metadata", $cb);' ), 'the check finds a default_post_metadata filter' );

$found = [];
foreach ( [ 'Components', 'Entities', 'Functionality', 'Includes', 'Utils' ] as $folder ) {
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$repo/$folder", FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		if ( 'php' === $file->getExtension() && 1 === preg_match( $pattern, (string) file_get_contents( $file->getPathname() ) ) ) {
			$found[] = substr( $file->getPathname(), strlen( $repo ) + 1 );
		}
	}
}
foreach ( [ 'translatewp.php', 'uninstall.php' ] as $file ) {
	if ( 1 === preg_match( $pattern, (string) file_get_contents( "$repo/$file" ) ) ) {
		$found[] = $file;
	}
}
$check( [] === $found, 'the plugin registers no post meta filter: ' . implode( ', ', $found ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "MetaFilterBypassTest failed with $failures assertion(s)\n" );
	exit( 1 );
}
echo "MetaFilterBypassTest passed\n";
