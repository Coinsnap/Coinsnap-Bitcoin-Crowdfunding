<?php
/**
 * Bundled core test, plain PHP (no WordPress):
 *   php tests/core-bundle-test.php [--verify]
 *
 * The shared Coinsnap core comes from Composer (coinsnap/coinsnap-core, pinned to one tag) and is
 * committed in vendor/coinsnap/coinsnap-core, so the plugin works as downloaded. This test checks
 * the pin, the lock file, the installed copy (also against vendor/composer/installed.json, offline), that
 * no hand-copied core exists in the usual old places, and that the plugin includes the core's own bootstrap
 * (never vendor/autoload.php) from its main file only and does not read the deprecated COINSNAP_CORE_* constants.
 * With --verify it also runs `composer install` from composer.json and composer.lock in a temporary
 * directory and checks that the result is byte-identical to the committed copy (needs network and
 * Composer; set COMPOSER_BIN to use another binary than "composer").
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = 0;

function t( string $name, bool $ok ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS[ $ok ? 't_pass' : 't_fail' ]++;
}

$root      = dirname( __DIR__ );
$main_file = 'coinsnap-bitcoin-crowdfunding.php';
$core_rel  = 'vendor/coinsnap/coinsnap-core';
$include   = 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';
// Crowdfunding never bundled a hand-copied core; these are the places other plugins used for one.
$old_paths = array( 'vendor/coinsnap-core/', 'vendor/coinsnap-core.php', 'vendor/src/', 'vendor/assets/' );
$verify    = in_array( '--verify', array_slice( $argv, 1 ), true );

function read_json( string $file ): ?array {
	if ( ! is_file( $file ) ) {
		return null;
	}
	$data = json_decode( (string) file_get_contents( $file ), true );
	return is_array( $data ) ? $data : null;
}

/** Every file below $dir, as relative path => sha1. */
function tree_hashes( string $dir ): array {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		if ( $file->isFile() ) {
			$rel         = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
			$out[ $rel ] = sha1_file( $file->getPathname() );
		}
	}
	ksort( $out );
	return $out;
}

/** The plugin's own PHP files: everything except vendor/ and dot-directories. */
function plugin_php_files( string $root ): array {
	$out = array();
	$it  = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			function ( $file ) use ( $root ) {
				$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
				if ( $file->isDir() ) {
					return ! in_array( $rel, array( 'vendor', 'docker-evidence' ), true ) && 0 !== strpos( $file->getFilename(), '.' ) && 'node_modules' !== $file->getFilename();
				}
				return 'php' === strtolower( $file->getExtension() );
			}
		)
	);
	foreach ( $it as $file ) {
		$out[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
	}
	sort( $out );
	return $out;
}

function rrmdir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $file ) {
		$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
	}
	rmdir( $dir );
}

// composer.json
$composer = read_json( $root . '/composer.json' );
t( "composer.json requires coinsnap/coinsnap-core exactly '1.3.0'", '1.3.0' === ( $composer['require']['coinsnap/coinsnap-core'] ?? null ) );
t( 'composer.json has no autoload key', is_array( $composer ) && ! array_key_exists( 'autoload', $composer ) );
t( "composer.json config preferred-install is 'dist'", 'dist' === ( $composer['config']['preferred-install'] ?? null ) );

// composer.lock
$lock         = read_json( $root . '/composer.lock' );
$lock_version = null;
foreach ( (array) ( $lock['packages'] ?? array() ) as $package ) {
	if ( 'coinsnap/coinsnap-core' === ( $package['name'] ?? '' ) ) {
		$lock_version = (string) ( $package['version'] ?? '' );
	}
}
t( "composer.lock has coinsnap/coinsnap-core at version '1.3.0'", '1.3.0' === $lock_version );

// The installed copy.
$bootstrap = $root . '/' . $include;
$header    = null;
if ( is_file( $bootstrap ) && preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', (string) file_get_contents( $bootstrap ), $m ) ) {
	$header = $m[1];
}
t( "$include exists", is_file( $bootstrap ) );
t( 'its Version: header equals the locked version', null !== $lock_version && $header === $lock_version );
t( "no $core_rel/.git (installed from the dist archive)", ! file_exists( $root . '/' . $core_rel . '/.git' ) );
t( "no $core_rel/tests", ! file_exists( $root . '/' . $core_rel . '/tests' ) );

// What Composer recorded when it installed vendor/ must be what the lock file names (no network needed).
$installed = read_json( $root . '/vendor/composer/installed.json' );
$inst_pkg  = null;
foreach ( (array) ( $installed['packages'] ?? $installed ?? array() ) as $package ) {
	if ( is_array( $package ) && 'coinsnap/coinsnap-core' === ( $package['name'] ?? '' ) ) {
		$inst_pkg = $package;
	}
}
$lock_pkg = null;
foreach ( (array) ( $lock['packages'] ?? array() ) as $package ) {
	if ( 'coinsnap/coinsnap-core' === ( $package['name'] ?? '' ) ) {
		$lock_pkg = $package;
	}
}
t( 'vendor/composer/installed.json has coinsnap/coinsnap-core with the version and dist reference of composer.lock',
	null !== $inst_pkg && null !== $lock_pkg && ( $inst_pkg['version'] ?? '' ) === ( $lock_pkg['version'] ?? '-' )
	&& ( $inst_pkg['dist']['reference'] ?? '' ) === ( $lock_pkg['dist']['reference'] ?? '-' ) );
