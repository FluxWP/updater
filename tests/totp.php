<?php
// TOTP: RFC 6238 vector, replay, window, recovery codes, panel code check.
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/settings.php';
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/server.php';
require_once __DIR__ . '/../lib/previews.php';
require_once __DIR__ . '/../lib/stats.php';
require_once __DIR__ . '/../lib/geo.php';
require_once __DIR__ . '/../lib/totp.php';
require_once __DIR__ . '/../lib/panel.php';
use FLXUpdate\Panel;
use FLXUpdate\Server;
use FLXUpdate\Settings;
use FLXUpdate\Totp;
use function FLXUpdate\load_config;

function same( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $message . ' (got ' . var_export( $actual, true ) . ')' );
	}
}

$secret = Totp::base32_encode( '12345678901234567890' );
same( Totp::code( $secret, 1 ), '287082', 'RFC 6238 vector, T=59' );
same( Totp::verify( $secret, '287082', 0, 59 ), 1, 'Right code accepted' );
same( Totp::verify( $secret, '287082', 1, 59 ), 0, 'Same step refused (replay)' );
same( Totp::verify( $secret, '287082', 0, 59 + 30 ), 1, 'One step late still within the window' );
same( Totp::verify( $secret, '287082', 0, 59 + 90 ), 0, 'Two steps late refused' );
same( Totp::verify( $secret, '12345', 0, 59 ), 0, 'Short code refused' );
same( Totp::verify( $secret, 'abcdef', 0, 59 ), 0, 'Non-digits refused' );
same( Totp::base32_decode( Totp::base32_encode( 'hello' ) ), 'hello', 'Base32 round trip' );
same( strlen( Totp::generate_secret() ), 32, 'Secret is 32 base32 chars' );

$dir = sys_get_temp_dir() . '/flx-totp-' . bin2hex( random_bytes( 8 ) );
mkdir( $dir, 0700, true );
putenv( 'FLX_UPDATE_DATA_DIR=' . $dir );
try {
	$real  = Totp::generate_secret();
	$codes = Totp::recovery_codes( 2 );
	Settings::update( $dir, array( 'admin_password_hash' => password_hash( 'long-password-1', PASSWORD_DEFAULT ), 'totp' => array( 'secret' => $real, 'last' => 0, 'recovery' => array_map( array( Totp::class, 'recovery_hash' ), $codes ) ) ) );
	$config = load_config( $dir );
	$panel  = new Panel( new Server( $config ), $config );
	$check  = new ReflectionMethod( $panel, 'totp_check' );
	$check->setAccessible( true );
	$now = (int) floor( time() / 30 );
	same( $check->invoke( $panel, '000000' ), false, 'Wrong code refused' );
	same( $check->invoke( $panel, Totp::code( $real, $now ) ), true, 'Current code accepted' );
	same( $check->invoke( $panel, Totp::code( $real, $now ) ), false, 'Same code refused the second time' );
	same( $check->invoke( $panel, $codes[0] ), true, 'Recovery code accepted' );
	same( $check->invoke( $panel, $codes[0] ), false, 'Recovery code works once' );
	same( $check->invoke( $panel, strtoupper( $codes[1] ) ), true, 'Recovery code is case-insensitive' );
	same( count( Settings::load( $dir )['totp']['recovery'] ), 0, 'Used recovery codes are gone' );
	echo "totp ok\n";
} finally {
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $f ) {
		@unlink( $dir . '/' . $f );
	}
	@rmdir( $dir );
}
