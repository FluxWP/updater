<?php
/**
 * Panelden girilen ayarlar: data/settings.json (web'den erişilemez).
 *
 * Alanlar: admin_user, admin_password_hash, secret (oturum imzası), github_token,
 * repo, webhook_secret, sites (hash => {name, packages, channel, created}).
 */

namespace FLXUpdate;

/**
 * JSON dosyasını atomik yazar (geçici dosya + rename). Metne çevrilemeyen ya da diske tam yazılamayan
 * veri (dolu disk/kota) eldeki dosyanın yerine geçmez: eski dosya olduğu gibi kalır.
 */
function write_json_file( string $file, array $data, int $flags = 0, int $mode = 0 ): bool {
	$json = json_encode( $data, $flags | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
	if ( ! is_string( $json ) ) {
		error_log( '[flx-update] ' . basename( $file ) . ' not written: ' . json_last_error_msg() );
		return false;
	}
	$tmp = $file . '.' . getmypid() . '.tmp';
	if ( @file_put_contents( $tmp, $json ) !== strlen( $json ) ) {
		@unlink( $tmp );
		error_log( '[flx-update] ' . basename( $file ) . ' not written: disk full or folder not writable' );
		return false;
	}
	if ( $mode ) {
		@chmod( $tmp, $mode );
	}
	if ( ! @rename( $tmp, $file ) ) {
		@unlink( $tmp );
		error_log( '[flx-update] ' . basename( $file ) . ' not written: rename failed' );
		return false;
	}
	return true;
}

/** Dışarıdan gelen kısa metin: geçersiz UTF-8 baytları atılır, en çok $max bayt (karakter ortasından kesilmez). */
function clean_text( $value, int $max ): string {
	$s = is_scalar( $value ) ? (string) $value : '';
	$s = mb_strcut( $s, 0, $max * 4, 'UTF-8' );
	$s = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) json_decode( (string) json_encode( $s, JSON_INVALID_UTF8_IGNORE ) ) );
	return mb_strcut( $s, 0, $max, 'UTF-8' );
}

final class Settings {

	public static function path( string $data_dir ): string {
		return rtrim( $data_dir, '/' ) . '/settings.json';
	}

	/**
	 * Dosya yoksa boş dizi (ilk kurulum). Dosya var ama okunamıyor ya da bozuksa hata: boş sayılsaydı
	 * parola ve anahtarlar yok görünür, kurulum ekranı yeniden açılırdı.
	 */
	public static function load( string $data_dir ): array {
		$file = self::path( $data_dir );
		if ( ! is_file( $file ) ) {
			return array();
		}
		$d = json_decode( (string) @file_get_contents( $file ), true );
		if ( ! is_array( $d ) ) {
			throw new \RuntimeException( 'data/settings.json is unreadable or damaged; restore it from a backup' );
		}
		return $d;
	}

	/**
	 * settings.json kilidi altında oku-değiştir-yaz. Geri çağrı dizi dönerse yazılır;
	 * null dönerse dosya değişmez (teslim gibi "yoksa dokunma" yolları için).
	 */
	public static function modify( string $data_dir, callable $fn ): array {
		if ( ! is_dir( $data_dir ) ) {
			mkdir( $data_dir, 0750, true );
		}
		// Klasör boş bir birime bağlanmışsa (Docker volume) webden kapatan dosya yoktur.
		if ( ! is_file( $data_dir . '/.htaccess' ) ) {
			@file_put_contents( $data_dir . '/.htaccess', "Require all denied\n" );
		}
		$file = self::path( $data_dir );
		$lock = @fopen( $file . '.lock', 'c' );
		if ( ! $lock ) {
			throw new \RuntimeException( 'data/ is not writable' );
		}
		flock( $lock, LOCK_EX );
		try {
			$data = self::load( $data_dir );
			$next = $fn( $data );
			if ( ! is_array( $next ) ) {
				return $data;
			}
			if ( ! write_json_file( $file, $next, JSON_PRETTY_PRINT, 0640 ) ) {
				throw new \RuntimeException( 'data/settings.json could not be saved' );
			}
			return $next;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/** Verilen alanları kaydeder (diğer alanlar korunur). */
	public static function update( string $data_dir, array $changes ): array {
		return self::modify(
			$data_dir,
			static function ( array $data ) use ( $changes ) {
				foreach ( $changes as $k => $v ) {
					if ( null === $v ) {
						unset( $data[ $k ] );
					} else {
						$data[ $k ] = $v;
					}
				}
				return $data;
			}
		);
	}
}