t( 'vendor/index.php exists (no directory listing)', is_file( $root . '/vendor/index.php' ) );

// The old, hand-copied location.
foreach ( $old_paths as $old ) {
	t( "the old location $old does not exist", ! file_exists( $root . '/' . rtrim( $old, '/' ) ) );
}

// The plugin's own PHP files.
$files    = plugin_php_files( $root );
$autoload = array();
$old_refs = array();
$consts   = array();
$includes = array();
foreach ( $files as $rel ) {
	if ( in_array( $rel, array( 'tests/core-bundle-test.php' ), true ) ) {
		continue; // This file names every string it looks for.
	}
	$src = (string) file_get_contents( $root . '/' . $rel );
	if ( false !== strpos( $src, 'vendor/autoload.php' ) ) {
		$autoload[] = $rel;
	}
	foreach ( $old_paths as $old ) {
		if ( false !== strpos( $src, $old ) ) {
			$old_refs[] = $rel;
		}
	}
	if ( preg_match( '/COINSNAP_CORE_PLUGIN_URL|COINSNAP_CORE_PLUGIN_DIR|COINSNAP_CORE_VERSION/', $src ) ) {
		$consts[] = $rel;
	}
	if ( false !== strpos( $src, $include ) ) {
		$includes[] = $rel;
	}
}
t( 'the plugin has PHP files to check (' . count( $files ) . ')', count( $files ) > 5 );
t( 'no plugin PHP file outside vendor/ contains vendor/autoload.php' . ( $autoload ? ': ' . implode( ', ', $autoload ) : '' ), array() === $autoload );
t( 'no plugin PHP file outside vendor/ contains the old path' . ( $old_refs ? ': ' . implode( ', ', $old_refs ) : '' ), array() === $old_refs );
t( 'no plugin PHP file outside vendor/ reads COINSNAP_CORE_PLUGIN_URL, _PLUGIN_DIR or _VERSION' . ( $consts ? ': ' . implode( ', ', $consts ) : '' ), array() === $consts );
// uninstall.php runs without the main file, so it includes the core's bootstrap itself (core README).
t( "only $main_file (and uninstall.php) include $include" . ( $includes ? ' (found: ' . implode( ', ', $includes ) . ')' : '' ), in_array( $main_file, $includes, true ) && array() === array_diff( $includes, array( $main_file, 'uninstall.php' ) ) );

// Release archives: tests/ and docker-evidence/ stay out of the GitHub zip and the wordpress.org build.
$attr = is_file( $root . '/.gitattributes' ) ? (string) file_get_contents( $root . '/.gitattributes' ) : '';
$dist = is_file( $root . '/.distignore' ) ? (string) file_get_contents( $root . '/.distignore' ) : '';
t( '.gitattributes marks /tests and /docker-evidence export-ignore', 1 === preg_match( '#^/tests\s+export-ignore#m', $attr ) && 1 === preg_match( '#^/docker-evidence\s+export-ignore#m', $attr ) );
t( '.distignore lists /tests and /docker-evidence', 1 === preg_match( '#^/tests$#m', $dist ) && 1 === preg_match( '#^/docker-evidence$#m', $dist ) );
$unguarded = array();
foreach ( glob( $root . '/tests/*.php' ) as $tf ) {
	if ( false === strpos( (string) file_get_contents( $tf ), "if ( 'cli' !== PHP_SAPI )" ) ) {
		$unguarded[] = basename( $tf );
	}
}
t( 'every PHP test stops unless run from the command line' . ( $unguarded ? ': ' . implode( ', ', $unguarded ) : '' ), array() === $unguarded );

// --verify: a fresh install from the lock gives the committed copy.
if ( $verify ) {
	$tmp = sys_get_temp_dir() . '/core-bundle-verify-' . bin2hex( random_bytes( 6 ) );
	mkdir( $tmp );
	copy( $root . '/composer.json', $tmp . '/composer.json' );
	copy( $root . '/composer.lock', $tmp . '/composer.lock' );
	$bin = getenv( 'COMPOSER_BIN' ) ?: 'composer';
	$cmd = escapeshellcmd( $bin ) . ' install --no-interaction --no-progress --quiet --working-dir=' . escapeshellarg( $tmp ) . ' 2>&1';
	exec( $cmd, $output, $code );
	t( '--verify: composer install from composer.lock succeeded' . ( 0 !== $code ? ' (exit ' . $code . ': ' . implode( ' ', array_slice( $output, -3 ) ) . ')' : '' ), 0 === $code );
	$fresh     = tree_hashes( $tmp . '/' . $core_rel );
	$committed = tree_hashes( $root . '/' . $core_rel );
	$differ    = array_keys( array_diff_assoc( $fresh, $committed ) + array_diff_assoc( $committed, $fresh ) );
	t( '--verify: the fresh install has files (' . count( $fresh ) . ')', count( $fresh ) > 0 );
	t( "--verify: the fresh $core_rel is byte-identical to the committed one" . ( $differ ? ': ' . implode( ', ', array_slice( $differ, 0, 10 ) ) : '' ), count( $fresh ) > 0 && array() === $differ );
	rrmdir( $tmp );
}

echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
