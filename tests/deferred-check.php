<?php
// Site checks never wait for GitHub: a stale list is served at once and refreshed after the response;
// a changed first page is merged into the cached list instead of re-reading every page.
require_once __DIR__ . '/../lib/server.php';
use FLXUpdate\Server;

function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ' (got ' . var_export( $actual, true ) . ')' );
	}
}

$dir  = sys_get_temp_dir() . '/flx-defer-' . bin2hex( random_bytes( 6 ) );
$data = $dir . '/data';
mkdir( $data, 0750, true );
$process = null;
try {
	$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
	$address = stream_socket_get_name( $socket, false );
	fclose( $socket );
	$state = $dir . '/state.json';
	$router = <<<'ROUTER'
<?php
$f = __DIR__ . '/state.json';
$st = json_decode( (string) file_get_contents( $f ), true ) ?: array();
$path = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
if ( '/ready' === $path ) { echo 'ready'; return; }
parse_str( (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY ), $q );
$page = (int) ( $q['page'] ?? 1 );
$st['pages'][] = $page;
file_put_contents( $f, json_encode( $st ), LOCK_EX );
if ( ! empty( $st['slow'] ) ) { sleep( 3 ); }
header( 'ETag: "v' . (int) ( $st['etag'] ?? 1 ) . '"' );
if ( ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) === '"v' . (int) ( $st['etag'] ?? 1 ) . '"' ) { http_response_code( 304 ); return; }
$rel = function ( string $tag ) { return array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'published_at' => '2026-01-01T00:00:00Z', 'body' => '', 'assets' => array( array( 'name' => preg_replace( '/-v[0-9].*$/', '', $tag ) . '.zip', 'id' => 7, 'size' => 10 ) ) ); };
$out = array();
if ( 1 === $page ) {
	for ( $i = 99; $i >= 0; $i-- ) { $out[] = $rel( 'flx-demo-v3.0.' . $i ); }
} elseif ( 2 === $page ) {
	for ( $i = 0; $i < 30; $i++ ) { $out[] = $rel( 'flx-page-two-v1.0.' . $i ); }
}
header( 'Content-Type: application/json' );
echo json_encode( $out );
ROUTER;
	file_put_contents( $dir . '/router.php', $router );
	file_put_contents( $state, '{}' );
	$process = proc_open( array( PHP_BINARY, '-S', $address, $dir . '/router.php' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'file', $dir . '/http.log', 'a' ), 2 => array( 'file', $dir . '/http.log', 'a' ) ), $pipes );
	fclose( $pipes[0] );
	for ( $i = 0; $i < 100 && 'ready' !== @file_get_contents( 'http://' . $address . '/ready' ); $i++ ) { usleep( 10000 ); }

	$config = array( 'data_dir' => $data, 'base_url' => 'https://u.example', 'github_api' => 'http://' . $address, 'github_token' => '', 'public_repos' => 'example/public', 'repo' => '', 'cache_ttl' => 300 );
	$server = new Server( $config );
	$ref    = new ReflectionClass( Server::class );
	$prop   = function ( string $n, $v = null ) use ( $ref, &$server ) { $p = $ref->getProperty( $n ); $p->setAccessible( true ); if ( func_num_args() > 1 ) { $p->setValue( $server, $v ); } return $p->getValue( $server ); };
	$after  = $ref->getMethod( 'after_check' ); $after->setAccessible( true );
	$sig    = md5( json_encode( $server->repos() ) );
	$row    = function ( string $slug, string $v ) { return array( 'slug' => $slug, 'version' => $v, 'tag' => $slug . '-v' . $v, 'asset_id' => 1, 'prerelease' => false, 'public' => true, 'repo' => 'example/public', 'type' => 'plugin', 'name' => $slug ); };
	$old    = array( $row( 'flx-demo', '3.0.0' ), $row( 'flx-old', '1.0.0' ) );
	$put    = function ( array $extra ) use ( $data, $sig, $old ) { file_put_contents( $data . '/releases.json', json_encode( $extra + array( 'sig' => $sig, 'items' => $old, 'errors' => array() ) ) ); };
	$st     = function () use ( $state ) { return json_decode( (string) file_get_contents( $state ), true ) ?: array(); };
	$saved  = function () use ( $data ) { return json_decode( (string) file_get_contents( $data . '/releases.json' ), true ); };
	$vers   = function ( array $items ) { $o = array(); foreach ( $items as $r ) { $o[ $r['slug'] ][] = $r['version']; } return $o; };

	// 1) Stale list on a site check: served at once, GitHub untouched until after the response.
	$put( array( 'at' => time() - 1000, 'etags' => array( 'example/public' => '"v0"' ), 'full_at' => array( 'example/public' => time() ) ) );
	file_put_contents( $state, json_encode( array( 'slow' => true ) ) );
	$prop( 'defer', true );
	$t = hrtime( true );
	$list = $server->releases();
	same( ( hrtime( true ) - $t ) / 1e9 < 1, true, 'A site check does not wait for a slow GitHub' );
	same( count( $list ), 2, 'The stale list is served' );
	same( $st()['pages'] ?? array(), array(), 'GitHub is not called before the response' );
	same( $prop( 'refresh_due' ), true, 'A refresh is scheduled for after the response' );

	// 2) After the response: the changed first page is merged, page 2 is not read.
	file_put_contents( $state, '{}' );
	$after->invoke( $server );
	same( $st()['pages'] ?? array(), array( 1 ), 'Only the first page is read when it reaches a known release' );
	$v = $vers( $saved()['items'] );
	same( count( $v['flx-demo'] ?? array() ), 100, 'New releases from the first page are added' );
	same( $v['flx-old'] ?? array(), array( '1.0.0' ), 'Releases on unread pages stay from the cache' );
	same( (int) $saved()['at'] > time() - 5, true, 'The merged list is fresh' );

	// 3) "Check now" with a full read due: only a conditional first-page request before the response.
	$server = new Server( $config );
	$put( array( 'at' => 0, 'etags' => array( 'example/public' => '"v1"' ), 'full_at' => array( 'example/public' => time() - Server::RELEASE_FULL_TTL - 5 ) ) );
	file_put_contents( $state, '{}' );
	$prop( 'defer', true ); $prop( 'fresh', true );
	$server->releases();
	same( $st()['pages'] ?? array(), array( 1 ), 'Check now asks only the first page (304)' );
	same( $prop( 'full_due' ), true, 'The due full read is left for after the response' );
	same( $vers( $saved()['items'] )['flx-old'] ?? array(), array( '1.0.0' ), 'A 304 keeps the cached list' );

	// 4) After the response the full read runs: every page, unknown old releases dropped.
	file_put_contents( $state, '{}' );
	$after->invoke( $server );
	same( $st()['pages'] ?? array(), array( 1, 2 ), 'The full read reads every page after the response' );
	$v = $vers( $saved()['items'] );
	same( isset( $v['flx-old'] ), false, 'A release gone from GitHub drops on the full read' );
	same( count( $v['flx-page-two'] ?? array() ), 30, 'The full read includes older pages' );
	same( (int) ( $saved()['full_at']['example/public'] ?? 0 ) > time() - 5, true, 'The full read time is recorded' );
} finally {
	if ( $process ) { proc_terminate( $process ); proc_close( $process ); }
	array_map( 'unlink', array_merge( glob( $data . '/*' ) ?: array(), glob( $data . '/.[!.]*' ) ?: array(), glob( $dir . '/*.*' ) ?: array() ) );
	@rmdir( $data ); @rmdir( $dir );
}
echo "Deferred check passed.\n";
