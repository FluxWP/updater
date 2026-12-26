<?php
// Package ownership: only the repository that owns a slug serves it, whatever version another repository publishes.
require_once __DIR__ . '/../lib/server.php';
use FLXUpdate\Server;
function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
	}
}
function rel( string $slug, string $version, string $repo, bool $is_public, string $at ): array {
	return array( 'slug' => $slug, 'version' => $version, 'repo' => $repo, 'public' => $is_public, 'published_at' => $at, 'asset_id' => 1, 'prerelease' => false );
}
function catalog_has( $s, string $slug, string $repo ): bool {
	$c = $s->catalog( 'stable' );
	return isset( $c[ $slug ] ) && $c[ $slug ]['repo'] === $repo;
}
function tags( array $items ): array {
	return array_map(
		static function ( $r ) {
			return $r['slug'] . '-' . $r['version'] . '@' . $r['repo'];
		},
		$items
	);
}

$core    = rel( 'core-plugin', '1.4.0', 'Org/core', true, '2026-01-10T10:00:00Z' );
$extra   = rel( 'extra-plugin', '0.3.0', 'Org/extras', false, '2026-02-01T10:00:00Z' );
$school  = rel( 'school-plugin', '2.0.0', 'Org/school', false, '2026-03-01T10:00:00Z' );
$fake    = rel( 'core-plugin', '99.0.0', 'Org/school', false, '2026-11-01T10:00:00Z' );
$fake_ex = rel( 'extra-plugin', '9.0.0', 'Org/school', false, '2026-11-02T10:00:00Z' );
$repos   = array( 'Org/extras', 'Org/school', 'Org/core' );

/* --- Pure rules ---------------------------------------------------- */
$owners = array( 'core-plugin' => array( 'repo' => 'Org/core' ), 'extra-plugin' => array( 'repo' => 'Org/extras' ) );
$items  = array( $core, $extra, $school, $fake, $fake_ex );
$map    = Server::resolve_owners( $items, $owners, $repos );
same( $map, array( 'core-plugin' => 'Org/core', 'extra-plugin' => 'Org/extras', 'school-plugin' => 'Org/school' ), 'Recorded owners stay, a new slug goes to its publisher' );
same( tags( Server::owned_only( $items, $map ) ), array( 'core-plugin-1.4.0@Org/core', 'extra-plugin-0.3.0@Org/extras', 'school-plugin-2.0.0@Org/school' ), 'A higher version from another repository is not served' );
same(
	array_map(
		static function ( $b ) {
			return $b['slug'] . ' ' . $b['version'] . ' ' . $b['repo'] . ' owner ' . $b['owner'];
		},
		Server::blocked_releases( $items, $map )
	),
	array( 'core-plugin 99.0.0 Org/school owner Org/core', 'extra-plugin 9.0.0 Org/school owner Org/extras' ),
	'Blocked releases are listed with their owner'
);
same( Server::resolve_owners( array( $core, $fake ), array(), $repos )['core-plugin'], 'Org/school', 'Without a record a private repository still hides the public copy' );
same(
	Server::resolve_owners( array( $extra, rel( 'extra-plugin', '0.1.0', 'Org/school', false, '2026-01-05T10:00:00Z' ) ), array(), $repos )['extra-plugin'],
	'Org/school',
	'Between two private repositories the first publisher owns the package'
);
same( Server::resolve_owners( array( $fake ), array( 'core-plugin' => array( 'repo' => 'Org/gone' ) ), $repos )['core-plugin'], 'Org/school', 'A record for a repository that is no longer a source is ignored' );
same( Server::resolve_owners( array( $fake ), array( 'core-plugin' => array( 'repo' => 'org/CORE' ) ), $repos )['core-plugin'], 'org/CORE', 'Repository names compare without case' );
same( tags( Server::owned_only( array( $fake ), array( 'core-plugin' => 'org/CORE' ) ) ), array(), 'The owner keeps the package even when none of its releases are listed' );

/* --- Server: learn, serve, change the owner ------------------------- */
$dir = sys_get_temp_dir() . '/flx-owner-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
$ref = new ReflectionClass( Server::class );
$s   = $ref->newInstanceWithoutConstructor();
$set = function ( string $name, $value ) use ( $ref, $s ) {
	$p = $ref->getProperty( $name );
	$p->setAccessible( true );
	$p->setValue( $s, $value );
};
$call = function ( string $name, ...$args ) use ( $ref, $s ) {
	$m = $ref->getMethod( $name );
	$m->setAccessible( true );
	return $m->invoke( $s, ...$args );
};
$set( 'data_dir', $dir );
$set( 'config', array( 'cache_ttl' => 300, 'repo' => 'Org/extras, Org/school, Org/core', 'public_repos' => 'Org/core', 'public_packages' => '' ) );
$sig   = md5( json_encode( $call( 'repos' ) ) );
$cache = function ( array $items ) use ( $dir, $sig ) {
	file_put_contents( $dir . '/releases.json', json_encode( array( 'at' => time(), 'sig' => $sig, 'items' => $items ) ) );
};
$fresh = function () use ( $set ) {
	$set( 'owners', null );
};

