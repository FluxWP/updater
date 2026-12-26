<?php
/**
 * FluxWP Update Server: GitHub release'lerini WordPress sitelerine sunar.
 *
 * Public depolardaki paketler herkese anahtarsız açıktır. Private depolardaki
 * paketler yalnız site anahtarıyla, anahtara tanımlı paketler kadar görünür.
 * GitHub token yalnız bu sunucuda durur.
 */

namespace FLXUpdate;

require_once __DIR__ . '/catalog-meta.php';
require_once __DIR__ . '/settings.php';

const VERSION = '1.27.0';
const DAY_SECONDS = 86400;

class HttpError extends \Exception {

	/** @var string Makinenin okuyacağı neden (ör. region_blocked). */
	public $reason = '';

	/** @var int 429/503 için Retry-After (saniye). */
	public $retry_after = 0;

	public function __construct( string $message, int $code = 500, string $reason = '', int $retry_after = 0 ) {
		parent::__construct( $message, $code );
		$this->reason      = $reason;
		$this->retry_after = $retry_after;
	}
}

final class Server {

	/** @var array */
	private $config;

	/** @var string */
	private $data_dir;

	/** @var array|null Kayıtlı paket sahipleri (istek boyunca). */
	private $owners = null;

	/** Site kontrolü: süresi geçmiş katalog hemen verilir, GitHub yanıttan sonra okunur. */
	private $defer = false;

	/** "Şimdi kontrol et": yanıt öncesi yalnız ucuz (koşullu, artımlı) okuma yapılır. */
	private $fresh = false;

	/** Yanıttan sonra yapılacaklar. */
	private $refresh_due = false;
	private $full_due    = false;
	private $preview_due = array();
	private $finished    = false;
	private $ob_level    = null;
	private $apps_defer  = false;
	private $apps_due    = array();

	/** Yanıttan önce GitHub'a giden tek release isteğinin ve tüm okumanın üst sınırı (saniye). */
	const FOREGROUND_TIMEOUT = 5;
	const FOREGROUND_BUDGET  = 8;

	/** Başarısız katalog yenilemesinden sonra GitHub yeniden denenmeden beklenen süre (saniye). */
	const RELEASE_BACKOFF = 30;

	/** Önbellek hiç yokken diğer isteklerin tek yenilemeyi bekleme üst sınırı (saniye). */
	const RELEASE_WAIT = 20;

	/** ETag ile atlanan sayfalar bu süreden eskiyse depo baştan okunur (eski release düzenlemeleri için). */
	const RELEASE_FULL_TTL = 3600;

	/** /v1/check fresh=1: GitHub'a en çok bu kadar saniyede bir koşullu istek (sunucu geneli). */
	const FRESH_MIN_AGE = 15;

	public function __construct( array $config ) {
		$this->config = $config + array(
			'repo'                => '',
			'public_repos'        => '',
			'public_packages'     => '',
			'app_repo'            => '',
			'fluxapp_repo'        => '',
			'github_token'        => '',
			'webhook_secret'      => '',
			'cache_ttl'           => 300,
			'zip_keep'            => 5,
			'zip_temp_hours'      => 24,
			'admin_user'          => '',
			'admin_password_hash' => '',
			'admin_password'      => '',
			'setup_token'         => '',
			'sites'               => array(),
			'data_dir'            => __DIR__ . '/../data',
			'github_api'          => 'https://api.github.com',
			'lockdown'            => false,
			'public_off'          => false,
			'geo_mode'            => 'off',
			'geo_countries'       => array(),
			'geo_keyed_exempt'    => true,
			'geo_auto'            => true,
		);
		$this->data_dir = rtrim( $this->config['data_dir'], '/' );
	}

	/* ------------------------------------------------------------------ */
	/* Yönlendirme                                                         */
	/* ------------------------------------------------------------------ */

	public function handle( string $method, string $path ): void {
		$path = '/' . trim( $path, '/' );
		try {
			if ( '/' === $path || '/v1/health' === $path ) {
				$this->json(
					array(
						'ok'         => true,
						'service'    => 'flx-update-server',
						'version'    => VERSION,
						'configured' => ( '' !== (string) $this->config['github_token'] && ! empty( $this->config['sites'] ) ) || (bool) $this->public_repos(),
						'public'     => $this->public_enabled(),
						'paused'     => ! empty( $this->config['lockdown'] ),
					)
				);
				return;
			}
			// Yönetici API'si: acil durdurma ve ülke kuralından bağımsız, yönetici anahtarıyla.
			if ( 0 === strpos( $path, '/v1/admin/' ) ) {
				( new AdminApi( $this, $this->config ) )->handle( $method, substr( $path, 10 ) );
				return;
			}
			// Mobil OTA yayını (CI, OTA anahtarı): webhook gibi acil durdurma ve ülke kuralından muaf.
			if ( Expo::is_publish_path( $path ) ) {
				( new Expo( $this, $this->config ) )->handle( $method, $path );
				return;
			}
			if ( 0 === strpos( $path, '/v1/' ) && '/v1/webhook' !== $path ) {
				$this->guard_lockdown();
				if ( 0 === strpos( $path, '/v1/app/' ) || 0 === strpos( $path, '/v1/fluxapp/' ) || 0 === strpos( $path, '/v1/expo/' ) ) {
					// Uygulama uçları anahtarsızdır: anahtarsız dağıtım ve ülke kuralı aynen uygulanır.
					if ( ! empty( $this->config['public_off'] ) ) {
						$this->deny( 'Keyless access is disabled on this server', 401, 'public_disabled' );
					}
					$this->guard_country( array( 'anon' => true ) );
				}
				if ( 0 === strpos( $path, '/v1/app/' ) || 0 === strpos( $path, '/v1/fluxapp/' ) ) {
					$this->route_apps( $path );
					return;
				}
			}
			if ( preg_match( '#^/v1/media/([a-z0-9][a-z0-9-]{0,63})/([a-f0-9]{64}\.(?:jpg|png|webp|svg))$#D', $path, $m ) ) {
				$this->route_preview_media( $m[1], $m[2] ); return;
			}
			if ( Expo::is_client_path( $path ) ) {
				( new Expo( $this, $this->config ) )->handle( $method, $path );
				return;
			}
			if ( '/v1/check' === $path ) {
				$this->route_check( $method );
				return;
			}
			if ( '/v1/announcements' === $path ) {
				$this->route_announcements();
				return;
			}
			if ( preg_match( '#^/v1/download/([a-z0-9][a-z0-9-]*)/([0-9][0-9A-Za-z.+-]*)\.zip\.sig$#D', $path, $m ) ) {
				$this->route_signature( $m[1], $m[2] );
				return;
			}
			if ( preg_match( '#^/v1/download/([a-z0-9][a-z0-9-]*)/(latest|[0-9][0-9A-Za-z.+-]*)\.zip$#', $path, $m ) ) {
				$this->route_download( $m[1], $m[2] );
				return;
			}
			if ( '/v1/webhook' === $path && 'POST' === $method ) {
				$this->route_webhook();
				return;
			}
			if ( '/admin' === $path || '/status' === $path ) {
				if ( '/status' === $path ) {
					header( 'Location: ' . $this->base_url() . '/admin', true, 302 );
					return;
				}
				( new Panel( $this, $this->config ) )->handle( $method );
				return;
			}
			throw new HttpError( 'Not found', 404 );
		} catch ( HttpError $e ) {
			$out = array( 'ok' => false, 'error' => $e->getMessage() );
			if ( '' !== $e->reason ) {
				$out['code'] = $e->reason;
			}
			if ( $e->retry_after > 0 && ! headers_sent() ) {
				header( 'Retry-After: ' . (int) $e->retry_after );
			} elseif ( 503 === $e->getCode() && ! headers_sent() ) {
				header( 'Retry-After: 3600' );
			}
			$this->json( $out, $e->getCode() ?: 500 );
			$this->after_apps();
		} catch ( \Throwable $e ) {
			error_log( '[flx-update] ' . $e->getMessage() );
			$this->json( array( 'ok' => false, 'error' => 'Server error' ), 500 );
		}
	}

	/** Uygulama uçları. Süresi geçmiş sürüm listesi hemen verilir, GitHub yanıttan sonra okunur. */
	private function route_apps( string $path ): void {
		if ( $this->can_finish_early() ) {
			$this->apps_defer = true;
			$this->ob_level   = ob_get_level();
			ob_start();
		}
		if ( '/v1/app/latest' === $path ) {
			$this->route_app_latest();
		} elseif ( preg_match( '#^/v1/app/download/(v[0-9][0-9A-Za-z.+-]*)/([A-Za-z0-9._-]+)$#', $path, $m ) ) {
			$this->route_app_download( $m[1], $m[2] );
		} elseif ( preg_match( '#^/v1/fluxapp/([a-z0-9][a-z0-9-]*)/latest$#', $path, $m ) ) {
			$this->route_fluxapp_latest( $m[1] );
		} elseif ( preg_match( '#^/v1/fluxapp/([a-z0-9][a-z0-9-]*)/tauri/([a-z0-9_-]+)/([a-z0-9_-]+)/([0-9][0-9A-Za-z.+-]*)$#', $path, $m ) ) {
			$this->route_fluxapp_tauri( $m[1], $m[2], $m[3], $m[4] );
		} elseif ( preg_match( '#^/v1/fluxapp/download/(fluxapp-v[0-9][0-9A-Za-z.+-]*)/([A-Za-z0-9._-]+)$#', $path, $m ) ) {
			$this->route_fluxapp_download( $m[1], $m[2] );
		} elseif ( preg_match( '#^/v1/fluxapp/([a-z0-9][a-z0-9-]*)/download/(macos|windows|windows-msi|linux|linux-deb)$#', $path, $m ) ) {
			$this->route_fluxapp_download_latest( $m[1], $m[2] );
		} else {
			throw new HttpError( 'Not found', 404 );
		}
		$this->after_apps();
	}

	/** Yanıttan sonra: süresi geçmiş uygulama listeleri. */
	private function after_apps(): void {
		if ( ! $this->apps_due ) {
			return;
		}
		$due              = array_unique( $this->apps_due );
		$this->apps_due   = array();
		$this->apps_defer = false;
		$this->finish_early();
		foreach ( $due as $which ) {
			try {
				'app' === $which ? $this->app_releases() : $this->fluxapp_releases();
			} catch ( \Throwable $e ) {
				error_log( '[flx-update] ' . $which . ' releases: ' . $e->getMessage() );
			}
		}
	}

	/** Synchronize configured repositories; public UI never gets repository paths or GitHub credentials. */
	public function sync_preview_sources( bool $fresh = false ): array {
		$out = array();
		foreach ( $this->repos() as $source ) { $this->sync_preview_source( $source['repo'], $fresh ); $out[ $source['repo'] ] = ( new Previews( $this->data_dir ) )->cached( $source['repo'] ); }
		return $out;
	}

	/** Önbellekteki tanıtım kaynakları; GitHub'a gitmez. */
	public function cached_preview_sources(): array {
		$out = array();
		foreach ( $this->repos() as $source ) { $out[ $source['repo'] ] = ( new Previews( $this->data_dir ) )->cached( $source['repo'] ); }
		return $out;
	}

	/** Süresi dolmuş (yeniden eşitlenmesi gereken) tanıtım kaynağı var mı? */
	public function previews_stale(): bool {
		foreach ( $this->cached_preview_sources() as $cache ) {
			if ( time() - (int) ( $cache['checked_at'] ?? 0 ) >= (int) $this->config['cache_ttl'] ) { return true; }
		}
		return false;
	}

