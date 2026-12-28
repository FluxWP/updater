<?php
// Admin API: key check, panel actions over JSON, denied actions.
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/settings.php';
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/server.php';
require_once __DIR__ . '/../lib/previews.php';
require_once __DIR__ . '/../lib/stats.php';
require_once __DIR__ . '/../lib/geo.php';
require_once __DIR__ . '/../lib/panel.php';
require_once __DIR__ . '/../lib/admin-api.php';
use FLXUpdate\AdminApi;
use FLXUpdate\HttpError;
use FLXUpdate\Server;
use FLXUpdate\Settings;
use function FLXUpdate\load_config;

function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ' (got ' . var_export( $actual, true ) . ')' );
	}
}
/** Runs one API request and returns [http status, decoded body]. */
function call( string $dir, string $method, string $route, string $key, array $body = array() ): array {
	$_SERVER['HTTP_X_FLUXWP_MANAGER_KEY'] = $key;
	$_GET                                = array( 'lang' => 'en' );
	$_POST                               = $body; // php://input is empty on the CLI; the API falls back to form fields.
	$config                              = load_config( $dir );
	ob_start();
	try {
		( new AdminApi( new Server( $config ), $config ) )->handle( $method, $route );
		$code = http_response_code() ?: 200;
	} catch ( HttpError $e ) {
		ob_end_clean();
		return array( $e->getCode(), array( 'code' => $e->reason ) );
	}
	return array( $code, json_decode( (string) ob_get_clean(), true ) );
}