// First read after the upgrade: every package gets its current repository as owner.
$cache( array( $core, $extra, $school ) );
$call( 'learn_owners', array( $core, $extra, $school ) );
$saved = json_decode( (string) file_get_contents( $dir . '/owners.json' ), true );
same( array( $saved['owners']['core-plugin']['repo'], $saved['owners']['core-plugin']['by'], $saved['blocked'] ), array( 'Org/core', 'auto', array() ), 'Owners are recorded on a complete read' );

// Another repository now publishes the core package with a higher version and a valid-looking release.
$cache( $items );
$call( 'learn_owners', $items );
$fresh();
$catalog = $s->catalog( 'stable' );
same( array( $catalog['core-plugin']['version'], $catalog['core-plugin']['repo'], $catalog['extra-plugin']['version'] ), array( '1.4.0', 'Org/core', '0.3.0' ), 'The catalog keeps the owner\'s version' );
same( count( $s->versions( 'stable' )['core-plugin'] ), 1, 'The foreign version is not offered for rollback either' );
$all_access = array( 'name' => 't', 'packages' => '*', 'channel' => 'stable' );
same( $s->catalog( 'stable', $all_access )['core-plugin']['version'], '1.4.0', 'A key with access to every repository gets the owner\'s version too' );
same( count( $s->owner_conflicts() ), 2, 'The panel lists both blocked packages' );
$log = (string) file_get_contents( $dir . '/access.log' );
same( substr_count( $log, "\towner-block\t" ), 2, 'Each blocked package is logged' );
$call( 'learn_owners', $items );
same( substr_count( (string) file_get_contents( $dir . '/access.log' ), "\towner-block\t" ), 2, 'A blocked package is logged once, not on every read' );

// The owner is changed only by hand, and only to a configured source.
same( $s->set_owner( 'core-plugin', 'Other/repo' ), false, 'An unknown repository cannot become the owner' );
same( $s->set_owner( '../x', 'Org/school' ), false, 'An invalid package name is refused' );
same( $s->set_owner( 'extra-plugin', 'org/school' ), true, 'The owner can be moved to another source' );
$fresh();
$catalog = $s->catalog( 'stable' );
same( array( $catalog['extra-plugin']['version'], $catalog['extra-plugin']['repo'], $catalog['core-plugin']['version'] ), array( '9.0.0', 'Org/school', '1.4.0' ), 'After the move the new owner serves the package, others are unchanged' );
same(
	array_map(
		static function ( $b ) {
			return $b['slug'] . '@' . $b['repo'];
		},
		$s->owner_conflicts()
	),
	array( 'core-plugin@Org/school', 'extra-plugin@Org/extras' ),
	'The old repository\'s copies are now the blocked ones'
);
$call( 'learn_owners', $items );
$saved = json_decode( (string) file_get_contents( $dir . '/owners.json' ), true );
same( array( $saved['owners']['extra-plugin']['repo'], $saved['owners']['extra-plugin']['by'] ), array( 'Org/school', 'panel' ), 'A later read keeps the manual owner' );

// An old copy left behind in the previous repository can be dismissed; a higher version brings the warning back.
same( $s->dismiss_conflict( 'extra-plugin', 'Org/nowhere' ), false, 'Only a listed warning can be dismissed' );
same( $s->dismiss_conflict( 'core-plugin', 'org/SCHOOL' ), true, 'A warning can be dismissed' );
same( array_column( $s->owner_conflicts(), 'slug' ), array( 'extra-plugin' ), 'A dismissed warning is no longer listed' );
$call( 'learn_owners', $items );
same( array_column( $s->owner_conflicts(), 'slug' ), array( 'extra-plugin' ), 'A later read keeps the dismissal' );
same( catalog_has( $s, 'core-plugin', 'Org/core' ), true, 'The dismissed release is still not served' );
$newer = rel( 'core-plugin', '99.1.0', 'Org/school', false, '2026-12-01T10:00:00Z' );
$cache( array( $core, $extra, $school, $newer, $fake_ex ) );
same( array_column( $s->owner_conflicts(), 'version' ), array( '99.1.0', '0.3.0' ), 'A higher version from that repository brings the warning back' );
same( $s->set_owner( 'core-plugin', 'Org/school' ), true, 'Moving the owner clears its dismissals' );

// A source that is removed loses its packages; the remaining publisher takes over on the next read.
$set( 'config', array( 'cache_ttl' => 300, 'repo' => 'Org/extras, Org/school', 'public_repos' => '', 'public_packages' => '' ) );
$fresh();
$call( 'learn_owners', array( $extra, $school, $fake, $fake_ex ) );
$saved = json_decode( (string) file_get_contents( $dir . '/owners.json' ), true );
same( $saved['owners']['core-plugin']['repo'], 'Org/school', 'Removing a source frees its packages' );

array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );

/* --- Through the GitHub read: owners are learned only from a complete read ---- */
$dir = sys_get_temp_dir() . '/flx-owner-gh-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir . '/data', 0750, true );
$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $message );
if ( ! $socket ) {
	throw new RuntimeException( 'fixture socket: ' . $message );
}
$address = stream_socket_get_name( $socket, false );
fclose( $socket );
$state = function ( array $repos, array $fail = array() ) use ( $dir ) {
	file_put_contents( $dir . '/state.json', json_encode( array( 'repos' => $repos, 'fail' => $fail ) ), LOCK_EX );
};
$gh = static function ( string $slug, string $version, string $at ): array {
	return array(
		'tag_name' => $slug . '-v' . $version, 'draft' => false, 'prerelease' => false, 'published_at' => $at, 'body' => '',
		'assets'   => array( array( 'name' => $slug . '.zip', 'id' => 7, 'size' => 10 ) ),
	);
};
file_put_contents(
	$dir . '/router.php',
	<<<'ROUTER'
<?php
$state = json_decode( (string) file_get_contents( __DIR__ . '/state.json' ), true );
$path  = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
if ( '/ready' === $path ) { echo 'ready'; return; }
if ( preg_match( '#^/repos/([^/]+/[^/]+)/releases$#', $path, $m ) ) {
	if ( in_array( $m[1], (array) $state['fail'], true ) ) { http_response_code( 503 ); echo 'unavailable'; return; }
	header( 'Content-Type: application/json' );
	echo json_encode( (array) ( $state['repos'][ $m[1] ] ?? array() ) );
	return;
}
http_response_code( 404 );
ROUTER
);
$process = proc_open(
	array( PHP_BINARY, '-S', $address, $dir . '/router.php' ),
	array( 0 => array( 'pipe', 'r' ), 1 => array( 'file', $dir . '/http.log', 'a' ), 2 => array( 'file', $dir . '/http.log', 'a' ) ),
	$pipes
);
fclose( $pipes[0] );
try {
	$state( array() );
	for ( $i = 0; $i < 200 && 'ready' !== @file_get_contents( 'http://' . $address . '/ready' ); $i++ ) {
		usleep( 10000 );
	}
	$config = array(
		'data_dir'     => $dir . '/data',
		'base_url'     => 'https://updates.example.test',
		'github_api'   => 'http://' . $address,
		'github_token' => 'test-token',
		'repo'         => 'Org/school, Org/core',
		'public_repos' => 'Org/core',
		'cache_ttl'    => 300,
	);
	$owners_file = $dir . '/data/owners.json';
	$real_core   = array( $gh( 'core-plugin', '1.4.0', '2026-01-10T10:00:00Z' ) );
	$with_fake   = array( $gh( 'school-plugin', '2.0.0', '2026-03-01T10:00:00Z' ), $gh( 'core-plugin', '99.0.0', '2026-11-01T10:00:00Z' ) );

	// The owner's repository cannot be read and nothing is cached: nothing is recorded.
	$state( array( 'Org/core' => $real_core, 'Org/school' => array( $with_fake[0] ) ), array( 'Org/core' ) );
	$server = new Server( $config );
	same( array_keys( $server->catalog( 'stable' ) ), array( 'school-plugin' ), 'A partial read still serves what was read' );
	same( is_file( $owners_file ), false, 'A partial read records no owner' );

	// Complete read: owners are recorded.
	$state( array( 'Org/core' => $real_core, 'Org/school' => array( $with_fake[0] ) ) );
	$server = new Server( $config );
	$server->expire_releases();
	same( $server->catalog( 'stable' )['core-plugin']['repo'], 'Org/core', 'Complete read serves the core package from its repository' );
	same( json_decode( (string) file_get_contents( $owners_file ), true )['owners']['core-plugin']['repo'], 'Org/core', 'Complete read records the owner' );

	// The other repository publishes the core package while the owner's repository is unreachable.
	$state( array( 'Org/core' => $real_core, 'Org/school' => $with_fake ), array( 'Org/core' ) );
	$server = new Server( $config );
	$server->expire_releases();
	$catalog = $server->catalog( 'stable' );
	same( array( $catalog['core-plugin']['version'], $catalog['core-plugin']['repo'] ), array( '1.4.0', 'Org/core' ), 'The owner keeps the package while its repository is unreachable' );

	// Both readable again: still the owner's version, the foreign one is reported.
	$state( array( 'Org/core' => $real_core, 'Org/school' => $with_fake ) );
	$server = new Server( $config );
	$server->expire_releases();
	same( $server->catalog( 'beta' )['core-plugin']['version'], '1.4.0', 'The foreign release never wins' );
	same( $server->owner_conflicts()[0]['repo'], 'Org/school', 'The foreign release is reported' );
	same( substr_count( (string) file_get_contents( $dir . '/data/access.log' ), "\towner-block\t" ), 1, 'The foreign release is logged' );
} finally {
	proc_terminate( $process );
	proc_close( $process );
	array_map( 'unlink', array_merge( glob( $dir . '/data/*' ), glob( $dir . '/data/.[!.]*' ) ?: array(), glob( $dir . '/*.*' ) ) );
	@rmdir( $dir . '/data' );
	@rmdir( $dir );
}
echo "Package owner checks passed.\n";