	private function sync_preview_source( string $repo, bool $fresh = false ): void {
		$source = null;
		foreach ( $this->repos() as $candidate ) { if ( strtolower( $candidate['repo'] ) === strtolower( $repo ) ) { $source = $candidate; break; } }
		if ( ! $source ) { return; }
		$store = new Previews( $this->data_dir ); $cache = $store->cached( $repo );
		if ( ! $fresh && time() - (int) ( $cache['checked_at'] ?? 0 ) < (int) $this->config['cache_ttl'] ) { return; }
		$dir = $this->data_dir . '/preview-locks'; if ( ! is_dir( $dir ) ) { mkdir( $dir, 0750, true ); }
		$lock = fopen( $dir . '/' . hash( 'sha256', strtolower( $repo ) ) . '.lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX ) ) { return; }
		try {
			$cache = $store->cached( $repo );
			if ( ! $fresh && time() - (int) ( $cache['checked_at'] ?? 0 ) < (int) $this->config['cache_ttl'] ) { return; }
			try {
				$commits = json_decode( $this->github( '/repos/' . $repo . '/commits?path=catalog%2Fpackages.json&per_page=1', 'application/vnd.github+json', null, ! $source['public'], 65536, 10 ), true, 32, JSON_THROW_ON_ERROR );
				$revision = (string) ( $commits[0]['sha'] ?? '' );
				if ( ! preg_match( '/^[a-f0-9]{40}$/D', $revision ) ) { throw new \RuntimeException( 'No GitHub package preview manifest commit found' ); }
				if ( $revision === ( $cache['revision'] ?? '' ) ) { $store->checked( $repo ); return; }
				$raw = $this->github( '/repos/' . $repo . '/contents/catalog/packages.json?ref=' . $revision, 'application/vnd.github.raw+json', null, ! $source['public'], 2 * 1024 * 1024, 15 );
				$manifest = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
				if ( ! is_array( $manifest ) ) { throw new \RuntimeException( 'Invalid GitHub package preview manifest' ); }
				$store->store( $repo, $revision, $manifest, (bool) $source['public'] );
			} catch ( \Throwable $error ) {
				// Keep the last good manifest and immutable media when GitHub is temporarily unavailable.
				$store->checked( $repo, 'GitHub preview synchronization failed' );
				error_log( '[flx-update] previews ' . $repo . ': ' . $error->getMessage() );
			}
		} finally { flock( $lock, LOCK_UN ); fclose( $lock ); }
	}

	/** Metadata is emitted only for an authorized release from the matching repository cache. */
	public function preview_metadata( string $slug, array $site, array $release ): array {
		$data = ( new Previews( $this->data_dir ) )->read( $slug, (string) ( $release['repo'] ?? '' ) );
		$out = array( 'desc' => $data['desc'] ?? array(), 'website' => $data['website'] ?? array(), 'gallery' => array(), 'shots' => array(), 'icons' => array() );
		$scope = ! empty( $site['anon'] ) ? '' : (string) ( $site['hash'] ?? '' );
		// Gün boyu aynı adres: her kontrolde değişirse tarayıcı ve site önbelleği işe yaramaz (6-7 gün geçerli).
		$expiry = ( intdiv( time(), DAY_SECONDS ) + 7 ) * DAY_SECONDS;
		$secret = (string) ( $this->config['secret'] ?? '' );
		if ( '' === $secret ) { return $out; }
		$url = function ( string $id ) use ( $slug, $scope, $expiry, $secret ): string {
			$query = array( 'expires' => $expiry, 'site' => $scope, 'sig' => hash_hmac( 'sha256', $slug . '|' . $id . '|' . $scope . '|' . $expiry, $secret ) );
			return $this->base_url() . '/v1/media/' . $slug . '/' . $id . '?' . http_build_query( $query );
		};
		foreach ( $data['gallery'] ?? array() as $locale => $ids ) {
			foreach ( $ids as $id ) { $out['gallery'][ $locale ][] = $url( $id ); }
			if ( ! empty( $out['gallery'][ $locale ] ) ) { $out['shots'][ $locale ] = $out['gallery'][ $locale ][0]; }
		}
		foreach ( $data['icons'] ?? array() as $kind => $id ) { $out['icons'][ $kind ] = $url( $id ); }
		return $out;
	}

	private function route_preview_media( string $slug, string $id ): void {
		$expiry = (int) ( $_GET['expires'] ?? 0 ); $scope = (string) ( $_GET['site'] ?? '' ); $secret = (string) ( $this->config['secret'] ?? '' );
		$expected = hash_hmac( 'sha256', $slug . '|' . $id . '|' . $scope . '|' . $expiry, $secret );
		if ( '' === $secret || $expiry < time() || $expiry > time() + 7 * DAY_SECONDS || ! hash_equals( $expected, (string) ( $_GET['sig'] ?? '' ) ) ) { throw new HttpError( 'Media access expired or invalid', 403 ); }
		$site = array( 'anon' => true, 'channel' => 'stable', 'hash' => '', 'packages' => array(), 'repos' => array() );
		if ( '' !== $scope ) {
			$conf = $this->config['sites'][ $scope ] ?? null;
			if ( ! is_array( $conf ) || ( isset( $conf['active'] ) && ! $conf['active'] ) ) { throw new HttpError( 'Media access revoked', 403 ); }
			$site = $conf + array( 'channel' => 'stable', 'packages' => array(), 'repos' => array() ); $site['hash'] = $scope; $site['anon'] = false;
		} elseif ( ! empty( $this->config['public_off'] ) ) { throw new HttpError( 'Keyless access is disabled', 403 ); }
		$this->guard_country( $site ); $this->defer = true; $catalog = $this->catalog( $site['channel'], $site );
		if ( ! isset( $catalog[ $slug ] ) && $this->refresh_due ) { $this->defer = false; $this->refresh_due = false; $catalog = $this->catalog( $site['channel'], $site ); }
		if ( ! isset( $catalog[ $slug ] ) ) { throw new HttpError( 'Media not available', 404 ); }
		$release = $catalog[ $slug ]; $repo = (string) ( $release['repo'] ?? '' ); $store = new Previews( $this->data_dir );
		$metadata = $store->read( $slug, $repo ); $asset = $metadata['assets'][ $id ] ?? null;
		if ( ! is_array( $asset ) ) { throw new HttpError( 'Media not found', 404 ); }
		$file = $store->path( $id );
		if ( '' === $file ) {
			$lock_dir = $this->data_dir . '/preview-media-locks'; if ( ! is_dir( $lock_dir ) ) { mkdir( $lock_dir, 0750, true ); }
			$lock = fopen( $lock_dir . '/' . $id . '.lock', 'c' );
			if ( ! $lock || ! flock( $lock, LOCK_EX ) ) { throw new HttpError( 'Preview media temporarily unavailable', 503 ); }
			try {
				$file = $store->path( $id ); $failure = $lock_dir . '/' . $id . '.failed';
				if ( '' === $file && is_file( $failure ) && time() - filemtime( $failure ) < 300 ) { throw new HttpError( 'Preview media temporarily unavailable', 503 ); }
				if ( '' === $file ) {
					try {
						$bytes = $this->github( '/repos/' . $repo . '/git/blobs/' . $asset['sha'], 'application/vnd.github.raw+json', null, ! in_array( strtolower( $repo ), array_map( 'strtolower', $this->public_repos() ), true ), 8 * 1024 * 1024, 25 );
						$file = $store->cache_media( $asset, $bytes ); if ( is_file( $failure ) ) { unlink( $failure ); }
					} catch ( \Throwable $error ) { touch( $failure ); error_log( '[flx-update] preview media: ' . $error->getMessage() ); throw new HttpError( 'Preview media temporarily unavailable', 503 ); }
				}
			} finally { flock( $lock, LOCK_UN ); fclose( $lock ); }
		}
		$mime = array( 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'svg' => 'image/svg+xml' )[ pathinfo( $file, PATHINFO_EXTENSION ) ];
		header( 'Content-Type: ' . $mime ); header( 'X-Content-Type-Options: nosniff' ); header( 'Referrer-Policy: no-referrer' );
		if ( 'image/svg+xml' === $mime ) { header( "Content-Security-Policy: sandbox; default-src 'none'; style-src 'none'" ); }
		// Dosya adı içeriğin özetidir: içerik değişirse adres de değişir.
		header( 'Cache-Control: private, max-age=86400, immutable' ); header( 'Content-Length: ' . filesize( $file ) ); readfile( $file );
		$this->after_download();
	}

	/* ------------------------------------------------------------------ */
	/* /v1/check                                                           */
	/* ------------------------------------------------------------------ */

	/** GET /v1/announcements: yayındaki duyurular (anahtarsız, kısa süre önbelleklenir). Hedefleme site tarafında. */
	private function route_announcements(): void {
		$all = Settings::load( $this->data_dir )['announcements'] ?? array();
		$out = array(
			'ok'    => true,
			'v'     => 1,
			'items' => Announcements::public_list( is_array( $all ) ? $all : array() ),
		);
		http_response_code( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		header( 'X-Content-Type-Options: nosniff' );
		echo json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private function route_check( string $method ): void {
		$body = array();
		if ( 'POST' === $method ) {
			$raw  = (string) file_get_contents( 'php://input', false, null, 0, 262144 );
			$body = json_decode( $raw, true );
			if ( ! is_array( $body ) ) {
				$body = array();
			}
		}
		// Site adresi zorunlu kayıttır (izinden bağımsız); gövdede yoksa User-Agent'tan, sadeleştirilmiş.
		$body['site'] = Stats::site_url( (string) ( $body['site'] ?? '' ), (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
		// Panelden "Anahtar ver" denen kurulum: anahtar, tam o kurulum kimliğini sunan ilk anahtarsız isteğe bir kez teslim edilir.
		$assigned = '' === $this->request_key() ? $this->assigned_key( (string) ( $body['install'] ?? '' ) ) : '';
		try {
			$site = $this->auth_site();
		} catch ( HttpError $e ) {
			if ( '' === $assigned || 'region_blocked' === $e->reason ) {
				if ( 401 === $e->getCode() && 'public_disabled' === $e->reason ) {
					$this->stats()->record_blocked( $this->request_country() );
				}
				throw $e;
			}
			// Anahtarsız erişim kapalı olsa da teslim yapılır; site anahtarla yeniden sorar.
			$this->guard_country( array( 'anon' => true ) );
			$this->stats()->record_check( array( 'anon' => true ), $body, $this->request_country() );
			$this->json( array( 'ok' => true, 'site' => '', 'public' => true, 'packages' => array(), 'assigned_key' => $assigned ) );
			return;
		}
		$this->guard_country( $site );
		// Yanıt erken kapatılabiliyorsa GitHub ve kayıt işleri yanıttan sonra yapılır: site hiç beklemez.
		$this->defer = $this->can_finish_early();
		if ( $this->defer ) {
			$this->ob_level = ob_get_level();
			ob_start();
		} else {
			$this->maybe_prune();
		}
		// Site "Şimdi kontrol et" dedi: 5 dk önbelleği beklemeden ETag ile yeniden doğrula (en çok 15 sn'de bir).
		if ( ! empty( $body['fresh'] ) ) {
			$this->fresh = true;
			$this->revalidate_releases( self::FRESH_MIN_AGE );
		}

		$catalog  = $this->catalog( $site['channel'], $site );
		$versions = $this->versions( $site['channel'], $site );
		$out      = array();
		$preview_repos = array();
		foreach ( $catalog as $slug => $rel ) {
			$repo = (string) ( $rel['repo'] ?? '' );
			if ( '' !== $repo && ! isset( $preview_repos[ $repo ] ) ) {
				$preview_repos[ $repo ] = true;
				if ( $this->defer ) { $this->preview_due[] = $repo; } else { $this->sync_preview_source( $repo ); }
			}
			$out[ $slug ] = array(
				'slug'         => $slug,
				'type'         => $rel['type'],
				'name'         => $rel['name'],
				'version'      => $rel['version'],
				'package'      => $this->base_url() . '/v1/download/' . $slug . '/' . rawurlencode( $rel['version'] ) . '.zip',
				'requires'     => $rel['requires'],
				'tested'       => $rel['tested'],
				'requires_php' => $rel['requires_php'],
				'requires_plugins' => $rel['requires_plugins'] ?? array(),
				'changelog'    => $rel['changelog_html'],
				'released'     => $rel['published_at'],
				'size'         => $rel['size'],
				// Ed25519 imzası var mı: <package>.sig (FluxWP Panel kurmadan önce doğrular).
				'signed'       => ! empty( $rel['sig_asset_id'] ),
				'public'       => $this->is_public( $rel ),
				'versions'     => $versions[ $slug ] ?? array(),
			) + $this->preview_metadata( $slug, $site, $rel ) + array_intersect_key( CatalogMeta::package( $this->config, $slug, $rel ), array_flip( array( 'category', 'order', 'rec' ) ) );
		}

		$res = array( 'ok' => true, 'site' => $site['name'], 'public' => ! empty( $site['anon'] ), 'packages' => $out, 'categories' => CatalogMeta::categories( $this->config ) );
		if ( ! empty( $site['disabled'] ) ) {
			$res['key_disabled'] = true;
		}
		if ( '' !== $assigned ) {
			$res['assigned_key'] = $assigned;
		}
		$country = $this->request_country();
		$this->json( $res, 200, true );
		if ( $this->defer ) {
			$this->finish_early();
		}

		// Yanıt gitti: buradan sonraki bir hata yanıta ikinci bir gövde eklemesin.
		try {
			if ( '' !== $site['hash'] ) {
				$this->remember_site( $site, $body );
				if ( ! empty( $site['pending'] ) ) {
					$this->claimed( $site['hash'] );
				}
			}
			$this->stats()->record_check( $site, $body, $country );
			if ( $this->defer ) {
				$this->after_check();
			}
			$this->maybe_update_geo();
		} catch ( \Throwable $e ) {
			error_log( '[flx-update] after check: ' . $e->getMessage() );
		}
	}

	/**
	 * Yanıt istemciye gönderilip bağlantı kapatılabilir mi. php-fpm ve LiteSpeed'de (Hostinger)
	 * kendi fonksiyonuyla; mod_php'de Content-Length + Connection: close ile. Çıktı sıkıştırması
	 * açıkken uzunluk bilinemez: o zaman işler eskisi gibi yanıttan önce yapılır.
	 */
	private function can_finish_early(): bool {
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			return true;
		}
		return 'cli' !== PHP_SAPI && ! filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN );
	}

	/** Yanıtı gönderir ve bağlantıyı kapatır; sonrası istemciyi bekletmez. */
	private function finish_early(): void {
		if ( $this->finished ) {
			return;
		}
		$this->finished = true;
		ignore_user_abort( true );
		@set_time_limit( 120 );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			$this->flush_buffers();
			fastcgi_finish_request();
			return;
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			$this->flush_buffers();
			litespeed_finish_request();
			return;
		}
		$len = ob_get_length();
		if ( false !== $len && ! headers_sent() ) {
			header( 'Content-Length: ' . $len );
			header( 'Connection: close' );
		}
		// php.ini output_buffering tamponu da boşaltılır; yoksa gövde betik bitene kadar gitmez.
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$this->ob_level = null;
		flush();
	}

	private function flush_buffers(): void {
		if ( null === $this->ob_level ) {
			return;
		}
		while ( ob_get_level() > $this->ob_level ) {
			ob_end_flush();
		}
		$this->ob_level = null;
	}

	/** Yanıttan sonra: release listesi, tanıtım kaynakları, zip temizliği. */
	private function after_check(): void {
		$this->defer = false;
		$this->fresh = false;
		try {
			if ( $this->full_due && ! $this->refresh_due ) {
				$this->mark_releases_stale();
			}
			if ( $this->refresh_due || $this->full_due ) {
				$this->releases();
			}
		} catch ( \Throwable $e ) {
			error_log( '[flx-update] releases: ' . $e->getMessage() );
		}
		foreach ( array_unique( $this->preview_due ) as $repo ) {
			$this->sync_preview_source( $repo );
		}
		$this->maybe_prune();
	}

	/* ------------------------------------------------------------------ */
	/* /v1/download/{slug}/{version}.zip                                   */
	/* ------------------------------------------------------------------ */

	private function route_download( string $slug, string $version ): void {
		try {
			$site = $this->auth_site();
		} catch ( HttpError $e ) {
			if ( 'public_disabled' === $e->reason ) {
				$this->stats()->record_blocked( $this->request_country() );
			}
			throw $e;
		}
		$this->guard_country( $site );
		$release = $this->pick_release( $slug, $version, $site );
		$version = (string) $release['version'];
		$file    = $this->zip_path( $slug, $version );
		$fetched = false;
		if ( ! is_file( $file ) || filesize( $file ) !== (int) $release['size'] ) {
			$this->fetch_asset( (string) $release['repo'], (int) $release['asset_id'], $file, ! empty( $release['public'] ), (int) $release['size'], (string) ( $release['digest'] ?? '' ) );
			$fetched = true;
		}
		@touch( $file ); // Eski sürüm: son indirmeden zip_temp_hours sonra silinir.

		$this->log( 'download', ( empty( $site['anon'] ) ? $site['name'] : 'public' ) . ' ' . $slug . ' ' . $version );
		$this->stats()->record_download( $site, $slug, (int) filesize( $file ), $this->request_country() );

		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'Content-Disposition: attachment; filename="' . $slug . '.zip"' );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		@set_time_limit( 300 );
		readfile( $file );
		$this->after_download( $fetched ? $slug : '' );
	}

	/**
	 * İstenen sürüm. "latest": sitenin görebildiği son kararlı sürüm (web sitesindeki "İndir" düğmesi).
	 * Public paket anahtarsız iner, private paket site anahtarı ister. Listenin süresi geçmişse eldeki liste
	 * kullanılır ve GitHub yanıttan sonra okunur; sürüm eldeki listede yoksa (yeni yayın) hemen okunur.
	 */
	private function pick_release( string $slug, string $version, array $site ): array {
		$this->defer = true;
		$hit         = $this->match_release( $slug, $version, $site );
		if ( ! $hit['release'] && $this->refresh_due ) {
			$this->defer       = false;
			$this->refresh_due = false;
			$hit               = $this->match_release( $slug, $version, $site );
		}
		if ( $hit['release'] ) {
			return $hit['release'];
		}
		if ( $hit['denied'] ) {
			throw new HttpError( empty( $site['anon'] ) ? 'Package not allowed for this site' : 'Site key required', empty( $site['anon'] ) ? 403 : 401 );
		}
		throw new HttpError( 'latest' === $version ? 'Package not found' : 'Version not found', 404 );
	}

	/** @return array{release:?array,denied:bool} */
	private function match_release( string $slug, string $version, array $site ): array {
		$out = array( 'release' => null, 'denied' => false );
		foreach ( $this->releases() as $r ) {
			if ( $r['slug'] !== $slug || ! $r['asset_id'] || ( 'latest' !== $version && $r['version'] !== $version ) ) {
				continue;
			}
			if ( $r['prerelease'] && 'beta' !== $site['channel'] ) {
				continue;
			}
			if ( ! $this->can_see( $site, $r ) ) {
				$out['denied'] = true;
				continue;
			}
			if ( ! $out['release'] || version_compare( $r['version'], $out['release']['version'], '>' ) ) {
				$out['release'] = $r;
			}
		}
		return $out;
	}

	/** İndirme gönderildikten sonra: süresi geçmiş listeyi yenile, yeni zip geldiyse eskilerini temizle. */
	private function after_download( string $prune = '' ): void {
		if ( ! $this->refresh_due && ! $this->full_due && '' === $prune ) {
			$this->defer = false;
			return;
		}
		if ( $this->can_finish_early() ) {
			$this->finish_early();
		}
		try {
			$this->after_check();
			if ( '' !== $prune ) {
				$this->prune_zips( $prune );
			}
		} catch ( \Throwable $e ) {
			error_log( '[flx-update] after download: ' . $e->getMessage() );
		}
	}

	/* ------------------------------------------------------------------ */
	/* /v1/download/{slug}/{version}.zip.sig                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Paketin Ed25519 imzası (release asset'i <slug>.zip.sig). Erişim kuralı zip'inkiyle aynı.
	 * İmzayı yalnız GitHub Actions üretir; bu sunucu imzalayamaz, yalnız taşır. İmzasız sürüm 404 "unsigned".
	 */
	private function route_signature( string $slug, string $version ): void {
		$site = $this->auth_site();
		$this->guard_country( $site );
		$release = $this->pick_release( $slug, $version, $site );
		if ( empty( $release['sig_asset_id'] ) ) {
			throw new HttpError( 'This version is not signed', 404, 'unsigned' );
		}
		$file = $this->zip_path( $slug, $version ) . '.sig';
		$body = is_file( $file ) ? (string) file_get_contents( $file ) : '';
		if ( ! self::valid_signature_file( $body ) ) {
			$body = $this->github( '/repos/' . $release['repo'] . '/releases/assets/' . (int) $release['sig_asset_id'], 'application/octet-stream', null, empty( $release['public'] ), 4096, 20 );
			if ( ! self::valid_signature_file( $body ) ) {
				throw new HttpError( 'Signature file is invalid', 502, 'bad_signature_file' );
			}
			$dir = dirname( $file );
			if ( is_dir( $dir ) || @mkdir( $dir, 0750, true ) ) {
				$tmp = $file . '.' . getmypid() . '.tmp';
				if ( false !== @file_put_contents( $tmp, $body ) ) {
					@rename( $tmp, $file );
				}
			}
		}
		$body = trim( $body );
		header( 'Content-Type: application/json' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body;
		$this->after_download();
	}

	/** {"v":1,"kid":"<16 hex>","sig":"<64 bayt base64>"} biçiminde mi. İçeriği burada doğrulanmaz (anahtar sitede). */
	public static function valid_signature_file( string $body ): bool {
		$j = json_decode( trim( $body ), true );
		if ( ! is_array( $j ) || 1 !== ( $j['v'] ?? null ) || ! preg_match( '/^[a-f0-9]{16}$/', (string) ( $j['kid'] ?? '' ) ) ) {
			return false;
		}
		$sig = base64_decode( (string) ( $j['sig'] ?? '' ), true );
		return false !== $sig && 64 === strlen( $sig );
	}

	/**
	 * Zip önbelleğini sınırlar: paket başına son `zip_keep` sürüm kalır. Daha eski bir sürüm
	 * istenirse GitHub release'ten yeniden çekilir ve son indirmeden `zip_temp_hours` saat sonra silinir.
	 *
	 * @param string|null $only Yalnız bu paketin klasörü (null: hepsi).
	 * @return array{deleted:int,bytes:int}
	 */
	public function prune_zips( ?string $only = null ): array {
		@unlink( $this->data_dir . '/resources.json' );
		$out  = array( 'deleted' => 0, 'bytes' => 0 );
		$root = $this->data_dir . '/zips';
		if ( ! is_dir( $root ) ) {
			return $out;
		}
		try {
			$releases = $this->releases();
		} catch ( \Throwable $e ) {
			return $out;
		}
		if ( ! $releases ) {
			return $out; // GitHub okunamadıysa hiçbir şeyi silme.
		}
		$by_slug = array();
		foreach ( $releases as $r ) {
			$by_slug[ $r['slug'] ][] = $r['version'];
		}
		$keep = array();
		foreach ( $by_slug as $slug => $list ) {
			usort( $list, 'version_compare' );
			foreach ( array_slice( array_reverse( $list ), 0, max( 1, (int) $this->config['zip_keep'] ) ) as $v ) {
				$keep[ $this->zip_path( $slug, $v ) ] = true;
			}
		}
		$ttl = max( 1, (int) $this->config['zip_temp_hours'] ) * 3600;
		foreach ( (array) glob( $root . '/*', GLOB_ONLYDIR ) as $dir ) {
			if ( null !== $only && basename( $dir ) !== $only ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*.zip' ) as $f ) {
				clearstatcache( true, $f );
				if ( isset( $keep[ $f ] ) || time() - (int) @filemtime( $f ) < $ttl ) {
					continue;
				}
				$size = (int) @filesize( $f );
				if ( @unlink( $f ) ) {
					@unlink( $f . '.lock' );
					@unlink( $f . '.sig' );
					++$out['deleted'];
					$out['bytes'] += $size;
				}
			}
			if ( ! glob( $dir . '/*' ) ) {
				@rmdir( $dir );
			}
		}
		if ( null === $only ) {
			@touch( $root . '/.pruned' );
		}
		if ( $out['deleted'] ) {
			$this->log( 'prune', $out['deleted'] . ' zip, ' . $out['bytes'] . ' bytes' );
		}
		return $out;
	}

	/** Saatte bir tüm klasörleri temizler (bir /v1/check isteğinde). */
	private function maybe_prune(): void {
		$stamp = $this->data_dir . '/zips/.pruned';
		if ( is_dir( $this->data_dir . '/zips' ) && ( ! is_file( $stamp ) || time() - (int) filemtime( $stamp ) > 3600 ) ) {
			$this->prune_zips();
			foreach ( (array) glob( $this->data_dir . '/asset-urls/*' ) as $f ) {
				if ( time() - (int) @filemtime( $f ) > 3600 ) {
					@unlink( $f );
				}
			}
		}
		$this->prune_log();
	}

	/** access.log satırları LOG_DAYS günden eski olunca silinir (günde bir kez bakılır). */
	const LOG_DAYS = 90;

	/** Dosya bu boyutu geçince eski yarısı silinir (dışarıdan yağan istekler diski doldurmasın). */
	const LOG_BYTES = 4194304;

	private function prune_log(): void {
		$file  = $this->data_dir . '/access.log';
		$stamp = $this->data_dir . '/.log-pruned';
		if ( ! is_file( $file ) || ( is_file( $stamp ) && time() - (int) filemtime( $stamp ) < DAY_SECONDS ) ) {
			return;
		}
		@touch( $stamp );
		$cut  = gmdate( 'c', time() - self::LOG_DAYS * DAY_SECONDS );
		$keep = array();
		foreach ( (array) @file( $file ) as $line ) {
			if ( strncmp( (string) $line, $cut, 19 ) >= 0 ) {
				$keep[] = $line;
			}
		}
		file_put_contents( $file, implode( '', $keep ), LOCK_EX );
	}

	/** @return array{files:int,bytes:int} */
	public function zip_stats(): array {
		$out = array( 'files' => 0, 'bytes' => 0 );
		foreach ( (array) glob( $this->data_dir . '/zips/*/*.zip' ) as $f ) {
			++$out['files'];
			$out['bytes'] += (int) @filesize( $f );
		}
		return $out;
	}

	private function zip_path( string $slug, string $version ): string {
		return $this->data_dir . '/zips/' . $slug . '/' . $slug . '-' . preg_replace( '/[^0-9A-Za-z.+-]/', '', $version ) . '.zip';
	}

	private function fetch_asset( string $repo, int $asset_id, string $file, bool $public = false, int $expected_size = 0, string $digest = '' ): void {
		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0750, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( 'Cannot create ' . $dir );
		}
		$lock = fopen( $file . '.lock', 'c' );
		flock( $lock, LOCK_EX );
		try {
			clearstatcache( true, $file );
			// Kilit alındıktan sonra tekrar bak: aynı zip'i bekleyen istek bir daha indirmesin.
			if ( is_file( $file ) ) {
				$have = (int) filesize( $file );
				if ( ( $expected_size > 0 && $have === $expected_size ) || ( $expected_size <= 0 && $have > 0 ) ) {
					return;
				}
			}
			$tmp = $file . '.part';
			try {
				$fp = fopen( $tmp, 'wb' );
				try {
					$this->github( '/repos/' . $repo . '/releases/assets/' . $asset_id, 'application/octet-stream', $fp, ! $public );
				} finally {
					fclose( $fp );
				}
				clearstatcache( true, $tmp );
				if ( 'PK' !== file_get_contents( $tmp, false, null, 0, 2 ) ) {
					throw new \RuntimeException( 'Downloaded asset is not a zip' );
				}
				// Yarım kalan (dolu disk, kopan bağlantı) ya da GitHub'ın bildirdiğinden farklı dosya dağıtılmaz.
				if ( $expected_size > 0 && (int) filesize( $tmp ) !== $expected_size ) {
					throw new \RuntimeException( 'Downloaded asset has the wrong size' );
				}
				if ( '' !== $digest && ! hash_equals( $digest, (string) hash_file( 'sha256', $tmp ) ) ) {
					throw new \RuntimeException( 'Downloaded asset does not match its GitHub digest' );
				}
				rename( $tmp, $file );
			} catch ( \Throwable $e ) {
				@unlink( $tmp );
				throw $e;
			}
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Uygulama: herkese açık, site anahtarı gerekmez             */
	/* ------------------------------------------------------------------ */

	/**
	 * GET /v1/app/latest?channel=stable|beta
	 * Son uygulama sürümü ve platform dosyaları. Dosya adresleri bu sunucudan geçer
	 * (depo private; GitHub token istemciye gitmez).
	 */
	private function route_app_latest(): void {
		$channel = 'beta' === ( $_GET['channel'] ?? '' ) ? 'beta' : 'stable';
		$best    = null;
		foreach ( $this->app_releases() as $r ) {
			if ( $r['prerelease'] && 'beta' !== $channel ) {
				continue;
			}
			if ( ! $best || version_compare( $r['version'], $best['version'], '>' ) ) {
				$best = $r;
			}
		}
		if ( ! $best ) {
			$this->json( array( 'ok' => true, 'version' => null ) );
			return;
		}
		$assets = array();
		foreach ( $best['assets'] as $platform => $a ) {
			$assets[ $platform ] = array(
				'name' => $a['name'],
				'size' => $a['size'],
				'url'  => $this->base_url() . '/v1/app/download/' . rawurlencode( $best['tag'] ) . '/' . rawurlencode( $a['name'] ),
			);
		}
		header( 'Access-Control-Allow-Origin: *' );
		$this->json(
			array(
				'ok'         => true,
				'version'    => $best['version'],
				'tag'        => $best['tag'],
				'name'       => $best['name'],
				'prerelease' => $best['prerelease'],
				'released'   => $best['published_at'],
				'notes'      => $best['notes_html'],
				'assets'     => $assets,
			)
		);
	}

	/** GET /v1/app/download/{tag}/{dosya}: GitHub'ın kısa ömürlü indirme adresine yönlendirir. */
	private function route_app_download( string $tag, string $name ): void {
		$asset_id = 0;
		foreach ( $this->app_releases() as $r ) {
			if ( $r['tag'] !== $tag ) {
				continue;
			}
			foreach ( $r['assets'] as $a ) {
				if ( $a['name'] === $name ) {
					$asset_id = (int) $a['id'];
				}
			}
		}
		if ( ! $asset_id ) {
			throw new HttpError( 'File not found', 404 );
		}
		$url = $this->asset_url( (string) $this->config['app_repo'], $asset_id );
		$this->log( 'app', $tag . ' ' . $name );
		header( 'Cache-Control: no-store' );
		header( 'Location: ' . $url, true, 302 );
	}

	/** GitHub'ın verdiği kısa ömürlü indirme adresi bu kadar saniye yeniden kullanılır (adres birkaç dakika geçerli). */
	const ASSET_URL_TTL = 120;

	/**
	 * Uygulama dosyasının indirme adresi. Önbelleksiz her anahtarsız indirme GitHub kotasından bir istek
	 * harcar; dışarıdan yağan istek kotayı bitirip paket listesini de durdururdu.
	 */
	private function asset_url( string $repo, int $asset_id ): string {
		$dir = $this->data_dir . '/asset-urls';
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0750, true ) && ! is_dir( $dir ) ) {
			return $this->github_redirect( '/repos/' . $repo . '/releases/assets/' . $asset_id );
		}
		$file = $dir . '/' . $asset_id . '.json';
		$read = function () use ( $file, $repo ) {
			$c = $this->read_json( $file );
			if ( ( $c['repo'] ?? '' ) !== $repo ) {
				return '';
			}
			if ( ! empty( $c['failed'] ) && time() - (int) $c['at'] < 30 ) {
				throw new HttpError( 'Download unavailable', 502 );
			}
			return time() - (int) ( $c['at'] ?? 0 ) < self::ASSET_URL_TTL ? (string) ( $c['url'] ?? '' ) : '';
		};
		$url  = $read();
		if ( '' !== $url ) {
			return $url;
		}
		$this->with_lock(
			$file,
			function () use ( $file, $repo, $asset_id, $read, &$url ) {
				$url = $read(); // Kilidi beklerken başka istek almış olabilir.
				if ( '' !== $url ) {
					return;
				}
				try {
					$url = $this->github_redirect( '/repos/' . $repo . '/releases/assets/' . $asset_id );
				} catch ( \Throwable $e ) {
					$this->write_json( $file, array( 'at' => time(), 'repo' => $repo, 'failed' => true ) );
					throw $e;
				}
				$this->write_json( $file, array( 'at' => time(), 'repo' => $repo, 'url' => $url ) );
			}
		);
		return $url;
	}

	/** Uygulama listesi bu süreden (saniye) eskiyse yanıttan önce okunur. */
	const APPS_STALE_MAX = 86400;

	/**
	 * Uygulama release listeleri için ortak önbellek: tek istek okur, diğerleri eldeki listeyi alır; süresi
	 * geçmiş liste hemen verilip yanıttan sonra yenilenir; hata olursa RELEASE_BACKOFF saniye yeniden denenmez.
	 *
	 * @param callable $fetch Ham GitHub listesinden öğe dizisi döner.
	 */
	private function app_list( string $which, string $repo, callable $fetch ): array {
		if ( '' === $repo ) {
			return array();
		}
		$file  = $this->data_dir . '/' . $which . '-releases.json';
		$load  = function () use ( $file, $repo ) {
			$c = $this->read_json( $file );
			return ( $c['repo'] ?? '' ) === $repo ? $c : array();
		};
		$ready = function ( array $c ) {
			if ( isset( $c['items'] ) && time() - (int) ( $c['at'] ?? 0 ) < (int) $this->config['cache_ttl'] ) {
				return $c['items'];
			}
			if ( (int) ( $c['fail_until'] ?? 0 ) > time() ) {
				if ( isset( $c['items'] ) ) {
					return $c['items'];
				}
				throw new HttpError( 'Release list unavailable', 502 );
			}
			return null;
		};
		$cache = $load();
		$items = $ready( $cache );
		if ( null !== $items ) {
			return $items;
		}
		if ( $this->apps_defer && isset( $cache['items'] ) && time() - (int) ( $cache['read_at'] ?? 0 ) < self::APPS_STALE_MAX ) {
			$this->apps_due[] = $which;
			return $cache['items'];
		}
		if ( ! is_dir( $this->data_dir ) ) {
			@mkdir( $this->data_dir, 0750, true );
		}
		$lock = @fopen( $file . '.lock', 'c' );
		if ( ! $lock ) {
			throw new HttpError( 'Release list unavailable', 503 );
		}
		try {
			if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
				if ( isset( $cache['items'] ) ) {
					return $cache['items'];
				}
				flock( $lock, LOCK_EX );
			}
			$cache = $load();
			$items = $ready( $cache );
			if ( null !== $items ) {
				return $items;
			}
			try {
				$items = $fetch();
			} catch ( \Throwable $e ) {
				error_log( '[flx-update] ' . $which . ' releases: ' . $e->getMessage() );
				$cache['repo']       = $repo;
				$cache['fail_until'] = time() + self::RELEASE_BACKOFF;
				$this->write_json( $file, $cache );
				if ( isset( $cache['items'] ) ) {
					return $cache['items'];
				}
				throw new HttpError( 'Release list unavailable', 502 );
			}
			$this->write_json( $file, array( 'at' => time(), 'read_at' => time(), 'repo' => $repo, 'items' => $items ) );
			return $items;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/** Uygulama listelerini süresi geçmiş sayar (silmez): bir sonraki istek beklemez. */
	private function expire_apps(): void {
		foreach ( array( 'app', 'fluxapp' ) as $which ) {
			$file  = $this->data_dir . '/' . $which . '-releases.json';
			$cache = $this->read_json( $file );
			if ( $cache ) {
				$cache['at'] = 0;
				unset( $cache['fail_until'] );
				$this->write_json( $file, $cache );
			}
		}
	}

	/** Uygulama release'leri (önbellekli). Tag biçimi: v<sürüm>. */
	public function app_releases(): array {
		$repo = (string) $this->config['app_repo'];
		return $this->app_list(
			'app',
			$repo,
			function () use ( $repo ) {
				return $this->fetch_app_releases( $repo );
			}
		);
	}

	private function fetch_app_releases( string $repo ): array {
		$list  = json_decode( $this->github( '/repos/' . $repo . '/releases?per_page=30' ), true );
		$items = array();
		foreach ( is_array( $list ) ? $list : array() as $rel ) {
			if ( ! empty( $rel['draft'] ) || ! preg_match( '/^v([0-9][0-9A-Za-z.+-]*)$/', (string) ( $rel['tag_name'] ?? '' ), $m ) ) {
				continue;
			}
			$assets = array();
			foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
				$platform = self::app_platform( (string) ( $a['name'] ?? '' ) );
				if ( $platform && ! isset( $assets[ $platform ] ) ) {
					$assets[ $platform ] = array( 'id' => (int) $a['id'], 'name' => (string) $a['name'], 'size' => (int) $a['size'] );
				}
			}
			$items[] = array(
				'version'      => $m[1],
				'tag'          => (string) $rel['tag_name'],
				'name'         => (string) ( $rel['name'] ?? $rel['tag_name'] ),
				'prerelease'   => ! empty( $rel['prerelease'] ),
				'published_at' => (string) ( $rel['published_at'] ?? '' ),
				'notes_html'   => self::markdown( (string) ( $rel['body'] ?? '' ) ),
				'assets'       => $assets,
			);
		}
		return $items;
	}

	/** Dosya adından platform: app-windows.zip, app-macos.zip, app-android.apk, app-ios*.zip. */
	public static function app_platform( string $name ): string {
		$n = strtolower( $name );
		if ( '.apk' === substr( $n, -4 ) ) {
			return 'android';
		}
		foreach ( array( 'windows', 'macos', 'ios', 'linux' ) as $p ) {
			if ( false !== strpos( $n, $p ) ) {
				return $p;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* FluxWP masaüstü (FluxWP/fluxwp fluxapp-v<sürüm> release'leri)        */
	/* ------------------------------------------------------------------ */

	/** FluxWP release'lerinin deposu: boşsa paket deposu (repo). */
	private function fluxapp_repo(): string {
		return (string) ( $this->config['fluxapp_repo'] ?: ( $this->private_repos()[0] ?? '' ) );
	}

	/**
	 * Kanal: "-" içeren sürüm (0.3.0-beta.1) yalnız beta'da. GitHub pre-release işareti kanalı belirlemez.
	 * $need: bu dosya türlerinden biri olan en yeni sürüm (dmg, tar, sig, exe, exe_sig, msi, appimage, appimage_sig, deb).
	 */
	private function fluxapp_best( string $brand, bool $beta, $need = array( 'dmg', 'exe', 'msi', 'appimage', 'deb' ) ): ?array {
		$best = null;
		foreach ( $this->fluxapp_releases() as $r ) {
			if ( ! $beta && false !== strpos( $r['version'], '-' ) ) {
				continue;
			}
			if ( ! array_intersect( (array) $need, array_keys( $r['brands'][ $brand ] ?? array() ) ) ) {
				continue;
			}
			if ( ! $best || version_compare( $r['version'], $best['version'], '>' ) ) {
				$best = $r;
			}
		}
		return $best;
	}

	private function fluxapp_url( string $tag, string $name ): string {
		return $this->base_url() . '/v1/fluxapp/download/' . rawurlencode( $tag ) . '/' . rawurlencode( $name );
	}

	/** GET /v1/fluxapp/{marka}/latest?channel=stable|beta: son sürüm + kurulum dosyaları (dmg, exe, msi, güncelleme paketi). */
	private function route_fluxapp_latest( string $brand ): void {
		$best = $this->fluxapp_best( $brand, 'beta' === ( $_GET['channel'] ?? '' ) );
		header( 'Access-Control-Allow-Origin: *' );
		if ( ! $best ) {
			$this->json( array( 'ok' => true, 'version' => null ) );
			return;
		}
		$assets = array();
		foreach ( $best['brands'][ $brand ] as $kind => $a ) {
			if ( ! in_array( $kind, array( 'sig', 'exe_sig', 'appimage_sig' ), true ) ) {
				$assets[ $kind ] = array( 'name' => $a['name'], 'size' => $a['size'], 'url' => $this->fluxapp_url( $best['tag'], $a['name'] ) );
			}
		}
		$this->json(
			array(
				'ok'       => true,
				'version'  => $best['version'],
				'tag'      => $best['tag'],
				'released' => $best['published_at'],
				'notes'    => $best['notes_html'],
				'assets'   => $assets,
			)
		);
	}

	/**
	 * GET /v1/fluxapp/{marka}/tauri/{target}/{arch}/{current}?channel=…
	 * Tauri updater biçimi. Yeni sürüm yoksa 204. macOS universal paket her iki mimariye de gider;
	 * Windows x64 setup.exe ARM64 Windows'ta da çalışır (emülasyon).
	 */
	private function route_fluxapp_tauri( string $brand, string $target, string $arch, string $current ): void {
		$beta = 'beta' === ( $_GET['channel'] ?? '' ) || false !== strpos( $current, '-' );
		$pair = array(
			'darwin'  => array( 'tar', 'sig' ),
			'windows' => array( 'exe', 'exe_sig' ),
			'linux'   => array( 'appimage', 'appimage_sig' ),
		)[ $target ] ?? null;
		if ( ! $pair ) {
			http_response_code( 204 );
			return;
		}
		list( $pkg, $sig_kind ) = $pair;
		$best = $this->fluxapp_best( $brand, $beta, $sig_kind );
		if ( ! $best || ! version_compare( $best['version'], $current, '>' ) || empty( $best['brands'][ $brand ][ $pkg ] ) ) {
			http_response_code( 204 );
			return;
		}
		$files = $best['brands'][ $brand ];
		$sig   = $this->fluxapp_signature( (int) $files[ $sig_kind ]['id'] );
		if ( '' === $sig ) {
			http_response_code( 204 );
			return;
		}
		$this->json(
			array(
				'version'   => $best['version'],
				'notes'     => trim( preg_replace( '/\s+/', ' ', strip_tags( $best['notes_html'] ) ) ),
				'pub_date'  => $best['published_at'],
				'url'       => $this->fluxapp_url( $best['tag'], $files[ $pkg ]['name'] ),
				'signature' => $sig,
			)
		);
	}

	/** .sig dosyasının içeriği (değişmez; asset id ile önbellekte). */
	private function fluxapp_signature( int $asset_id ): string {
		$file  = $this->data_dir . '/fluxapp-sigs.json';
		$cache = $this->read_json( $file );
		if ( isset( $cache[ (string) $asset_id ] ) ) {
			return (string) $cache[ (string) $asset_id ];
		}
		$failed = $this->data_dir . '/.fluxapp-sig-failed';
		clearstatcache( true, $failed );
		if ( is_file( $failed ) && time() - (int) filemtime( $failed ) < self::RELEASE_BACKOFF ) {
			return '';
		}
		try {
			$sig = trim( $this->github( '/repos/' . $this->fluxapp_repo() . '/releases/assets/' . $asset_id, 'application/octet-stream', null, true, 16384, 15 ) );
		} catch ( \Throwable $e ) {
			@touch( $failed );
			error_log( '[flx-update] fluxapp sig: ' . $e->getMessage() );
			return '';
		}
		$cache[ (string) $asset_id ] = $sig;
		$this->write_json( $file, $cache );
		return $sig;
	}

	/** GET /v1/fluxapp/download/{tag}/{dosya}: GitHub'ın kısa ömürlü indirme adresine 302. */
	private function route_fluxapp_download( string $tag, string $name ): void {
		$asset_id = 0;
		foreach ( $this->fluxapp_releases() as $r ) {
			if ( $r['tag'] !== $tag ) {
				continue;
			}
			foreach ( $r['brands'] as $files ) {
				foreach ( $files as $a ) {
					if ( $a['name'] === $name ) {
						$asset_id = (int) $a['id'];
					}
				}
			}
		}
		if ( ! $asset_id ) {
			throw new HttpError( 'File not found', 404 );
		}
		$url = $this->asset_url( $this->fluxapp_repo(), $asset_id );
		$this->log( 'fluxapp', $tag . ' ' . $name );
		header( 'Cache-Control: no-store' );
		header( 'Location: ' . $url, true, 302 );
	}

	/**
	 * GET /v1/fluxapp/{marka}/download/{macos|windows|windows-msi|linux|linux-deb}?channel=…: son kurulum dosyasına 302.
	 * Sitelerde ve fluxwp.com'da "İndir" düğmeleri bu kalıcı adresi kullanır.
	 */
	private function route_fluxapp_download_latest( string $brand, string $os ): void {
		$kind = array( 'macos' => 'dmg', 'windows' => 'exe', 'windows-msi' => 'msi', 'linux' => 'appimage', 'linux-deb' => 'deb' )[ $os ];
		$best = $this->fluxapp_best( $brand, 'beta' === ( $_GET['channel'] ?? '' ), $kind );
		if ( ! $best ) {
			throw new HttpError( 'No release for this platform yet', 404 );
		}
		header( 'Cache-Control: no-store' );
		header( 'Location: ' . $this->fluxapp_url( $best['tag'], $best['brands'][ $brand ][ $kind ]['name'] ), true, 302 );
	}

	/**
	 * FluxWP release'leri (önbellekli). Tag: fluxapp-v<sürüm>. Dosya adları:
	 * fluxapp-<marka>-<sürüm>-macos-universal.(dmg|app.tar.gz|app.tar.gz.sig),
	 * fluxapp-<marka>-<sürüm>-windows-x64(-setup.exe|-setup.exe.sig|.msi).
	 * Paket release'leri aynı depoda olduğundan iki sayfa okunur.
	 */
	public function fluxapp_releases(): array {
		$repo = $this->fluxapp_repo();
		return $this->app_list(
			'fluxapp',
			$repo,
			function () use ( $repo ) {
				return $this->fetch_fluxapp_releases( $repo );
			}
		);
	}

	private function fetch_fluxapp_releases( string $repo ): array {
		$list = array();
		for ( $page = 1; $page <= 2; $page++ ) {
			$chunk = json_decode( $this->github( '/repos/' . $repo . '/releases?per_page=100&page=' . $page ), true );
			$list  = array_merge( $list, is_array( $chunk ) ? $chunk : array() );
			if ( ! is_array( $chunk ) || count( $chunk ) < 100 ) {
				break;
			}
		}
		$items = array();
		foreach ( $list as $rel ) {
			if ( ! empty( $rel['draft'] ) || ! preg_match( '/^fluxapp-v([0-9][0-9A-Za-z.+-]*)$/', (string) ( $rel['tag_name'] ?? '' ), $m ) ) {
				continue;
			}
			$brands = array();
			foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
				$name = (string) ( $a['name'] ?? '' );
				if ( ! preg_match( '/^fluxapp-([a-z0-9][a-z0-9-]*?)-[0-9][0-9A-Za-z.+-]*-(macos-universal\.dmg|macos-universal\.app\.tar\.gz|macos-universal\.app\.tar\.gz\.sig|windows-x64-setup\.exe|windows-x64-setup\.exe\.sig|windows-x64\.msi|linux-x64\.AppImage|linux-x64\.AppImage\.sig|linux-x64\.deb)$/', $name, $am ) ) {
					continue;
				}
				$kind                       = array(
					'macos-universal.dmg'            => 'dmg',
					'macos-universal.app.tar.gz'     => 'tar',
					'macos-universal.app.tar.gz.sig' => 'sig',
					'windows-x64-setup.exe'          => 'exe',
					'windows-x64-setup.exe.sig'      => 'exe_sig',
					'windows-x64.msi'                => 'msi',
					'linux-x64.AppImage'             => 'appimage',
					'linux-x64.AppImage.sig'         => 'appimage_sig',
					'linux-x64.deb'                  => 'deb',
				)[ $am[2] ];
				$brands[ $am[1] ][ $kind ] = array( 'id' => (int) $a['id'], 'name' => $name, 'size' => (int) $a['size'] );
			}
			$items[] = array(
				'version'      => $m[1],
				'tag'          => (string) $rel['tag_name'],
				'published_at' => (string) ( $rel['published_at'] ?? '' ),
				'notes_html'   => self::markdown( (string) ( $rel['body'] ?? '' ) ),
				'brands'       => $brands,
			);
		}
		return $items;
	}

	/* ------------------------------------------------------------------ */
	/* /v1/webhook (GitHub "Releases" olayı): önbelleği temizler           */
	/* ------------------------------------------------------------------ */

	private function route_webhook(): void {
		$secret = (string) $this->config['webhook_secret'];
		if ( '' === $secret ) {
			throw new HttpError( 'Webhook disabled', 404 );
		}
		$raw  = (string) file_get_contents( 'php://input', false, null, 0, 1048576 );
		$sig  = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
		$want = 'sha256=' . hash_hmac( 'sha256', $raw, $secret );
		if ( ! hash_equals( $want, $sig ) ) {
			throw new HttpError( 'Bad signature', 401 );
		}
		$this->expire_releases();
		$this->expire_apps();
		$this->log( 'webhook', (string) ( $_SERVER['HTTP_X_GITHUB_EVENT'] ?? '' ) );
		$this->json( array( 'ok' => true, 'flushed' => true ) );
		// Refresh GitHub manifests after the release response; media blobs remain lazy.
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			$this->finish_early();
		}
		ignore_user_abort( true );
		try {
			$this->releases();
		} catch ( \Throwable $e ) {
			$this->log( 'releases', $e->getMessage() );
		}
		try {
			$this->sync_preview_sources( true );
		} catch ( \Throwable $e ) {
			$this->log( 'media', $e->getMessage() );
		}
		// Yalnız kullanılan (önbelleği olan) uygulama listeleri.
		foreach ( array( 'app', 'fluxapp' ) as $which ) {
			if ( is_file( $this->data_dir . '/' . $which . '-releases.json' ) ) {
				$this->apps_due[] = $which;
			}
		}
		$this->finished = true;
		$this->after_apps();
	}

	/** Sitelerin son bildirdiği durum (sites.json): hash => {...}. */
	public function site_states(): array {
		return $this->read_json( $this->data_dir . '/sites.json' );
	}

	public function stats(): Stats {
		return new Stats( $this->data_dir );
	}

	/**
	 * Panelin depo seçicisi için GitHub depoları: token'ın erişebildikleri ve kayıtlı
	 * depoların sahiplerindeki public depolar. 10 dakika önbellekte.
	 *
	 * @return array{repos:array,error:string}
	 */
	public function github_repos( bool $fresh = false ): array {
		$file  = $this->data_dir . '/gh-repos.json';
		$cache = $this->read_json( $file );
		if ( ! $fresh && isset( $cache['at'], $cache['repos'] ) && time() - (int) $cache['at'] < 600 ) {
			return array( 'repos' => $cache['repos'], 'error' => (string) ( $cache['error'] ?? '' ) );
		}
		$out    = array();
		$errors = array();
		$add    = static function ( array $list ) use ( &$out ) {
			foreach ( $list as $r ) {
				if ( ! is_array( $r ) || empty( $r['full_name'] ) || ! empty( $r['archived'] ) ) {
					continue;
				}
				$out[ strtolower( $r['full_name'] ) ] = array(
					'name'    => (string) $r['full_name'],
					'private' => ! empty( $r['private'] ),
					'desc'    => mb_substr( (string) ( $r['description'] ?? '' ), 0, 120 ),
				);
			}
		};
		if ( '' !== (string) $this->config['github_token'] ) {
			try {
				for ( $page = 1; $page <= 5; $page++ ) {
					$list = json_decode( $this->github( '/user/repos?per_page=100&sort=full_name&page=' . $page ), true );
					if ( ! is_array( $list ) ) {
						break;
					}
					$add( $list );
					if ( count( $list ) < 100 ) {
						break;
					}
				}
			} catch ( \Throwable $e ) {
				$errors[] = $e->getMessage();
			}
		}
		$owners = array();
		foreach ( $this->repos() as $src ) {
			$owners[ strtolower( strtok( $src['repo'], '/' ) ) ] = strtok( $src['repo'], '/' );
		}
		foreach ( $owners as $owner ) {
			try {
				$list = json_decode( $this->github( '/users/' . rawurlencode( $owner ) . '/repos?type=public&per_page=100&sort=full_name', 'application/vnd.github+json', null, false ), true );
				$add( is_array( $list ) ? $list : array() );
			} catch ( \Throwable $e ) {
				$errors[] = $e->getMessage();
			}
		}
		// Fine-grained token kendi hesabının public depolarını da listeler: yalnız kayıtlı depoların
		// sahiplerine ait depolar ve token'a açıkça verilmiş private depolar kalır.
		if ( $owners ) {
			$out = array_filter(
				$out,
				static function ( $r ) use ( $owners ) {
					return $r['private'] || isset( $owners[ strtolower( strtok( $r['name'], '/' ) ) ] );
				}
			);
		}
		ksort( $out );
		$data = array( 'at' => time(), 'repos' => array_values( $out ), 'error' => implode( '; ', $errors ) );
		$this->write_json( $file, $data );
		return array( 'repos' => $data['repos'], 'error' => $data['error'] );
	}

	/**
	 * GitHub API kotası (kota harcamaz). 5 dakika önbellekte; panel yüklenirken uzun beklemez:
	 * 4 saniyelik zaman aşımı, başarısızsa son iyi değer ve 60 saniye yeniden denememe.
	 */
	public function github_rate(): array {
		$file  = $this->data_dir . '/gh-rate.json';
		$cache = $this->read_json( $file );
		$ttl   = empty( $cache['error'] ) ? 300 : 60;
		if ( isset( $cache['at'] ) && time() - (int) $cache['at'] < $ttl ) {
			return $cache;
		}
		$data = array( 'at' => time() );
		try {
			$r    = json_decode( $this->github( '/rate_limit', 'application/vnd.github+json', null, false, 0, 4 ), true );
			$core = is_array( $r ) ? (array) ( $r['resources']['core'] ?? ( $r['rate'] ?? array() ) ) : array();
			$data += array(
				'limit'     => (int) ( $core['limit'] ?? 0 ),
				'remaining' => (int) ( $core['remaining'] ?? 0 ),
				'reset'     => (int) ( $core['reset'] ?? 0 ),
			);
		} catch ( \Throwable $e ) {
			$data = array_diff_key( $cache, array( 'error' => 1 ) );
			$data['at']    = time();
			$data['error'] = $e->getMessage();
		}
		$this->write_json( $file, $data );
		return $data;
	}

	/**
	 * data/ klasörünün türe göre boyutları. Klasörü baştan sona gezmek paylaşımlı diskte yavaştır
	 * (zip, önizleme ve kilit dosyaları binlerce olabilir), bu yüzden 10 dakika önbellekte tutulur.
	 *
	 * @return array{zips:int,logs:int,cache:int,stats:int,other:int}
	 */
	private function data_sizes(): array {
		$dir   = $this->data_dir;
		$file  = $dir . '/resources.json';
		$cache = $this->read_json( $file );
		if ( isset( $cache['at'], $cache['sizes'] ) && time() - (int) $cache['at'] < 600 ) {
			return (array) $cache['sizes'];
		}
		$sizes = array( 'zips' => 0, 'logs' => 0, 'cache' => 0, 'stats' => 0, 'other' => 0 );
		if ( is_dir( $dir ) ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() ) {
					continue;
				}
				$rel = substr( $f->getPathname(), strlen( $dir ) + 1 );
				$sz  = (int) $f->getSize();
				if ( 0 === strpos( $rel, 'zips/' ) ) {
					$sizes['zips'] += $sz;
				} elseif ( '.log' === substr( $rel, -4 ) ) {
					$sizes['logs'] += $sz;
				} elseif ( 0 === strpos( $rel, 'stats' ) ) {
					$sizes['stats'] += $sz;
				} elseif ( preg_match( '/releases\.json$|^gh-/', $rel ) ) {
					$sizes['cache'] += $sz;
				} else {
					$sizes['other'] += $sz;
				}
			}
			$this->write_json( $file, array( 'at' => time(), 'sizes' => $sizes ) );
		}
		return $sizes;
	}

	/** Sunucu kaynakları: disk, data klasörü, önbellek, PHP. */
	public function resources(): array {
		$dir   = $this->data_dir;
		$sizes = $this->data_sizes();
		$rel = $this->read_json( $dir . '/releases.json' );
		return array(
			'data'       => $sizes,
			'data_total' => array_sum( $sizes ),
			'disk_free'  => is_dir( $dir ) ? (float) @disk_free_space( $dir ) : 0.0,
			'disk_total' => is_dir( $dir ) ? (float) @disk_total_space( $dir ) : 0.0,
			'cache_at'   => (int) ( $rel['at'] ?? 0 ),
			'cache_ttl'  => (int) $this->config['cache_ttl'],
			'php'        => PHP_VERSION,
			'memory'     => (string) ini_get( 'memory_limit' ),
			'peak'       => memory_get_peak_usage( true ),
			'max_time'   => (int) ini_get( 'max_execution_time' ),
			'curl'       => function_exists( 'curl_version' ) ? (string) ( curl_version()['version'] ?? '' ) : '',
			'load'       => function_exists( 'sys_getloadavg' ) ? @sys_getloadavg() : false,
		);
	}

	/** access.log'u boşaltır. */
	public function clear_log(): int {
		@unlink( $this->data_dir . '/resources.json' );
		$f = $this->data_dir . '/access.log';
		$n = is_file( $f ) ? (int) filesize( $f ) : 0;
		@unlink( $f );
		return $n;
	}

	/** Release önbelleğini boşaltır; bir sonraki istek GitHub'dan okur. */
	public function flush_cache(): void {
		( new Previews( $this->data_dir ) )->invalidate();
		foreach ( glob( $this->data_dir . '/preview-media-locks/*.failed' ) ?: array() as $failure ) { unlink( $failure ); }
		$this->expire_releases();
		$this->expire_apps();
		@unlink( $this->data_dir . '/gh-repos.json' );
		@unlink( $this->data_dir . '/gh-rate.json' );
	}

	/** GitHub'a token ile erişilebiliyor mu (önbelleği kullanmadan). */
	public function test_github(): string {
		try {
			foreach ( $this->repos() as $src ) {
				$repo = json_decode( $this->github( '/repos/' . $src['repo'], 'application/vnd.github+json', null, ! $src['public'] ), true );
				if ( ! is_array( $repo ) || empty( $repo['full_name'] ) ) {
					return $src['repo'] . ': beklenmeyen yanıt';
				}
			}
			return '';
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Güvenlik: acil durdurma, anahtarsız dağıtım, ülke kuralı             */
	/* ------------------------------------------------------------------ */

	/** @var Geo|null */
	private $geo = null;

	public function geo(): Geo {
		if ( ! $this->geo ) {
			$this->geo = new Geo( $this->data_dir );
		}
		return $this->geo;
	}

	/** İsteğin ülke kodu ('' bilinmiyor). IP saklanmaz. */
	public function request_country(): string {
		return $this->geo()->request_country()['cc'];
	}

	/** Anahtarsız dağıtım açık mı: public depo/paket var ve panelden kapatılmamış. */
	public function public_enabled(): bool {
		return empty( $this->config['public_off'] ) && ( (bool) $this->public_repos() || (bool) $this->public_packages() );
	}

	/** Seçili ülkeler (büyük harf ISO kodları). */
	public function geo_countries(): array {
		$out = array();
		foreach ( (array) $this->config['geo_countries'] as $cc ) {
			$cc = strtoupper( trim( (string) $cc ) );
			if ( preg_match( '/^[A-Z]{2}$/', $cc ) ) {
				$out[ $cc ] = $cc;
			}
		}
		return array_values( $out );
	}

	/**
	 * Ülke kuralı bu ülkeye izin veriyor mu? deny: listedekiler kapalı, bilinmeyen açık.
	 * allow: yalnız listedekiler açık, bilinmeyen kapalı.
	 */
	public function country_allowed( string $cc ): bool {
		$mode = (string) $this->config['geo_mode'];
		if ( 'deny' === $mode ) {
			return '' === $cc || ! in_array( $cc, $this->geo_countries(), true );
		}
		if ( 'allow' === $mode ) {
			return '' !== $cc && in_array( $cc, $this->geo_countries(), true );
		}
		return true;
	}

	private function guard_lockdown(): void {
		if ( ! empty( $this->config['lockdown'] ) ) {
			throw new HttpError( 'Update distribution is paused on this server', 503, 'paused' );
		}
	}

	/** Ülke kuralı. Anahtarlı (aktif) siteler, ayar açıksa muaftır. */
	private function guard_country( array $site ): void {
		if ( 'off' === (string) $this->config['geo_mode'] || '' === (string) $this->config['geo_mode'] ) {
			return;
		}
		if ( empty( $site['anon'] ) && ! empty( $this->config['geo_keyed_exempt'] ) ) {
			return;
		}
		$cc = $this->request_country();
		if ( $this->country_allowed( $cc ) ) {
			return;
		}
		$this->deny( 'Not available in your region', 403, 'region_blocked' );
	}

	/** Engellenen isteği sayar (yalnız ülke kodu) ve geri çevirir. */
	private function deny( string $msg, int $code, string $reason ): void {
		$this->stats()->record_blocked( $this->request_country() );
		throw new HttpError( $msg, $code, $reason );
	}

	/**
	 * Ülke veritabanı eskiyse yanıt gönderildikten sonra yeniler (istemciyi bekletmez).
	 * Yanıtı erken kapatma imkânı yoksa (fastcgi/litespeed) panelden yenilenir.
	 */
	private function maybe_update_geo(): void {
		if ( empty( $this->config['geo_auto'] ) || ! $this->geo()->needs_update() ) {
			return;
		}
		if ( ! $this->finished ) {
			if ( ! function_exists( 'fastcgi_finish_request' ) && ! function_exists( 'litespeed_finish_request' ) ) {
				return;
			}
			$this->finish_early();
		}
		@set_time_limit( 120 );
		try {
			$src = $this->geo()->update();
			$this->log( 'geo-update', $src );
		} catch ( \Throwable $e ) {
			$this->log( 'geo-update-failed', $e->getMessage() );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Site doğrulama                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Anahtarsız istek: yalnız public paketleri gören anonim site. Anahtar verildiyse
	 * geçerli olmalı (yanlış anahtar sessizce public'e düşmez, site hatayı görür).
	 */
	private function request_key(): string {
		$key  = $_SERVER['HTTP_X_FLUXWP_SITE_KEY'] ?? ( $_SERVER['HTTP_X_FLX_SITE_KEY'] ?? '' );
		$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );
		if ( '' === $key && preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			$key = $m[1];
		}
		return trim( (string) $key );
	}

	/**
	 * İstemci anahtarı: IP saklanmaz. Cloudflare arkasında gerçek adres yalnız
	 * bağlantı Cloudflare IP'sinden geliyorsa okunur; özeti 10 dk'lık tuzla yazılır.
	 */
	private function throttle_client(): string {
		$remote = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$ip     = $remote;
		if ( '' !== $remote && Geo::is_cloudflare( $remote ) ) {
			$real = (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' );
			if ( filter_var( $real, FILTER_VALIDATE_IP ) ) {
				$ip = $real;
			}
		}
		// IPv6'da bir istemcinin elinde en az bir /64 vardır: adres adres saymak sınırı boşa çıkarır.
		$bin = false !== strpos( $ip, ':' ) ? @inet_pton( $ip ) : false;
		if ( is_string( $bin ) && 16 === strlen( $bin ) && 0 !== strncmp( $bin, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			$ip = bin2hex( substr( $bin, 0, 8 ) ) . '/64';
		}
		return '' !== $ip ? $ip : 'unknown';
	}

	/**
	 * Başarısız kimlik doğrulama denemelerini sınırlar (panel girişi, kurulum, yönetici anahtarı).
	 * Dosyada IP yok: kapsam + istemci, kısa ömürlü tuzla HMAC'lenir. Tuz pencereyle birlikte değişir.
	 *
	 * Ön kontrol ($record false) yalnız bu istemciyi kilitler; başka yerden gelen başarılı giriş
	 * genel sayaca takılmaz. Genel sınır yalnız başarısız denemeyi 429 yapar.
	 *
	 * @param bool $record true: başarısız denemeyi kaydeder; false: bu istemci kilitli mi bakar.
	 * @return int Sınır aşıldıysa kalan saniye (Retry-After), değilse 0.
	 */
	public function auth_throttle( string $scope, bool $record = false, int $client_max = 8, int $global_max = 40, int $window = 600 ): int {
		if ( ! is_dir( $this->data_dir ) && ! @mkdir( $this->data_dir, 0750, true ) && ! is_dir( $this->data_dir ) ) {
			return 0;
		}
		$file = $this->data_dir . '/.throttle.json';
		$lock = @fopen( $file . '.lock', 'c' );
		if ( ! $lock ) {
			return 0;
		}
		flock( $lock, LOCK_EX );
		try {
			$now          = time();
			$data         = $this->read_json( $file );
			$prev_clients = (array) ( $data['clients'] ?? array() );
			$prev_global  = (array) ( $data['global'] ?? array() );
			$salt         = (string) ( $data['salt'] ?? '' );
			$born         = (int) ( $data['salt_at'] ?? 0 );
			$fresh        = strlen( $salt ) < 32 || $born <= 0 || ( $now - $born ) >= $window;
			if ( $fresh ) {
				$salt         = bin2hex( random_bytes( 32 ) );
				$born         = $now;
				$prev_clients = array();
			}
			$cut     = $now - $window;
			$clients = array();
			foreach ( $prev_clients as $k => $e ) {
				if ( is_array( $e ) && (int) ( $e['t'] ?? 0 ) > $cut ) {
					$clients[ (string) $k ] = array( 'n' => (int) ( $e['n'] ?? 0 ), 't' => (int) $e['t'] );
				}
			}
			$global = array();
			foreach ( $prev_global as $s => $e ) {
				if ( is_array( $e ) && (int) ( $e['t'] ?? 0 ) > $cut ) {
					$global[ (string) $s ] = array( 'n' => (int) ( $e['n'] ?? 0 ), 't' => (int) $e['t'] );
				}
			}
			$cid   = substr( hash_hmac( 'sha256', $scope . '|' . $this->throttle_client(), $salt ), 0, 32 );
			$ce    = $clients[ $cid ] ?? array( 'n' => 0, 't' => $now );
			$ge    = $global[ $scope ] ?? array( 'n' => 0, 't' => $now );
			$retry = 0;
			if ( (int) $ce['n'] >= $client_max ) {
				$retry = max( 1, ( (int) $ce['t'] + $window ) - $now );
			}
			if ( $record ) {
				if ( (int) $ce['n'] < 1 ) {
					$ce['t'] = $now;
				}
				if ( (int) $ge['n'] < 1 ) {
					$ge['t'] = $now;
				}
				$ce['n'] = min( $client_max, (int) $ce['n'] + 1 );
				$ge['n'] = min( $global_max, (int) $ge['n'] + 1 );
				if ( count( $clients ) >= 2000 && ! isset( $clients[ $cid ] ) ) {
					uasort(
						$clients,
						static function ( $a, $b ) {
							return $a['t'] <=> $b['t'];
						}
					);
					$clients = array_slice( $clients, -1000, null, true );
				}
				$clients[ $cid ]  = $ce;
				$global[ $scope ] = $ge;
				if ( (int) $ce['n'] >= $client_max ) {
					$retry = max( $retry, max( 1, ( (int) $ce['t'] + $window ) - $now ) );
				}
				if ( (int) $ge['n'] >= $global_max ) {
					$retry = max( $retry, max( 1, ( (int) $ge['t'] + $window ) - $now ) );
				}
			}
			$dirty = $fresh || $record || count( $clients ) !== count( (array) ( $data['clients'] ?? array() ) ) || count( $global ) !== count( (array) ( $data['global'] ?? array() ) );
			if ( $dirty ) {
				$tmp = $file . '.' . getmypid() . '.tmp';
				if ( false !== @file_put_contents( $tmp, json_encode( array( 'salt' => $salt, 'salt_at' => $born, 'clients' => $clients, 'global' => $global ) ) ) ) {
					@chmod( $tmp, 0600 );
					@rename( $tmp, $file );
				}
			}
			return $retry;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	private function auth_site(): array {
		$key = $this->request_key();
		if ( '' === $key ) {
			if ( ! empty( $this->config['public_off'] ) ) {
				throw new HttpError( 'Keyless access is disabled on this server', 401, 'public_disabled' );
			}
			if ( ! $this->public_repos() && ! $this->public_packages() ) {
				throw new HttpError( 'Missing site key', 401 );
			}
			return array(
				'hash'     => '',
				'name'     => '',
				'packages' => array(),
				'repos'    => array(),
				'channel'  => 'stable',
				'anon'     => true,
			);
		}
		// Site anahtarı 192 bit rastgeledir; deneme sınırı konmaz. Paylaşımlı barındırmada aynı çıkış IP'sindeki
		// tek hatalı site, geçerli anahtarlı komşularını da kilitlerdi.
		if ( strlen( $key ) < 20 ) {
			$this->log_auth_fail();
			throw new HttpError( 'Invalid site key', 403 );
		}
		$hash = hash( 'sha256', $key );
		foreach ( $this->config['sites'] as $h => $conf ) {
			if ( hash_equals( strtolower( (string) $h ), $hash ) ) {
				$site = array(
					'hash'     => $hash,
					'name'     => (string) ( $conf['name'] ?? 'Site' ),
					'packages' => $conf['packages'] ?? array(),
					'repos'    => (array) ( $conf['repos'] ?? array() ),
					'channel'  => ( $conf['channel'] ?? 'stable' ) === 'beta' ? 'beta' : 'stable',
					'pending'  => ! empty( $conf['pending'] ),
				);
				// Pasif anahtar: site tanınır ama yalnız public paketleri görür.
				if ( isset( $conf['active'] ) && ! $conf['active'] ) {
					if ( ! empty( $this->config['public_off'] ) ) {
						// Pasif anahtar anahtarsız sayılır; anahtarsız dağıtım kapalıyken hiçbir şey almaz.
						throw new HttpError( 'Site key disabled', 403, 'key_disabled' );
					}
					$site['anon']     = true;
					$site['disabled'] = true;
					$site['packages'] = array();
					$site['repos']    = array();
				}
				return $site;
			}
		}
		$this->log_auth_fail();
		throw new HttpError( 'Invalid site key', 403 );
	}

	/**
	 * Anahtarın private pakete izni: "*" tüm private depolar; yoksa depo bütünüyle
	 * (repos, sonradan eklenen paketler dahil) ya da tek tek seçilen paket (packages).
	 */
	public function site_allows( array $site, array $release ): bool {
		if ( ! empty( $site['anon'] ) ) {
			return false;
		}
		$packages = $site['packages'] ?? array();
		if ( '*' === $packages ) {
			return true;
		}
		$repo = strtolower( (string) ( $release['repo'] ?? '' ) );
		foreach ( (array) ( $site['repos'] ?? array() ) as $r ) {
			if ( '' !== $repo && strtolower( (string) $r ) === $repo ) {
				return true;
			}
		}
		return is_array( $packages ) && in_array( (string) $release['slug'], $packages, true );
	}

	/** Public depodaki paket herkese; private depodaki yalnız izinli anahtara. Panelde kapatılan paket kimseye. */
	public function can_see( array $site, array $release ): bool {
		if ( CatalogMeta::off( $this->config, (string) ( $release['slug'] ?? '' ) ) ) {
			return false;
		}
		return $this->is_public( $release ) || $this->site_allows( $site, $release );
	}

	/* ------------------------------------------------------------------ */
	/* Panelden verilen anahtarın siteye teslimi                           */
	/* ------------------------------------------------------------------ */

	const CLAIM_HOURS = 24;

	/** Yönetici API'sindeki claim_days alanı. Teslim süresi CLAIM_HOURS'tur. */
	const CLAIM_DAYS = 1;

	/**
	 * Teslim bekleyen anahtar, sunucunun gizli değeri ve kurulum kimliği özetinden türetilir;
	 * düz anahtar hiçbir yerde saklanmaz. Kurulum kimliğini yalnız site bilir (sunucu özetini tutar).
	 */
	public static function derive_key( string $secret, string $ih, string $nonce ): string {
		return 'flxu_' . substr( hash_hmac( 'sha256', 'claim|' . $ih . '|' . $nonce, $secret ), 0, 48 );
	}

	/**
	 * Kurulum kimliği opak bir belirteçtir: tam 40 küçük onaltılık karakter (istemci 20 bayt üretir).
	 * Uymayan değer yok sayılır. Stats ve bekleyen anahtar bunun sha256 özetini tutar.
	 */
	public static function install_hash( string $install ): string {
		if ( 40 !== strlen( $install ) || ! preg_match( '/^[a-f0-9]{40}$/', $install ) ) {
			return '';
		}
		return hash( 'sha256', $install );
	}

	/** Bellekte bu kurulum özetine verilmiş, süresi dolmamış teslim var mı? */
	private function pending_matches( string $ih ): bool {
		foreach ( (array) $this->config['sites'] as $conf ) {
			if ( ! is_array( $conf ) ) {
				continue;
			}
			$p = is_array( $conf['pending'] ?? null ) ? $conf['pending'] : null;
			if ( ! $p ) {
				continue;
			}
			$pih = (string) ( $p['ih'] ?? '' );
			if ( 64 === strlen( $pih ) && hash_equals( $pih, $ih ) && (int) ( $p['exp'] ?? 0 ) >= time() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bu kurulum kimliğine verilmiş anahtar ('' yoksa). İlk eşleşen istek anahtarı alır;
	 * teslim settings.json kilidi altında silinir. Süresi dolan teslim durur, silinmez.
	 */
	private function assigned_key( string $install ): string {
		$ih     = self::install_hash( $install );
		$secret = (string) ( $this->config['secret'] ?? '' );
		if ( '' === $ih || '' === $secret || ! $this->pending_matches( $ih ) ) {
			return '';
		}
		$key  = '';
		$name = '';
		$hash = '';
		Settings::modify(
			$this->data_dir,
			function ( array $data ) use ( $ih, $secret, &$key, &$name, &$hash ) {
				$sites = is_array( $data['sites'] ?? null ) ? $data['sites'] : array();
				foreach ( $sites as $h => $conf ) {
					if ( ! is_array( $conf ) ) {
						continue;
					}
					$p = is_array( $conf['pending'] ?? null ) ? $conf['pending'] : null;
					if ( ! $p ) {
						continue;
					}
					$pih = (string) ( $p['ih'] ?? '' );
					if ( 64 !== strlen( $pih ) || ! hash_equals( $pih, $ih ) || (int) ( $p['exp'] ?? 0 ) < time() ) {
						continue;
					}
					$candidate = self::derive_key( $secret, $ih, (string) ( $p['n'] ?? '' ) );
					if ( ! hash_equals( strtolower( (string) $h ), hash( 'sha256', $candidate ) ) ) {
						continue;
					}
					unset( $sites[ $h ]['pending'] );
					$sites[ $h ]['claimed'] = gmdate( 'Y-m-d H:i' ) . ' UTC';
					$data['sites']          = $sites;
					$key                    = $candidate;
					$name                   = (string) ( $conf['name'] ?? '' );
					$hash                   = (string) $h;
					return $data;
				}
				return null;
			}
		);
		if ( '' === $key ) {
			return '';
		}
		if ( isset( $this->config['sites'][ $hash ] ) && is_array( $this->config['sites'][ $hash ] ) ) {
			unset( $this->config['sites'][ $hash ]['pending'] );
			$this->config['sites'][ $hash ]['claimed'] = gmdate( 'Y-m-d H:i' ) . ' UTC';
		}
		$this->log( 'key-delivered', $name );
		return $key;
	}

	/** Site anahtarla bağlandı: teslim tamam. Kilit altında okunur; başka bir teslimin silinmesini geri getirmez. */
	private function claimed( string $hash ): void {
		Settings::modify(
			$this->data_dir,
			static function ( array $data ) use ( $hash ) {
				$sites = is_array( $data['sites'] ?? null ) ? $data['sites'] : array();
				if ( ! isset( $sites[ $hash ]['pending'] ) ) {
					return null;
				}
				unset( $sites[ $hash ]['pending'] );
				$sites[ $hash ]['claimed'] = gmdate( 'Y-m-d H:i' ) . ' UTC';
				$data['sites']             = $sites;
				return $data;
			}
		);
	}

	/** @return string[] owner/repo listesi (virgül, boşluk ya da satır ile ayrılmış metin de olur). */
	private static function repo_list( $value ): array {
		$list = is_array( $value ) ? $value : preg_split( '/[\s,]+/', (string) $value );
		$out  = array();
		foreach ( (array) $list as $r ) {
			$r = trim( (string) $r );
			if ( preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r ) ) {
				$out[ strtolower( $r ) ] = $r;
			}
		}
		return array_values( $out );
	}

	/**
	 * Private depodaki ama herkese anahtarsız açık paketler (ör. web sitesinden indirilen flx-setup).
	 *
	 * @return string[] slug listesi
	 */
	public function public_packages(): array {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', (string) ( $this->config['public_packages'] ?? '' ) ) as $s ) {
			$s = strtolower( trim( $s ) );
			if ( preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $s ) ) {
				$out[ $s ] = $s;
			}
		}
		return array_values( $out );
	}

	/** Paket anahtarsız iner mi: public depoda ya da public paket listesinde. */
	public function is_public( array $release ): bool {
		return ! empty( $release['public'] ) || in_array( (string) $release['slug'], $this->public_packages(), true );
	}

	public function public_repos(): array {
		return self::repo_list( $this->config['public_repos'] );
	}

	public function private_repos(): array {
		return array_values( array_diff( self::repo_list( $this->config['repo'] ), $this->public_repos() ) );
	}

	/** Okunacak depolar: önce private (paketler), sonra public. */
	public function repos(): array {
		$out = array();
		foreach ( $this->private_repos() as $r ) {
			$out[] = array( 'repo' => $r, 'public' => false );
		}
		foreach ( $this->public_repos() as $r ) {
			$out[] = array( 'repo' => $r, 'public' => true );
		}
		return $out;
	}

	private function remember_site( array $site, array $body ): void {
		$file = $this->data_dir . '/sites.json';
		$this->with_lock(
			$file,
			function () use ( $file, $site, $body ) {
				$all  = $this->read_json( $file );
				if ( ! Stats::usage_allowed( $body ) ) {
					unset( $body['wp'], $body['php'] );
				}
				$pkgs = array();
				foreach ( (array) ( $body['packages'] ?? array() ) as $slug => $ver ) {
					if ( is_string( $slug ) && preg_match( '/^[a-z0-9-]{1,64}$/', $slug ) && is_scalar( $ver ) ) {
						$pkgs[ $slug ] = clean_text( $ver, 32 );
					}
					if ( count( $pkgs ) >= 200 ) {
						break;
					}
				}
				$all[ $site['hash'] ] = array(
					'name'      => $site['name'],
					'url'       => (string) ( $body['site'] ?? '' ),
					'wp'        => clean_text( $body['wp'] ?? '', 20 ),
					'php'       => clean_text( $body['php'] ?? '', 20 ),
					'packages'  => $pkgs,
					'last_seen' => gmdate( 'Y-m-d H:i' ) . ' UTC',
					'last_seen_ts' => time(),
				);
				$this->write_json( $file, $all );
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* GitHub release'leri                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Son sürümler: slug => release. $channel 'stable' ise pre-release'ler atlanır.
	 */
	public function catalog( string $channel, ?array $site = null, bool $stale_ok = false ): array {
		$out = array();
		foreach ( $stale_ok ? $this->releases_stale_ok() : $this->releases() as $r ) {
			if ( ! $r['asset_id'] || ( $r['prerelease'] && 'beta' !== $channel ) || ( null !== $site && ! $this->can_see( $site, $r ) ) ) {
				continue;
			}
			if ( ! isset( $out[ $r['slug'] ] ) || version_compare( $r['version'], $out[ $r['slug'] ]['version'], '>' ) ) {
				$out[ $r['slug'] ] = $r;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Paket başına indirilebilir sürümler (yeniden eskiye, en çok 20): sürüm geri alma için.
	 */
	public function versions( string $channel, ?array $site = null ): array {
		$out = array();
		foreach ( $this->releases() as $r ) {
			if ( ! $r['asset_id'] || ( $r['prerelease'] && 'beta' !== $channel ) || ( null !== $site && ! $this->can_see( $site, $r ) ) ) {
				continue;
			}
			$out[ $r['slug'] ][] = array(
				'version'  => $r['version'],
				'released' => $r['published_at'],
				'package'  => $this->base_url() . '/v1/download/' . $r['slug'] . '/' . rawurlencode( $r['version'] ) . '.zip',
			);
		}
		foreach ( $out as $slug => $list ) {
			usort(
				$list,
				static function ( $a, $b ) {
					return version_compare( $b['version'], $a['version'] );
				}
			);
			$out[ $slug ] = array_slice( $list, 0, 20 );
		}
		return $out;
	}

	/**
	 * Tüm depoların release'leri (önbellekli). Tag biçimi: <slug>-v<sürüm>.
	 * Süre dolunca tek istek kilidi alıp GitHub'ı okur; diğerleri eski listeyi beklemeden verir.
	 * Liste hiç yoksa diğerleri en çok RELEASE_WAIT saniye o isteği bekler, GitHub'a gitmez.
	 * Okuma bütün depolarda başarısızsa eski liste kalır ve RELEASE_BACKOFF saniye yeniden denenmez.
	 * Webhook ve paneldeki yeniden okuma önbellek dosyasını sildiği için bir sonraki istek yine okur.
	 * Okunamayan tek depo için önbellekteki eski liste kullanılır; diğerleri etkilenmez.
	 */
	public function releases(): array {
		$file  = $this->data_dir . '/releases.json';
		$sig   = md5( json_encode( $this->repos() ) );
		$cache = $this->read_json( $file );
		$ready = $this->release_result( $cache, $sig );
		if ( null !== $ready ) {
			return $ready;
		}
		// Site kontrolü: eldeki liste hemen verilir, GitHub yanıttan sonra okunur.
		if ( $this->defer && ! $this->fresh && $this->releases_usable( $cache ) && (string) ( $cache['sig'] ?? '' ) === $sig ) {
			$this->refresh_due = true;
			return $this->owned( (array) $cache['items'] );
		}

		$lock = $this->open_release_lock();
		if ( ! $lock ) {
			if ( $this->releases_usable( $cache ) ) {
				return $this->owned( (array) $cache['items'] );
			}
			throw new HttpError( 'Release list unavailable', 503 );
		}
		$owned = false;
		try {
			$owned = flock( $lock, LOCK_EX | LOCK_NB );
			if ( ! $owned ) {
				if ( $this->releases_usable( $cache ) ) {
					return $this->owned( (array) $cache['items'] );
				}
				$deadline = microtime( true ) + self::RELEASE_WAIT;
				while ( microtime( true ) < $deadline ) {
					$cache = $this->read_json( $file );
					$ready = $this->release_result( $cache, $sig );
					if ( null !== $ready ) {
						return $ready;
					}
					usleep( 50000 );
					if ( flock( $lock, LOCK_EX | LOCK_NB ) ) {
						$owned = true;
						break;
					}
				}
				if ( ! $owned ) {
					$cache = $this->read_json( $file );
					if ( $this->releases_usable( $cache ) ) {
						return $this->owned( (array) $cache['items'] );
					}
					throw new HttpError( 'Release list unavailable', 503 );
				}
			}
			$cache = $this->read_json( $file );
			$ready = $this->release_result( $cache, $sig );
			if ( null !== $ready ) {
				return $ready;
			}
			return $this->fetch_releases( $file, $cache, $sig );
		} finally {
			if ( $owned ) {
				flock( $lock, LOCK_UN );
			}
			fclose( $lock );
		}
	}

	/**
	 * Panel ve yönetici API'si için: önbellekte liste varsa süresi geçmiş olsa da hemen döner,
	 * GitHub'ı beklemez. Yenileme sayfa açıldıktan sonra ayrı istekle (refresh_releases) yapılır.
	 * Hiç liste yoksa normal releases() gibi okur.
	 */
	public function releases_stale_ok(): array {
		$cache = $this->read_json( $this->data_dir . '/releases.json' );
		if ( $this->releases_usable( $cache ) ) {
			return $this->owned( (array) $cache['items'] );
		}
		return $this->releases();
	}

	/**
	 * Webhook ve "Paketleri yeniden oku": liste silinmez, süresi geçmiş sayılır ve ETag'ler
	 * atılır. Bir sonraki okuma depoları baştan okur; o sırada panel ve diğer istekler eski
	 * listeyi bekletmeden verir.
	 */
	public function expire_releases(): void {
		$file  = $this->data_dir . '/releases.json';
		$cache = $this->read_json( $file );
		if ( ! $this->releases_usable( $cache ) ) {
			@unlink( $file );
			return;
		}
		$cache['at'] = 0;
		unset( $cache['etags'], $cache['full_at'], $cache['fail_until'] );
		$this->write_json( $file, $cache );
	}

	/**
	 * "Şimdi kontrol et" (/v1/check fresh=1): liste $min_age saniyeden eskiyse süresi geçmiş sayılır,
	 * ETag'ler KORUNUR. Bir sonraki okuma her depoda koşullu istek yapar: değişiklik yoksa 304
	 * (GitHub kotasından düşmez), yeni release varsa hemen gelir. $min_age sunucu genelinde alt sınırdır:
	 * kaç site ya da kaç kez sorarsa sorsun GitHub'a en çok $min_age saniyede bir gidilir.
	 */
	public function revalidate_releases( int $min_age = 15 ): void {
		$file  = $this->data_dir . '/releases.json';
		$cache = $this->read_json( $file );
		$sig   = md5( json_encode( $this->repos() ) );
		if ( ! $this->releases_usable( $cache ) || (string) ( $cache['sig'] ?? '' ) !== $sig || $this->releases_backing_off( $cache, $sig ) ) {
			return;
		}
		if ( (int) ( $cache['at'] ?? 0 ) <= 0 || time() - (int) $cache['at'] < max( 1, $min_age ) ) {
			return;
		}
		$cache['at'] = 0;
		$this->write_json( $file, $cache );
	}

	/** Listeyi süresi geçmiş sayar (ETag'ler kalır); bir sonraki okuma baştan okuması gelen depoları baştan okur. */
	private function mark_releases_stale(): void {
		$file  = $this->data_dir . '/releases.json';
		$cache = $this->read_json( $file );
		if ( $this->releases_usable( $cache ) && (int) ( $cache['at'] ?? 0 ) > 0 ) {
			$cache['at'] = 0;
			$this->write_json( $file, $cache );
		}
	}

	/** Önbellekteki release listesinin süresi geçti mi (ya da depo listesi değişti mi). */
	public function releases_stale(): bool {
		$cache = $this->read_json( $this->data_dir . '/releases.json' );
		$sig   = md5( json_encode( $this->repos() ) );
		return ! $this->releases_fresh( $cache, $sig ) && ! $this->releases_backing_off( $cache, $sig );
	}

	/** Taze liste ya da backoff içindeki eski liste. Yenilemek gerekiyorsa null. */
	private function release_result( array $cache, string $sig ): ?array {
		if ( $this->releases_fresh( $cache, $sig ) ) {
			return $this->owned( (array) $cache['items'] );
		}
		if ( $this->releases_backing_off( $cache, $sig ) ) {
			if ( $this->releases_usable( $cache ) ) {
				return $this->owned( (array) $cache['items'] );
			}
			throw new HttpError( 'Release list unavailable', 502 );
		}
		return null;
	}

	private function releases_fresh( array $cache, string $sig ): bool {
		return isset( $cache['at'], $cache['items'] ) && is_array( $cache['items'] ) && (string) ( $cache['sig'] ?? '' ) === $sig && (int) $cache['at'] > 0 && time() - (int) $cache['at'] < (int) $this->config['cache_ttl'];
	}

	private function releases_usable( array $cache ): bool {
		return isset( $cache['items'] ) && is_array( $cache['items'] ) && count( $cache['items'] ) > 0;
	}

	private function releases_backing_off( array $cache, string $sig ): bool {
		return (string) ( $cache['sig'] ?? '' ) === $sig && (int) ( $cache['fail_until'] ?? 0 ) > time();
	}

	/** @return resource|false */
	private function open_release_lock() {
		if ( ! is_dir( $this->data_dir ) && ! @mkdir( $this->data_dir, 0750, true ) && ! is_dir( $this->data_dir ) ) {
			return false;
		}
		return @fopen( $this->data_dir . '/releases.json.lock', 'c' );
	}

	private function fetch_releases( string $file, array $cache, string $sig ): array {
		$items  = array();
		$errors = array();
		$repos  = $this->repos();
		$etags  = array();
		$fulls  = array();
		$o_etag = (array) ( $cache['etags'] ?? array() );
		$o_full = (array) ( $cache['full_at'] ?? array() );
		$until  = microtime( true ) + self::FOREGROUND_BUDGET;
		foreach ( $repos as $src ) {
			// Yanıttan önceki okuma süre sınırını aştı: kalan depolar önbellekten, yanıttan sonra okunur.
			if ( $this->defer && microtime( true ) > $until ) {
				$this->full_due = true;
				foreach ( (array) ( $cache['items'] ?? array() ) as $o ) {
					if ( ( $o['repo'] ?? '' ) === $src['repo'] ) {
						$items[] = $o;
					}
				}
				if ( isset( $o_etag[ $src['repo'] ] ) ) {
					$etags[ $src['repo'] ] = $o_etag[ $src['repo'] ];
					$fulls[ $src['repo'] ] = (int) ( $o_full[ $src['repo'] ] ?? 0 );
				}
				continue;
			}
			try {
				$got  = array();
				$repo = $src['repo'];
				// İlk sayfa değişmediyse (304, GitHub kotasından düşmez) depo önbellekten gelir;
				// yeni release her zaman ilk sayfayı değiştirir. Saatte bir yine baştan okunur.
				$etag = (string) ( $o_etag[ $repo ] ?? '' );
				$old  = array();
				foreach ( (array) ( $cache['items'] ?? array() ) as $o ) {
					if ( ( $o['repo'] ?? '' ) === $repo ) {
						$old[] = $o;
					}
				}
				$full_at = (int) ( $o_full[ $repo ] ?? 0 );
				$full    = '' === $etag || ! $old || time() - $full_at >= self::RELEASE_FULL_TTL;
				// Baştan okuma (büyük depoda 10 sayfa) site yanıtını bekletmez: yanıttan sonraya kalır.
				if ( $full && $old && $this->defer ) {
					$full           = false;
					$this->full_due = true;
				}
				if ( $full ) {
					$etag = '';
				}
				// Artımlı okuma: yeni release'ler ilk sayfalardadır; bilinen bir release görülünce durulur.
				$known = array();
				if ( ! $full ) {
					foreach ( $old as $o ) {
						$known[ (string) ( $o['tag'] ?? '' ) ] = true;
					}
				}
				$seen    = array();
				$partial = false;
				$timeout = $this->defer ? self::FOREGROUND_TIMEOUT : 30;
				for ( $page = 1; $page <= 10; $page++ ) {
					$path = '/repos/' . $repo . '/releases?per_page=100&page=' . $page;
					if ( 1 === $page ) {
						$res = $this->github_etag( $path, $etag, ! $src['public'], $timeout );
						if ( 304 === $res['code'] ) {
							$got            = $old;
							$etags[ $repo ] = $etag;
							$fulls[ $repo ] = $full_at;
							break;
						}
						$etags[ $repo ] = $res['etag'];
						$fulls[ $repo ] = $full ? time() : $full_at;
						$list           = json_decode( $res['body'], true );
					} else {
						$list = json_decode( $this->github( $path, 'application/vnd.github+json', null, ! $src['public'], 0, $timeout ), true );
					}
					if ( ! is_array( $list ) || ! $list ) {
						break;
					}
					$hit = false;
					foreach ( $list as $rel ) {
						$tag = is_array( $rel ) ? (string) ( $rel['tag_name'] ?? '' ) : '';
						if ( '' !== $tag ) {
							$seen[ $tag ] = true;
							if ( isset( $known[ $tag ] ) ) {
								$hit = true;
							}
						}
						$parsed = is_array( $rel ) ? $this->parse_release( $rel ) : null;
						if ( $parsed ) {
							$got[] = $parsed + array(
								'repo'   => $src['repo'],
								'public' => $src['public'],
							);
						}
					}
					if ( count( $list ) < 100 ) {
						break;
					}
					if ( $hit ) {
						$partial = true;
						break;
					}
				}
				if ( $partial ) {
					// Okunmayan eski sayfalar önbellekten; silinen eski release'ler saatlik baştan okumada düşer.
					foreach ( $old as $o ) {
						if ( ! isset( $seen[ (string) ( $o['tag'] ?? '' ) ] ) ) {
							$got[] = $o;
						}
					}
				}
				$items = array_merge( $items, $got );
			} catch ( \Throwable $e ) {
				// GitHub'a ulaşılamazsa bu deponun eski önbelleğiyle devam et.
				unset( $etags[ $src['repo'] ], $fulls[ $src['repo'] ] );
				error_log( '[flx-update] releases ' . $src['repo'] . ': ' . $e->getMessage() );
				$errors[ $src['repo'] ] = $e->getMessage();
				foreach ( (array) ( $cache['items'] ?? array() ) as $old ) {
					if ( ( $old['repo'] ?? '' ) === $src['repo'] ) {
						$items[] = $old;
					}
				}
			}
		}
		if ( $repos && count( $errors ) === count( $repos ) ) {
			if ( $this->releases_usable( $cache ) ) {
				$cache['fail_until'] = time() + self::RELEASE_BACKOFF;
				$cache['errors']     = $errors;
				$this->write_json( $file, $cache );
				return $this->owned( (array) $cache['items'] );
			}
			$this->write_json(
				$file,
				array(
					'at'         => 0,
					'sig'        => $sig,
					'items'      => array(),
					'errors'     => $errors,
					'fail_until' => time() + self::RELEASE_BACKOFF,
				)
			);
			throw new HttpError( 'Release list unavailable', 502 );
		}

		$this->write_json( $file, array( 'at' => time(), 'sig' => $sig, 'items' => $items, 'errors' => $errors, 'etags' => array_filter( $etags ), 'full_at' => $fulls ) );
		if ( ! $errors ) {
			$this->learn_owners( $items );
		}
		return $this->owned( $items );
	}

	/* ------------------------------------------------------------------ */
	/* Paket sahipliği: bir paketi yalnız sahibi depo dağıtır              */
	/* ------------------------------------------------------------------ */

	/**
	 * Her paketin sahibi depo. Kayıtlı sahip (data/owners.json) kaynak depolar arasındaysa odur:
	 * başka bir depo aynı slug'ı hangi sürümle yayınlarsa yayınlasın dağıtılmaz. Kayıt yoksa paketi
	 * yayınlayan depolardan önce private olan, sonra ilk yayınlayan seçilir (ilk kurulumda bugünkü
	 * "private depo public kopyayı gizler" davranışı korunur). Sahip yalnız panelden değişir.
	 *
	 * @param array[]       $items  releases() ham öğeleri
	 * @param array         $owners slug => { repo, at, by }
	 * @param string[]|null $repos  Kaynak depolar; verilirse listede olmayan depoya ait kayıt yok sayılır.
	 * @return array<string,string> slug => owner/repo
	 */
	public static function resolve_owners( array $items, array $owners, ?array $repos = null ): array {
		$known = null;
		if ( null !== $repos ) {
			$known = array();
			foreach ( $repos as $r ) {
				$known[ strtolower( (string) $r ) ] = true;
			}
		}
		$out  = array();
		$cand = array();
		foreach ( $items as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['slug'] ) || '' === (string) ( $r['repo'] ?? '' ) ) {
				continue;
			}
			$slug = (string) $r['slug'];
			$repo = (string) $r['repo'];
			$key  = strtolower( $repo );
			$at   = (string) ( $r['published_at'] ?? '' );
			if ( ! isset( $cand[ $slug ][ $key ] ) ) {
				$cand[ $slug ][ $key ] = array( 'repo' => $repo, 'public' => ! empty( $r['public'] ), 'first' => $at );
			} elseif ( '' !== $at && ( '' === $cand[ $slug ][ $key ]['first'] || strcmp( $at, $cand[ $slug ][ $key ]['first'] ) < 0 ) ) {
				$cand[ $slug ][ $key ]['first'] = $at;
			}
		}
		foreach ( $owners as $slug => $o ) {
			$repo = is_array( $o ) ? (string) ( $o['repo'] ?? '' ) : '';
			if ( '' !== $repo && ( null === $known || isset( $known[ strtolower( $repo ) ] ) ) ) {
				$out[ (string) $slug ] = $repo;
			}
		}
		foreach ( $cand as $slug => $list ) {
			if ( isset( $out[ $slug ] ) ) {
				continue;
			}
			$best = null;
			foreach ( $list as $c ) {
				if ( null === $best ) {
					$best = $c;
					continue;
				}
				if ( $c['public'] !== $best['public'] ) {
					$best = $c['public'] ? $best : $c;
					continue;
				}
				if ( '' !== $c['first'] && ( '' === $best['first'] || strcmp( $c['first'], $best['first'] ) < 0 ) ) {
					$best = $c;
				}
			}
			$out[ (string) $slug ] = $best['repo'];
		}
		return $out;
	}

	/**
	 * Yalnız sahibi depodan gelen release'ler. Sahibi olmayan deponun aynı slug'la çıkardığı sürüm
	 * (public ya da private) listeye girmez: kontrol, indirme, imza ve tanıtım onu görmez.
	 *
	 * @param array[]              $items releases() ham öğeleri
	 * @param array<string,string> $map   resolve_owners() çıktısı
	 * @return array[]
	 */
	public static function owned_only( array $items, array $map ): array {
		return array_values(
			array_filter(
				$items,
				static function ( $r ) use ( $map ) {
					if ( ! is_array( $r ) || ! isset( $r['slug'] ) ) {
						return true;
					}
					$owner = (string) ( $map[ (string) $r['slug'] ] ?? '' );
					return '' === $owner || strtolower( $owner ) === strtolower( (string) ( $r['repo'] ?? '' ) );
				}
			)
		);
	}

	/** Kaynak depoların adları (private + public). */
	private function repo_names(): array {
		$out = array();
		foreach ( $this->repos() as $src ) {
			$out[] = $src['repo'];
		}
		return $out;
	}

	private function owners_file(): string {
		return $this->data_dir . '/owners.json';
	}

	/** Kayıtlı paket sahipleri: slug => { repo, at, by: auto|panel }. */
	public function owners(): array {
		if ( null === $this->owners ) {
			$data         = $this->read_json( $this->owners_file() );
			$this->owners = is_array( $data['owners'] ?? null ) ? $data['owners'] : array();
		}
		return $this->owners;
	}

	private function owned( array $items ): array {
		// Eski listede deponun o günkü görünürlüğü yazar. Panelde private yapılan ya da çıkarılan depo, liste
		// yenilenene kadar anahtarsız dağıtılmasın: geçerli olan şimdiki ayardır.
		$now = array();
		foreach ( $this->repos() as $src ) {
			$now[ strtolower( $src['repo'] ) ] = $src['public'];
		}
		foreach ( $items as $i => $r ) {
			$repo = strtolower( (string) ( $r['repo'] ?? '' ) );
			if ( ! isset( $now[ $repo ] ) ) {
				unset( $items[ $i ] );
				continue;
			}
			$items[ $i ]['public'] = $now[ $repo ];
		}
		$items = array_values( $items );
		return self::owned_only( $items, self::resolve_owners( $items, $this->owners(), $this->repo_names() ) );
	}

	/**
	 * Depolar eksiksiz okunduktan sonra: sahibi olmayan paketlerin sahibi kaydedilir, sahibi
	 * olmayan depodan gelen sürümler erişim günlüğüne bir kez "owner-block" olarak yazılır.
	 * Bir depo okunamadıysa çağrılmaz: geçici bir hata yüzünden paket yanlış depoya yazılmaz.
	 */
	private function learn_owners( array $items ): void {
		$file = $this->owners_file();
		$this->with_lock(
			$file,
			function () use ( $file, $items ) {
				$data    = $this->read_json( $file );
				$owners  = is_array( $data['owners'] ?? null ) ? $data['owners'] : array();
				$seen    = is_array( $data['blocked'] ?? null ) ? $data['blocked'] : array();
				$map     = self::resolve_owners( $items, $owners, $this->repo_names() );
				$changed = false;
				foreach ( $map as $slug => $repo ) {
					if ( ! isset( $owners[ $slug ]['repo'] ) || strtolower( (string) $owners[ $slug ]['repo'] ) !== strtolower( $repo ) ) {
						$owners[ $slug ] = array( 'repo' => $repo, 'at' => time(), 'by' => 'auto' );
						$changed         = true;
					}
				}
				$blocked = array();
				foreach ( self::blocked_releases( $items, $map ) as $b ) {
					$key             = $b['slug'] . '|' . strtolower( $b['repo'] );
					$blocked[ $key ] = (int) ( $seen[ $key ] ?? time() );
					if ( ! isset( $seen[ $key ] ) ) {
						$this->log( 'owner-block', $b['slug'] . ' ' . $b['version'] . ' ' . $b['repo'] . ' (owner ' . $b['owner'] . ')' );
					}
				}
				ksort( $blocked );
				ksort( $seen );
				if ( $changed || $blocked !== $seen ) {
					$this->write_json( $file, array( 'owners' => $owners, 'blocked' => $blocked ) );
				}
				$this->owners = $owners;
			}
		);
	}

	/**
	 * Sahibi olmayan depodan gelen paketler: slug + depo başına en yüksek sürüm.
	 *
	 * @param array[]              $items releases() ham öğeleri
	 * @param array<string,string> $map   resolve_owners() çıktısı
	 * @return array[] { slug, repo, owner, version, public, published_at }
	 */
	public static function blocked_releases( array $items, array $map ): array {
		$out = array();
		foreach ( $items as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['slug'] ) ) {
				continue;
			}
			$slug  = (string) $r['slug'];
			$repo  = (string) ( $r['repo'] ?? '' );
			$owner = (string) ( $map[ $slug ] ?? '' );
			if ( '' === $owner || '' === $repo || strtolower( $owner ) === strtolower( $repo ) ) {
				continue;
			}
			$key = $slug . '|' . strtolower( $repo );
			$ver = (string) ( $r['version'] ?? '' );
			if ( ! isset( $out[ $key ] ) || version_compare( $ver, $out[ $key ]['version'], '>' ) ) {
				$out[ $key ] = array(
					'slug'         => $slug,
					'repo'         => $repo,
					'owner'        => $owner,
					'version'      => $ver,
					'public'       => ! empty( $r['public'] ),
					'published_at' => (string) ( $r['published_at'] ?? '' ),
				);
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/** Paneldeki uyarı: önbellekteki listede sahibi olmayan depodan gelen paketler. GitHub'a gitmez. */
	public function owner_conflicts(): array {
		$items = (array) ( $this->read_json( $this->data_dir . '/releases.json' )['items'] ?? array() );
		return self::blocked_releases( $items, self::resolve_owners( $items, $this->owners(), $this->repo_names() ) );
	}

	/**
	 * Paketin sahibini elle değiştirir (paket başka depoya taşındığında). Depo kaynak listesinde olmalı.
	 */
	public function set_owner( string $slug, string $repo ): bool {
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $slug ) ) {
			return false;
		}
		$match = '';
		foreach ( $this->repo_names() as $r ) {
			if ( strtolower( $r ) === strtolower( $repo ) ) {
				$match = $r;
			}
		}
		if ( '' === $match ) {
			return false;
		}
		$file = $this->owners_file();
		$this->with_lock(
			$file,
			function () use ( $file, $slug, $match ) {
				$data                    = $this->read_json( $file );
				$data['owners']          = is_array( $data['owners'] ?? null ) ? $data['owners'] : array();
				$data['owners'][ $slug ] = array( 'repo' => $match, 'at' => time(), 'by' => 'panel' );
				$data['blocked']         = is_array( $data['blocked'] ?? null ) ? $data['blocked'] : array();
				$this->write_json( $file, $data );
				$this->owners = $data['owners'];
			}
		);
		$this->log( 'owner', $slug . ' ' . $match );
		return true;
	}

	/** Son okumada hata veren depolar: repo => hata. */
	public function repo_errors(): array {
		return (array) ( $this->read_json( $this->data_dir . '/releases.json' )['errors'] ?? array() );
	}

	/** @param mixed $v true, 1, "yes", "evet", "true". */
	private static function truthy( $v ): bool {
		return true === $v || 1 === $v || in_array( strtolower( trim( (string) $v ) ), array( '1', 'true', 'yes', 'evet' ), true );
	}

	/** @param mixed $list Dizi ya da virgüllü metin. */
	private static function plugin_slugs( $list ): array {
		if ( is_string( $list ) ) {
			$list = explode( ',', $list );
		}
		$out = array();
		foreach ( (array) $list as $s ) {
			$s = strtolower( trim( (string) $s ) );
			if ( preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $s ) ) {
				$out[] = $s;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function parse_release( array $rel ): ?array {
		if ( ! empty( $rel['draft'] ) ) {
			return null;
		}
		if ( ! preg_match( '/^([a-z0-9][a-z0-9-]*)-v([0-9][0-9A-Za-z.+-]*)$/', (string) ( $rel['tag_name'] ?? '' ), $m ) ) {
			return null;
		}
		$slug    = $m[1];
		$version = $m[2];
		$body    = (string) ( $rel['body'] ?? '' );
		$meta    = array();
		if ( preg_match( '/<!--\s*flx-meta\s+(\{.*?\})\s*-->/s', $body, $mm ) ) {
			$meta = json_decode( $mm[1], true ) ?: array();
			$body = trim( str_replace( $mm[0], '', $body ) );
		}

		$asset = null;
		$sig   = null;
		foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
			if ( ( $a['name'] ?? '' ) === $slug . '.zip' ) {
				$asset = $a;
			} elseif ( ( $a['name'] ?? '' ) === $slug . '.zip.sig' ) {
				$sig = $a;
			}
		}

		return array(
			'slug'           => $slug,
			'version'        => $version,
			'tag'            => (string) $rel['tag_name'],
			'type'           => ( $meta['type'] ?? 'plugin' ) === 'theme' ? 'theme' : 'plugin',
			'name'           => (string) ( $meta['name'] ?? $slug ),
			'requires'       => (string) ( $meta['requires'] ?? '' ),
			'tested'         => (string) ( $meta['tested'] ?? '' ),
			'requires_php'   => (string) ( $meta['requires_php'] ?? '' ),
			// "Requires Plugins:" başlığındaki eklenti slug'ları (ör. ["woocommerce"]).
			'requires_plugins' => self::plugin_slugs( $meta['requires_plugins'] ?? array() ),
			// Kurulum sihirbazındaki yeri (eklenti başlığı Flux Category / Flux Order / Flux Recommended).
			'meta_category'  => CatalogMeta::key( (string) ( $meta['category'] ?? '' ) ),
			'meta_order'     => isset( $meta['order'] ) && is_numeric( $meta['order'] ) ? max( 0, min( 9999, (int) $meta['order'] ) ) : null,
			'meta_rec'       => self::truthy( $meta['rec'] ?? false ),
			'prerelease'     => ! empty( $rel['prerelease'] ),
			'published_at'   => (string) ( $rel['published_at'] ?? '' ),
			'asset_id'       => $asset ? (int) $asset['id'] : 0,
			'size'           => $asset ? (int) $asset['size'] : 0,
			'sig_asset_id'   => $sig ? (int) $sig['id'] : 0,
			'digest'         => $asset && preg_match( '/^sha256:([a-f0-9]{64})$/D', (string) ( $asset['digest'] ?? '' ), $dm ) ? $dm[1] : '',
			'changelog_html' => self::markdown( $body ),
		);
	}

	/**
	 * GitHub API isteği. $sink verilirse gövde dosyaya yazılır.
	 * Asset indirmesinde GitHub başka bir host'a yönlendirir; curl Authorization
	 * başlığını başka host'a taşımaz (doğru davranış).
	 */
	private function github( string $path, string $accept = 'application/vnd.github+json', $sink = null, bool $need_token = true, int $max_bytes = 0, int $timeout = 30 ): string {
		$token = (string) $this->config['github_token'];
		if ( '' === $token && $need_token ) {
			throw new \RuntimeException( 'github_token is empty' );
		}
		$headers = array(
			'Accept: ' . $accept,
			'X-GitHub-Api-Version: 2022-11-28',
			'User-Agent: flx-update-server/' . VERSION,
		);
		if ( '' !== $token ) {
			$headers[] = 'Authorization: Bearer ' . $token;
		}
		$ch = curl_init( rtrim( $this->config['github_api'], '/' ) . $path );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_REDIR_PROTOCOLS => $this->github_protocols(),
				CURLOPT_MAXREDIRS      => 5,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT        => $sink ? 300 : $timeout,
				CURLOPT_FAILONERROR    => false,
			)
		);
		if ( $sink ) {
			curl_setopt( $ch, CURLOPT_FILE, $sink );
		} else {
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		}
		$buffer = '';
		if ( ! $sink && $max_bytes > 0 ) {
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, false );
			curl_setopt( $ch, CURLOPT_WRITEFUNCTION, static function ( $handle, string $chunk ) use ( &$buffer, $max_bytes ): int { if ( strlen( $buffer ) + strlen( $chunk ) > $max_bytes ) { return 0; } $buffer .= $chunk; return strlen( $chunk ); } );
		}
		$res  = curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$err  = curl_error( $ch );
		curl_close( $ch );
		if ( false === $res ) {
			throw new \RuntimeException( 'GitHub request failed: ' . $err );
		}
		if ( $code >= 400 ) {
			throw new \RuntimeException( 'GitHub HTTP ' . $code . ' for ' . $path );
		}
		return $sink ? '' : ( $max_bytes > 0 ? $buffer : (string) $res );
	}

	/**
	 * Koşullu GET: If-None-Match ile. 304'te gövde boş döner.
	 *
	 * @return array{code:int,body:string,etag:string}
	 */
	private function github_etag( string $path, string $etag, bool $need_token = true, int $timeout = 30 ): array {
		$token = (string) $this->config['github_token'];
		if ( '' === $token && $need_token ) {
			throw new \RuntimeException( 'github_token is empty' );
		}
		$headers = array(
			'Accept: application/vnd.github+json',
			'X-GitHub-Api-Version: 2022-11-28',
			'User-Agent: flx-update-server/' . VERSION,
		);
		if ( '' !== $token ) {
			$headers[] = 'Authorization: Bearer ' . $token;
		}
		if ( '' !== $etag ) {
			$headers[] = 'If-None-Match: ' . $etag;
		}
		$got = '';
		$ch  = curl_init( rtrim( $this->config['github_api'], '/' ) . $path );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_REDIR_PROTOCOLS => $this->github_protocols(),
				CURLOPT_MAXREDIRS      => 5,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_FAILONERROR    => false,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( &$got ): int {
					if ( 0 === stripos( $line, 'etag:' ) ) {
						$got = trim( substr( $line, 5 ) );
					}
					return strlen( $line );
				},
			)
		);
		$res  = curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$err  = curl_error( $ch );
		curl_close( $ch );
		if ( false === $res ) {
			throw new \RuntimeException( 'GitHub request failed: ' . $err );
		}
		if ( $code >= 400 ) {
			throw new \RuntimeException( 'GitHub HTTP ' . $code . ' for ' . $path );
		}
		return array( 'code' => $code, 'body' => 304 === $code ? '' : (string) $res, 'etag' => 304 === $code ? $etag : $got );
	}

	/** Token taşıyan istek düz http'ye yönlendirilmez (testteki yerel http sunucusu hariç). */
	private function github_protocols(): int {
		return 0 === stripos( (string) $this->config['github_api'], 'http://' ) ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
	}

	/** Asset indirme adresi: GitHub'ın verdiği yönlendirmeyi izlemeden döner. */
	private function github_redirect( string $path ): string {
		$token = (string) $this->config['github_token'];
		if ( '' === $token ) {
			throw new \RuntimeException( 'github_token is empty' );
		}
		$ch = curl_init( rtrim( $this->config['github_api'], '/' ) . $path );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_HTTPHEADER     => array(
					'Accept: application/octet-stream',
					'Authorization: Bearer ' . $token,
					'X-GitHub-Api-Version: 2022-11-28',
					'User-Agent: flx-update-server/' . VERSION,
				),
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_NOBODY         => false,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT        => 30,
			)
		);
		curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$loc  = (string) curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
		curl_close( $ch );
		if ( $code < 300 || $code >= 400 || 0 !== strpos( $loc, 'https://' ) ) {
			throw new HttpError( 'Download unavailable', 502 );
		}
		return $loc;
	}

	/* ------------------------------------------------------------------ */
	/* Yardımcılar                                                         */
	/* ------------------------------------------------------------------ */

	/** Release notu için küçük, güvenli markdown (başlık, liste, kalın, kod, link). */
	public static function markdown( string $md ): string {
		$lines = preg_split( '/\r?\n/', trim( $md ) );
		$html  = '';
		$list  = false;
		foreach ( $lines as $line ) {
			$t = trim( $line );
			if ( preg_match( '/^[-*]\s+(.*)$/', $t, $m ) ) {
				if ( ! $list ) {
					$html .= '<ul>';
					$list  = true;
				}
				$html .= '<li>' . self::inline( $m[1] ) . '</li>';
				continue;
			}
			if ( $list ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( '' === $t ) {
				continue;
			}
			if ( preg_match( '/^(#{1,6})\s+(.*)$/', $t, $m ) ) {
				$html .= '<h4>' . self::inline( $m[2] ) . '</h4>';
			} else {
				$html .= '<p>' . self::inline( $t ) . '</p>';
			}
		}
		if ( $list ) {
			$html .= '</ul>';
		}
		return $html;
	}

	private static function inline( string $s ): string {
		$s = htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
		$s = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $s );
		$s = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s );
		$s = preg_replace( '/\[([^\]]+)\]\((https:\/\/[^)\s"]+)\)/', '<a href="$2">$1</a>', $s );
		return $s;
	}

	public function base_url(): string {
		if ( ! empty( $this->config['base_url'] ) ) {
			return rtrim( $this->config['base_url'], '/' );
		}
		$host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
		$host  = preg_replace( '/[^A-Za-z0-9.:-]/', '', (string) $host );
		$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) || ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https';
		return ( $https ? 'https' : 'http' ) . '://' . $host;
	}

	/** $gzip: büyük yanıt (site kontrolü) istemci destekliyorsa sıkıştırılır; web sunucusu sıkıştırmasa da küçük gider. */
	private function json( $data, int $code = 200, bool $gzip = false ): void {
		$out = (string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! headers_sent() ) {
			http_response_code( $code );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			header( 'X-Content-Type-Options: nosniff' );
			if ( $gzip && strlen( $out ) > 4096 && 'cli' !== PHP_SAPI && function_exists( 'gzencode' )
				&& preg_match( '/\bgzip\b(?!\s*;\s*q=0(?:\.0*)?(?:\s|,|$))/i', (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ) )
				&& ! filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN ) ) {
				$small = gzencode( $out, 5 );
				if ( is_string( $small ) ) {
					$out = $small;
					header( 'Content-Encoding: gzip' );
					header( 'Vary: Accept-Encoding' );
				}
			}
		}
		echo $out;
	}

	private function read_json( string $file ): array {
		if ( ! is_file( $file ) ) {
			return array();
		}
		$d = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $d ) ? $d : array();
	}

	private function write_json( string $file, array $data ): void {
		if ( ! is_dir( $this->data_dir ) ) {
			mkdir( $this->data_dir, 0750, true );
		}
		write_json_file( $file, $data );
	}

	private function with_lock( string $file, callable $fn ): void {
		if ( ! is_dir( $this->data_dir ) ) {
			mkdir( $this->data_dir, 0750, true );
		}
		$lock = fopen( $file . '.lock', 'c' );
		flock( $lock, LOCK_EX );
		try {
			$fn();
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	private function log( string $type, string $msg ): void {
		if ( ! is_dir( $this->data_dir ) ) {
			return;
		}
		$line = gmdate( 'c' ) . "\t" . $type . "\t" . str_replace( array( "\n", "\r", "\t" ), ' ', $msg ) . "\n";
		$file = $this->data_dir . '/access.log';
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
		clearstatcache( true, $file );
		if ( (int) @filesize( $file ) > self::LOG_BYTES ) {
			$this->trim_log( $file );
		}
	}

	private function trim_log( string $file ): void {
		$fh = @fopen( $file, 'c+' );
		if ( ! $fh ) {
			return;
		}
		flock( $fh, LOCK_EX );
		if ( (int) fstat( $fh )['size'] > self::LOG_BYTES ) {
			fseek( $fh, -intdiv( self::LOG_BYTES, 2 ), SEEK_END );
			fgets( $fh ); // Yarım kalan satır.
			$tail = (string) stream_get_contents( $fh );
			ftruncate( $fh, 0 );
			rewind( $fh );
			fwrite( $fh, $tail );
		}
		flock( $fh, LOCK_UN );
		fclose( $fh );
	}

	/** Hatalı site anahtarı: en çok 10 saniyede bir yazılır; yoksa yağan istekler yönetici kayıtlarını günlükten iter. */
	private function log_auth_fail(): void {
		$stamp = $this->data_dir . '/.auth-fail';
		clearstatcache( true, $stamp );
		if ( is_file( $stamp ) && time() - (int) filemtime( $stamp ) < 10 ) {
			return;
		}
		@touch( $stamp );
		$this->log( 'auth-fail', $this->request_country() );
	}
}
