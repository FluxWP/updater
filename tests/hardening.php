<?php
// Security and load regressions, end to end: the real index.php behind PHP's web server and a fake GitHub.
$root = dirname( __DIR__ );
$dir  = sys_get_temp_dir() . '/flx-hard-' . bin2hex( random_bytes( 6 ) );
$data = $dir . '/app/data';
$procs = array();

function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ' (got ' . substr( var_export( $actual, true ), 0, 600 ) . ')' );
	}
}
function copy_tree( string $from, string $to ): void {
	mkdir( $to, 0750, true );
	foreach ( array_diff( scandir( $from ), array( '.', '..' ) ) as $f ) {
		is_dir( "$from/$f" ) ? copy_tree( "$from/$f", "$to/$f" ) : copy( "$from/$f", "$to/$f" );
	}
}
function drop_tree( string $d ): void {
	foreach ( array_diff( (array) @scandir( $d ), array( '.', '..', false ) ) as $f ) {
		is_dir( "$d/$f" ) ? drop_tree( "$d/$f" ) : unlink( "$d/$f" );
	}
	@rmdir( $d );
}
function free_address(): string {
	$s = stream_socket_server( 'tcp://127.0.0.1:0' );
	$a = stream_socket_get_name( $s, false );
	fclose( $s );
	return $a;
}
function serve( string $address, string $router, string $log, int $workers ) {
	$env = getenv();
	foreach ( array_keys( $env ) as $k ) {
		if ( 0 === strpos( $k, 'FLX_UPDATE_' ) ) {
			unset( $env[ $k ] );
		}
	}
	$p = proc_open( array( PHP_BINARY, '-S', $address, $router ), array( array( 'file', '/dev/null', 'r' ), array( 'file', $log, 'a' ), array( 'file', $log, 'a' ) ), $pipes, dirname( $router ), array( 'PHP_CLI_SERVER_WORKERS' => (string) $workers ) + $env );
	for ( $i = 0; $i < 200; $i++ ) {
		$c = @stream_socket_client( 'tcp://' . $address, $e, $s, 1 );
		if ( $c ) {
			fclose( $c );
			return $p;
		}
		usleep( 20000 );
	}
	throw new RuntimeException( 'Test server did not start' );
}