$dir = sys_get_temp_dir() . '/flx-admin-api-' . bin2hex( random_bytes( 8 ) );
mkdir( $dir, 0700, true );
putenv( 'FLX_UPDATE_DATA_DIR=' . $dir );
$key = 'flxm_' . bin2hex( random_bytes( 24 ) );
try {
	Settings::update(
		$dir,
		array(
			'admin_user'          => 'admin',
			'admin_password_hash' => password_hash( 'long-password-1', PASSWORD_DEFAULT ),
			'manager_keys'        => array( hash( 'sha256', $key ) => array( 'name' => 'Test', 'created' => time(), 'last' => 0, 'hint' => substr( $key, -4 ) ) ),
		)
	);

	same( call( $dir, 'GET', 'info', 'flxm_' . str_repeat( 'a', 48 ) )[0], 401, 'Unknown manager key must be rejected' );
	same( call( $dir, 'GET', 'info', '' )[0], 401, 'Missing manager key must be rejected' );
	list( $code, $info ) = call( $dir, 'GET', 'info', $key );
	same( $code, 200, 'Valid manager key must be accepted' );
	same( $info['key_name'], 'Test', 'Info must name the key' );
	same( Settings::load( $dir )['manager_keys'][ hash( 'sha256', $key ) ]['last'] > 0, true, 'Last use must be recorded' );

	list( $code, $r ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'save_switch', 'switch' => 'lockdown', 'on' => '1' ) );
	same( $r['ok'], true, 'Panel action must run over the API' );
	same( Settings::load( $dir )['lockdown'], true, 'Lockdown must be saved' );
	same( call( $dir, 'GET', 'info', $key )[1]['lockdown'], true, 'The API must keep working while distribution is paused' );

	list( $code, $r ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'add_site', 'name' => 'Example', 'scope' => 'all', 'channel' => 'beta' ) );
	same( 1 === preg_match( '/^flxu_[a-f0-9]{48}$/', (string) ( $r['data']['new_key'] ?? '' ) ), true, 'New site key must be returned once' );
	$site = Settings::load( $dir )['sites'][ hash( 'sha256', $r['data']['new_key'] ) ] ?? null;
	same( $site['channel'] ?? '', 'beta', 'Site must be stored with its channel' );
	same( call( $dir, 'POST', 'test-key', $key, array( 'key' => $r['data']['new_key'] ) )[1]['valid'], true, 'Test key must find the new site' );

	list( $code, $r ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'add_site', 'name' => '' ) );
	same( array( $code, $r['ok'] ), array( 422, false ), 'Validation errors must come back as 422' );
	same( call( $dir, 'POST', 'action', $key, array( 'action' => 'gen_manager_key' ) )[1]['code'], 'action_denied', 'Manager keys cannot be created over the API' );
	same( call( $dir, 'POST', 'action', $key, array( 'action' => 'logout' ) )[1]['code'], 'action_denied', 'Session actions are denied' );
	same( call( $dir, 'POST', 'action', $key, array( 'action' => 'no_such' ) )[1]['code'], 'unknown_action', 'Unknown actions are reported' );

	list( $code, $s ) = call( $dir, 'GET', 'settings', $key );
	same( count( $s['sites'] ), 1, 'Settings must list the sites' );
	same( $s['manager_keys'][0]['current'], true, 'Settings must mark the calling key' );
	same( isset( $s['github']['token'] ), false, 'The GitHub token is never returned' );

	list( $code, $limited ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'add_site', 'name' => 'Limited' ) );
	$stored = Settings::load( $dir )['sites'][ hash( 'sha256', (string) ( $limited['data']['new_key'] ?? '' ) ) ] ?? null;
	same( is_array( $stored ) ? $stored['packages'] : null, array( 'flx-setup' ), 'A new key without a scope must not receive every private package' );

	// Cloud can opt in to an explicit catalog without changing normal keys or anonymous downloads.
	list( $code, $cloud ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'add_site', 'name' => 'Cloud', 'explicit_packages' => true, 'packages' => array( 'flx-seo' ) ) );
	$cloud_key = $cloud['data']['new_key'];
	$cloud_hash = hash( 'sha256', $cloud_key );
	$config = load_config( $dir );
	$config['public_packages'] = 'flx-seo,flx-mail';
	$server = new Server( $config );
	$_SERVER['HTTP_X_FLUXWP_SITE_KEY'] = $cloud_key;
	$auth = new ReflectionMethod( $server, 'auth_site' );
	if ( PHP_VERSION_ID < 80100 ) {
		$auth->setAccessible( true );
	}
	$site = $auth->invoke( $server );
	unset( $_SERVER['HTTP_X_FLUXWP_SITE_KEY'] );
	$mail = array( 'slug' => 'flx-mail', 'repo' => 'Org/Tools' );
	same( $server->can_see( $site, $mail ), false, 'Unchecked public packages stay out of a Cloud catalog' );
	same( $server->can_see( $site, array( 'slug' => 'flx-seo' ) ), true, 'Selected public package included' );
	same( $server->can_see( $site, array( 'slug' => 'flx-setup' ) ), true, 'Setup retained' );
	same( $server->can_see( $stored, $mail ), true, 'Traditional keys keep public packages' );
	same( $server->can_see( array( 'anon' => true ), $mail ), true, 'Public downloads remain available' );
	same( $server->can_see( $site, array( 'slug' => 'flx-paid' ) ), false, 'Unselected private package excluded' );
	call( $dir, 'POST', 'action', $key, array( 'action' => 'update_site', 'hash' => $cloud_hash, 'packages' => array( 'flx-mail' ) ) );
	$updated = Settings::load( $dir )['sites'][ $cloud_hash ];
	same( $server->can_see( $updated, array( 'slug' => 'flx-seo' ) ), false, 'Updating a Cloud key retains its policy' );
	same( $server->can_see( $updated, $mail ), true, 'Update changes selection' );
	$old_hash = hash( 'sha256', $limited['data']['new_key'] );
	call( $dir, 'POST', 'action', $key, array( 'action' => 'update_site', 'hash' => $old_hash, 'explicit_packages' => true ) );
	same( $server->can_see( Settings::load( $dir )['sites'][ $old_hash ], $mail ), false, 'Existing keys can opt in' );

	list( $code, $gen ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'gen_webhook' ) );
	$once = (string) ( $gen['data']['new_webhook_secret'] ?? '' );
	same( 1 === preg_match( '/^[a-f0-9]{48}$/', $once ), true, 'Generating a webhook secret returns it once' );
	list( $code, $s ) = call( $dir, 'GET', 'settings', $key );
	same( $s['github']['webhook_secret'], '', 'Settings must not return the saved webhook secret' );
	same( $s['github']['webhook_secret_set'], true, 'Settings must report that a webhook secret exists' );
	same( $s['github']['webhook_secret_hint'], substr( $once, -4 ), 'Settings must return only a hint' );

	// Package ownership: settings list owners and blocked releases, set_owner moves a package by hand.
	Settings::update( $dir, array( 'repo' => 'Org/extras, Org/school', 'github_token' => 'test-token' ) );
	$row = static function ( string $version, string $repo ): array {
		return array( 'slug' => 'extra-plugin', 'version' => $version, 'repo' => $repo, 'public' => false, 'asset_id' => 1, 'prerelease' => false, 'type' => 'plugin', 'name' => 'Extra', 'size' => 10, 'published_at' => '2026-02-01T10:00:00Z' );
	};
	file_put_contents(
		$dir . '/releases.json',
		json_encode( array( 'at' => time(), 'sig' => md5( json_encode( ( new Server( load_config( $dir ) ) )->repos() ) ), 'items' => array( $row( '0.3.0', 'Org/extras' ), $row( '9.0.0', 'Org/school' ) ) ) )
	);
	file_put_contents( $dir . '/owners.json', json_encode( array( 'owners' => array( 'extra-plugin' => array( 'repo' => 'Org/extras', 'at' => 1, 'by' => 'auto' ) ), 'blocked' => array() ) ) );
	list( $code, $s ) = call( $dir, 'GET', 'settings', $key );
	same( array( $s['pkg_owners']['extra-plugin']['repo'], $s['owner_conflicts'][0]['repo'], $s['owner_conflicts'][0]['version'] ), array( 'Org/extras', 'Org/school', '9.0.0' ), 'Settings list the owner and the blocked release' );
	list( $code, $r ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'set_owner', 'slug' => 'extra-plugin', 'repo' => 'Other/repo' ) );
	same( array( $code, $r['ok'], $r['code'] ), array( 422, false, 'owner_bad' ), 'A repository that is not a source cannot become the owner' );
	list( $code, $r ) = call( $dir, 'POST', 'action', $key, array( 'action' => 'set_owner', 'slug' => 'extra-plugin', 'repo' => 'Org/school' ) );
	same( array( $code, $r['ok'], $r['code'] ), array( 200, true, 'owner' ), 'The owner can be changed over the API' );
	list( $code, $s ) = call( $dir, 'GET', 'settings', $key );
	same( array( $s['pkg_owners']['extra-plugin']['repo'], $s['pkg_owners']['extra-plugin']['by'], $s['owner_conflicts'][0]['repo'] ), array( 'Org/school', 'panel', 'Org/extras' ), 'After the change the old repository is the blocked one' );

	call( $dir, 'POST', 'action', $key, array( 'action' => 'revoke_manager_key', 'hash' => hash( 'sha256', $key ) ) );
	same( call( $dir, 'GET', 'info', $key )[0], 401, 'A revoked key stops working' );
	echo "Admin API checks passed.\n";
} finally {
	foreach ( array_merge( glob( $dir . '/*' ) ?: array(), glob( $dir . '/.*' ) ?: array() ) as $file ) {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
	@rmdir( $dir );
}
