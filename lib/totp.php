<?php
/**
 * TOTP (RFC 6238, SHA-1, 6 digits, 30 s) for the admin sign-in. No dependencies.
 */

namespace FLXUpdate;

final class Totp {

	const STEP   = 30;
	const DIGITS = 6;
	const WINDOW = 1;
	const ALPHA  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/** New random secret (160 bit), base32. */
	public static function generate_secret(): string {
		return self::base32_encode( random_bytes( 20 ) );
	}

	public static function base32_encode( string $bin ): string {
		$bits = '';
		foreach ( str_split( $bin ) as $c ) {
			$bits .= str_pad( decbin( ord( $c ) ), 8, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$out .= self::ALPHA[ bindec( str_pad( $chunk, 5, '0', STR_PAD_RIGHT ) ) ];
		}
		return $out;
	}

	public static function base32_decode( string $s ): string {
		$s    = strtoupper( preg_replace( '/[\s=-]+/', '', $s ) );
		$bits = '';
		foreach ( str_split( $s ) as $c ) {
			$i = strpos( self::ALPHA, $c );
			if ( false === $i ) {
				return '';
			}
			$bits .= str_pad( decbin( $i ), 5, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 8 ) as $byte ) {
			if ( 8 === strlen( $byte ) ) {
				$out .= chr( bindec( $byte ) );
			}
		}
		return $out;
	}

	public static function code( string $secret, int $counter ): string {
		$key = self::base32_decode( $secret );
		$msg = pack( 'N2', $counter >> 32, $counter & 0xFFFFFFFF );
		$h   = hash_hmac( 'sha1', $msg, $key, true );
		$o   = ord( $h[19] ) & 0x0F;
		$n   = ( ( ord( $h[ $o ] ) & 0x7F ) << 24 ) | ( ord( $h[ $o + 1 ] ) << 16 ) | ( ord( $h[ $o + 2 ] ) << 8 ) | ord( $h[ $o + 3 ] );
		return str_pad( (string) ( $n % 1000000 ), self::DIGITS, '0', STR_PAD_LEFT );
	}

	/**
	 * Checks a code within ±1 step. Returns the matched counter, or 0.
	 * A counter at or below $last is refused (a code works once).
	 */
	public static function verify( string $secret, string $input, int $last = 0, ?int $now = null ): int {
		$input = preg_replace( '/\s+/', '', $input );
		if ( ! preg_match( '/^\d{6}$/', $input ) || '' === self::base32_decode( $secret ) ) {
			return 0;
		}
		$t   = (int) floor( ( $now ?? time() ) / self::STEP );
		$hit = 0;
		for ( $i = -self::WINDOW; $i <= self::WINDOW; $i++ ) {
			$c = $t + $i;
			if ( $c > $last && hash_equals( self::code( $secret, $c ), $input ) ) {
				$hit = $c;
			}
		}
		return $hit;
	}

	public static function uri( string $secret, string $account, string $issuer ): string {
		return 'otpauth://totp/' . rawurlencode( $issuer . ':' . $account ) . '?secret=' . $secret . '&issuer=' . rawurlencode( $issuer ) . '&algorithm=SHA1&digits=6&period=30';
	}

	/** @return string[] Plain recovery codes like "k3x9a-m2p7q". */
	public static function recovery_codes( int $n = 8 ): array {
		$out = array();
		$set = 'abcdefghjkmnpqrstuvwxyz23456789';
		for ( $i = 0; $i < $n; $i++ ) {
			$c = '';
			for ( $j = 0; $j < 10; $j++ ) {
				$c .= $set[ random_int( 0, strlen( $set ) - 1 ) ];
			}
			$out[] = substr( $c, 0, 5 ) . '-' . substr( $c, 5 );
		}
		return $out;
	}

	public static function recovery_hash( string $code ): string {
		return hash( 'sha256', strtolower( preg_replace( '/[^a-z0-9]/i', '', $code ) ) );
	}
}