try {
	mkdir( $dir . '/gh', 0750, true );
	copy_tree( $root . '/lib', $dir . '/app/lib' );
	copy( $root . '/index.php', $dir . '/app/index.php' );
	mkdir( $data, 0750 );

	// ZIP bytes: only the size, the digest and the first two bytes matter to the server.
	$zip = 'PK' . str_repeat( 'z', 998 );
	file_put_contents(
		$dir . '/gh/router.php',
		'<?php $zip = ' . var_export( $zip, true ) . ';' . <<<'ROUTER'

$path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
file_put_contents( __DIR__ . '/log', $path . "\n", FILE_APPEND | LOCK_EX );
if ( is_file( __DIR__ . '/slow' ) ) { sleep( 3 ); }
if ( is_file( __DIR__ . '/down' ) ) { http_response_code( 500 ); return; }
$asset = function ( string $name, int $id, string $digest = '' ) use ( $zip ) {
	return array( 'name' => $name, 'id' => $id, 'size' => 1000, 'digest' => 'sha256:' . ( $digest ?: hash( 'sha256', $zip ) ) );
};
$rel = function ( string $tag, array $assets ) {
	return array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'published_at' => '2026-01-01T00:00:00Z', 'body' => '', 'assets' => $assets );
};
if ( '/repos/example/public/releases' === $path || '/repos/example/moved/releases' === $path ) {
	$out = '/repos/example/moved/releases' === $path ? array( $rel( 'flx-moved-v1.0.0', array( $asset( 'flx-moved.zip', 21 ) ) ) ) : array(
		$rel( 'flx-demo-v1.0.0', array( $asset( 'flx-demo.zip', 11 ) ) ),
		$rel( 'flx-bad-v1.0.0', array( $asset( 'flx-bad.zip', 12, str_repeat( '0', 64 ) ) ) ),
		$rel( 'flx-short-v1.0.0', array( $asset( 'flx-short.zip', 13 ) ) ),
	);
	if ( is_file( __DIR__ . '/new' ) && '/repos/example/public/releases' === $path ) { array_unshift( $out, $rel( 'flx-demo-v1.1.0', array( $asset( 'flx-demo.zip', 14 ) ) ) ); }
	$body = json_encode( $out ); $etag = '"' . md5( $body ) . '"';
	header( 'ETag: ' . $etag );
	if ( ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) === $etag ) { http_response_code( 304 ); return; }
	echo $body; return;
}
if ( '/repos/example/app/releases' === $path ) {
	echo json_encode( array( $rel( 'fluxapp-v1.0.0', array( $asset( 'fluxapp-fluxwp-1.0.0-macos-universal.dmg', 31 ) ) ) ) ); return;
}
if ( '/repos/example/app/releases/assets/31' === $path ) { header( 'Location: https://objects.example/file?sig=1', true, 302 ); return; }
if ( preg_match( '#/releases/assets/(\d+)$#', $path, $m ) ) { echo '13' === $m[1] ? substr( $zip, 0, 500 ) : $zip; return; }
http_response_code( 404 ); echo '{}';
ROUTER
	);
	$gh   = free_address();
	$addr = free_address();
	$site = 'flxu_' . str_repeat( 'b', 48 );
	$mgr  = 'flxm_' . str_repeat( 'a', 48 );
	file_put_contents( $dir . '/app/config.php', '<?php return ' . var_export( array( 'github_api' => 'http://' . $gh, 'base_url' => 'http://' . $addr, 'data_dir' => $data ), true ) . ';' );
	$settings = array(
		'admin_user' => 'admin', 'admin_password_hash' => password_hash( 'long-password-1', PASSWORD_BCRYPT, array( 'cost' => 4 ) ), 'secret' => str_repeat( 's', 64 ),
		'github_token' => 'token-value', 'public_repos' => 'example/public, example/moved', 'fluxapp_repo' => 'example/app', 'geo_auto' => false,
		'manager_keys' => array( hash( 'sha256', $mgr ) => array( 'name' => 'M', 'created' => 1, 'last' => time(), 'hint' => 'aaaa' ) ),
		'sites' => array( hash( 'sha256', $site ) => array( 'name' => 'S', 'packages' => '*', 'channel' => 'stable', 'active' => true ) ),
	);
	file_put_contents( $data . '/settings.json', json_encode( $settings ) );
	$procs[] = serve( $gh, $dir . '/gh/router.php', $dir . '/gh.log', 4 );
	$procs[] = serve( $addr, $dir . '/app/index.php', $dir . '/app.log', 4 );

	$req = function ( string $method, string $path, $body = null, array $headers = array() ) use ( $addr ) {
		$ch = curl_init( 'http://' . $addr . $path );
		$h  = array();
		curl_setopt_array( $ch, array(
			CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers,
			CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$h ) {
				$p = explode( ':', $line, 2 );
				if ( 2 === count( $p ) ) { $h[ strtolower( trim( $p[0] ) ) ] = trim( $p[1] ); }
				return strlen( $line );
			},
		) );
		if ( null !== $body ) { curl_setopt( $ch, CURLOPT_POSTFIELDS, $body ); }
		$t   = hrtime( true );
		$out = (string) curl_exec( $ch );
		return array( 'code' => curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), 'body' => $out, 'h' => $h, 'time' => ( hrtime( true ) - $t ) / 1e9 );
	};
	$json   = function ( string $f ) use ( $data ) { return json_decode( (string) file_get_contents( $data . '/' . $f ), true ); };
	$calls  = function ( string $needle ) use ( $dir ) { return substr_count( (string) @file_get_contents( $dir . '/gh/log' ), $needle ); };
	$clear  = function () use ( $dir ) { file_put_contents( $dir . '/gh/log', '' ); };
	$stale  = function ( string $f ) use ( $data ) { $c = json_decode( (string) file_get_contents( "$data/$f" ), true ); $c['at'] = time() - 5000; file_put_contents( "$data/$f", json_encode( $c ) ); };
	$until  = function ( callable $ok ) { for ( $i = 0; $i < 100 && ! $ok(); $i++ ) { usleep( 100000 ); } return $ok(); };
	$key    = array( 'X-FluxWP-Site-Key: ' . $site );
	$admin  = array( 'X-FluxWP-Manager-Key: ' . $mgr );
	$action = function ( array $a ) use ( $req, $admin ) { return $req( 'POST', '/v1/admin/action', json_encode( $a ), array_merge( $admin, array( 'Content-Type: application/json' ) ) ); };

	// 1) Text from a site that is not valid UTF-8 (or is cut in the middle of a character) never empties a data file.
	$r = $req( 'POST', '/v1/check', json_encode( array( 'wp' => 'a' . str_repeat( 'é', 30 ), 'php' => '8.3', 'usage' => true, 'packages' => array( 'flx-demo' => 'a' . str_repeat( 'é', 40 ) ) ) ), $key );
	same( $r['code'], 200, 'A keyed check answers' );
	same( $until( function () use ( $data ) { return is_file( $data . '/sites.json' ); } ), true, 'The site state is written' );
	$row = $json( 'sites.json' )[ hash( 'sha256', $site ) ] ?? array();
	same( $row['wp'] ?? '', 'a' . str_repeat( 'é', 9 ), 'Text is cut at a character boundary' );
	$req( 'POST', '/v1/admin/action', http_build_query( array( 'action' => 'save_webhook', 'webhook_secret' => "\xff\xfe\xff" . str_repeat( 'x', 20 ) ) ), $admin );
	same( $json( 'settings.json' )['github_token'] ?? '', 'token-value', 'Invalid bytes sent to a panel action keep settings.json' );

	// 2) A manager key alone cannot take over the panel password.
	$hash = $json( 'settings.json' )['admin_password_hash'];
	$r    = $action( array( 'action' => 'change_password', 'password' => 'new-password-22', 'password2' => 'new-password-22' ) );
	same( array( $r['code'], json_decode( $r['body'], true )['ok'] ?? null ), array( 422, false ), 'Password change needs the current password' );
	same( $json( 'settings.json' )['admin_password_hash'], $hash, 'The password is unchanged' );
	$r = $action( array( 'action' => 'change_password', 'current_password' => 'long-password-1', 'password' => 'new-password-22', 'password2' => 'new-password-22' ) );
	same( $r['code'], 200, 'The current password allows the change' );
	same( password_verify( 'new-password-22', $json( 'settings.json' )['admin_password_hash'] ), true, 'The new password is saved' );
	for ( $i = 0; $i < 9; $i++ ) { $action( array( 'action' => 'change_password', 'current_password' => 'guess' . $i, 'password' => 'x', 'password2' => 'x' ) ); }
	$r = $action( array( 'action' => 'change_password', 'current_password' => 'new-password-22', 'password' => 'other-password-3', 'password2' => 'other-password-3' ) );
	same( $r['code'], 422, 'Guessing the current password is throttled' );

	// 3) Anonymous app downloads reuse one GitHub call, and a GitHub failure is not retried by every request.
	$clear();
	for ( $i = 0; $i < 10; $i++ ) {
		$r = $req( 'GET', '/v1/fluxapp/download/fluxapp-v1.0.0/fluxapp-fluxwp-1.0.0-macos-universal.dmg' );
		same( array( $r['code'], $r['h']['location'] ?? '' ), array( 302, 'https://objects.example/file?sig=1' ), 'The app download redirects' );
	}
	same( array( $calls( '/assets/31' ), $calls( '/app/releases' ) - $calls( '/app/releases/assets' ) ), array( 1, 1 ), 'Ten downloads cost one asset call and one list call' );
	$stale( 'fluxapp-releases.json' );
	touch( $dir . '/gh/down' );
	$clear();
	for ( $i = 0; $i < 5; $i++ ) { same( $req( 'GET', '/v1/fluxapp/fluxwp/latest' )['code'], 200, 'The known app list is served while GitHub is down' ); }
	usleep( 300000 );
	same( $calls( '/app/releases' ) <= 1, true, 'A failing GitHub is asked once a minute, not on every request' );
	unlink( $dir . '/gh/down' );

	// 4) A cached package is sent without waiting for a slow GitHub; a new version is still found.
	same( $req( 'GET', '/v1/download/flx-demo/1.0.0.zip' )['body'], $zip, 'The package downloads' );
	$stale( 'releases.json' );
	touch( $dir . '/gh/slow' );
	$r = $req( 'GET', '/v1/download/flx-demo/1.0.0.zip' );
	same( array( $r['body'] === $zip, $r['time'] < 2 ), array( true, true ), 'A cached package does not wait for GitHub' );
	unlink( $dir . '/gh/slow' );
	same( $until( function () use ( $json ) { return $json( 'releases.json' )['at'] > time() - 60; } ), true, 'The list is refreshed after the download' );
	touch( $dir . '/gh/new' );
	$stale( 'releases.json' );
	same( $req( 'GET', '/v1/download/flx-demo/1.1.0.zip' )['code'], 200, 'A version missing from the stale list is looked up at once' );

	// 5) Damaged or incomplete files are never stored or served.
	same( $req( 'GET', '/v1/download/flx-bad/1.0.0.zip' )['code'] >= 500, true, 'A file that differs from the GitHub digest is refused' );
	same( $req( 'GET', '/v1/download/flx-short/1.0.0.zip' )['code'] >= 500, true, 'A truncated file is refused' );
	same( array_merge( glob( $data . '/zips/flx-bad/*.zip' ), glob( $data . '/zips/flx-short/*.zip' ), glob( $data . '/zips/*/*.part' ) ), array(), 'Nothing is left on disk' );

	// 6) A repository switched to private (or removed) is not served keyless from the old list.
	same( $req( 'GET', '/v1/download/flx-moved/1.0.0.zip' )['code'], 200, 'A public package downloads without a key' );
	$s = $json( 'settings.json' );
	file_put_contents( $data . '/settings.json', json_encode( array( 'public_repos' => 'example/public', 'repo' => 'example/moved' ) + $s ) );
	touch( $dir . '/gh/slow' );
	same( $req( 'GET', '/v1/download/flx-moved/1.0.0.zip' )['code'], 401, 'The same package now needs a key' );
	unlink( $dir . '/gh/slow' );

	// 7) Random client data does not grow the statistics or the OTA state without limit.
	require_once $root . '/lib/server.php';
	require_once $root . '/lib/stats.php';
	require_once $root . '/lib/expo.php';
	require_once $root . '/lib/geo.php';
	$stats = new FLXUpdate\Stats( $dir . '/stats' );
	mkdir( $dir . '/stats', 0750 );
	$apply = new ReflectionMethod( FLXUpdate\Stats::class, 'apply_check' );
	$apply->setAccessible( true );
	$all = array( 'days' => array(), 'clients' => array() );
	for ( $i = 0; $i < 1500; $i++ ) { $all = $apply->invoke( $stats, $all, array( 'day' => '2026-01-01', 'id' => 'u' . $i, 'anon' => true ) ); }
	$all = $apply->invoke( $stats, $all, array( 'day' => '2026-01-01', 'id' => 'kreal', 'hash' => 'h' ) );
	same( array( count( $all['days']['2026-01-01']['s'] ), isset( $all['days']['2026-01-01']['s']['kreal'] ), $all['days']['2026-01-01']['c'] ), array( 1001, true, 1501 ), 'Keyless ids per day are capped, keyed sites always count' );
	mkdir( $data . '/expo/demo', 0750, true );
	for ( $i = 0; $i < 30; $i++ ) { $req( 'GET', '/v1/expo/demo/manifest', null, array( 'expo-protocol-version: 1', 'expo-platform: ios', 'expo-runtime-version: 1.0', 'expo-channel-name: chan' . $i ) ); }
	same( count( $json( 'expo/demo/state.json' )['seen'] ?? array() ), 20, 'Unknown OTA channels are capped' );
	$throttle = new ReflectionMethod( FLXUpdate\Server::class, 'throttle_client' );
	$throttle->setAccessible( true );
	$server = new FLXUpdate\Server( array( 'data_dir' => $dir . '/stats' ) );
	$ids    = array();
	foreach ( array( '2001:db8:1:2::1', '2001:db8:1:2:ffff::9', '2001:db8:1:3::1' ) as $ip ) { $_SERVER['REMOTE_ADDR'] = $ip; $ids[] = $throttle->invoke( $server ); }
	same( array( $ids[0] === $ids[1], $ids[0] === $ids[2] ), array( true, false ), 'IPv6 clients are throttled per /64' );

	// 8) The panel cannot load or send anything outside its own origin; big answers are compressed.
	$r = $req( 'GET', '/admin' );
	same( array( 0 === strpos( $r['h']['content-security-policy'] ?? '', "default-src 'none'" ), isset( $r['h']['x-powered-by'] ), strpos( $r['body'], 'token-value' ) ), array( true, false, false ), 'Panel headers' );
	$r = $req( 'POST', '/v1/check', '{}', array_merge( $key, array( 'Accept-Encoding: gzip' ) ) );
	if ( isset( $r['h']['content-encoding'] ) ) { $r['body'] = (string) gzdecode( $r['body'] ); }
	same( isset( json_decode( $r['body'], true )['packages'] ), true, 'The check answer is readable with gzip' );

	// 9) A row deleted while another request saves does not come back; a damaged settings file closes the server.
	$req( 'POST', '/v1/admin/action', json_encode( array( 'action' => 'delete_site', 'hash' => hash( 'sha256', $site ) ) ), array_merge( $admin, array( 'Content-Type: application/json' ) ) );
	same( $json( 'settings.json' )['sites'] ?? null, array(), 'The site key is deleted' );
	$action( array( 'action' => 'toggle_site', 'hash' => hash( 'sha256', $site ), 'on' => '1' ) );
	same( $json( 'settings.json' )['sites'] ?? null, array(), 'Switching a deleted site does not bring it back' );
	file_put_contents( $data . '/settings.json', '{"admin_us' );
	$r = $req( 'GET', '/admin' );
	same( array( $r['code'], strpos( $r['body'], 'setup' ) ), array( 503, false ), 'A damaged settings file does not reopen the setup screen' );
	same( file_get_contents( $data . '/settings.json' ), '{"admin_us', 'The damaged file is left for recovery' );
} finally {
	foreach ( $procs as $p ) { proc_terminate( $p ); proc_close( $p ); }
	drop_tree( $dir );
}
echo "Hardening checks passed.\n";
