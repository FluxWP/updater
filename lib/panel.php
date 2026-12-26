<?php
/**
 * /admin: kurulum, giriş, GitHub ayarı, siteler (anahtar üret/test/sil), paketler.
 *
 * config.php düzenlemeden her şey buradan yapılır. Ayarlar data/settings.json'a yazılır.
 */

namespace FLXUpdate;

final class Panel {

	const COOKIE = 'flxu_admin';
	const TTL    = 43200; // 12 saat

	/** Siteye her zaman açık güncelleyici paketi: Flux Setup (güncelleyiciyi içerir; ayrı Flux Updater paketi artık yok). */
	const UPDATER_SLUGS = array( 'flx-setup' );

	/** ISO 3166-1 alpha-2 ülke kodları (+ XK Kosova), ülke erişimi seçicisi için. */
	const ISO = array(
		'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ', 'BA', 'BB', 'BD', 'BE',
		'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ', 'CA', 'CC', 'CD',
		'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM',
		'DO', 'DZ', 'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GF',
		'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM', 'HN', 'HR', 'HT', 'HU',
		'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP', 'KE', 'KG', 'KH', 'KI', 'KM', 'KN',
		'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME',
		'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA',
		'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM',
		'PN', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW', 'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI',
		'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK',
		'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ', 'UA', 'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI',
		'VN', 'VU', 'WF', 'WS', 'XK', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
	);

	/** @var Server */
	private $server;

	/** @var array */
	private $config;

	/** @var string */
	private $data_dir;

	/** @var string */
	private $notice = '';

	/** @var string */
	private $notice_type = 'ok';

	/** @var array|null Yönetici API'si: yönlendirme ve sayfa yerine sonuç burada toplanır. */
	private $api = null;

	/** API'den çağrılamayan işlemler (oturum, dosya yükleme, yönetici anahtarı üretme). */
	const API_DENY = array( 'setup', 'login', 'logout', 'login_2fa', 'totp_start', 'totp_enable', 'totp_disable', 'totp_recovery', 'geo_upload', 'gen_manager_key', 'gen_ota_key' );

	public function __construct( Server $server, array $config ) {
		$this->server   = $server;
		$this->config   = $config;
		$this->data_dir = rtrim( (string) $config['data_dir'], '/' );
	}

	/**
	 * Paneldeki bir işlemi yönetici API'sinden çalıştırır (AdminApi). Form alanları $params'tan gelir;
	 * paneldeki her işlem (yeni eklenenler dahil) böylece yönetici API'siyle başka bir panelden de yapılır.
	 *
	 * @return array{ok:bool,code:string,message:string,data:array}
	 */
	public function api_action( string $action, array $params, string $actor ): array {
		if ( in_array( $action, self::API_DENY, true ) || ! preg_match( '/^[a-z_]{2,40}$/', $action ) ) {
			throw new HttpError( 'This action is not available over the API', 400, 'action_denied' );
		}
		$post      = $_POST;
		$get       = $_GET;
		$_POST     = $params;
		$_GET      = array();
		$this->api = array( 'actor' => $actor, 'msg' => '', 'extra' => array(), 'args' => array(), 'unknown' => false );
		try {
			$this->dispatch( $action );
			$r = $this->api;
		} finally {
			$this->api = null;
			$_POST     = $post;
			$_GET      = $get;
		}
		if ( $r['unknown'] ) {
			throw new HttpError( 'Unknown action', 400, 'unknown_action' );
		}
		$err  = 'err' === $this->notice_type && '' !== $this->notice;
		$msgs = $this->messages( $r['extra'] );
		$text = $err ? $this->notice : ( isset( $msgs[ $r['msg'] ] ) ? $msgs[ $r['msg'] ][0] : $this->notice );
		if ( isset( $msgs[ $r['msg'] ] ) && 'err' === $msgs[ $r['msg'] ][1] ) {
			$err = true;
		}
		if ( '' === $text && ! empty( $r['args']['issued'] ) ) {
			$text = __( 'Anahtar verildi: site bir sonraki güncelleme kontrolünde kendiliğinden alır. Şimdi erişimini seçin.' );
		} elseif ( '' === $text && ! empty( $r['args']['new_key'] ) ) {
			$text = __( 'Site anahtarı üretildi. Bir daha gösterilmez; şimdi kopyalayın.' );
		}
		$this->notice = '';
		return array(
			'ok'      => ! $err,
			'code'    => '' !== $r['msg'] ? $r['msg'] : ( $err ? 'error' : 'done' ),
			'message' => (string) $text,
			'data'    => $r['args'],
		);
	}

	/* ------------------------------------------------------------------ */
	/* Giriş noktası                                                       */
	/* ------------------------------------------------------------------ */

	public function handle( string $method ): void {
		header( 'Cache-Control: no-store' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );

		if ( 'GET' === $method && isset( $_GET['lang'] ) ) {
			I18n::set( (string) $_GET['lang'] );
			$this->redirect();
			return;
		}
		if ( 'POST' === $method && isset( $_POST['lang'] ) ) {
			I18n::set( (string) $_POST['lang'] );
		}

		$action = 'POST' === $method ? (string) ( $_POST['action'] ?? '' ) : '';

		if ( ! $this->has_admin() ) {
			$this->setup_token();
			if ( 'setup' === $action ) {
				$this->do_setup();
				return;
			}
			$this->page( __( 'Kurulum' ), array( $this, 'view_setup' ) );
			return;
		}

		$user = $this->current_user();
		if ( '' === $user ) {
			if ( 'login' === $action ) {
				$this->do_login();
				return;
			}
			if ( 'login_2fa' === $action ) {
				$this->do_login_2fa();
				return;
			}
			$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
			return;
		}

		if ( 'GET' === $method && 'repos' === ( $_GET['ajax'] ?? '' ) ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo json_encode( $this->server->github_repos( ! empty( $_GET['fresh'] ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			return;
		}

		if ( 'GET' === $method && 'previews' === ( $_GET['ajax'] ?? '' ) ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			echo $this->preview_rows( $this->server->sync_preview_sources() );
			return;
		}

		if ( 'GET' === $method && 'releases' === ( $_GET['ajax'] ?? '' ) ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			ignore_user_abort( true );
			$ok = true;
			try {
				$this->server->releases();
			} catch ( \Throwable $ex ) {
				$ok = false;
			}
			echo json_encode( array( 'ok' => $ok ) );
			return;
		}

		if ( 'GET' === $method && 'resources' === ( $_GET['ajax'] ?? '' ) ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			$this->view_resources_body();
			return;
		}

		if ( '' !== $action ) {
			if ( ! hash_equals( $this->csrf(), (string) ( $_POST['csrf'] ?? '' ) ) ) {
				$this->notice( __( 'Oturum süresi doldu, tekrar deneyin.' ), 'err' );
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
				return;
			}
			$this->dispatch( $action );
			return;
		}

		$msgs = $this->messages( $_GET );
		$m = (string) ( $_GET['m'] ?? '' );
		if ( isset( $msgs[ $m ] ) ) {
			$this->notice( $msgs[ $m ][0], $msgs[ $m ][1] );
		}
		$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
	}

	/** Yönlendirme kodlarının metinleri (panel ve API). */
	private function messages( array $q ): array {
		return array(
			'github'        => array( __( 'GitHub ayarları kaydedildi.' ), 'ok' ),
			'deleted'       => array( __( 'Site silindi. O sitenin anahtarı artık çalışmaz.' ), 'ok' ),
			'forgotten'     => array( _f( '%d kayıt bağlanan siteler listesinden silindi.', (int) ( $q['n'] ?? 0 ) ), 'ok' ),
			'updated'       => array( __( 'Site güncellendi.' ), 'ok' ),
			'on'            => array( __( 'Anahtar aktif: site izinli private paketleri yeniden alır.' ), 'ok' ),
			'off'           => array( __( 'Anahtar pasif: site yalnız public paketleri görür.' ), 'ok' ),
			'noclient'      => array( __( 'Bu siteye anahtar verilemedi: kayıt yok ya da sitede Flux Setup (veya Flux Updater 1.7.0+) yok.' ), 'err' ),
			'flushed'       => array( __( 'Paket listesi GitHub\'dan yeniden okundu.' ), 'ok' ),
			'pw'            => array( __( 'Parola değiştirildi.' ), 'ok' ),
			'totp_off'      => array( __( 'İki adımlı doğrulama kapatıldı.' ), 'ok' ),
			'webhook'       => array( __( 'Webhook secret üretildi. GitHub\'a eklemeyi unutmayın.' ), 'ok' ),
			'webhook_saved' => array( __( 'Webhook secret kaydedildi.' ), 'ok' ),
			'zips'          => array( __( 'Dosya saklama ayarı kaydedildi.' ), 'ok' ),
			'log'           => array( sprintf( __( 'Erişim günlüğü temizlendi (%s).' ), self::size( (int) ( $q['b'] ?? 0 ) ) ), 'ok' ),
			'switch'        => array( __( 'Dağıtım ayarı kaydedildi.' ), 'ok' ),
			'pkgmeta'       => array( __( 'Paketlerin kurulum sihirbazındaki yeri kaydedildi.' ), 'ok' ),
			'cats'          => array( __( 'Kurulum sihirbazı kategorileri kaydedildi.' ), 'ok' ),
			'owner'         => array( __( 'Paketin sahibi değiştirildi. Bundan sonra yalnız o depodaki sürümler dağıtılır.' ), 'ok' ),
			'owner_bad'     => array( __( 'Sahip değiştirilemedi: paket adı geçersiz ya da depo kaynak listesinde yok.' ), 'err' ),
			'georule'       => array( __( 'Ülke erişimi kaydedildi.' ), 'ok' ),
			'geodb'         => array( __( 'Ülke veritabanı güncellendi.' ), 'ok' ),
			'geodel'        => array( __( 'Ülke veritabanı silindi.' ), 'ok' ),
			'ota_cert'      => array( __( 'OTA sertifikası kaydedildi. Yayınlar bununla doğrulanır.' ), 'ok' ),
			'ota_cert_bad'  => array( __( 'Bu bir PEM sertifikası değil (-----BEGIN CERTIFICATE-----).' ), 'err' ),
			'ota_on'        => array( __( 'Mobil güncelleme değiştirildi. Cihazlar bir sonraki açılışta alır.' ), 'ok' ),
			'ota_fail'      => array( __( 'Mobil güncelleme değiştirilemedi: kayıt bulunamadı.' ), 'err' ),
			'ota_beta'      => array( __( 'Beta listesi kaydedildi. Cihaz bir sonraki açılışta beta güncellemesini alır.' ), 'ok' ),
			'ota_beta_bad'  => array( sprintf( __( 'Beta listesi kaydedildi; okunamayan satırlar atlandı: %s' ), (string) ( $q['bad'] ?? '' ) ), 'err' ),
			'ota_promoted'  => array( __( 'Beta güncellemesi kararlı kanala alındı. Herkes bir sonraki açılışta alır.' ), 'ok' ),
			'ann_saved'     => array( __( 'Duyuru kaydedildi.' ), 'ok' ),
			'ann_bad'       => array( __( 'Duyuru kaydedilmedi: en az bir dilde başlık gerekir.' ), 'err' ),
			'ann_deleted'   => array( __( 'Duyuru silindi.' ), 'ok' ),
			'mkey_off'      => array( __( 'Yönetici anahtarı silindi. O anahtarla artık yönetilemez.' ), 'ok' ),
			'pruned'        => array( sprintf( __( '%d eski zip silindi (%s).' ), (int) ( $q['n'] ?? 0 ), self::size( (int) ( $q['b'] ?? 0 ) ) ), 'ok' ),
		);
	}

	/** Tanıtım kaynakları tablosunun satırları. */
	private function preview_rows( array $sources ): string {
		$e = static function ( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); };
		$h = '';
		foreach ( $sources as $repo => $source ) {
			$status = ! empty( $source['error'] ) ? __( 'Using cached data; GitHub sync will retry.' ) : ( empty( $source['revision'] ) ? __( 'Not synchronized yet' ) : __( 'Synced from GitHub' ) );
			$h .= '<tr><td><a href="https://github.com/' . $e( $repo ) . '/blob/' . $e( $source['revision'] ?? 'HEAD' ) . '/catalog/packages.json" target="_blank" rel="noopener noreferrer">' . $e( $repo ) . '</a></td><td><code>' . $e( substr( $source['revision'] ?? '—', 0, 12 ) ) . '</code></td><td>' . count( $source['packages'] ?? array() ) . '</td><td>' . $e( $status ) . '</td></tr>';
		}
		return $h;
	}

	/**
	 * Tanıtım kaynakları önbellekten çizilir; GitHub'a sayfa yüklenirken gidilmez (depo başına iki istek,
	 * her biri 10-15 sn bekleyebilir). Süresi dolmuşsa tablo sayfa açıldıktan sonra ayrı istekle yenilenir.
	 */
	private function view_previews( array $catalog ): void {
		$sources = $this->server->cached_preview_sources();
		?>
		<div class="card" id="previews">
			<h2><?php echo __( 'GitHub package previews' ); ?></h2>
			<p class="muted"><?php echo __( 'Descriptions, icons, gallery images and website links come from catalog/packages.json in each package repository. Edit them in GitHub; this server caches and distributes them to authorized sites.' ); ?></p>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Repository' ); ?></th><th><?php echo __( 'Revision' ); ?></th><th><?php echo __( 'Paketler' ); ?></th><th><?php echo __( 'Status' ); ?></th></tr>
				<tbody id="previews-rows"><?php echo $this->preview_rows( $sources ); ?></tbody>
			</table></div>
			<p class="small muted"><?php echo __( 'Media is fetched from GitHub on first use, verified against its immutable blob and cached here. Private media follows the same site and package permissions as downloads.' ); ?></p>
			<form method="post"><?php echo $this->hidden( 'refresh_previews' ); ?><button class="btn sec sm"><?php echo __( 'Sync previews from GitHub' ); ?></button></form>
		</div>
		<?php if ( $this->server->previews_stale() ) : ?>
		<script>
		(function () {
			var body = document.getElementById('previews-rows');
			if (!body || !window.fetch) return;
			fetch(location.pathname + '?ajax=previews', { credentials: 'same-origin' })
				.then(function (r) { if (!r.ok) throw 0; return r.text(); })
				.then(function (h) { body.innerHTML = h; })
				.catch(function () {});
		})();
		</script>
		<?php endif; ?>
		<?php
	}

	private function dispatch( string $action ): void {
		if ( 'refresh_previews' === $action ) {
			$this->server->sync_preview_sources( true );
			$this->notice( __( 'GitHub package previews checked.' ) );
			$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) ); return;
		}

		switch ( $action ) {
			case 'logout':
				$this->set_cookie( '', time() - 3600 );
				$this->redirect();
				return;

			case 'clear_log':
				$this->redirect( 'log', array( 'b' => $this->server->clear_log() ) );
				return;

			case 'save_github':
				$changes = array(
					'repo'         => $this->clean_repos( (string) ( $_POST['repo'] ?? '' ), 'repo', true ),
					'public_repos' => $this->clean_repos( (string) ( $_POST['public_repos'] ?? '' ), 'public_repos', true ),
					'app_repo'     => $this->clean_repos( (string) ( $_POST['app_repo'] ?? '' ), 'app_repo', true, 1 ),
				);
				if ( isset( $_POST['fluxapp_repo'] ) ) {
					$changes['fluxapp_repo'] = $this->clean_repos( (string) $_POST['fluxapp_repo'], 'fluxapp_repo', true, 1 );
				}
				if ( isset( $_POST['public_packages_sent'] ) ) {
					$pp = array();
					foreach ( (array) ( $_POST['public_packages'] ?? array() ) as $slug ) {
						if ( is_string( $slug ) && preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $slug ) ) {
							$pp[] = $slug;
						}
					}
					$changes['public_packages'] = $pp ? implode( ', ', array_unique( $pp ) ) : '-';
				}
				$token = trim( (string) ( $_POST['github_token'] ?? '' ) );
				if ( '' !== $token ) {
					$changes['github_token'] = $token;
				}
				$wh_secret = trim( (string) ( $_POST['webhook_secret'] ?? '' ) );
				if ( '' !== $wh_secret ) {
					$changes['webhook_secret'] = $wh_secret;
				}
				Settings::update( $this->data_dir, $changes );
				$this->server->flush_cache();
				$this->redirect( 'github' );
				return;

			case 'gen_webhook':
				$secret = bin2hex( random_bytes( 24 ) );
				Settings::update( $this->data_dir, array( 'webhook_secret' => $secret ) );
				$this->config['webhook_secret'] = $secret;
				$this->notice( __( 'Webhook secret üretildi. GitHub\'a eklemeyi unutmayın.' ) );
				if ( null !== $this->api ) {
					$this->api['msg'] = 'webhook';
				}
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'new_webhook_secret' => $secret ) );
				return;

			case 'save_webhook':
				$wh_secret = trim( (string) ( $_POST['webhook_secret'] ?? '' ) );
				if ( '' !== $wh_secret ) {
					Settings::update( $this->data_dir, array( 'webhook_secret' => $wh_secret ) );
					$this->config['webhook_secret'] = $wh_secret;
				}
				$this->redirect( 'webhook_saved' );
				return;

			case 'flush':
				$this->server->flush_cache();
				$this->redirect( 'flushed' );
				return;

			case 'save_zips':
				Settings::update(
					$this->data_dir,
					array(
						'zip_keep'       => max( 1, min( 50, (int) ( $_POST['zip_keep'] ?? 5 ) ) ),
						'zip_temp_hours' => max( 1, min( 720, (int) ( $_POST['zip_temp_hours'] ?? 24 ) ) ),
					)
				);
				$this->redirect( 'zips' );
				return;

			case 'prune_zips':
				$r = $this->server->prune_zips();
				$this->redirect( 'pruned', array( 'n' => (int) $r['deleted'], 'b' => (int) $r['bytes'] ) );
				return;

			case 'save_switch':
				$this->do_save_switch();
				return;

			case 'save_geo':
				$this->do_save_geo();
				return;

			case 'geo_update':
				@set_time_limit( 120 );
				try {
					$this->server->geo()->update();
					$this->redirect( 'geodb' );
				} catch ( \Throwable $ex ) {
					$this->notice( __( 'Ülke veritabanı indirilemedi: ' ) . $ex->getMessage(), 'err' );
					$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
				}
				return;

			case 'geo_upload':
				$f = $_FILES['mmdb'] ?? null;
				try {
					if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? -1 ) || ! is_uploaded_file( (string) $f['tmp_name'] ) ) {
						throw new \RuntimeException( __( 'dosya yüklenemedi' ) );
					}
					$this->server->geo()->upload( (string) $f['tmp_name'], (string) ( $f['name'] ?? '' ) );
					$this->redirect( 'geodb' );
				} catch ( \Throwable $ex ) {
					$this->notice( __( 'Ülke veritabanı yüklenemedi: ' ) . $ex->getMessage(), 'err' );
					$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
				}
				return;

			case 'geo_delete':
				$this->server->geo()->delete();
				$this->redirect( 'geodel' );
				return;

			case 'geo_lookup':
				$ip = trim( (string) ( $_POST['ip'] ?? '' ) );
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'geo_lookup' => array( $ip, filter_var( $ip, FILTER_VALIDATE_IP ) ? $this->server->geo()->lookup( $ip ) : null ) ) );
				return;

			case 'add_site':
				$this->do_add_site();
				return;

			case 'update_site':
				$this->do_update_site();
				return;

			case 'issue_key':
				$this->do_issue_key();
				return;

			case 'toggle_site':
				$hash  = (string) ( $_POST['hash'] ?? '' );
				$sites = $this->panel_sites();
				if ( isset( $sites[ $hash ] ) ) {
					$on                       = ! empty( $_POST['on'] );
					$sites[ $hash ]['active'] = $on;
					Settings::update( $this->data_dir, array( 'sites' => $sites ) );
					$this->redirect( $on ? 'on' : 'off' );
					return;
				}
				$this->redirect();
				return;

			case 'delete_site':
				$hash  = (string) ( $_POST['hash'] ?? '' );
				$sites = $this->panel_sites();
				unset( $sites[ $hash ] );
				Settings::update( $this->data_dir, array( 'sites' => $sites ) );
				$this->redirect( 'deleted' );
				return;

			case 'forget_clients':
				$ids = array_slice( (array) ( $_POST['cid'] ?? array() ), 0, 500 );
				$n   = $this->server->stats()->forget( $ids );
				$this->server_log( 'forget_clients ' . $n );
				$this->redirect( 'forgotten', array( 'n' => $n ), 'clients' );
				return;

			case 'gen_manager_key':
				$name = trim( (string) ( $_POST['name'] ?? '' ) );
				$key  = 'flxm_' . bin2hex( random_bytes( 24 ) );
				$keys = AdminApi::keys( $this->data_dir );
				$keys[ hash( 'sha256', $key ) ] = array(
					'name'    => mb_substr( '' !== $name ? $name : 'Manager', 0, 80 ),
					'created' => time(),
					'last'    => 0,
					'hint'    => substr( $key, -4 ),
				);
				Settings::update( $this->data_dir, array( 'manager_keys' => $keys ) );
				$this->server_log( 'manager key added ' . $keys[ hash( 'sha256', $key ) ]['name'] );
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'new_manager_key' => $key ) );
				return;

			case 'save_announcement':
			case 'toggle_announcement':
			case 'delete_announcement':
				$this->do_announcement( $action );
				return;

			case 'revoke_manager_key':
				$hash = (string) ( $_POST['hash'] ?? '' );
				$keys = AdminApi::keys( $this->data_dir );
				if ( isset( $keys[ $hash ] ) ) {
					$this->server_log( 'manager key revoked ' . $keys[ $hash ]['name'] );
					unset( $keys[ $hash ] );
					Settings::update( $this->data_dir, array( 'manager_keys' => $keys ) );
				}
				$this->redirect( 'mkey_off', array(), 'manager' );
				return;

			case 'gen_ota_key':
				$key = 'flxota_' . bin2hex( random_bytes( 24 ) );
				Settings::update( $this->data_dir, array( 'ota_key_hash' => hash( 'sha256', $key ), 'ota_key_hint' => substr( $key, -4 ), 'ota_key_created' => time() ) );
				$this->server_log( 'ota key generated' );
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'new_ota_key' => $key ) );
				return;

			case 'save_ota_cert':
				$pem = trim( str_replace( "\r", '', (string) ( $_POST['ota_cert'] ?? '' ) ) );
				if ( '' !== $pem && ( ! preg_match( '/^-----BEGIN CERTIFICATE-----\n[A-Za-z0-9+\/=\n]+\n-----END CERTIFICATE-----$/D', $pem ) || ( function_exists( 'openssl_x509_read' ) && false === @openssl_x509_read( $pem ) ) ) ) {
					$this->redirect( 'ota_cert_bad', array(), 'ota' );
					return;
				}
				Settings::update( $this->data_dir, array( 'ota_cert' => '' === $pem ? null : $pem . "\n" ) );
				$this->server_log( '' === $pem ? 'ota cert removed' : 'ota cert saved' );
				$this->redirect( 'ota_cert', array(), 'ota' );
				return;

			case 'ota_activate':
				$ok = ( new Expo( $this->server, $this->config ) )->activate(
					(string) ( $_POST['brand'] ?? '' ),
					(string) ( $_POST['channel'] ?? '' ),
					(string) ( $_POST['platform'] ?? '' ),
					(string) ( $_POST['runtime'] ?? '' ),
					(string) ( $_POST['id'] ?? '' )
				);
				if ( $ok ) {
					$this->server_log( 'ota ' . ( '' === (string) ( $_POST['id'] ?? '' ) ? 'paused ' : 'activated ' ) . (string) ( $_POST['brand'] ?? '' ) . ' ' . (string) ( $_POST['platform'] ?? '' ) . ' ' . (string) ( $_POST['id'] ?? '' ) );
				}
				$this->redirect( $ok ? 'ota_on' : 'ota_fail', array(), 'ota' );
				return;

			case 'ota_beta_device':
				$ok = ( new Expo( $this->server, $this->config ) )->set_beta_device( (string) ( $_POST['brand'] ?? '' ), (string) ( $_POST['device'] ?? '' ), ! empty( $_POST['on'] ) );
				if ( $ok ) {
					$this->server_log( 'ota beta device ' . ( ! empty( $_POST['on'] ) ? 'on ' : 'off ' ) . substr( (string) ( $_POST['device'] ?? '' ), 0, 8 ) );
				}
				$this->redirect( $ok ? 'ota_beta' : 'ota_fail', array(), 'ota-beta' );
				return;

			case 'ota_beta_accounts':
				$r = ( new Expo( $this->server, $this->config ) )->set_beta_accounts( (string) ( $_POST['brand'] ?? '' ), (string) ( $_POST['accounts'] ?? '' ) );
				if ( $r['ok'] ) {
					$this->server_log( 'ota beta accounts ' . $r['count'] );
				}
				if ( null !== $this->api ) {
					$this->api['args'] = array( 'count' => $r['count'], 'invalid' => $r['invalid'] );
				}
				$this->redirect( ! $r['ok'] ? 'ota_fail' : ( $r['invalid'] ? 'ota_beta_bad' : 'ota_beta' ), $r['invalid'] ? array( 'bad' => implode( ', ', array_slice( $r['invalid'], 0, 5 ) ) ) : array(), 'ota-beta' );
				return;

			case 'ota_promote':
				$ok = ( new Expo( $this->server, $this->config ) )->promote( (string) ( $_POST['brand'] ?? '' ), (string) ( $_POST['platform'] ?? '' ), (string) ( $_POST['runtime'] ?? '' ), (string) ( $_POST['to'] ?? 'production' ) );
				if ( $ok ) {
					$this->server_log( 'ota promote ' . (string) ( $_POST['brand'] ?? '' ) . ' ' . (string) ( $_POST['platform'] ?? '' ) );
				}
				$this->redirect( $ok ? 'ota_promoted' : 'ota_fail', array(), 'ota' );
				return;

			case 'test_key':
				$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'test_key' => trim( (string) ( $_POST['key'] ?? '' ) ) ) );
				return;

			case 'save_pkg_meta':
				$this->do_save_pkg_meta();
				return;
			case 'save_categories':
				$this->do_save_categories();
				return;
			case 'set_owner':
				$slug = strtolower( trim( (string) ( $_POST['slug'] ?? '' ) ) );
				$repo = trim( (string) ( $_POST['repo'] ?? '' ) );
				if ( ! $this->server->set_owner( $slug, $repo ) ) {
					$this->redirect( 'owner_bad', array(), 'packages' );
					return;
				}
				$this->server_log( 'package owner: ' . $slug . ' -> ' . $repo );
				$this->redirect( 'owner', array(), 'packages' );
				return;
			case 'totp_start':
				if ( '' === $this->totp_secret() ) {
					Settings::update( $this->data_dir, array( 'totp_pending' => Totp::generate_secret() ) );
				}
				$this->redirect( '', array(), 'twofa' );
				return;

			case 'totp_enable':
				$pending = (string) ( Settings::load( $this->data_dir )['totp_pending'] ?? '' );
				$retry   = $this->server->auth_throttle( 'login', false );
				$hit     = ( '' !== $pending && 0 === $retry ) ? Totp::verify( $pending, (string) ( $_POST['code'] ?? '' ) ) : 0;
				if ( ! $hit ) {
					$this->server->auth_throttle( 'login', true );
					$this->notice( __( 'Kod hatalı. Uygulamadaki güncel 6 haneli kodu girin.' ), 'err' );
					$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
					return;
				}
				$codes = Totp::recovery_codes();
				Settings::update(
					$this->data_dir,
					array(
						'totp'         => array(
							'secret'   => $pending,
							'last'     => $hit,
							'recovery' => array_map( array( Totp::class, 'recovery_hash' ), $codes ),
						),
						'totp_pending' => null,
					)
				);
				$this->server_log( '2fa enabled' );
				$this->login_as( $this->admin_user() );
				$this->notice( __( 'İki adımlı doğrulama açıldı. Kurtarma kodlarını şimdi kaydedin.' ) );
				$this->page( __( 'Kurtarma kodları' ), array( $this, 'view_recovery' ), array( 'codes' => $codes ) );
				return;

			case 'totp_recovery':
			case 'totp_disable':
				if ( '' === $this->totp_secret() ) {
					$this->redirect();
					return;
				}
				$retry = $this->server->auth_throttle( 'login', false );
				if ( $retry > 0 || ! $this->password_ok( (string) ( $_POST['password'] ?? '' ) ) || ! $this->totp_check( (string) ( $_POST['code'] ?? '' ) ) ) {
					if ( $retry > 0 ) {
						http_response_code( 429 );
						header( 'Retry-After: ' . $retry );
						$this->notice( __( 'Çok fazla başarısız giriş denemesi. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
					} else {
						$this->server->auth_throttle( 'login', true );
						$this->notice( __( 'Parola ya da kod hatalı.' ), 'err' );
					}
					$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
					return;
				}
				if ( 'totp_disable' === $action ) {
					Settings::update( $this->data_dir, array( 'totp' => null, 'totp_pending' => null ) );
					$this->server_log( '2fa disabled' );
					$this->login_as( $this->admin_user() );
					$this->redirect( 'totp_off' );
					return;
				}
				$codes = Totp::recovery_codes();
				Settings::modify(
					$this->data_dir,
					static function ( array $d ) use ( $codes ) {
						$d['totp']['recovery'] = array_map( array( Totp::class, 'recovery_hash' ), $codes );
						return $d;
					}
				);
				$this->page( __( 'Kurtarma kodları' ), array( $this, 'view_recovery' ), array( 'codes' => $codes ) );
				return;

			case 'change_password':
				$p1 = (string) ( $_POST['password'] ?? '' );
				if ( strlen( $p1 ) < 10 || $p1 !== (string) ( $_POST['password2'] ?? '' ) ) {
					$this->notice( __( 'Parola en az 10 karakter olmalı ve iki alan aynı olmalı.' ), 'err' );
					$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
					return;
				}
				Settings::update( $this->data_dir, array( 'admin_password_hash' => password_hash( $p1, PASSWORD_DEFAULT ) ) );
				$this->config['admin_password_hash'] = Settings::load( $this->data_dir )['admin_password_hash'];
				if ( null === $this->api ) {
					$this->login_as( $this->admin_user() );
				}
				$this->redirect( 'pw' );
				return;
		}
		if ( null !== $this->api ) {
			$this->api['unknown'] = true;
			return;
		}
		$this->redirect();
	}

	/** Üst menüdeki dil seçici (EN | TR). */
	private function lang_switch(): string {
		$out = '<span class="langs">';
		foreach ( I18n::LANGS as $code => $name ) {
			$cur  = I18n::lang() === $code;
			$out .= '<a href="' . self::e( $this->server->base_url() . '/admin?lang=' . $code ) . '" title="' . self::e( $name ) . '"' . ( $cur ? ' aria-current="true"' : '' ) . '>' . strtoupper( $code ) . '</a>';
		}
		return $out . '</span>';
	}

	/** Giriş ve kurulum formundaki dil alanı; seçilen dil girişte kaydedilir. */
	private function lang_field(): string {
		$out = '<label>' . self::e( __( 'Panel dili' ) ) . '</label><select name="lang" onchange="location.href=\'?lang=\'+this.value">';
		foreach ( I18n::LANGS as $code => $name ) {
			$out .= '<option value="' . $code . '"' . ( I18n::lang() === $code ? ' selected' : '' ) . '>' . self::e( $name ) . '</option>';
		}
		return $out . '</select>';
	}

	/* ------------------------------------------------------------------ */
	/* Kurulum ve giriş                                                    */
	/* ------------------------------------------------------------------ */

	private function has_admin(): bool {
		return '' !== (string) $this->config['admin_password_hash'] || strlen( (string) $this->config['admin_password'] ) >= 10;
	}

	private function admin_user(): string {
		$u = (string) ( $this->config['admin_user'] ?? '' );
		return '' !== $u ? $u : 'admin';
	}

	private function setup_token_path(): string {
		return $this->data_dir . '/.setup-token';
	}

	private function read_setup_token( string $file ): string {
		if ( ! is_file( $file ) ) {
			return '';
		}
		$tok = trim( (string) @file_get_contents( $file ) );
		return strlen( $tok ) >= 16 ? $tok : '';
	}

	/**
	 * İlk kurulum anahtarı. FLX_UPDATE_SETUP_TOKEN / config en az 16 karakterse o;
	 * yoksa data/.setup-token (0600, webden kapalı) bir kez üretilir ve PHP hata
	 * günlüğüne yazılır (Docker çıktısında görünür). Sayfada gösterilmez.
	 */
	private function setup_token(): string {
		$configured = trim( (string) ( $this->config['setup_token'] ?? '' ) );
		if ( '' !== $configured ) {
			return strlen( $configured ) >= 16 ? $configured : '';
		}
		$file = $this->setup_token_path();
		$tok  = $this->read_setup_token( $file );
		if ( '' !== $tok ) {
			return $tok;
		}
		if ( ! is_dir( $this->data_dir ) && ! @mkdir( $this->data_dir, 0750, true ) && ! is_dir( $this->data_dir ) ) {
			return '';
		}
		$lock = @fopen( $file . '.lock', 'c' );
		if ( $lock ) {
			flock( $lock, LOCK_EX );
		}
		try {
			clearstatcache( true, $file );
			$tok = $this->read_setup_token( $file );
			if ( '' !== $tok ) {
				return $tok;
			}
			$tok = bin2hex( random_bytes( 24 ) );
			$tmp = $file . '.' . getmypid() . '.tmp';
			if ( false === @file_put_contents( $tmp, $tok . "\n" ) ) {
				return '';
			}
			@chmod( $tmp, 0600 );
			if ( ! @rename( $tmp, $file ) ) {
				@unlink( $tmp );
				return '';
			}
			@chmod( $file, 0600 );
			error_log( '[flx-update] setup token created (not shown in the panel): ' . $tok );
			return $tok;
		} finally {
			if ( $lock ) {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
		}
	}

	private function do_setup(): void {
		$retry = $this->server->auth_throttle( 'setup', false );
		if ( $retry > 0 ) {
			http_response_code( 429 );
			header( 'Retry-After: ' . $retry );
			$this->notice( __( 'Çok fazla başarısız deneme. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
			$this->page( __( 'Kurulum' ), array( $this, 'view_setup' ) );
			return;
		}
		$expected = $this->setup_token();
		$given    = trim( (string) ( $_POST['setup_token'] ?? '' ) );
		// Sabit uzunlukta özet: hash_equals farklı boyda girdide süreyi sızdırmaz.
		$match = strlen( $expected ) >= 16 && hash_equals( hash( 'sha256', $expected, true ), hash( 'sha256', $given, true ) );
		if ( ! $match ) {
			$retry = $this->server->auth_throttle( 'setup', true );
			if ( $retry > 0 ) {
				http_response_code( 429 );
				header( 'Retry-After: ' . $retry );
				$this->notice( __( 'Çok fazla başarısız deneme. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
			} else {
				http_response_code( 403 );
				$this->notice( __( 'Kurulum anahtarı geçersiz.' ), 'err' );
			}
			$this->page( __( 'Kurulum' ), array( $this, 'view_setup' ) );
			return;
		}
		$user = trim( (string) ( $_POST['user'] ?? '' ) );
		$p1   = (string) ( $_POST['password'] ?? '' );
		$p2   = (string) ( $_POST['password2'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9._@-]{3,40}$/', $user ) || strlen( $p1 ) < 10 || $p1 !== $p2 ) {
			$this->notice( __( 'Kullanıcı adı 3–40 karakter (harf, rakam, . _ - @), parola en az 10 karakter ve iki alan aynı olmalı.' ), 'err' );
			$this->page( __( 'Kurulum' ), array( $this, 'view_setup' ) );
			return;
		}
		$data = Settings::update(
			$this->data_dir,
			array(
				'admin_user'          => $user,
				'admin_password_hash' => password_hash( $p1, PASSWORD_DEFAULT ),
				'secret'              => bin2hex( random_bytes( 32 ) ),
			)
		);
		if ( ! is_file( Settings::path( $this->data_dir ) ) ) {
			$this->notice( __( 'data/ klasörüne yazılamadı. Klasörün yazılabilir olduğundan emin olun.' ), 'err' );
			$this->page( __( 'Kurulum' ), array( $this, 'view_setup' ) );
			return;
		}
		@unlink( $this->setup_token_path() );
		@unlink( $this->setup_token_path() . '.lock' );
		$this->config = array_merge( $this->config, $data );
		$this->login_as( $user );
		$this->redirect();
	}

	private function do_login(): void {
		$retry = $this->server->auth_throttle( 'login', false );
		if ( $retry > 0 ) {
			http_response_code( 429 );
			header( 'Retry-After: ' . $retry );
			$this->notice( __( 'Çok fazla başarısız giriş denemesi. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
			$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
			return;
		}
		$user = (string) ( $_POST['user'] ?? '' );
		$ok   = $this->password_ok( (string) ( $_POST['password'] ?? '' ) );
		if ( ! $ok || ! hash_equals( $this->admin_user(), $user ) ) {
			$this->login_failed();
			return;
		}
		if ( '' !== $this->totp_secret() ) {
			$this->page( __( 'Giriş' ), array( $this, 'view_login_2fa' ), array( 'tok' => $this->pending_token( $user ) ) );
			return;
		}
		$this->login_as( $user );
		$this->redirect();
	}

	/** İkinci adım: parola doğru, şimdi uygulamadaki kod (ya da kurtarma kodu). */
	private function do_login_2fa(): void {
		$retry = $this->server->auth_throttle( 'login', false );
		if ( $retry > 0 ) {
			http_response_code( 429 );
			header( 'Retry-After: ' . $retry );
			$this->notice( __( 'Çok fazla başarısız giriş denemesi. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
			$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
			return;
		}
		$tok  = (string) ( $_POST['tok'] ?? '' );
		$user = $this->pending_user( $tok );
		if ( '' === $user || '' === $this->totp_secret() ) {
			$this->notice( __( 'Oturum süresi doldu, tekrar deneyin.' ), 'err' );
			$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
			return;
		}
		if ( ! $this->totp_check( (string) ( $_POST['code'] ?? '' ) ) ) {
			$retry = $this->server->auth_throttle( 'login', true );
			if ( $retry > 0 ) {
				http_response_code( 429 );
				header( 'Retry-After: ' . $retry );
				$this->notice( __( 'Çok fazla başarısız giriş denemesi. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
				$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
				return;
			}
			http_response_code( 401 );
			$this->notice( __( 'Kod hatalı.' ), 'err' );
			$this->page( __( 'Giriş' ), array( $this, 'view_login_2fa' ), array( 'tok' => $tok ) );
			return;
		}
		$this->login_as( $user );
		$this->redirect();
	}

	private function login_failed(): void {
		$retry = $this->server->auth_throttle( 'login', true );
		if ( $retry > 0 ) {
			http_response_code( 429 );
			header( 'Retry-After: ' . $retry );
			$this->notice( __( 'Çok fazla başarısız giriş denemesi. Lütfen biraz bekleyip tekrar deneyin.' ), 'err' );
		} else {
			http_response_code( 401 );
			$this->notice( __( 'Kullanıcı adı veya parola hatalı.' ), 'err' );
		}
		$this->page( __( 'Giriş' ), array( $this, 'view_login' ) );
	}

	private function password_ok( string $pass ): bool {
		$hash = (string) $this->config['admin_password_hash'];
		return '' !== $hash ? password_verify( $pass, $hash ) : hash_equals( (string) $this->config['admin_password'], $pass );
	}

	/** Etkin TOTP gizli anahtarı ('' = kapalı). */
	private function totp_secret(): string {
		$t = Settings::load( $this->data_dir )['totp'] ?? null;
		return is_array( $t ) ? (string) ( $t['secret'] ?? '' ) : '';
	}

	/** Kodu doğrular ve harcar: TOTP bir kez geçer, kurtarma kodu tek kullanımlıktır. */
	private function totp_check( string $input ): bool {
		$ok = false;
		Settings::modify(
			$this->data_dir,
			static function ( array $d ) use ( $input, &$ok ) {
				$t = $d['totp'] ?? null;
				if ( ! is_array( $t ) || '' === (string) ( $t['secret'] ?? '' ) ) {
					return null;
				}
				$hit = Totp::verify( (string) $t['secret'], $input, (int) ( $t['last'] ?? 0 ) );
				if ( $hit ) {
					$d['totp']['last'] = $hit;
					$ok                = true;
					return $d;
				}
				$h = Totp::recovery_hash( $input );
				foreach ( (array) ( $t['recovery'] ?? array() ) as $i => $stored ) {
					if ( strlen( $h ) === 64 && hash_equals( (string) $stored, $h ) && strlen( preg_replace( '/[^a-z0-9]/i', '', $input ) ) === 10 ) {
						unset( $d['totp']['recovery'][ $i ] );
						$d['totp']['recovery'] = array_values( $d['totp']['recovery'] );
						$ok                    = true;
						return $d;
					}
				}
				return null;
			}
		);
		return $ok;
	}

	/** Parola doğru, kod bekleniyor: 5 dakikalık imzalı jeton (oturum değil). */
	private function pending_token( string $user ): string {
		$val = base64_encode( $user ) . '.' . ( time() + 300 );
		return $val . '.' . $this->sign( '2fa|' . $val );
	}

	private function pending_user( string $tok ): string {
		$parts = explode( '.', $tok );
		if ( 3 !== count( $parts ) ) {
			return '';
		}
		list( $u, $exp, $sig ) = $parts;
		if ( (int) $exp < time() || ! hash_equals( $this->sign( '2fa|' . $u . '.' . $exp ), $sig ) ) {
			return '';
		}
		$user = (string) base64_decode( $u );
		return hash_equals( $this->admin_user(), $user ) ? $user : '';
	}

	private function secret(): string {
		$s = (string) ( $this->config['secret'] ?? '' );
		if ( '' === $s ) {
			$s = bin2hex( random_bytes( 32 ) );
			Settings::update( $this->data_dir, array( 'secret' => $s ) );
			$this->config['secret'] = $s;
		}
		return $s;
	}

	/** İmza parolaya bağlı: parola değişince eski oturumlar düşer. */
	private function sign( string $payload ): string {
		$pw = (string) $this->config['admin_password_hash'] . (string) $this->config['admin_password'] . $this->totp_secret();
		return hash_hmac( 'sha256', $payload . '|' . substr( hash( 'sha256', $pw ), 0, 16 ), $this->secret() );
	}

	private function login_as( string $user ): void {
		$exp = time() + self::TTL;
		$val = base64_encode( $user ) . '.' . $exp;
		$this->set_cookie( $val . '.' . $this->sign( $val ), $exp );
		$_COOKIE[ self::COOKIE ] = $val . '.' . $this->sign( $val );
	}

	private function current_user(): string {
		$c     = (string) ( $_COOKIE[ self::COOKIE ] ?? '' );
		$parts = explode( '.', $c );
		if ( 3 !== count( $parts ) ) {
			return '';
		}
		list( $u, $exp, $sig ) = $parts;
		if ( (int) $exp < time() || ! hash_equals( $this->sign( $u . '.' . $exp ), $sig ) ) {
			return '';
		}
		$user = (string) base64_decode( $u );
		return hash_equals( $this->admin_user(), $user ) ? $user : '';
	}

	private function set_cookie( string $value, int $exp ): void {
		$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) || ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) === 'https';
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $exp,
				'path'     => '/admin',
				'secure'   => $https,
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);
	}

	private function csrf(): string {
		return hash_hmac( 'sha256', 'csrf|' . (string) ( $_COOKIE[ self::COOKIE ] ?? '' ), $this->secret() );
	}

	/* ------------------------------------------------------------------ */
	/* Siteler                                                             */
	/* ------------------------------------------------------------------ */

	private function panel_sites(): array {
		$s = Settings::load( $this->data_dir );
		return is_array( $s['sites'] ?? null ) ? $s['sites'] : array();
	}

	/** Seçilen depolar (bütünüyle, sonradan eklenen paketler dahil). "Tümü" seçiliyse boş. */
	private function repos_from_post(): array {
		if ( 'all' === ( $_POST['scope'] ?? 'some' ) ) {
			return array();
		}
		$private = array_map( 'strtolower', $this->server->private_repos() );
		$out     = array();
		foreach ( (array) ( $_POST['repos'] ?? array() ) as $r ) {
			if ( is_string( $r ) && in_array( strtolower( $r ), $private, true ) ) {
				$out[] = $r;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function packages_from_post() {
		if ( 'all' === ( $_POST['scope'] ?? 'some' ) ) {
			return '*';
		}
		$out = array();
		foreach ( (array) ( $_POST['packages'] ?? array() ) as $slug ) {
			if ( is_string( $slug ) && preg_match( '/^[a-z0-9-]{1,64}$/', $slug ) ) {
				$out[] = $slug;
			}
		}
		// Güncelleyici paketi (Flux Setup) her seçime eklenir.
		foreach ( self::UPDATER_SLUGS as $u ) {
			if ( ! in_array( $u, $out, true ) ) {
				$out[] = $u;
			}
		}
		sort( $out );
		return $out;
	}

	private function do_add_site(): void {
		$name = trim( (string) ( $_POST['name'] ?? '' ) );
		if ( '' === $name ) {
			$this->notice( __( 'Site adı girin.' ), 'err' );
			$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ) );
			return;
		}
		$key   = 'flxu_' . bin2hex( random_bytes( 24 ) );
		$hash  = hash( 'sha256', $key );
		$sites = $this->panel_sites();
		$sites[ $hash ] = array(
			'name'     => mb_substr( $name, 0, 80 ),
			'packages' => $this->packages_from_post(),
			'repos'    => $this->repos_from_post(),
			'channel'  => 'beta' === ( $_POST['channel'] ?? '' ) ? 'beta' : 'stable',
			'active'   => true,
			'created'  => gmdate( 'Y-m-d H:i' ) . ' UTC',
		);
		Settings::update( $this->data_dir, array( 'sites' => $sites ) );
		$this->config['sites'][ $hash ] = $sites[ $hash ] + array( 'source' => 'panel' );
		$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'new_key' => $key, 'new_name' => $sites[ $hash ]['name'] ) );
	}

	private function do_update_site(): void {
		$hash  = (string) ( $_POST['hash'] ?? '' );
		$sites = $this->panel_sites();
		if ( isset( $sites[ $hash ] ) ) {
			$name = trim( (string) ( $_POST['name'] ?? '' ) );
			if ( '' !== $name ) {
				$sites[ $hash ]['name'] = mb_substr( $name, 0, 80 );
			}
			$sites[ $hash ]['packages'] = $this->packages_from_post();
			$sites[ $hash ]['repos']    = $this->repos_from_post();
			$sites[ $hash ]['channel']  = 'beta' === ( $_POST['channel'] ?? '' ) ? 'beta' : 'stable';
			Settings::update( $this->data_dir, array( 'sites' => $sites ) );
		}
		$this->redirect( 'updated' );
	}

	/**
	 * "Bağlanan siteler"den anahtar ver: yalnız seçilen kaydın kurulum kimliğine bağlanır.
	 * Teslim tek kullanımlıktır ve CLAIM_HOURS içinde alınmazsa düşer. Varsayılan izin boş.
	 */
	private function do_issue_key(): void {
		$id = (string) ( $_POST['client'] ?? '' );
		$c  = preg_match( '/^i[a-f0-9]{15}$/', $id ) ? $this->server->stats()->client( $id ) : null;
		if ( ! is_array( $c ) || ! Stats::bound_install( $id, $c ) ) {
			$this->redirect( 'noclient' );
			return;
		}
		$ih    = (string) $c['ih'];
		$nonce = bin2hex( random_bytes( 8 ) );
		$key   = Server::derive_key( $this->secret(), $ih, $nonce );
		$hash  = hash( 'sha256', $key );
		$url   = (string) ( $c['url'] ?? '' );
		$name  = (string) parse_url( $url, PHP_URL_HOST );
		$name  = preg_replace( '/^www\./', '', $name ) . rtrim( (string) parse_url( $url, PHP_URL_PATH ), '/' );
		$row   = array(
			'name'     => mb_substr( '' !== $name ? $name : 'Site', 0, 80 ),
			'packages' => array(),
			'repos'    => array(),
			'channel'  => 'stable',
			'active'   => true,
			'created'  => gmdate( 'Y-m-d H:i' ) . ' UTC',
			'pending'  => array(
				'ih'  => $ih,
				'n'   => $nonce,
				'exp' => time() + Server::CLAIM_HOURS * 3600,
				'url' => mb_substr( $url, 0, 200 ),
			),
		);
		Settings::modify(
			$this->data_dir,
			static function ( array $data ) use ( $ih, $hash, $row ) {
				$sites = is_array( $data['sites'] ?? null ) ? $data['sites'] : array();
				foreach ( $sites as $h => $conf ) {
					if ( ! is_array( $conf ) ) {
						continue;
					}
					$p   = is_array( $conf['pending'] ?? null ) ? $conf['pending'] : null;
					$pih = (string) ( $p['ih'] ?? '' );
					if ( 64 === strlen( $pih ) && hash_equals( $pih, $ih ) ) {
						unset( $sites[ $h ] );
					}
				}
				$sites[ $hash ] = $row;
				$data['sites']  = $sites;
				return $data;
			}
		);
		foreach ( $this->config['sites'] as $h => $conf ) {
			if ( ! is_array( $conf ) ) {
				continue;
			}
			$p   = is_array( $conf['pending'] ?? null ) ? $conf['pending'] : null;
			$pih = (string) ( $p['ih'] ?? '' );
			if ( 64 === strlen( $pih ) && hash_equals( $pih, $ih ) ) {
				unset( $this->config['sites'][ $h ] );
			}
		}
		$this->config['sites'][ $hash ] = $row + array( 'source' => 'panel' );
		$this->page( __( 'Panel' ), array( $this, 'view_dashboard' ), array( 'new_key' => $key, 'new_name' => $row['name'], 'issued' => $hash ) );
	}

	/** Acil durdurma ve anahtarsız dağıtım anahtarları. */
	/**
	 * Paketler tablosu: her paketin sihirbaz kategorisi, sırası, önerilen olup olmadığı ve sitelere kapalı mı.
	 * Yalnız release'in getirdiğinden (eklenti başlığı) farklı olan yer kaydedilir; böylece paket başlığını
	 * sonradan değiştirince panel eski değeri dayatmaz. Formda olmayan (artık listede olmayan) kayıt korunur.
	 */
	private function do_save_pkg_meta(): void {
		$catalog = $this->server->catalog( 'beta', null, true );
		$meta    = array();
		foreach ( (array) ( $this->config['pkg_meta'] ?? array() ) as $slug => $row ) {
			if ( ! isset( $catalog[ $slug ] ) && is_array( $row ) ) {
				$meta[ $slug ] = $row;
			}
		}
		foreach ( (array) ( $_POST['pkg'] ?? array() ) as $slug => $p ) {
			$slug = CatalogMeta::key( (string) $slug );
			if ( '' === $slug || ! is_array( $p ) ) {
				continue;
			}
			$row = array();
			if ( isset( $p['category'] ) ) {
				$place = array(
					'category' => CatalogMeta::key( (string) $p['category'] ),
					'order'    => max( 0, min( 9999, (int) ( $p['order'] ?? 0 ) ) ),
					'rec'      => ! empty( $p['rec'] ),
				);
				if ( $place !== CatalogMeta::base( $slug, $catalog[ $slug ] ?? array() ) ) {
					$row = $place;
				}
			}
			if ( ! empty( $p['off'] ) ) {
				$row['off'] = true;
			}
			if ( $row ) {
				$meta[ $slug ] = $row;
			} else {
				unset( $meta[ $slug ] );
			}
		}
		Settings::update( $this->data_dir, array( 'pkg_meta' => $meta ) );
		$this->server_log( 'package categories saved' );
		$this->redirect( 'pkgmeta', array(), 'packages' );
	}

	/** Sihirbaz kategorileri. Anahtarı boş satır silinir; "Varsayılana dön" kayıtlı listeyi kaldırır. */
	private function do_save_categories(): void {
		if ( ! empty( $_POST['reset'] ) ) {
			Settings::update( $this->data_dir, array( 'categories' => null ) );
			$this->redirect( 'cats', array(), 'categories' );
			return;
		}
		$out = array();
		foreach ( (array) ( $_POST['cat'] ?? array() ) as $c ) {
			$key = CatalogMeta::key( (string) ( $c['key'] ?? '' ) );
			if ( '' === $key || isset( $out[ $key ] ) ) {
				continue;
			}
			$text = static function ( $v ): array {
				$r = array();
				foreach ( I18n::LANGS as $l => $unused ) {
					$s = trim( (string) ( $v[ $l ] ?? '' ) );
					if ( '' !== $s ) {
						$r[ $l ] = mb_substr( $s, 0, 200 );
					}
				}
				return $r;
			};
			$out[ $key ] = array(
				'key'   => $key,
				'order' => max( 0, min( 9999, (int) ( $c['order'] ?? 0 ) ) ),
				'name'  => $text( $c['name'] ?? array() ),
				'lead'  => $text( $c['lead'] ?? array() ),
			);
		}
		Settings::update( $this->data_dir, array( 'categories' => array_values( $out ) ) );
		$this->server_log( 'categories saved' );
		$this->redirect( 'cats', array(), 'categories' );
	}

	/** Duyuru ekle/düzenle (id varsa), aç-kapat, sil. data/settings.json › announcements. */
	private function do_announcement( string $action ): void {
		$id   = (string) ( $_POST['id'] ?? '' );
		$list = Settings::load( $this->data_dir )['announcements'] ?? array();
		$list = is_array( $list ) ? $list : array();
		$at   = null;
		foreach ( $list as $i => $a ) {
			if ( is_array( $a ) && '' !== $id && (string) ( $a['id'] ?? '' ) === $id ) {
				$at = $i;
			}
		}
		if ( 'delete_announcement' === $action ) {
			if ( null !== $at ) {
				unset( $list[ $at ] );
				$this->server_log( 'announcement deleted ' . $id );
			}
			Settings::update( $this->data_dir, array( 'announcements' => array_values( $list ) ) );
			$this->redirect( 'ann_deleted', array(), 'announcements' );
			return;
		}
		if ( 'toggle_announcement' === $action ) {
			if ( null !== $at ) {
				$list[ $at ]['on'] = empty( $list[ $at ]['on'] );
				Settings::update( $this->data_dir, array( 'announcements' => array_values( $list ) ) );
				$this->server_log( 'announcement ' . ( $list[ $at ]['on'] ? 'on ' : 'off ' ) . $id );
			}
			$this->redirect( 'ann_saved', array(), 'announcements' );
			return;
		}
		$row = Announcements::clean( $_POST, null !== $at ? (array) $list[ $at ] : array() );
		if ( ! $row ) {
			$this->notice( __( 'Duyuru kaydedilmedi: en az bir dilde başlık gerekir.' ), 'err' );
			$this->redirect( 'ann_bad', array(), 'announcements' );
			return;
		}
		if ( null === $at && count( $list ) >= Announcements::MAX ) {
			$this->notice( __( 'En fazla 50 duyuru tutulur; eskilerini silin.' ), 'err' );
			$this->redirect( '', array(), 'announcements' );
			return;
		}
		if ( null === $at ) {
			array_unshift( $list, $row );
		} else {
			$list[ $at ] = $row;
		}
		Settings::update( $this->data_dir, array( 'announcements' => array_values( $list ) ) );
		$this->server_log( 'announcement saved ' . $row['id'] );
		$this->redirect( 'ann_saved', array(), 'announcements' );
	}

	private function do_save_switch(): void {
		$which = (string) ( $_POST['switch'] ?? '' );
		if ( in_array( $which, array( 'lockdown', 'public_off' ), true ) ) {
			$on = ! empty( $_POST['on'] );
			Settings::update( $this->data_dir, array( $which => $on ) );
			$this->server_log( $which . ( $on ? ' on' : ' off' ) );
		}
		$this->redirect( 'switch', array(), 'security' );
	}

	private function do_save_geo(): void {
		$mode = (string) ( $_POST['geo_mode'] ?? 'off' );
		$mode = in_array( $mode, array( 'off', 'deny', 'allow' ), true ) ? $mode : 'off';
		$list = array();
		foreach ( preg_split( '/[\s,]+/', strtoupper( (string) ( $_POST['geo_countries'] ?? '' ) ) ) as $cc ) {
			if ( in_array( $cc, self::ISO, true ) ) {
				$list[ $cc ] = $cc;
			}
		}
		sort( $list );
		Settings::update(
			$this->data_dir,
			array(
				'geo_mode'         => $mode,
				'geo_countries'    => array_values( $list ),
				'geo_keyed_exempt' => ! empty( $_POST['geo_keyed_exempt'] ),
				'geo_auto'         => ! empty( $_POST['geo_auto'] ),
			)
		);
		$this->server_log( 'geo ' . $mode . ' ' . implode( ',', $list ) );
		$this->redirect( 'georule', array(), 'security' );
	}

	/** Güvenlik değişikliklerini access.log'a yazar (kim, ne zaman). */
	private function server_log( string $msg ): void {
		if ( is_dir( $this->data_dir ) ) {
			@file_put_contents( $this->data_dir . '/access.log', gmdate( 'c' ) . "\tadmin\t" . str_replace( array( "\n", "\r", "\t" ), ' ', ( null !== $this->api ? 'manager:' . $this->api['actor'] : $this->admin_user() ) . ' ' . $msg ) . "\n", FILE_APPEND | LOCK_EX );
		}
	}

	/** Anahtarlı site satırının bağlantı kimliği. */
	private static function key_anchor( string $hash ): string {
		return 'key-' . substr( $hash, 0, 15 );
	}

	/** İzin özeti: "Tüm private paketler" ya da depolar + paketler. Alan yoksa erişim yok. */
	private function scope_label( array $conf, array $catalog ): string {
		$packages = $conf['packages'] ?? array();
		if ( '*' === $packages ) {
			return self::e( __( 'Tüm private paketler' ) );
		}
		$parts = array();
		foreach ( (array) ( $conf['repos'] ?? array() ) as $r ) {
			$parts[] = '<b>' . self::e( $r ) . '</b> ' . self::e( __( '(tümü)' ) );
		}
		$in = array_map( 'strtolower', (array) ( $conf['repos'] ?? array() ) );
		foreach ( (array) $packages as $slug ) {
			$r = $catalog[ $slug ] ?? null;
			if ( ! $r && in_array( $slug, self::UPDATER_SLUGS, true ) ) {
				continue; // Her seçime kendiliğinden eklenir; katalogda yoksa gösterme.
			}
			if ( $r && in_array( strtolower( (string) ( $r['repo'] ?? '' ) ), $in, true ) ) {
				continue;
			}
			$parts[] = self::e( $r['name'] ?? $slug );
		}
		return $parts ? implode( ', ', $parts ) : '<span class="muted">' . self::e( __( 'Yalnız public paketler' ) ) . '</span>';
	}

	/* ------------------------------------------------------------------ */
	/* Görünümler                                                          */
	/* ------------------------------------------------------------------ */

	private static function e( $s ): string {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/** Kayıtlı secret: sonda dört karakter. Kısa değerin tamamı gösterilmez. */
	private static function secret_mask( string $secret ): string {
		if ( strlen( $secret ) < 8 ) {
			return '••••';
		}
		return '••••' . substr( $secret, -4 );
	}

	private function notice( string $msg, string $type = 'ok' ): void {
		$this->notice      = $msg;
		$this->notice_type = $type;
	}

	private function redirect( string $msg = '', array $extra = array(), string $anchor = '' ): void {
		if ( null !== $this->api ) {
			$this->api['msg']   = $msg;
			$this->api['extra'] = $extra;
			return;
		}
		$q = $msg ? '?' . http_build_query( array( 'm' => $msg ) + $extra ) : '';
		header( 'Location: ' . $this->server->base_url() . '/admin' . $q . ( $anchor ? '#' . $anchor : '' ), true, 303 );
	}

	private static function size( int $bytes ): string {
		$u = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i = 0;
		$n = (float) $bytes;
		while ( $n >= 1024 && $i < 4 ) {
			$n /= 1024;
			++$i;
		}
		return ( $i ? I18n::num( $n, 1 ) : (string) (int) $n ) . ' ' . $u[ $i ];
	}

	private function hidden( string $action ): string {
		return '<input type="hidden" name="action" value="' . self::e( $action ) . '"><input type="hidden" name="csrf" value="' . self::e( $this->csrf() ) . '">';
	}

	private function page( string $title, callable $view, array $args = array() ): void {
		if ( null !== $this->api ) {
			$this->api['args'] = $args;
			return;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		$e = array( __CLASS__, 'e' );
		?>
<!doctype html>
<html lang="<?php echo $e( I18n::lang() ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo $e( $title ); ?> · Flux Update Server</title>
<style>
:root{--bg:#f4f7f5;--card:#fff;--line:#e2e8e4;--text:#1d2a22;--muted:#66756b;--green:#247833;--green-bg:#e6f4ea;--red:#c0392b;--red-bg:#fcecea;--amber:#9a6700;--amber-bg:#fff6dd}
*{box-sizing:border-box}body{margin:0;font:14px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
.wrap{max-width:1080px;margin:0 auto;padding:20px 16px 60px}
header{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}
h1{font-size:20px;margin:0}h1 small{font-weight:400;color:var(--muted);font-size:13px;margin-left:6px}
h2{font-size:16px;margin:0 0 12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:18px;margin-bottom:16px}
.grid{display:grid;gap:16px;grid-template-columns:1fr 1fr}@media(max-width:800px){.grid{grid-template-columns:1fr}}
label{display:block;font-weight:600;margin:10px 0 4px}
input[type=text],input[type=password],input[type=number],select{width:100%;padding:8px 10px;border:1px solid #cfd8d2;border-radius:6px;font:inherit;background:#fff}
.btn{display:inline-block;padding:8px 14px;border-radius:6px;border:1px solid var(--green);background:var(--green);color:#fff;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.btn.sec{background:#fff;color:var(--green)}.btn.danger{background:#fff;color:var(--red);border-color:#e3b3ad}.btn.sm{padding:4px 10px;font-size:13px}
.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.notice{padding:10px 14px;border-radius:8px;margin-bottom:16px}.notice.ok{background:var(--green-bg);color:#14531f}.notice.err{background:var(--red-bg);color:#7d1f14}
.pill{display:inline-flex;align-items:center;gap:6px;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600}
.pill.ok{background:var(--green-bg);color:var(--green)}.pill.err{background:var(--red-bg);color:var(--red)}.pill.warn{background:var(--amber-bg);color:var(--amber)}.pill.muted{background:#eef1ef;color:var(--muted)}
.pill::before{content:"";width:8px;height:8px;border-radius:50%;background:currentColor}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:8px 6px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:var(--muted);font-weight:600}
.muted{color:var(--muted)}.small{font-size:12px}code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
pre{background:#f6f8f7;border:1px solid var(--line);border-radius:6px;padding:10px;white-space:pre-wrap;word-break:break-all;margin:6px 0}
.key{background:#fffbe8;border-color:#f0dc9a}
form.inline{display:inline-block;margin:0}th.pick,td.pick{width:28px;text-align:center}form.give{display:block;margin-top:6px}
.repo-grp{border:1px solid var(--line,#e3e7e4);border-radius:10px;padding:8px 10px;margin:8px 0}.repo-grp .repo-all{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0;font-weight:400}
.repo-grp.whole .checks{opacity:.45;pointer-events:none}tr.off td{opacity:.7}
.checks{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:4px 12px;margin-top:6px}.checks label{font-weight:400;margin:0;display:flex;gap:6px;align-items:center}
details summary{cursor:pointer;color:var(--green);font-weight:600}
.table-wrap{overflow-x:auto}
.wrap{max-width:1180px}
.langs{display:inline-flex;gap:2px;background:#e8eeea;border-radius:8px;padding:2px}.langs a{padding:3px 9px;border-radius:6px;color:var(--muted);text-decoration:none;font-size:12px;font-weight:600}.langs a[aria-current]{background:#fff;color:var(--text)}
.tabs-nav{display:flex;gap:4px;flex-wrap:wrap;margin:-4px 0 14px}.tabs-nav a{padding:5px 12px;border-radius:999px;color:var(--muted);text-decoration:none;font-size:13px;border:1px solid transparent}.tabs-nav a:hover{border-color:var(--line);background:#fff;color:var(--text)}
h2.sec{font-size:18px;margin:8px 0 12px}.sec-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;scroll-margin-top:12px}
.seg-wrap{flex-wrap:wrap;margin:0 0 12px}.seg .cnt{display:inline-block;min-width:1.6em;padding:0 6px;margin-left:4px;border-radius:999px;background:#d9e3dd;color:var(--text);font-size:11px;font-weight:600;text-align:center}.seg a[aria-selected=true] .cnt{background:var(--green-bg);color:var(--green)}.seg{display:inline-flex;gap:2px;background:#e8eeea;border-radius:8px;padding:2px}.seg a{padding:4px 12px;border-radius:6px;color:var(--muted);text-decoration:none;font-size:13px}.seg a[aria-selected=true]{background:#fff;color:var(--text);box-shadow:0 1px 2px rgba(0,0,0,.06)}
.kpis{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:10px;margin-bottom:16px}@media(max-width:980px){.kpis{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:520px){.kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
.kpi{--k:#1f8a5b;--kbg:#e3f4ea;position:relative;overflow:hidden;background:var(--card);border:1px solid var(--line);border-top:3px solid var(--k);border-radius:12px;padding:12px 14px}
.kpi::after{content:"";position:absolute;right:-24px;top:-24px;width:80px;height:80px;border-radius:50%;background:var(--kbg);opacity:.7;pointer-events:none}
.kpi--green{--k:#1f8a5b;--kbg:#e3f4ea}.kpi--blue{--k:#2563eb;--kbg:#e6eefc}.kpi--violet{--k:#7c3aed;--kbg:#efe8fd}.kpi--amber{--k:#d97706;--kbg:#fdf1e1}.kpi--teal{--k:#0d9488;--kbg:#e0f4f1}.kpi--rose{--k:#e11d48;--kbg:#fde7ec}
.kpi__top{display:flex;align-items:center;gap:8px;position:relative;z-index:1}.kpi__ico{display:inline-flex;width:28px;height:28px;border-radius:8px;align-items:center;justify-content:center;background:var(--kbg);color:var(--k)}.kpi__ico svg{width:16px;height:16px}
.kpi__label{color:var(--muted);font-size:13px}.kpi__row{display:flex;align-items:baseline;gap:6px;margin-top:8px;position:relative;z-index:1}.kpi__value{font-size:24px;font-weight:700;line-height:1.1}
.kpi__sub{font-size:12px;color:var(--muted);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.delta{font-size:12px;font-weight:600}.delta.up{color:#137a43}.delta.down{color:#b32d2e}
.legend{display:flex;gap:14px;font-size:12px;color:var(--muted)}.legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:5px;vertical-align:-1px}
.legend i.c,.chart .c{background:#b9d8c1;fill:#b9d8c1}.legend i.s,.chart .s{background:var(--green);fill:var(--green)}.legend i.dl{background:#d97706;border-radius:50%}.chart .dl{fill:#d97706;stroke:#fff;stroke-width:1.5}
.chart svg{width:100%;height:auto;display:block}.chart .grid line{stroke:var(--line);stroke-dasharray:2 3}.chart text{fill:var(--muted);font-size:11px}.chart .hit{fill:transparent}.chart .hit:hover{fill:rgba(0,0,0,.04)}
.tip-host{position:relative}.tip{position:absolute;display:none;pointer-events:none;background:var(--text);color:#fff;padding:6px 9px;border-radius:8px;font-size:12px;line-height:1.4;transform:translate(-50%,-100%);white-space:nowrap;z-index:5}
table.bars td{padding:0 6px;height:34px;vertical-align:middle}table.bars .n,th.n,td.n{text-align:right;white-space:nowrap}
.lbl{position:relative}.lbl .bar{position:absolute;left:0;top:5px;bottom:5px;background:#e3f1e7;border-radius:6px;z-index:0}.lbl .txt{position:relative;z-index:1;padding-left:8px}.lbl small{color:var(--muted);margin-left:4px}
.cc{display:inline-block;font-size:10px;font-weight:700;background:#eef1ef;color:var(--muted);border-radius:4px;padding:1px 4px;margin-right:6px;letter-spacing:.3px}
.empty{color:var(--muted);text-align:center;padding:18px 6px}
.map svg{width:100%;height:auto;display:block}.map path{fill:#e5ebe7;stroke:#fff;stroke-width:.4}.map path:hover{opacity:.75}
.map .l1,.map-legend .l1{fill:#cfe6d5;background:#cfe6d5}.map .l2,.map-legend .l2{fill:#9fcfad;background:#9fcfad}.map .l3,.map-legend .l3{fill:#5fae75;background:#5fae75}.map .l4,.map-legend .l4{fill:#247833;background:#247833}.map .l5,.map-legend .l5{fill:#14531f;background:#14531f}
.map-legend{display:flex;align-items:center;gap:3px;font-size:11px;color:var(--muted);margin:6px 0 8px}.map-legend i{width:22px;height:8px;border-radius:2px}.map-legend span{margin:0 4px}
.grid3{display:grid;gap:16px;grid-template-columns:repeat(3,minmax(0,1fr))}@media(max-width:900px){.grid3{grid-template-columns:1fr}}
.res-line{display:flex;justify-content:space-between;gap:8px;margin:10px 0 6px;font-size:13px}.res-line span{color:var(--muted)}
.meter{height:8px;background:#eef1ef;border-radius:99px;overflow:hidden}.meter i{display:block;height:100%;border-radius:99px;background:var(--green)}.meter.warn i{background:#d97706}.meter.err i{background:var(--red)}
.stack{display:flex;height:8px;background:#eef1ef;border-radius:99px;overflow:hidden;gap:1px}.stack i{display:block;height:100%}
table.mini td{padding:5px 2px;font-size:13px}.dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px}
.chips{position:relative;display:flex;flex-wrap:wrap;gap:6px;align-items:center;min-height:40px;padding:5px 6px;border:1px solid #cfd8d2;border-radius:6px;background:#fff;cursor:text}
.chips:focus-within{border-color:var(--green);box-shadow:0 0 0 2px #e6f4ea}
.chip{display:inline-flex;align-items:center;gap:4px;background:var(--green-bg);color:#14531f;border-radius:999px;padding:3px 4px 3px 10px;font-size:13px;font-weight:600}
.chip button{border:0;background:transparent;color:inherit;width:20px;height:20px;border-radius:50%;cursor:pointer;font-size:15px;line-height:1;padding:0}.chip button:hover{background:#c9e7d1}
.chip-in{flex:1;min-width:140px;border:0!important;outline:0;padding:4px!important;font:inherit;background:transparent}
.chip-dd{position:absolute;left:-1px;right:-1px;top:calc(100% + 4px);background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 10px 30px rgba(0,0,0,.12);max-height:260px;overflow:auto;z-index:20}
.banner{padding:10px 14px;border-radius:8px;margin-bottom:12px;border:1px solid}.banner.err{background:var(--red-bg);color:#7d1f14;border-color:#efc2bc}.banner.warn{background:var(--amber-bg);color:#6b4a00;border-color:#efd99a}.banner a{color:inherit;font-weight:600}
.switch-row{display:flex;gap:12px;align-items:flex-start;justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--line)}.switch-row p{margin:4px 0 0}.switch-row form{flex:none}
.seg-radio{display:flex;flex-wrap:wrap;gap:6px}.seg-radio label{display:inline-flex;gap:6px;align-items:center;margin:0;font-weight:500;padding:6px 12px;border:1px solid var(--line);border-radius:999px;cursor:pointer}.seg-radio label:has(input:checked){border-color:var(--green);background:var(--green-bg);color:#14531f}
label.check{display:flex;gap:8px;align-items:center;font-weight:400}
.chip .cc{background:#fff}
table.geo tr.has{cursor:pointer}table.geo tr.has:hover td{background:#f8faf9}table.geo .chev{font-style:normal;color:var(--muted);display:inline-block;margin-left:4px;transition:transform .15s}table.geo tr[aria-expanded=true] .chev{transform:rotate(90deg)}
tr.geo-detail>td{background:#f8faf9;padding:6px 10px 10px;height:auto}table.mini.pk{max-width:560px}table.mini.pk th{font-size:11px}.blk{color:var(--red);font-weight:600}
@media(max-width:640px){.hide-sm{display:none}.switch-row{flex-direction:column}table.geo td.lbl{max-width:140px}table.mini.pk td,table.mini.pk th{padding:5px 4px}table.geo .txt{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}table.geo .chev{display:none}}
.chip-dd div{padding:7px 10px;cursor:pointer;display:flex;justify-content:space-between;gap:8px}.chip-dd div.on,.chip-dd div:hover{background:var(--green-bg)}.chip-dd small{color:var(--muted)}.chip-dd .lock{font-size:11px;color:var(--amber);font-weight:600}.chip-dd .note{cursor:default;color:var(--muted);font-size:12px}.chip-dd .note:hover{background:none}
</style>
</head>
<body><div class="wrap">
<header>
	<h1>Flux Update Server <small><?php echo $e( VERSION ); ?></small></h1>
	<div class="row">
	<?php echo $this->lang_switch(); ?>
	<?php if ( '' !== $this->current_user() ) : ?>
		<form method="post"><?php echo $this->hidden( 'logout' ); ?><button class="btn sec sm"><?php echo __( 'Çıkış' ); ?></button></form>
	<?php endif; ?>
	</div>
</header>
<?php if ( $this->notice ) : ?>
	<div class="notice <?php echo $e( $this->notice_type ); ?>"><?php echo $e( $this->notice ); ?></div>
<?php endif; ?>
<?php call_user_func( $view, $args ); ?>
</div>
<script>
var L = <?php echo json_encode( array(
	'uniq'    => __( 'Tekil site' ),
	'checks'  => __( 'Kontrol' ),
	'dl'      => __( 'İndirme' ),
	'site'    => __( 'Site' ),
	'fail'    => __( 'Liste alınamadı' ),
	'pick'    => __( 'Depo seçin' ),
	'add'     => __( 'Depo ekle…' ),
	'remove'  => __( '%s kaldır' ),
	'repos'   => __( '%d depo · ' ),
	'enter'   => __( 'Enter ile ekleyin · ' ),
	'nomatch' => __( 'Eşleşen depo yok · ' ),
	'refresh' => __( 'Listeyi yenile' ),
), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ); ?>;
(function () {
	// Grafik ve harita ipucu.
	document.querySelectorAll('.tip-host').forEach(function (host) {
		var tip = host.querySelector('.tip');
		host.addEventListener('mousemove', function (ev) {
			var t = ev.target.getAttribute && ev.target.getAttribute('data-t');
			if (!t) { tip.style.display = 'none'; return; }
			var p = t.split('|'), r = host.getBoundingClientRect();
			tip.innerHTML = '';
			var b = document.createElement('b'); b.textContent = p[0]; tip.appendChild(b);
			var lines = p.length > 2 ? [L.uniq + ': ' + p[1], L.checks + ': ' + p[2], L.dl + ': ' + p[3]] : [L.site + ': ' + p[1]];
			lines.forEach(function (l) { tip.appendChild(document.createElement('br')); tip.appendChild(document.createTextNode(l)); });
			tip.style.left = (ev.clientX - r.left) + 'px';
			tip.style.top = (ev.clientY - r.top - 10) + 'px';
			tip.style.display = 'block';
		});
		host.addEventListener('mouseleave', function () { tip.style.display = 'none'; });
	});

	// Ülke trafiği: satır açılınca paketler.
	document.querySelectorAll('table.geo tr.geo-row.has').forEach(function (row) {
		function toggle() {
			var d = row.nextElementSibling; if (!d || !d.classList.contains('geo-detail')) return;
			d.hidden = !d.hidden; row.setAttribute('aria-expanded', d.hidden ? 'false' : 'true');
		}
		row.addEventListener('click', toggle);
		row.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); toggle(); } });
	});

	// Ülke seçici.
	document.querySelectorAll('.cc-pick').forEach(function (box) {
		var hidden = box.querySelector('input[type=hidden]'), input = box.querySelector('.chip-in');
		var opts = Array.prototype.map.call(document.querySelectorAll('#cc-list option'), function (o) { return o.value; });
		function values() { return Array.prototype.map.call(box.querySelectorAll('.chip'), function (c) { return c.getAttribute('data-v'); }); }
		function sync() { hidden.value = values().join(','); }
		function find(v) {
			v = v.trim(); if (!v) return null;
			var up = v.toUpperCase(), lo = v.toLowerCase();
			for (var i = 0; i < opts.length; i++) {
				var code = opts[i].slice(0, 2), name = opts[i].slice(5);
				if (up === code || up.slice(0, 5) === code + ' ·' || name.toLowerCase() === lo) return opts[i];
			}
			var hits = opts.filter(function (o) { return o.slice(5).toLowerCase().indexOf(lo) === 0; });
			return hits.length === 1 ? hits[0] : null;
		}
		function add(v) {
			var o = find(v); if (!o) return false;
			var code = o.slice(0, 2);
			if (values().indexOf(code) < 0) {
				var c = document.createElement('span'); c.className = 'chip'; c.setAttribute('data-v', code);
				var b = document.createElement('b'); b.className = 'cc'; b.textContent = code; c.appendChild(b);
				c.appendChild(document.createTextNode(o.slice(5)));
				var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', L.remove.replace('%s', code));
				c.appendChild(x); box.insertBefore(c, input); sync();
			}
			return true;
		}
		box.addEventListener('click', function (ev) {
			if (ev.target.tagName === 'BUTTON' && ev.target.parentNode.classList.contains('chip')) { ev.target.parentNode.remove(); sync(); return; }
			input.focus();
		});
		input.addEventListener('input', function () { if (opts.indexOf(input.value) >= 0 && add(input.value)) input.value = ''; });
		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter' || ev.key === ',') { ev.preventDefault(); if (add(input.value)) input.value = ''; }
			else if (ev.key === 'Backspace' && !input.value) { var ch = box.querySelectorAll('.chip'); if (ch.length) { ch[ch.length - 1].remove(); sync(); } }
		});
	});

	// Depo seçici.
	var repos = null;
	function load(fresh) {
		if (!repos || fresh) {
			repos = fetch(location.pathname + '?ajax=repos' + (fresh ? '&fresh=1' : ''), { credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.catch(function () { return { repos: [], error: L.fail }; });
		}
		return repos;
	}
	var valid = /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/;
	document.querySelectorAll('.chips:not(.cc-pick)').forEach(function (box) {
		var hidden = box.querySelector('input[type=hidden]'), input = box.querySelector('.chip-in'), dd = box.querySelector('.chip-dd');
		var mode = box.getAttribute('data-mode'), single = box.hasAttribute('data-single'), active = -1;
		function values() { return Array.prototype.map.call(box.querySelectorAll('.chip'), function (c) { return c.getAttribute('data-v'); }); }
		function sync() { hidden.value = values().join(', '); input.placeholder = single && values().length ? '' : (single ? L.pick : L.add); }
		function add(v) {
			v = v.trim().replace(/^https?:\/\/github\.com\//, '').replace(/\/+$/, '');
			if (!valid.test(v)) return false;
			if (values().some(function (x) { return x.toLowerCase() === v.toLowerCase(); })) return true;
			if (single) box.querySelectorAll('.chip').forEach(function (c) { c.remove(); });
			var c = document.createElement('span'); c.className = 'chip'; c.setAttribute('data-v', v); c.textContent = v;
			var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', L.remove.replace('%s', v));
			c.appendChild(x); box.insertBefore(c, input); sync(); return true;
		}
		box.addEventListener('click', function (ev) {
			if (ev.target.tagName === 'BUTTON' && ev.target.parentNode.classList.contains('chip')) { ev.target.parentNode.remove(); sync(); render(); return; }
			input.focus();
		});
		function render() {
			load(false).then(function (data) {
				if (document.activeElement !== input) return;
				var q = input.value.trim().toLowerCase(), have = values().map(function (v) { return v.toLowerCase(); });
				var list = (data.repos || []).filter(function (r) {
					if (mode === 'public' && r.private) return false;
					if (have.indexOf(r.name.toLowerCase()) >= 0) return false;
					return !q || r.name.toLowerCase().indexOf(q) >= 0 || (r.desc || '').toLowerCase().indexOf(q) >= 0;
				}).slice(0, 50);
				dd.innerHTML = ''; active = -1;
				list.forEach(function (r) {
					var d = document.createElement('div'); d.setAttribute('data-v', r.name);
					var l = document.createElement('span'); l.textContent = r.name;
					if (r.desc) { var sm = document.createElement('small'); sm.textContent = ' ' + r.desc; l.appendChild(sm); }
					d.appendChild(l);
					var k = document.createElement('span'); k.className = 'lock'; k.textContent = r.private ? 'private' : ''; d.appendChild(k);
					d.addEventListener('mousedown', function (ev) { ev.preventDefault(); add(r.name); input.value = ''; render(); });
					dd.appendChild(d);
				});
				var note = document.createElement('div'); note.className = 'note';
				note.textContent = data.error ? ('GitHub: ' + data.error) : (list.length ? L.repos.replace('%d', data.repos.length) : (valid.test(input.value.trim()) ? L.enter : L.nomatch));
				var re = document.createElement('a'); re.href = '#'; re.textContent = L.refresh;
				re.addEventListener('mousedown', function (ev) { ev.preventDefault(); load(true); render(); });
				note.appendChild(re); dd.appendChild(note);
				dd.hidden = false;
			});
		}
		input.addEventListener('focus', render);
		input.addEventListener('input', render);
		input.addEventListener('blur', function () { setTimeout(function () { dd.hidden = true; }, 120); });
		input.addEventListener('keydown', function (ev) {
			var items = dd.querySelectorAll('div[data-v]');
			if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
				ev.preventDefault();
				active = Math.max(0, Math.min(items.length - 1, active + (ev.key === 'ArrowDown' ? 1 : -1)));
				items.forEach(function (it, i) { it.classList.toggle('on', i === active); });
			} else if (ev.key === 'Enter' || ev.key === ',') {
				ev.preventDefault();
				var v = active >= 0 && items[active] ? items[active].getAttribute('data-v') : input.value;
				if (add(v)) { input.value = ''; render(); }
			} else if (ev.key === 'Backspace' && !input.value) {
				var chips = box.querySelectorAll('.chip'); if (chips.length) { chips[chips.length - 1].remove(); sync(); render(); }
			} else if (ev.key === 'Escape') { dd.hidden = true; }
		});
		sync();
	});
})();
</script>
</body></html>
		<?php
	}

	public function view_setup( array $args ): void {
		$configured = trim( (string) ( $this->config['setup_token'] ?? '' ) );
		$ready      = strlen( $this->setup_token() ) >= 16;
		?>
		<div class="card" style="max-width:460px">
			<h2><?php echo __( 'İlk kurulum' ); ?></h2>
			<p class="muted"><?php echo __( 'Yönetici hesabı için kurulum anahtarı gerekir. Anahtarı FLX_UPDATE_SETUP_TOKEN ile verin. Vermediyseniz sunucu bir kez üretip PHP hata günlüğüne yazar (Docker günlüğünde görünür) ve data/.setup-token dosyasına koyar. Dosya webden açılmaz; anahtar bu sayfada yazmaz. Kurulum bir kez yapılır.' ); ?></p>
			<?php if ( '' !== $configured && ! $ready ) : ?>
				<p class="notice err"><?php echo __( 'FLX_UPDATE_SETUP_TOKEN en az 16 karakter olmalı.' ); ?></p>
			<?php elseif ( ! $ready ) : ?>
				<p class="notice err"><?php echo __( 'data/ klasörüne yazılamadı. Klasörün yazılabilir olduğundan emin olun.' ); ?></p>
			<?php endif; ?>
			<form method="post" autocomplete="off">
				<input type="hidden" name="action" value="setup">
				<label><?php echo __( 'Kurulum anahtarı' ); ?></label><input type="password" name="setup_token" required autocomplete="off" minlength="16">
				<label><?php echo __( 'Kullanıcı adı' ); ?></label><input type="text" name="user" value="admin" required>
				<label><?php echo __( 'Parola (en az 10 karakter)' ); ?></label><input type="password" name="password" required minlength="10">
				<label><?php echo __( 'Parola tekrar' ); ?></label><input type="password" name="password2" required minlength="10">
				<?php echo $this->lang_field(); ?>
				<p><button class="btn"><?php echo __( 'Kurulumu tamamla' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public function view_login( array $args ): void {
		?>
		<div class="card" style="max-width:400px">
			<h2><?php echo __( 'Giriş' ); ?></h2>
			<form method="post">
				<input type="hidden" name="action" value="login">
				<label><?php echo __( 'Kullanıcı adı' ); ?></label><input type="text" name="user" required autocomplete="username">
				<label><?php echo __( 'Parola' ); ?></label><input type="password" name="password" required autocomplete="current-password">
				<?php echo $this->lang_field(); ?>
				<p><button class="btn"><?php echo __( 'Giriş yap' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public function view_login_2fa( array $args ): void {
		?>
		<div class="card" style="max-width:400px">
			<h2><?php echo __( 'İki adımlı doğrulama' ); ?></h2>
			<form method="post" autocomplete="off">
				<input type="hidden" name="action" value="login_2fa">
				<input type="hidden" name="tok" value="<?php echo self::e( (string) $args['tok'] ); ?>">
				<label><?php echo __( 'Doğrulama uygulamasındaki 6 haneli kod' ); ?></label>
				<input type="text" name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="20" style="letter-spacing:.2em">
				<p class="small muted"><?php echo __( 'Telefonunuz yoksa kurtarma kodlarından birini yazın (xxxxx-xxxxx).' ); ?></p>
				<?php echo $this->lang_field(); ?>
				<p><button class="btn"><?php echo __( 'Doğrula' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public function view_recovery( array $args ): void {
		?>
		<div class="card" style="max-width:520px">
			<h2><?php echo __( 'Kurtarma kodları' ); ?></h2>
			<p class="small"><?php echo __( 'Telefonunuza erişemezseniz bu kodlardan biriyle girersiniz. Her kod bir kez çalışır. Bu liste yalnız şimdi gösterilir; güvenli bir yere kaydedin.' ); ?></p>
			<pre style="font-size:16px;line-height:1.8;background:#f4f7f5;padding:12px;border-radius:6px"><?php echo self::e( implode( "\n", $args['codes'] ) ); ?></pre>
			<p><a class="btn" href="/admin"><?php echo __( 'Kaydettim' ); ?></a></p>
		</div>
		<?php
	}

	private function view_twofa(): void {
		$e       = array( __CLASS__, 'e' );
		$secret  = $this->totp_secret();
		$pending = (string) ( Settings::load( $this->data_dir )['totp_pending'] ?? '' );
		$left    = count( (array) ( Settings::load( $this->data_dir )['totp']['recovery'] ?? array() ) );
		?>
		<div class="card" id="twofa">
			<h2><?php echo __( 'İki adımlı doğrulama' ); ?></h2>
			<?php if ( '' !== $secret ) : ?>
				<p><span class="pill ok"><?php echo __( 'Açık' ); ?></span> <span class="small muted"><?php echo $e( _f( 'Kalan kurtarma kodu: %d', $left ) ); ?></span></p>
				<p class="small muted"><?php echo __( 'Kapatmak ya da yeni kurtarma kodları almak için parolanızı ve güncel bir kodu girin.' ); ?></p>
				<form method="post" autocomplete="off">
					<input type="hidden" name="action" value="totp_disable"><input type="hidden" name="csrf" value="<?php echo $e( $this->csrf() ); ?>">
					<label><?php echo __( 'Parola' ); ?></label><input type="password" name="password" required autocomplete="current-password">
					<label><?php echo __( 'Kod' ); ?></label><input type="text" name="code" required inputmode="numeric" autocomplete="one-time-code">
					<p class="row">
						<button class="btn sec sm"><?php echo __( 'Kapat' ); ?></button>
						<button class="btn sec sm" name="action" value="totp_recovery"><?php echo __( 'Yeni kurtarma kodları' ); ?></button>
					</p>
				</form>
			<?php elseif ( '' !== $pending ) : ?>
				<p class="small"><?php echo __( 'Doğrulama uygulamanızda (Google Authenticator, Authy, 1Password…) elle yeni hesap ekleyin, "zamana dayalı" anahtarı girin:' ); ?></p>
				<p><code style="font-size:16px;letter-spacing:.08em;user-select:all"><?php echo $e( trim( chunk_split( $pending, 4, ' ' ) ) ); ?></code></p>
				<p class="small muted"><?php echo __( 'Ya da bu bağlantıyı doğrulama uygulamasına açın:' ); ?> <code style="word-break:break-all;user-select:all"><?php echo $e( Totp::uri( $pending, $this->admin_user(), 'Flux Update Server' ) ); ?></code></p>
				<form method="post" autocomplete="off">
					<?php echo $this->hidden( 'totp_enable' ); ?>
					<label><?php echo __( 'Uygulamadaki 6 haneli kod' ); ?></label><input type="text" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="10">
					<p><button class="btn sm"><?php echo __( 'Doğrula ve aç' ); ?></button></p>
				</form>
			<?php else : ?>
				<p class="small muted"><?php echo __( 'Girişte parolaya ek olarak telefondaki doğrulama uygulamasından 6 haneli kod istenir.' ); ?></p>
				<form method="post"><?php echo $this->hidden( 'totp_start' ); ?><button class="btn sec sm"><?php echo __( 'Kurulumu başlat' ); ?></button></form>
			<?php endif; ?>
		</div>
		<?php
	}

	public function view_dashboard( array $args ): void {
		$e        = array( __CLASS__, 'e' );
		$token    = (string) $this->config['github_token'];
		$gh_error = '';
		$catalog  = array();
		$stable   = array();
		$has_pub  = (bool) $this->server->public_repos();
		if ( '' === $token && ! $has_pub ) {
			$gh_error = __( 'GitHub token girilmemiş.' );
		} else {
			try {
				// Sayfa GitHub'ı beklemez: süresi geçmiş olsa da önbellekteki liste basılır,
				// yenileme sayfa açıldıktan sonra ?ajax=releases ile yapılır.
				$catalog = $this->server->catalog( 'beta', null, true );
				$stable  = $this->server->catalog( 'stable', null, true );
			} catch ( \Throwable $ex ) {
				$gh_error = $this->server->test_github();
				$gh_error = $gh_error ? __( 'GitHub\'a erişilemedi: ' ) . $gh_error : __( 'GitHub release listesi okunamadı.' );
			}
		}
		$states = $this->server->site_states();
		$sites  = (array) $this->config['sites'];

		if ( ! empty( $this->config['lockdown'] ) ) {
			echo '<div class="banner err"><b>' . $e( __( 'Acil durdurma açık.' ) ) . '</b> ' . $e( __( 'Hiçbir siteye güncelleme, paket ya da uygulama dağıtılmıyor (503).' ) ) . ' <a href="#security">' . $e( __( 'Güvenlik' ) ) . '</a></div>';
		} elseif ( ! empty( $this->config['public_off'] ) ) {
			echo '<div class="banner warn"><b>' . $e( __( 'Anahtarsız dağıtım kapalı.' ) ) . '</b> ' . $e( __( 'Yalnız aktif site anahtarı olan siteler paket alıyor.' ) ) . ' <a href="#security">' . $e( __( 'Güvenlik' ) ) . '</a></div>';
		}
		if ( 'off' !== (string) $this->config['geo_mode'] && ! $this->server->geo()->status()['ok'] ) {
			echo '<div class="banner warn"><b>' . $e( __( 'Ülke erişimi açık ama ülke veritabanı yok.' ) ) . '</b> ' . $e( 'allow' === $this->config['geo_mode'] ? __( 'Ülkesi bilinmeyen istekler engelleniyor.' ) : __( 'Kural yalnız Cloudflare arkasındaki isteklerde çalışır.' ) ) . ' <a href="#security">' . $e( __( 'Güvenlik' ) ) . '</a></div>';
		}
		$conflicts = $this->server->owner_conflicts();
		if ( $conflicts ) {
			echo '<div class="banner warn"><b>' . $e( _f( '%d paket sahibi olmayan bir depodan yayınlandı.', count( $conflicts ) ) ) . '</b> ' . $e( __( 'Bu sürümler dağıtılmıyor; paketin sahibini kontrol edin.' ) ) . ' <a href="#packages">' . $e( __( 'Paketler' ) ) . '</a></div>';
		}

		// Yeni üretilen anahtar: yalnız bu yanıtta görünür.
		if ( ! empty( $args['new_key'] ) ) {
			$key = $args['new_key'];
			?>
			<div class="card" style="border-color:#e6cf7a">
				<h2><?php echo __( 'Yeni site anahtarı:' ); ?> <?php echo $e( $args['new_name'] ); ?></h2>
				<?php if ( ! empty( $args['issued'] ) ) : ?>
				<p><?php echo $e( _f( 'Site bu anahtarı bir sonraki güncelleme kontrolünde kendiliğinden alır (%d saat içinde, yalnız bu kurulum kimliği ve bir kez). Hemen almak için sitede Setup › Ayarlar › "Bağlantıyı test et". Elle girmeniz gerekmez.', Server::CLAIM_HOURS ) ); ?></p>
				<p><b><?php echo __( 'Şimdi erişimini seçin:' ); ?></b> <a href="#<?php echo $e( self::key_anchor( (string) $args['issued'] ) ); ?>"><?php echo __( 'Anahtarlı siteler' ); ?> › <?php echo $e( $args['new_name'] ); ?></a>. <?php echo __( 'Seçene kadar site yalnız public paketleri görür.' ); ?></p>
				<details><summary class="small"><?php echo __( 'Anahtarı elle girmek için göster' ); ?></summary>
				<?php endif; ?>
				<p><?php echo __( '<b>Bu anahtar bir daha gösterilmez.</b> Şimdi kopyalayın ve sitenin <b>WordPress › Setup › Ayarlar</b> ekranında <i>Site anahtarı</i> alanına yapıştırın. Sunucu adresi:' ); ?></p>
				<pre><?php echo $e( $this->server->base_url() ); ?></pre>
				<p><?php echo __( 'Site anahtarı:' ); ?></p>
				<pre class="key" id="newkey"><?php echo $e( $key ); ?></pre>
				<div class="row">
					<button class="btn sec sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('newkey').textContent);this.textContent=<?php echo $e( json_encode( __( 'Kopyalandı' ), JSON_UNESCAPED_UNICODE ) ); ?>"><?php echo __( 'Anahtarı kopyala' ); ?></button>
					<form method="post"><?php echo $this->hidden( 'test_key' ); ?><input type="hidden" name="key" value="<?php echo $e( $key ); ?>"><button class="btn sec sm"><?php echo __( 'Bu anahtarı test et' ); ?></button></form>
				</div>
				<p class="muted small"><?php echo __( 'Sunucu artık bu anahtarın yalnız özetini (sha256) saklar. Kaybederseniz siteyi silip yeni anahtar üretin.' ); ?></p>
				<?php if ( ! empty( $args['issued'] ) ) : ?></details><?php endif; ?>
			</div>
			<?php
		}

		if ( isset( $args['test_key'] ) ) {
			$this->view_key_test( (string) $args['test_key'], $catalog, $stable, $states );
		}
		$this->view_usage( $catalog );
		$this->view_security( $args );
		?>
		<h2 class="sec" id="settings"><?php echo __( 'Ayarlar' ); ?></h2>
		<div class="grid">
			<div class="card">
				<h2>GitHub</h2>
				<p>
					<?php if ( $gh_error ) : ?>
						<span class="pill err"><?php echo __( 'Bağlı değil' ); ?></span> <span class="small"><?php echo $e( $gh_error ); ?></span>
					<?php else : ?>
						<?php
						$n_pub = count( array_filter( $catalog, static function ( $r ) {
							return ! empty( $r['public'] );
						} ) );
						?>
						<span class="pill ok"><?php echo __( 'Bağlı' ); ?></span> <span class="small"><?php echo $e( _f( '%1$d paket okundu (%2$d private, %3$d public)', count( $catalog ), count( $catalog ) - $n_pub, $n_pub ) ); ?></span>
					<?php endif; ?>
				</p>
				<?php if ( '' === $token && $has_pub ) : ?>
					<p class="small muted"><?php echo __( 'Token yok: yalnız public depolar okunuyor.' ); ?></p>
				<?php endif; ?>
				<?php foreach ( $this->server->repo_errors() as $repo => $err ) : ?>
					<p class="small"><span class="pill err"><?php echo __( 'Okunamadı' ); ?></span> <?php echo $e( $repo . ': ' . $err ); ?></p>
				<?php endforeach; ?>
				<form method="post" autocomplete="off">
					<?php echo $this->hidden( 'save_github' ); ?>
					<label><?php echo __( 'Private depolar' ); ?> <span class="muted small"><?php echo __( '(paketleri yalnız site anahtarıyla)' ); ?></span></label>
					<?php $this->repo_chips( 'repo', implode( ', ', $this->server->private_repos() ), 'private' ); ?>
					<label><?php echo __( 'Public depolar' ); ?> <span class="muted small"><?php echo __( '(paketleri herkese anahtarsız; boşsa public güncelleme kapalı)' ); ?></span></label>
					<?php $this->repo_chips( 'public_repos', implode( ', ', $this->server->public_repos() ), 'public' ); ?>
					<?php
					$priv_pk = array_filter( $catalog, static function ( $r ) {
						return empty( $r['public'] );
					} );
					$pub_pk  = $this->server->public_packages();
					?>
					<?php if ( $priv_pk || $pub_pk ) : ?>
					<label><?php echo __( 'Herkese açık paketler' ); ?> <span class="muted small"><?php echo __( '(private depodaki bu paketler anahtarsız iner; ör. web sitesindeki indirme butonu için flx-setup)' ); ?></span></label>
					<input type="hidden" name="public_packages_sent" value="1">
					<div class="checks">
						<?php foreach ( $priv_pk as $slug => $r ) : ?>
							<label><input type="checkbox" name="public_packages[]" value="<?php echo $e( $slug ); ?>" <?php echo in_array( $slug, $pub_pk, true ) ? 'checked' : ''; ?>> <?php echo $e( $r['name'] ); ?></label>
						<?php endforeach; ?>
						<?php foreach ( array_diff( $pub_pk, array_keys( $priv_pk ) ) as $slug ) : ?>
							<label><input type="checkbox" name="public_packages[]" value="<?php echo $e( $slug ); ?>" checked> <?php echo $e( $slug ); ?></label>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<label><?php echo __( 'Uygulama deposu' ); ?> <span class="muted small"><?php echo __( '(masaüstü/mobil uygulama, tag v&lt;sürüm&gt;)' ); ?></span></label>
					<?php $this->repo_chips( 'app_repo', (string) ( $this->config['app_repo'] ?? '' ), 'app', true ); ?>
					<label><?php echo __( 'FluxWP masaüstü deposu' ); ?> <span class="muted small"><?php echo __( '(fluxapp-v&lt;sürüm&gt; yayınları; boşsa ilk private depo)' ); ?></span></label>
					<?php $this->repo_chips( 'fluxapp_repo', (string) ( $this->config['fluxapp_repo'] ?? '' ), 'app', true ); ?>
					<p class="small muted"><?php echo __( 'Liste GitHub\'dan gelir: token\'ın erişebildiği depolar ve bu sahiplerin public depoları. Listede olmayanı <code>owner/repo</code> yazıp Enter ile ekleyin.' ); ?></p>
					<label>Token <span class="muted small"><?php echo __( '(fine-grained, private depolar + uygulama deposu, Contents: Read-only)' ); ?></span></label>
					<input type="password" name="github_token" placeholder="<?php echo $token ? $e( _f( 'Kayıtlı: …%s (değiştirmek için yenisini yazın)', substr( $token, -4 ) ) ) : 'github_pat_…'; ?>">
					<p class="row"><button class="btn"><?php echo __( 'Kaydet ve test et' ); ?></button></p>
				</form>
				<form method="post"><?php echo $this->hidden( 'flush' ); ?><button class="btn sec sm"><?php echo __( 'Paketleri yeniden oku' ); ?></button></form>
			</div>

			<div class="card">
				<h2><?php echo __( 'Site ekle' ); ?></h2>
				<form method="post">
					<?php echo $this->hidden( 'add_site' ); ?>
					<label><?php echo __( 'Site adı' ); ?></label>
					<input type="text" name="name" placeholder="<?php echo $e( __( 'ör. Örnek Site' ) ); ?>" required>
					<?php $this->packages_field( $catalog, array() ); ?>
					<label><?php echo __( 'Kanal' ); ?></label>
					<select name="channel"><option value="stable"><?php echo __( 'Kararlı sürümler' ); ?></option><option value="beta"><?php echo __( 'Beta dahil' ); ?></option></select>
					<p><button class="btn"><?php echo __( 'Anahtar üret' ); ?></button></p>
				</form>
				<details>
					<summary><?php echo __( 'Var olan bir anahtarı test et' ); ?></summary>
					<form method="post" class="row" style="margin-top:8px">
						<?php echo $this->hidden( 'test_key' ); ?>
						<input type="password" name="key" placeholder="flxu_…" required style="flex:1;min-width:200px" autocomplete="off">
						<button class="btn sec"><?php echo __( 'Test et' ); ?></button>
					</form>
				</details>
			</div>
		</div>

		<div class="card" id="keys">
			<h2><?php echo __( 'Anahtarlı siteler' ); ?></h2>
			<?php if ( ! $sites ) : ?>
				<p class="muted"><?php echo __( 'Henüz site yok. "Site ekle" ile ilk anahtarı üretin.' ); ?></p>
			<?php else : ?>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Site' ); ?></th><th><?php echo __( 'Durum' ); ?></th><th><?php echo __( 'Kurulu paketler' ); ?></th><th><?php echo __( 'İzin' ); ?></th><th></th></tr>
				<?php foreach ( $sites as $hash => $conf ) : ?>
					<?php
					$off  = isset( $conf['active'] ) && ! $conf['active'];
					$pend = is_array( $conf['pending'] ?? null ) ? $conf['pending'] : null;
					$st  = $states[ $hash ] ?? array();
					$ts  = (int) ( $st['last_seen_ts'] ?? 0 );
					$pkg = array();
					foreach ( (array) ( $st['packages'] ?? array() ) as $slug => $ver ) {
						$latest = $catalog[ $slug ]['version'] ?? null;
						$old    = $latest && version_compare( (string) $ver, $latest, '<' );
						$pkg[]  = $e( $slug ) . ' <b style="color:' . ( $old ? 'var(--amber)' : 'var(--green)' ) . '">' . $e( $ver ) . '</b>' . ( $old ? ' <span class="muted">→ ' . $e( $latest ) . '</span>' : '' );
					}
					?>
					<tr id="<?php echo $e( self::key_anchor( (string) $hash ) ); ?>"<?php echo $off ? ' class="off"' : ''; ?>>
						<td><b><?php echo $e( $conf['name'] ?? '?' ); ?></b><br><span class="small muted"><?php echo $e( $st['url'] ?? '' ); ?></span>
							<?php if ( ! empty( $st['wp'] ) ) : ?><br><span class="small muted">WP <?php echo $e( $st['wp'] ); ?> · PHP <?php echo $e( $st['php'] ?? '' ); ?></span><?php endif; ?></td>
						<td>
							<?php if ( $off ) : ?>
								<span class="pill err"><?php echo __( 'Pasif' ); ?></span><br>
							<?php endif; ?>
							<?php if ( $pend && (int) $pend['exp'] < time() ) : ?>
								<span class="pill err"><?php echo __( 'Teslim süresi doldu' ); ?></span>
							<?php elseif ( $pend ) : ?>
								<span class="pill warn" title="<?php echo $e( __( 'Site bir sonraki kontrolde anahtarı kendiliğinden alacak.' ) ); ?>"><?php echo __( 'Teslim bekliyor' ); ?></span>
							<?php elseif ( ! $ts && empty( $st['last_seen'] ) ) : ?>
								<span class="pill muted"><?php echo __( 'Hiç bağlanmadı' ); ?></span>
							<?php elseif ( $ts && time() - $ts > 2 * DAY_SECONDS ) : ?>
								<span class="pill warn"><?php echo $e( _f( '%d gündür yok', (int) floor( ( time() - $ts ) / DAY_SECONDS ) ) ); ?></span>
							<?php else : ?>
								<span class="pill ok"><?php echo __( 'Bağlı' ); ?></span>
							<?php endif; ?>
							<br><span class="small muted"><?php echo $e( $st['last_seen'] ?? '' ); ?></span>
						</td>
						<td class="small"><?php echo $pkg ? implode( '<br>', $pkg ) : '<span class="muted">—</span>'; ?></td>
						<td class="small"><?php echo $this->scope_label( $conf, $catalog ); ?><br><span class="muted"><?php echo 'beta' === ( $conf['channel'] ?? '' ) ? __( 'Beta dahil' ) : __( 'Kararlı' ); ?></span></td>
						<td>
							<?php if ( 'panel' === ( $conf['source'] ?? '' ) ) : ?>
								<form method="post" class="inline">
									<?php echo $this->hidden( 'toggle_site' ); ?>
									<input type="hidden" name="hash" value="<?php echo $e( $hash ); ?>">
									<input type="hidden" name="on" value="<?php echo $off ? '1' : ''; ?>">
									<button class="btn sm <?php echo $off ? '' : 'sec'; ?>"><?php echo $off ? __( 'Aktif yap' ) : __( 'Pasif yap' ); ?></button>
								</form>
								<details<?php echo ( $args['issued'] ?? '' ) === $hash ? ' open' : ''; ?>><summary><?php echo __( 'Erişimi düzenle' ); ?></summary>
									<form method="post" style="min-width:240px">
										<?php echo $this->hidden( 'update_site' ); ?>
										<input type="hidden" name="hash" value="<?php echo $e( $hash ); ?>">
										<label><?php echo __( 'Ad' ); ?></label><input type="text" name="name" value="<?php echo $e( $conf['name'] ?? '' ); ?>">
										<?php $this->packages_field( $catalog, $conf['packages'] ?? array(), (array) ( $conf['repos'] ?? array() ) ); ?>
										<label><?php echo __( 'Kanal' ); ?></label>
										<select name="channel"><option value="stable"><?php echo __( 'Kararlı' ); ?></option><option value="beta" <?php echo 'beta' === ( $conf['channel'] ?? '' ) ? 'selected' : ''; ?>><?php echo __( 'Beta dahil' ); ?></option></select>
										<p><button class="btn sm"><?php echo __( 'Kaydet' ); ?></button></p>
									</form>
									<form method="post" onsubmit="return confirm(<?php echo $e( json_encode( __( 'Bu site silinsin mi? Anahtarı hemen geçersiz olur.' ), JSON_UNESCAPED_UNICODE ) ); ?>)">
										<?php echo $this->hidden( 'delete_site' ); ?>
										<input type="hidden" name="hash" value="<?php echo $e( $hash ); ?>">
										<button class="btn danger sm"><?php echo __( 'Siteyi sil' ); ?></button>
									</form>
								</details>
							<?php else : ?>
								<span class="small muted"><?php echo __( 'config.php\'den' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table></div>
			<?php endif; ?>
		</div>

		<div class="card" id="packages">
			<h2><?php echo __( 'Paketler' ); ?></h2>
			<?php if ( ! $catalog ) : ?>
				<p class="muted"><?php echo __( 'Paket yok. Depoları ve (private depo için) GitHub token\'ı girin; depoda release yoksa bir pakete sürüm çıkın.' ); ?></p>
			<?php else : ?>
			<?php $cats = CatalogMeta::categories( $this->config ); ?>
			<?php if ( $conflicts ) : ?>
				<div class="banner warn">
					<b><?php echo __( 'Sahibi olmayan depodan gelen sürümler dağıtılmıyor' ); ?></b>
					<p class="small"><?php echo __( 'Bir paketi yalnız sahibi depo dağıtır. Aşağıdaki depolar başka bir deponun paketiyle aynı adda sürüm çıkardı; bu sürümler hiçbir siteye gitmez. Paketi o depoya siz taşıdıysanız sahibini değiştirin; taşımadıysanız o depoyu ve yazma yetkisi olanları kontrol edin.' ); ?></p>
					<div class="table-wrap"><table>
						<tr><th><?php echo __( 'Paket' ); ?></th><th><?php echo __( 'Sahibi' ); ?></th><th><?php echo __( 'Dağıtılmayan' ); ?></th><th></th></tr>
						<?php foreach ( $conflicts as $c ) : ?>
							<tr>
								<td><b><?php echo $e( $c['slug'] ); ?></b></td>
								<td class="small"><?php echo $e( $c['owner'] ); ?></td>
								<td class="small"><?php echo $e( $c['repo'] ); ?> · <?php echo $e( $c['version'] ); ?> · <?php echo $e( str_replace( 'T', ' ', substr( $c['published_at'], 0, 16 ) ) ); ?></td>
								<td><form method="post" class="inline" onsubmit="return confirm(<?php echo $e( json_encode( _f( '%1$s paketinin sahibi %2$s olsun mu? Siteler bundan sonra bu paketi yalnız o depodan alır.', $c['slug'], $c['repo'] ), JSON_UNESCAPED_UNICODE ) ); ?>)"><?php echo $this->hidden( 'set_owner' ); ?><input type="hidden" name="slug" value="<?php echo $e( $c['slug'] ); ?>"><input type="hidden" name="repo" value="<?php echo $e( $c['repo'] ); ?>"><button class="btn sec sm"><?php echo __( 'Sahibi bu depo yap' ); ?></button></form></td>
							</tr>
						<?php endforeach; ?>
					</table></div>
				</div>
			<?php endif; ?>
			<p class="small muted"><?php echo __( 'Configure wizard placement here. Package descriptions, icons and images are synchronized from GitHub below.' ); ?></p>
			<p class="small muted"><?php echo __( 'Yeni paket için sunucuyu güncellemek gerekmez: kategori, sıra ve önerilen bilgisi eklentinin başlığından (Flux Category, Flux Order, Flux Recommended) sürümle gelir. Burada değiştirdiğiniz değer onu ezer. Kapalı işaretli paket sitelere hiç gitmez.' ); ?></p>
			<form method="post">
			<?php echo $this->hidden( 'save_pkg_meta' ); ?>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Paket' ); ?></th><th><?php echo __( 'Erişim' ); ?></th><th><?php echo __( 'Tür' ); ?></th><th><?php echo __( 'Son sürüm' ); ?></th><th><?php echo __( 'Yayın' ); ?></th><th><?php echo __( 'Sihirbaz kategorisi' ); ?></th><th><?php echo __( 'Sıra' ); ?></th><th><?php echo __( 'Önerilen' ); ?></th><th title="<?php echo $e( __( 'Kapalı paket sitelere gitmez: listede görünmez, güncelleme ve indirme verilmez. Kurulu olan sitede çalışmaya devam eder.' ) ); ?>"><?php echo __( 'Kapalı' ); ?></th></tr>
				<?php foreach ( $catalog as $slug => $r ) : ?>
					<?php $pm = CatalogMeta::package( $this->config, (string) $slug, $r ); ?>
					<tr>
						<td><b><?php echo $e( $r['name'] ); ?></b><br><span class="small muted"><?php echo $e( $slug ); ?></span></td>
						<td><?php echo $this->server->is_public( $r ) ? '<span class="pill ok">Public</span>' : '<span class="pill muted">' . __( 'Anahtarla' ) . '</span>'; ?><br><span class="small muted"><?php echo $e( $r['repo'] ?? '' ); ?></span></td>
						<td><?php echo 'theme' === $r['type'] ? __( 'Tema' ) : __( 'Eklenti' ); ?></td>
						<td><?php echo $e( $r['version'] ); ?><?php echo ( isset( $stable[ $slug ] ) && $stable[ $slug ]['version'] === $r['version'] ) ? '' : ' <span class="pill warn">beta</span>'; ?></td>
						<td class="small"><?php echo $e( str_replace( 'T', ' ', substr( $r['published_at'], 0, 16 ) ) ); ?></td>
						<?php if ( 'plugin' === $r['type'] ) : ?>
							<td><select name="pkg[<?php echo $e( $slug ); ?>][category]">
								<option value=""><?php echo __( 'Diğer' ); ?></option>
								<?php foreach ( $cats as $c ) : ?>
									<option value="<?php echo $e( $c['key'] ); ?>"<?php echo $pm['category'] === $c['key'] ? ' selected' : ''; ?>><?php echo $e( $c['name'][ I18n::lang() ] ?? ( $c['name']['en'] ?? $c['key'] ) ); ?></option>
								<?php endforeach; ?>
							</select></td>
							<td><input type="number" name="pkg[<?php echo $e( $slug ); ?>][order]" min="0" max="9999" value="<?php echo (int) $pm['order']; ?>" style="width:5.5em"></td>
							<td><input type="checkbox" name="pkg[<?php echo $e( $slug ); ?>][rec]" value="1"<?php echo $pm['rec'] ? ' checked' : ''; ?>></td>
						<?php else : ?>
							<td class="muted">—</td><td></td><td></td>
						<?php endif; ?>
						<td><input type="checkbox" name="pkg[<?php echo $e( $slug ); ?>][off]" value="1"<?php echo $pm['off'] ? ' checked' : ''; ?>></td>
					</tr>
				<?php endforeach; ?>
			</table></div>
			<p class="row"><button class="btn sec sm"><?php echo __( 'Kaydet' ); ?></button></p>
			</form>
			<?php endif; ?>
		</div>

		<div class="card" id="categories">
			<h2><?php echo __( 'Kurulum sihirbazı kategorileri' ); ?></h2>
			<p class="small muted"><?php echo __( 'Her kategori sihirbazda bir ekrandır; küçük sıra önce gelir. Ad ve açıklama sitenin diline göre (TR/EN) gösterilir. Bir kategoriyi silmek için anahtarını boşaltın; yeni kategori için son satırı doldurun.' ); ?></p>
			<form method="post">
			<?php echo $this->hidden( 'save_categories' ); ?>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Anahtar' ); ?></th><th><?php echo __( 'Sıra' ); ?></th><th><?php echo __( 'Ad' ); ?> (EN / TR)</th><th><?php echo __( 'Açıklama' ); ?> (EN / TR)</th></tr>
				<?php foreach ( array_merge( CatalogMeta::categories( $this->config ), array( array( 'key' => '', 'order' => '', 'name' => array(), 'lead' => array() ) ) ) as $i => $c ) : ?>
					<tr>
						<td><input type="text" name="cat[<?php echo (int) $i; ?>][key]" value="<?php echo $e( $c['key'] ); ?>" pattern="[a-z0-9_-]*" maxlength="32" style="width:8em"></td>
						<td><input type="number" name="cat[<?php echo (int) $i; ?>][order]" min="0" max="9999" value="<?php echo $e( $c['order'] ); ?>" style="width:5.5em"></td>
						<td><?php foreach ( I18n::LANGS as $l => $ln ) : ?><input type="text" name="cat[<?php echo (int) $i; ?>][name][<?php echo $e( $l ); ?>]" value="<?php echo $e( $c['name'][ $l ] ?? '' ); ?>" placeholder="<?php echo $e( strtoupper( $l ) ); ?>" maxlength="200"><?php endforeach; ?></td>
						<td><?php foreach ( I18n::LANGS as $l => $ln ) : ?><input type="text" name="cat[<?php echo (int) $i; ?>][lead][<?php echo $e( $l ); ?>]" value="<?php echo $e( $c['lead'][ $l ] ?? '' ); ?>" placeholder="<?php echo $e( strtoupper( $l ) ); ?>" maxlength="200"><?php endforeach; ?></td>
					</tr>
				<?php endforeach; ?>
			</table></div>
			<p class="row"><button class="btn sec sm"><?php echo __( 'Kaydet' ); ?></button> <button class="btn sec sm" name="reset" value="1"><?php echo __( 'Varsayılana dön' ); ?></button></p>
			</form>
		</div>
		<?php $this->view_previews( $catalog ); ?>
		<?php if ( $catalog && $this->server->releases_stale() ) : ?>
		<script>window.fetch && fetch(location.pathname + '?ajax=releases', { credentials: 'same-origin' }).catch(function () {});</script>
		<?php endif; ?>


		<div class="grid">
			<div class="card">
				<h2><?php echo __( 'Anında yayın (isteğe bağlı)' ); ?></h2>
				<p class="small muted"><?php echo _f( 'Yeni sürüm en geç 5 dakikada görünür. Anında görünsün isterseniz bu secret\'ı paket deposunun Settings › Secrets › Actions bölümüne <code>UPDATE_WEBHOOK_SECRET</code> adıyla ekleyin; repo değişkeni <code>UPDATE_SERVER</code> = <code>%s</code>.', $e( $this->server->base_url() ) ); ?></p>
				<?php if ( ! empty( $args['new_webhook_secret'] ) ) : ?>
					<p><?php echo __( '<b>Bu secret bir daha gösterilmez.</b> Şimdi kopyalayıp GitHub\'a ekleyin.' ); ?></p>
					<pre class="key" id="newwh"><?php echo $e( (string) $args['new_webhook_secret'] ); ?></pre>
					<p><button class="btn sec sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('newwh').textContent);this.textContent=<?php echo $e( json_encode( __( 'Kopyalandı' ), JSON_UNESCAPED_UNICODE ) ); ?>"><?php echo __( 'Secret\'ı kopyala' ); ?></button></p>
				<?php elseif ( '' !== (string) $this->config['webhook_secret'] ) : ?>
					<p><code><?php echo $e( self::secret_mask( (string) $this->config['webhook_secret'] ) ); ?></code></p>
					<p class="small muted"><?php echo __( 'Kayıtlı secret\'ın tamamı gösterilmez. Değiştirmek için yenisini üretin.' ); ?></p>
				<?php endif; ?>
				<form method="post"><?php echo $this->hidden( 'gen_webhook' ); ?><button class="btn sec sm"><?php echo empty( $this->config['webhook_secret'] ) ? __( 'Secret üret' ) : __( 'Yeni secret üret' ); ?></button></form>
			</div>
			<div class="card">
				<h2><?php echo __( 'Dosyalar' ); ?></h2>
				<?php $zs = $this->server->zip_stats(); ?>
				<p class="small"><?php echo $e( _f( '%d zip', (int) $zs['files'] ) ); ?>, <?php echo $e( self::size( $zs['bytes'] ) ); ?></p>
				<p class="small muted"><?php echo __( 'Her paketin son sürümleri sunucuda saklanır. Daha eski bir sürüm istenirse GitHub release\'ten yeniden indirilir ve son indirmeden sonra belirtilen süre dolunca silinir. Temizlik saatte bir kendiliğinden yapılır.' ); ?></p>
				<form method="post">
					<?php echo $this->hidden( 'save_zips' ); ?>
					<label><?php echo __( 'Paket başına saklanan sürüm' ); ?></label>
					<input type="number" name="zip_keep" min="1" max="50" value="<?php echo (int) ( $this->config['zip_keep'] ?? 5 ); ?>">
					<label><?php echo __( 'Eski sürüm kaç saat sonra silinsin' ); ?></label>
					<input type="number" name="zip_temp_hours" min="1" max="720" value="<?php echo (int) ( $this->config['zip_temp_hours'] ?? 24 ); ?>">
					<p class="row"><button class="btn sec sm"><?php echo __( 'Kaydet' ); ?></button></p>
				</form>
				<form method="post"><?php echo $this->hidden( 'prune_zips' ); ?><button class="btn sec sm"><?php echo __( 'Şimdi temizle' ); ?></button></form>
			</div>
			<div class="card">
				<h2><?php echo __( 'Parola değiştir' ); ?></h2>
				<form method="post" autocomplete="off">
					<?php echo $this->hidden( 'change_password' ); ?>
					<label><?php echo __( 'Yeni parola' ); ?></label><input type="password" name="password" minlength="10" required>
					<label><?php echo __( 'Tekrar' ); ?></label><input type="password" name="password2" minlength="10" required>
					<p><button class="btn sec sm"><?php echo __( 'Değiştir' ); ?></button></p>
				</form>
			</div>
		</div>
		<?php $this->view_twofa(); ?>
		<?php $this->view_announcements(); ?>
		<?php $this->view_manager_keys( $args ); ?>
		<?php $this->view_ota( $args ); ?>
		<?php
	}

	/** Beta: seçili cihazlar ve site kullanıcıları beta kanalındaki güncellemeyi önce alır. */
	private function view_ota_beta( string $brand, array $b ): void {
		$e = array( __CLASS__, 'e' );
		?>
		<h3 id="ota-beta"><?php echo __( 'Beta: önce kimler alsın' ); ?></h3>
		<p class="small muted"><?php echo __( 'Güncellemeyi Actions\'ta <code>beta</code> kanalına yayınlayın; buradaki cihazlar ve kullanıcılar onu alır, diğer herkes kararlıda kalır. Beğenince "Kararlıya al". Cihaz kodu uygulamada Ayarlar › Hakkında altında görünür.' ); ?></p>
		<?php if ( $b['devices'] ) : ?>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Cihaz' ); ?></th><th><?php echo __( 'Hesaplar' ); ?></th><th><?php echo __( 'Son görüldü' ); ?></th><th><?php echo __( 'Beta' ); ?></th></tr>
				<?php foreach ( array_slice( $b['devices'], 0, 50 ) as $d ) : ?>
					<?php $direct = in_array( $d['id'], $b['beta']['devices'], true ); ?>
					<tr>
						<td class="small"><b><?php echo $e( '' !== $d['name'] ? $d['name'] : $d['platform'] ); ?></b><br><code><?php echo $e( substr( $d['id'], 0, 8 ) ); ?></code> · <?php echo $e( $d['platform'] ); ?></td>
						<td class="small"><?php echo $d['accounts'] ? $e( implode( ', ', $d['accounts'] ) ) : '<span class="muted">—</span>'; ?></td>
						<td class="small"><?php echo $e( self::ago( $d['last'] ) ); ?></td>
						<td>
							<form method="post" action="#ota-beta" class="inline">
								<?php echo $this->hidden( 'ota_beta_device' ); ?>
								<input type="hidden" name="brand" value="<?php echo $e( $brand ); ?>"><input type="hidden" name="device" value="<?php echo $e( $d['id'] ); ?>"><input type="hidden" name="on" value="<?php echo $direct ? '' : '1'; ?>">
								<button class="btn <?php echo $direct ? '' : 'sec '; ?>sm"><?php echo $direct ? __( 'Beta: açık' ) : __( 'Betaya al' ); ?></button>
							</form>
							<?php if ( ! $direct && $d['beta'] ) : ?><span class="small muted"><?php echo __( 'kullanıcıdan' ); ?></span><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table></div>
		<?php else : ?>
			<p class="small muted"><?php echo __( 'Henüz cihaz kaydı yok: uygulama ilk güncelleme kontrolünde görünür.' ); ?></p>
		<?php endif; ?>
		<form method="post" action="#ota-beta">
			<?php echo $this->hidden( 'ota_beta_accounts' ); ?>
			<input type="hidden" name="brand" value="<?php echo $e( $brand ); ?>">
			<label><?php echo __( 'Beta kullanıcılar (her satıra site#kullanıcıNo, ör. fluxwp.com#1)' ); ?></label>
			<textarea name="accounts" rows="3" style="width:100%;font-family:monospace" placeholder="fluxwp.com#1"><?php echo $e( implode( "\n", $b['beta']['accounts'] ) ); ?></textarea>
			<p class="row"><button class="btn sec sm"><?php echo __( 'Kaydet' ); ?></button></p>
		</form>
		<?php
	}

	/** Mobil OTA (Expo Updates): yayın anahtarı, imza sertifikası, kanal/runtime başına etkin güncelleme. */
	private function view_ota( array $args ): void {
		$e     = array( __CLASS__, 'e' );
		$set   = Settings::load( $this->data_dir );
		$expo  = new Expo( $this->server, $this->config );
		$all   = $expo->overview();
		$cert  = (string) ( $set['ota_cert'] ?? '' );
		$env_c = '' === $cert && '' !== (string) ( $this->config['ota_cert'] ?? '' );
		?>
		<div class="card" id="ota">
			<h2><?php echo __( 'OTA güncellemeleri (mobil + masaüstü)' ); ?></h2>
			<p class="small muted"><?php echo _f( 'Mobil uygulama (expo-updates) JS ve görsel güncellemelerini, masaüstü uygulaması (macos, windows, linux) panel paketini mağazaya ya da yeni kuruluma gitmeden buradan alır. Uygulamadaki adres: <code>%s</code>. Güncellemeleri GitHub Actions imzalayıp yükler; imza anahtarı bu sunucuda durmaz.', $e( $this->server->base_url() . '/v1/expo/flux/manifest' ) ); ?></p>
			<h3><?php echo __( 'Yayın anahtarı' ); ?></h3>
			<?php if ( ! empty( $args['new_ota_key'] ) ) : ?>
				<p><?php echo __( '<b>Bu anahtar bir daha gösterilmez.</b> FluxWP/FluxWP deposunda Settings › Secrets › Actions altına <code>FLUX_OTA_PUBLISH_KEY</code> adıyla ekleyin.' ); ?></p>
				<pre class="key" id="newota"><?php echo $e( (string) $args['new_ota_key'] ); ?></pre>
				<p><button class="btn sec sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('newota').textContent);this.textContent=<?php echo $e( json_encode( __( 'Kopyalandı' ), JSON_UNESCAPED_UNICODE ) ); ?>"><?php echo __( 'Anahtarı kopyala' ); ?></button></p>
			<?php elseif ( ! empty( $set['ota_key_hash'] ) ) : ?>
				<p><code>flxota_…<?php echo $e( (string) ( $set['ota_key_hint'] ?? '' ) ); ?></code> <span class="small muted"><?php echo $e( gmdate( 'Y-m-d H:i', (int) ( $set['ota_key_created'] ?? 0 ) ) ); ?> UTC</span></p>
			<?php elseif ( $expo->key_hashes() ) : ?>
				<p class="small"><?php echo __( 'Anahtar ortam değişkeninden geliyor (FLX_UPDATE_OTA_KEY).' ); ?></p>
			<?php else : ?>
				<p class="small muted"><?php echo __( 'Anahtar yok: yayın kapalı. Cihazlara güncelleme sunulmaz.' ); ?></p>
			<?php endif; ?>
			<form method="post" action="#ota"><?php echo $this->hidden( 'gen_ota_key' ); ?><button class="btn sec sm"><?php echo empty( $set['ota_key_hash'] ) ? __( 'Yayın anahtarı üret' ) : __( 'Yeni yayın anahtarı üret' ); ?></button></form>

			<h3><?php echo __( 'İmza sertifikası' ); ?></h3>
			<p class="small muted"><?php echo __( 'Uygulamaya gömülü sertifikanın aynısı (brands/&lt;marka&gt;/ota-certificate.pem). Kayıtlıysa yanlış anahtarla imzalanmış yayın sunucuda reddedilir. Asıl doğrulamayı uygulama yapar.' ); ?></p>
			<?php if ( '' !== $cert || $env_c ) : ?>
				<?php $info = function_exists( 'openssl_x509_parse' ) ? @openssl_x509_parse( '' !== $cert ? $cert : (string) $this->config['ota_cert'] ) : false; ?>
				<p class="small"><?php echo __( 'Kayıtlı' ); ?><?php if ( is_array( $info ) ) : ?>: <code><?php echo $e( (string) ( $info['subject']['CN'] ?? '' ) ); ?></code>, <?php echo $e( _f( '%s tarihine kadar', gmdate( 'Y-m-d', (int) ( $info['validTo_time_t'] ?? 0 ) ) ) ); ?><?php endif; ?><?php echo $env_c ? ' (FLX_UPDATE_OTA_CERT)' : ''; ?></p>
			<?php endif; ?>
			<form method="post" action="#ota">
				<?php echo $this->hidden( 'save_ota_cert' ); ?>
				<textarea name="ota_cert" rows="4" style="width:100%;font-family:monospace" placeholder="-----BEGIN CERTIFICATE-----"><?php echo $e( $cert ); ?></textarea>
				<p class="row"><button class="btn sec sm"><?php echo __( 'Kaydet' ); ?></button></p>
			</form>

			<?php foreach ( $all as $brand => $b ) : ?>
				<h3><?php echo $e( $brand ); ?> <span class="small muted"><?php echo $e( self::size( (int) $b['disk'] ) ); ?></span></h3>
				<div class="table-wrap"><table>
					<tr><th><?php echo __( 'Kanal' ); ?></th><th><?php echo __( 'Platform' ); ?></th><th><?php echo __( 'Runtime' ); ?></th><th><?php echo __( 'Sunulan' ); ?></th><th><?php echo __( 'Cihaz son sordu' ); ?></th><th></th></tr>
					<?php foreach ( $b['rows'] as $r ) : ?>
						<?php
						$cur = null;
						foreach ( $r['history'] as $h ) {
							if ( $h['id'] === $r['active'] ) {
								$cur = $h;
							}
						}
						?>
						<tr>
							<td><?php echo $e( $r['channel'] ); ?></td>
							<td><?php echo $e( $r['platform'] ); ?></td>
							<td class="small"><code title="<?php echo $e( $r['runtime'] ); ?>"><?php echo $e( strlen( $r['runtime'] ) > 14 ? substr( $r['runtime'], 0, 12 ) . '…' : $r['runtime'] ); ?></code></td>
							<td class="small">
								<?php if ( $cur ) : ?>
									<b><?php echo $e( '' !== $cur['message'] ? $cur['message'] : substr( $cur['id'], 0, 8 ) ); ?></b><br><span class="muted"><?php echo $e( gmdate( 'Y-m-d H:i', $cur['published'] ) ); ?> UTC · <?php echo $e( self::size( $cur['bytes'] ) ); ?><?php echo '' !== $cur['commit'] ? ' · ' . $e( substr( $cur['commit'], 0, 7 ) ) : ''; ?></span>
								<?php elseif ( $r['rollback'] ) : ?>
									<?php echo __( 'Gömülü sürüme dönüş' ); ?>
								<?php else : ?>
									<span class="muted"><?php echo __( 'Durduruldu (güncelleme sunulmuyor)' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="small"><?php echo $e( self::ago( $r['seen'] ) ); ?></td>
							<td>
								<form method="post" action="#ota" class="row" style="gap:6px;flex-wrap:nowrap">
									<?php echo $this->hidden( 'ota_activate' ); ?>
									<input type="hidden" name="brand" value="<?php echo $e( $brand ); ?>"><input type="hidden" name="channel" value="<?php echo $e( $r['channel'] ); ?>"><input type="hidden" name="platform" value="<?php echo $e( $r['platform'] ); ?>"><input type="hidden" name="runtime" value="<?php echo $e( $r['runtime'] ); ?>">
									<select name="id">
										<?php foreach ( $r['history'] as $h ) : ?>
											<option value="<?php echo $e( $h['id'] ); ?>"<?php echo $h['id'] === $r['active'] ? ' selected' : ''; ?>><?php echo $e( gmdate( 'm-d H:i', $h['published'] ) . ' ' . ( '' !== $h['message'] ? mb_substr( $h['message'], 0, 30 ) : substr( $h['id'], 0, 8 ) ) ); ?></option>
										<?php endforeach; ?>
										<option value=""<?php echo '' === $r['active'] ? ' selected' : ''; ?>><?php echo __( 'Durdur' ); ?></option>
									</select>
									<button class="btn sec sm"><?php echo __( 'Uygula' ); ?></button>
								</form>
								<?php if ( Expo::BETA === $r['channel'] && $cur ) : ?>
									<form method="post" action="#ota" style="margin-top:6px">
										<?php echo $this->hidden( 'ota_promote' ); ?>
										<input type="hidden" name="brand" value="<?php echo $e( $brand ); ?>"><input type="hidden" name="platform" value="<?php echo $e( $r['platform'] ); ?>"><input type="hidden" name="runtime" value="<?php echo $e( $r['runtime'] ); ?>">
										<button class="btn sm"><?php echo __( 'Kararlıya al' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php foreach ( $b['seen_only'] as $r ) : ?>
						<tr class="muted"><td><?php echo $e( $r['channel'] ); ?></td><td><?php echo $e( $r['platform'] ); ?></td><td class="small"><code title="<?php echo $e( $r['runtime'] ); ?>"><?php echo $e( strlen( $r['runtime'] ) > 14 ? substr( $r['runtime'], 0, 12 ) . '…' : $r['runtime'] ); ?></code></td><td class="small"><?php echo __( 'Bu runtime için yayın yok' ); ?></td><td class="small"><?php echo $e( self::ago( $r['seen'] ) ); ?></td><td></td></tr>
					<?php endforeach; ?>
				</table></div>
				<?php $this->view_ota_beta( $brand, $b ); ?>
			<?php endforeach; ?>
			<p class="small muted"><?php echo __( 'Gömülü sürüme dönüş imza ister; GitHub Actions\'taki "Mobile OTA update" ya da "Desktop OTA update" iş akışından action=rollback ile yapılır. Buradaki seçim geçmişteki imzalı bir güncellemeyi yeniden sunar.' ); ?></p>
		</div>
		<?php
	}

	/** Yönetici anahtarları: bu sunucuyu yönetici API'siyle başka bir panelden yöneten anahtarlar. */
	private function view_announcements(): void {
		$e    = array( __CLASS__, 'e' );
		$list = Settings::load( $this->data_dir )['announcements'] ?? array();
		$list = is_array( $list ) ? array_filter( $list, 'is_array' ) : array();
		$now  = time();
		$dt   = static function ( $ts ): string {
			return $ts ? gmdate( 'Y-m-d\TH:i', (int) $ts ) : '';
		};
		$form = function ( array $a ) use ( $e, $dt ) {
			$g = static function ( $k, $l = '' ) use ( $a ) {
				return (string) ( 'title' === $k || 'body' === $k || 'cta' === $k ? ( $a[ $k ][ $l ] ?? '' ) : ( $a[ $k ] ?? '' ) );
			};
			?>
			<form method="post" action="#announcements" class="ann-form">
				<?php echo $this->hidden( 'save_announcement' ); ?>
				<?php if ( ! empty( $a['id'] ) ) : ?><input type="hidden" name="id" value="<?php echo $e( $a['id'] ); ?>"><?php endif; ?>
				<div class="row">
					<label><?php echo __( 'Önem' ); ?>
						<select name="tone">
							<?php foreach ( array( 'info' => __( 'Bilgi' ), 'success' => __( 'Yenilik' ), 'warn' => __( 'Uyarı' ), 'critical' => __( 'Önemli' ) ) as $k => $l ) : ?>
								<option value="<?php echo $e( $k ); ?>"<?php echo ( $a['tone'] ?? 'info' ) === $k ? ' selected' : ''; ?>><?php echo $e( $l ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><input type="checkbox" name="on" value="1"<?php echo ! isset( $a['on'] ) || $a['on'] ? ' checked' : ''; ?>> <?php echo __( 'Yayında' ); ?></label>
				</div>
				<div class="grid">
					<div>
						<label><?php echo __( 'Başlık (English)' ); ?></label><input type="text" name="title_en" maxlength="120" value="<?php echo $e( $g( 'title', 'en' ) ); ?>">
						<label><?php echo __( 'Metin (English)' ); ?></label><textarea name="body_en" rows="3" maxlength="600"><?php echo $e( $g( 'body', 'en' ) ); ?></textarea>
						<label><?php echo __( 'Düğme yazısı (English)' ); ?></label><input type="text" name="cta_en" maxlength="40" value="<?php echo $e( $g( 'cta', 'en' ) ); ?>">
					</div>
					<div>
						<label><?php echo __( 'Başlık (Türkçe)' ); ?></label><input type="text" name="title_tr" maxlength="120" value="<?php echo $e( $g( 'title', 'tr' ) ); ?>">
						<label><?php echo __( 'Metin (Türkçe)' ); ?></label><textarea name="body_tr" rows="3" maxlength="600"><?php echo $e( $g( 'body', 'tr' ) ); ?></textarea>
						<label><?php echo __( 'Düğme yazısı (Türkçe)' ); ?></label><input type="text" name="cta_tr" maxlength="40" value="<?php echo $e( $g( 'cta', 'tr' ) ); ?>">
					</div>
				</div>
				<label><?php echo __( 'Bağlantı (https://…)' ); ?></label><input type="url" name="url" maxlength="500" value="<?php echo $e( $g( 'url' ) ); ?>">
				<div class="grid">
					<div><label><?php echo __( 'Başlangıç (UTC, boşsa hemen)' ); ?></label><input type="datetime-local" name="starts" value="<?php echo $e( $dt( $a['starts'] ?? 0 ) ); ?>"></div>
					<div><label><?php echo __( 'Bitiş (UTC, boşsa süresiz)' ); ?></label><input type="datetime-local" name="ends" value="<?php echo $e( $dt( $a['ends'] ?? 0 ) ); ?>"></div>
				</div>
				<div class="grid">
					<div><label><?php echo __( 'Yalnız bu eklentileri kullanan siteler (boşsa hepsi)' ); ?></label><input type="text" name="plugins" placeholder="flx-donate, flx-chat" value="<?php echo $e( implode( ', ', (array) ( $a['plugins'] ?? array() ) ) ); ?>"></div>
					<div><label><?php echo __( 'Yalnız bu site dilleri (boşsa hepsi)' ); ?></label><input type="text" name="langs" placeholder="tr, en" value="<?php echo $e( implode( ', ', (array) ( $a['langs'] ?? array() ) ) ); ?>"></div>
				</div>
				<p><button class="btn sm"><?php echo empty( $a['id'] ) ? __( 'Duyuru ekle' ) : __( 'Kaydet' ); ?></button></p>
			</form>
			<?php
		};
		?>
		<div class="card" id="announcements">
			<h2><?php echo __( 'Duyurular' ); ?></h2>
			<p class="small muted"><?php echo __( 'FluxWP Panel\'li sitelerin Flux Admin ana sayfasında kapatılabilir kart olarak görünür. Metin düz metindir; bağlantı https olmalıdır. Kullanıcı kartı kapatınca bir daha o kullanıcıya gösterilmez. Yayın adresi:' ); ?> <code><?php echo $e( $this->server->base_url() . '/v1/announcements' ); ?></code></p>
			<?php foreach ( $list as $a ) : ?>
				<?php
				$live  = ! empty( $a['on'] ) && ( ! (int) ( $a['starts'] ?? 0 ) || $now >= (int) $a['starts'] ) && ( ! (int) ( $a['ends'] ?? 0 ) || $now < (int) $a['ends'] );
				$title = (string) ( ( $a['title']['tr'] ?? '' ) ?: ( $a['title']['en'] ?? '' ) );
				?>
				<details class="ann-row">
					<summary>
						<b><?php echo $e( $title ); ?></b>
						<span class="pill <?php echo $live ? 'ok' : 'muted'; ?>"><?php echo $live ? __( 'Yayında' ) : ( empty( $a['on'] ) ? __( 'Kapalı' ) : __( 'Zamanlanmış / bitti' ) ); ?></span>
						<span class="pill muted"><?php echo $e( (string) ( $a['tone'] ?? 'info' ) ); ?></span>
					</summary>
					<?php $form( $a ); ?>
					<div class="row">
						<form method="post" action="#announcements" class="inline"><?php echo $this->hidden( 'toggle_announcement' ); ?><input type="hidden" name="id" value="<?php echo $e( $a['id'] ); ?>"><button class="btn sec sm"><?php echo empty( $a['on'] ) ? __( 'Yayına al' ) : __( 'Yayından kaldır' ); ?></button></form>
						<form method="post" action="#announcements" class="inline" onsubmit="return confirm(<?php echo $e( json_encode( __( 'Bu duyuru silinsin mi?' ), JSON_UNESCAPED_UNICODE ) ); ?>)"><?php echo $this->hidden( 'delete_announcement' ); ?><input type="hidden" name="id" value="<?php echo $e( $a['id'] ); ?>"><button class="btn danger sm"><?php echo __( 'Sil' ); ?></button></form>
					</div>
				</details>
			<?php endforeach; ?>
			<details class="ann-row"<?php echo $list ? '' : ' open'; ?>>
				<summary><b><?php echo __( 'Yeni duyuru' ); ?></b></summary>
				<?php $form( array() ); ?>
			</details>
		</div>
		<?php
	}

	private function view_manager_keys( array $args ): void {
		$e    = array( __CLASS__, 'e' );
		$keys = AdminApi::keys( $this->data_dir );
		?>
		<div class="card" id="manager">
			<h2><?php echo __( 'Yönetici API\'si (yönetici anahtarı)' ); ?></h2>
			<p class="small muted"><?php echo __( 'Bu sunucuyu başka bir yönetim panelinden (ör. bir WordPress sitesinden) yönetmek için: orada sunucu adresini ve buradaki yönetici anahtarını girin. Anahtar bu paneldeki tüm ayarlara ve istatistiklere erişir (yönetici anahtarı üretme ve ülke veritabanı dosyası yükleme hariç); güvenli saklayın.' ); ?></p>
			<?php if ( ! empty( $args['new_manager_key'] ) ) : ?>
				<p><?php echo __( '<b>Bu anahtar bir daha gösterilmez.</b> Şimdi kopyalayıp yönetim panelinin bağlantı ayarlarına yapıştırın. Sunucu adresi:' ); ?></p>
				<pre><?php echo $e( $this->server->base_url() ); ?></pre>
				<pre class="key" id="newmkey"><?php echo $e( $args['new_manager_key'] ); ?></pre>
				<p><button class="btn sec sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('newmkey').textContent);this.textContent=<?php echo $e( json_encode( __( 'Kopyalandı' ), JSON_UNESCAPED_UNICODE ) ); ?>"><?php echo __( 'Anahtarı kopyala' ); ?></button></p>
			<?php endif; ?>
			<?php if ( $keys ) : ?>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Ad' ); ?></th><th><?php echo __( 'Anahtar' ); ?></th><th><?php echo __( 'Oluşturuldu' ); ?></th><th><?php echo __( 'Son kullanım' ); ?></th><th></th></tr>
				<?php foreach ( $keys as $hash => $k ) : ?>
					<tr>
						<td><b><?php echo $e( $k['name'] ?? '' ); ?></b></td>
						<td class="small"><code>flxm_…<?php echo $e( $k['hint'] ?? '' ); ?></code></td>
						<td class="small"><?php echo $e( gmdate( 'Y-m-d H:i', (int) ( $k['created'] ?? 0 ) ) ); ?> UTC</td>
						<td class="small"><?php echo $e( self::ago( (int) ( $k['last'] ?? 0 ) ) ); ?></td>
						<td><form method="post" class="inline" onsubmit="return confirm(<?php echo $e( json_encode( __( 'Bu yönetici anahtarı silinsin mi?' ), JSON_UNESCAPED_UNICODE ) ); ?>)"><?php echo $this->hidden( 'revoke_manager_key' ); ?><input type="hidden" name="hash" value="<?php echo $e( $hash ); ?>"><button class="btn danger sm"><?php echo __( 'Sil' ); ?></button></form></td>
					</tr>
				<?php endforeach; ?>
			</table></div>
			<?php endif; ?>
			<form method="post" action="#manager" class="row" style="margin-top:10px" autocomplete="off">
				<?php echo $this->hidden( 'gen_manager_key' ); ?>
				<input type="text" name="name" placeholder="<?php echo $e( __( 'ör. fluxwp.com yönetim' ) ); ?>" style="flex:1;min-width:200px" maxlength="80">
				<button class="btn sm"><?php echo __( 'Yönetici anahtarı üret' ); ?></button>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Genel bakış: kullanım ve kaynaklar                                  */
	/* ------------------------------------------------------------------ */

	const ICONS = array(
		'sites'  => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>',
		'key'    => '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.7 12.3 9.3-9.3M17 6l3 3M14 9l2 2"/>',
		'check'  => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
		'down'   => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
		'data'   => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.7 4 3 9 3s9-1.3 9-3V5"/><path d="M3 12c0 1.7 4 3 9 3s9-1.3 9-3"/>',
		'globe'  => '<circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20z"/>',
	);

	private static function n( $x ): string {
		return I18n::num( $x );
	}

	private static function ago( int $ts ): string {
		if ( ! $ts ) {
			return '—';
		}
		$d = time() - $ts;
		if ( $d < 90 ) {
			return __( 'az önce' );
		}
		if ( $d < 3600 ) {
			return _f( '%d dk önce', (int) round( $d / 60 ) );
		}
		if ( $d < 2 * DAY_SECONDS ) {
			return _f( '%d sa önce', (int) round( $d / 3600 ) );
		}
		return _f( '%d gün önce', (int) floor( $d / DAY_SECONDS ) );
	}

	public static function country_name( string $cc ): string {
		if ( '?' === $cc || '' === $cc ) {
			return __( 'Bilinmiyor' );
		}
		if ( class_exists( '\Locale' ) ) {
			$n = \Locale::getDisplayRegion( '-' . $cc, I18n::lang() );
			if ( $n && $n !== $cc ) {
				return $n;
			}
		}
		return $cc;
	}

	private static function delta( int $now, int $prev ): string {
		if ( $prev <= 0 ) {
			return '';
		}
		$ch  = round( ( $now - $prev ) / $prev * 100, 1 );
		$cls = $ch > 0 ? 'up' : ( $ch < 0 ? 'down' : '' );
		return '<span class="delta ' . $cls . '" title="' . self::e( __( 'Önceki eşit döneme göre' ) ) . '">' . ( $ch > 0 ? '↑' : ( $ch < 0 ? '↓' : '' ) ) . I18n::num( abs( $ch ), 1 ) . '%</span>';
	}

	private static function kpi( string $label, string $value, string $delta, string $sub, string $tone, string $icon ): string {
		return '<div class="kpi kpi--' . $tone . '"><div class="kpi__top"><span class="kpi__ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . self::ICONS[ $icon ] . '</svg></span><span class="kpi__label">' . self::e( $label ) . '</span></div>'
			. '<div class="kpi__row"><div class="kpi__value">' . $value . '</div>' . $delta . '</div><div class="kpi__sub" title="' . self::e( $sub ) . '">' . self::e( $sub ) . '</div></div>';
	}

	private static function nice_step( float $max ): float {
		if ( $max <= 4 ) {
			return 1;
		}
		$raw = $max / 4;
		$p   = pow( 10, floor( log10( $raw ) ) );
		$f   = $raw / $p;
		return ( $f <= 1 ? 1 : ( $f <= 2 ? 2 : ( $f <= 5 ? 5 : 10 ) ) ) * $p;
	}

	/** Günlük çubuk grafik: açık = kontrol isteği, koyu = tekil site, nokta = indirme. */
	public static function chart( array $series ): string {
		$W   = 960;
		$H   = 240;
		$pl  = 40;
		$pb  = 22;
		$pt  = 8;
		$max = 0;
		foreach ( $series as $it ) {
			$max = max( $max, $it['checks'], $it['downloads'] );
		}
		$step = self::nice_step( $max );
		$top  = max( $step, ceil( $max / $step ) * $step );
		$iw   = $W - $pl;
		$ih   = $H - $pb - $pt;
		$bw   = $iw / max( 1, count( $series ) );
		$s    = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . self::e( __( 'Günlük kontrol, site ve indirme grafiği' ) ) . '"><g class="grid">';
		for ( $y = 0; $y <= $top; $y += $step ) {
			$yy = $pt + $ih - $y / $top * $ih;
			$s .= '<line x1="' . $pl . '" x2="' . $W . '" y1="' . $yy . '" y2="' . $yy . '"/><text x="' . ( $pl - 6 ) . '" y="' . ( $yy + 4 ) . '" text-anchor="end">' . self::n( $y ) . '</text>';
		}
		$s    .= '</g>';
		$every = (int) ceil( count( $series ) / max( 2, floor( $iw / 70 ) ) );
		$mon   = explode( ' ', ' ' . __( 'Oca Şub Mar Nis May Haz Tem Ağu Eyl Eki Kas Ara' ) );
		foreach ( $series as $i => $it ) {
			$x   = $pl + $i * $bw;
			$w   = max( 2, $bw * 0.72 );
			$ox  = $x + ( $bw - $w ) / 2;
			$rx  = min( 3, $w / 3 );
			$hc  = $it['checks'] ? max( 3, $it['checks'] / $top * $ih ) : 0;
			$hs  = $it['sites'] ? max( 3, $it['sites'] / $top * $ih ) : 0;
			$lab = (int) substr( $it['d'], 8, 2 ) . ' ' . $mon[ (int) substr( $it['d'], 5, 2 ) ];
			$s  .= '<rect class="c" x="' . round( $ox, 1 ) . '" y="' . round( $pt + $ih - $hc, 1 ) . '" width="' . round( $w, 1 ) . '" height="' . round( $hc, 1 ) . '" rx="' . $rx . '"/>';
			$s  .= '<rect class="s" x="' . round( $ox, 1 ) . '" y="' . round( $pt + $ih - $hs, 1 ) . '" width="' . round( $w, 1 ) . '" height="' . round( $hs, 1 ) . '" rx="' . $rx . '"/>';
			if ( $it['downloads'] ) {
				$s .= '<circle class="dl" cx="' . round( $x + $bw / 2, 1 ) . '" cy="' . round( $pt + $ih - $it['downloads'] / $top * $ih, 1 ) . '" r="3.5"/>';
			}
			$s .= '<rect class="hit" x="' . round( $x, 1 ) . '" y="' . $pt . '" width="' . round( $bw, 1 ) . '" height="' . $ih . '" data-t="' . self::e( $lab . '|' . $it['sites'] . '|' . $it['checks'] . '|' . $it['downloads'] ) . '"/>';
			if ( 0 === $i % $every ) {
				$s .= '<text class="ax" x="' . round( $x + $bw / 2, 1 ) . '" y="' . ( $H - 6 ) . '" text-anchor="middle">' . self::e( $lab ) . '</text>';
			}
		}
		return $s . '</svg>';
	}

	/** Dünya haritası (Flux Analytics ile aynı veri, Natural Earth 1:110m). */
	public function world_map( array $countries ): string {
		$file = __DIR__ . '/world.json';
		$w    = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		if ( ! is_array( $w ) || empty( $w['p'] ) ) {
			return '';
		}
		$max = max( 1, (int) max( array_values( $countries ) ?: array( 1 ) ) );
		$s   = '<svg viewBox="0 0 ' . (int) $w['w'] . ' ' . (int) $w['h'] . '" role="img" aria-label="' . self::e( __( 'Dünya haritası' ) ) . '">';
		foreach ( $w['p'] as $cc => $d ) {
			$v   = (int) ( $countries[ $cc ] ?? 0 );
			$lvl = $v ? max( 1, (int) ceil( sqrt( $v / $max ) * 5 ) ) : 0;
			$s  .= '<path d="' . self::e( $d ) . '" class="l' . $lvl . '" data-t="' . self::e( self::country_name( $cc ) . '|' . $v ) . '"/>';
		}
		return $s . '</svg>';
	}

	private function view_usage( array $catalog ): void {
		$e     = array( __CLASS__, 'e' );
		$range = (int) ( $_GET['r'] ?? 30 );
		$range = in_array( $range, array( 7, 30, 90 ), true ) ? $range : 30;
		$S     = $this->server->stats()->summary( $range );
		$T     = $S['totals'];
		$P     = $S['prev'];
		$known = array_diff_key( $S['countries'], array( '?' => 0 ) );
		$base  = $this->server->base_url() . '/admin';
		?>
		<nav class="tabs-nav">
			<a href="#usage"><?php echo __( 'Genel bakış' ); ?></a><a href="#countries"><?php echo __( 'Ülkeler' ); ?></a><a href="#resources"><?php echo __( 'Kaynaklar' ); ?></a><a href="#security"><?php echo __( 'Güvenlik' ); ?></a><a href="#settings"><?php echo __( 'Ayarlar' ); ?></a><a href="#keys"><?php echo __( 'Anahtarlı siteler' ); ?></a><a href="#packages"><?php echo __( 'Paketler' ); ?></a><a href="#categories"><?php echo __( 'Kategoriler' ); ?></a><a href="#announcements"><?php echo __( 'Duyurular' ); ?></a><a href="#manager"><?php echo __( 'Yönetici API' ); ?></a>
		</nav>
		<div class="sec-head" id="usage">
			<h2 class="sec"><?php echo __( 'Genel bakış' ); ?></h2>
			<div class="seg" role="tablist">
				<?php foreach ( array( 7 => __( '7 gün' ), 30 => __( '30 gün' ), 90 => __( '90 gün' ) ) as $k => $l ) : ?>
					<a href="<?php echo $e( $base . '?r=' . $k ); ?>#usage" role="tab" aria-selected="<?php echo $k === $range ? 'true' : 'false'; ?>"><?php echo $e( $l ); ?></a>
				<?php endforeach; ?>
			</div>
		</div>
		<div class="kpis">
			<?php
			echo self::kpi( __( 'Aktif site' ), self::n( $T['sites'] ), self::delta( $T['sites'], $P['sites'] ), _f( 'Önceki dönem: %s', self::n( $P['sites'] ) ), 'green', 'sites' );
			echo self::kpi( __( 'Anahtarlı' ), self::n( $T['keyed'] ), '', _f( '%s site anahtarsız (public)', self::n( $T['sites'] - $T['keyed'] ) ), 'violet', 'key' );
			echo self::kpi( __( 'Kontrol isteği' ), self::n( $T['checks'] ), self::delta( $T['checks'], $P['checks'] ), _f( '%s anahtarsız', self::n( $T['anon'] ) ), 'blue', 'check' );
			echo self::kpi( __( 'İndirme' ), self::n( $T['downloads'] ), self::delta( $T['downloads'], $P['downloads'] ), _f( 'Önceki dönem: %s', self::n( $P['downloads'] ) ), 'amber', 'down' );
			echo self::kpi( __( 'Aktarılan' ), $e( self::size( (int) $T['bytes'] ) ), '', __( 'Zip indirmeleri' ), 'teal', 'data' );
			echo self::kpi( __( 'Ülke' ), self::n( count( $known ) ), '', isset( $S['countries']['?'] ) ? _f( '%s sitenin ülkesi bilinmiyor', self::n( $S['countries']['?'] ) ) : __( 'İstekten, IP saklanmadan' ), 'rose', 'globe' );
			?>
		</div>

		<div class="card chart-card">
			<div class="row" style="justify-content:space-between">
				<h2><?php echo __( 'Günlük kullanım' ); ?></h2>
				<div class="legend"><span><i class="c"></i><?php echo __( 'Kontrol' ); ?></span><span><i class="s"></i><?php echo __( 'Tekil site' ); ?></span><span><i class="dl"></i><?php echo __( 'İndirme' ); ?></span></div>
			</div>
			<div class="chart tip-host"><?php echo self::chart( $S['series'] ); ?><div class="tip"></div></div>
		</div>

		<div class="grid">
			<div class="card">
				<h2><?php echo __( 'Paketler' ); ?></h2>
				<?php
				$rows = array();
				foreach ( $S['installs'] as $slug => $n ) {
					$rows[ $slug ] = array( $n, (int) ( $S['downloads'][ $slug ] ?? 0 ) );
				}
				foreach ( $S['downloads'] as $slug => $n ) {
					if ( ! isset( $rows[ $slug ] ) ) {
						$rows[ $slug ] = array( 0, $n );
					}
				}
				$rows = array_slice( $rows, 0, 12, true );
				$pmax = 0;
				foreach ( $rows as $r ) {
					$pmax = max( $pmax, $r[0] );
				}
				?>
				<?php if ( ! $rows ) : ?>
					<p class="empty"><?php echo __( 'Bu aralıkta kayıt yok.' ); ?></p>
				<?php else : ?>
				<table class="bars">
					<tr><th><?php echo __( 'Paket' ); ?></th><th class="n"><?php echo __( 'Kurulu site' ); ?></th><th class="n"><?php echo __( 'İndirme' ); ?></th></tr>
					<?php foreach ( $rows as $slug => $r ) : ?>
						<tr>
							<td class="lbl"><span class="bar" style="width:<?php echo $pmax ? round( $r[0] / $pmax * 100, 1 ) : 0; ?>%"></span><span class="txt"><?php echo $e( $catalog[ $slug ]['name'] ?? $slug ); ?><?php if ( isset( $catalog[ $slug ] ) && $this->server->is_public( $catalog[ $slug ] ) ) : ?> <small>public</small><?php endif; ?></span></td>
							<td class="n"><?php echo self::n( $r[0] ); ?></td>
							<td class="n"><?php echo self::n( $r[1] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php endif; ?>
			</div>
			<div class="card">
				<h2><?php echo __( 'Ülkeler' ); ?></h2>
				<div class="map tip-host"><?php echo $this->world_map( $known ); ?><div class="tip"></div></div>
				<div class="map-legend"><span><?php echo __( 'Az' ); ?></span><i class="l1"></i><i class="l2"></i><i class="l3"></i><i class="l4"></i><i class="l5"></i><span><?php echo __( 'Çok' ); ?></span></div>
				<?php if ( $S['countries'] ) : ?>
				<?php $cmax = (int) max( $S['countries'] ); ?>
				<table class="bars">
					<?php foreach ( array_slice( $S['countries'], 0, 6, true ) as $cc => $n ) : ?>
						<tr><td class="lbl"><span class="bar" style="width:<?php echo round( $n / $cmax * 100, 1 ); ?>%"></span><span class="txt"><?php if ( '?' !== $cc ) : ?><b class="cc"><?php echo $e( $cc ); ?></b><?php endif; ?><?php echo $e( self::country_name( (string) $cc ) ); ?></span></td><td class="n"><?php echo $e( _f( '%s site', self::n( $n ) ) ); ?></td></tr>
					<?php endforeach; ?>
				</table>
				<?php endif; ?>
			</div>
		</div>

		<div class="card" id="clients">
			<div class="row" style="justify-content:space-between">
				<h2><?php echo __( 'Bağlanan siteler' ); ?></h2>
				<span class="small muted"><?php echo $e( _f( '%1$s site bu aralıkta, toplam %2$s kayıtlı', self::n( count( $S['clients'] ) ), self::n( $S['all_clients'] ) ) ); ?></span>
			</div>
			<?php if ( ! $S['clients'] ) : ?>
				<p class="empty"><?php echo __( 'Bu aralıkta güncelleme denetleyen site yok.' ); ?></p>
			<?php else : ?>
			<?php
				$pending = array();
				foreach ( (array) $this->config['sites'] as $h => $conf ) {
					if ( ! empty( $conf['pending']['ih'] ) && (int) ( $conf['pending']['exp'] ?? 0 ) >= time() ) {
						$pending[ $conf['pending']['ih'] ] = (string) $h;
					}
				}
				$shared = Stats::shared_urls( $S['clients'] );
				$flags  = array();
				$counts = array( 'all' => 0, 'key' => 0, 'pub' => 0, 'local' => 0, 'wait' => 0, 'off' => 0, 'warn' => 0 );
				foreach ( $S['clients'] as $cid => $c ) {
					$f     = array( 'all' );
					$local = self::is_local_host( (string) parse_url( (string) ( $c['url'] ?? '' ), PHP_URL_HOST ) );
					if ( $local ) {
						$f[] = 'local';
					}
					if ( ! empty( $c['key'] ) ) {
						$f[] = 'key';
						if ( ! empty( $c['off'] ) ) {
							$f[] = 'off';
						}
					} else {
						$f[] = 'pub';
						$ih = (string) ( $c['ih'] ?? '' );
						if ( '' !== $ih && isset( $pending[ $ih ] ) && Stats::bound_install( (string) $cid, $c ) ) {
							$f[] = 'wait';
						}
					}
					// Yerel/test adresini herkes bildirebilir (localhost); taklit uyarısı anlamsız.
					if ( ! $local && isset( $shared[ (string) ( $c['url'] ?? '' ) ] ) ) {
						$f[] = 'warn';
					}
					foreach ( $f as $k ) {
						++$counts[ $k ];
					}
					$flags[ $cid ] = implode( ' ', $f );
				}
				$tabs = array(
					'all'  => __( 'Tümü' ),
					'key'  => __( 'Anahtarlı' ),
					'pub'  => __( 'Public' ),
					'local' => __( 'Yerel / test' ),
					'wait' => __( 'Teslim bekliyor' ),
					'off'  => __( 'Pasif' ),
					'warn' => __( 'Olası taklit' ),
				);
				?>
			<div class="seg seg-wrap" id="client-tabs" role="tablist">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<?php if ( $counts[ $k ] > 0 || in_array( $k, array( 'all', 'key', 'pub' ), true ) ) : ?>
						<a href="#clients" role="tab" data-f="<?php echo $e( $k ); ?>" aria-selected="<?php echo 'all' === $k ? 'true' : 'false'; ?>"><?php echo $e( $label ); ?> <span class="cnt"><?php echo self::n( $counts[ $k ] ); ?></span></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<div class="table-wrap"><table>
				<tr><th><?php echo __( 'Site' ); ?></th><th><?php echo __( 'Erişim' ); ?></th><th><?php echo __( 'Ülke' ); ?></th><th><?php echo __( 'Ortam' ); ?></th><th class="n"><?php echo __( 'Paket' ); ?></th><th class="n"><?php echo __( 'İstek' ); ?></th><th><?php echo __( 'İlk' ); ?></th><th><?php echo __( 'Son' ); ?></th><th class="pick"><input type="checkbox" id="client-all" aria-label="<?php echo $e( __( 'Görünenlerin hepsini seç' ) ); ?>"></th></tr>
				<?php
				$i = 0;
				foreach ( $S['clients'] as $cid => $c ) :
					?>
					<?php
					$host = (string) parse_url( (string) ( $c['url'] ?? '' ), PHP_URL_HOST );
					$path = rtrim( (string) parse_url( (string) ( $c['url'] ?? '' ), PHP_URL_PATH ), '/' );
					$warn = in_array( 'warn', explode( ' ', $flags[ $cid ] ), true );
					?>
					<tr data-f="<?php echo $e( $flags[ $cid ] ); ?>">
						<td><b><?php echo $e( '' !== $host ? $host . $path : 'Adres bildirmedi' ); ?></b><?php if ( ! empty( $c['name'] ) ) : ?><br><span class="small muted"><?php echo $e( $c['name'] ); ?></span><?php endif; ?><?php if ( ! empty( $c['pfx'] ) ) : ?><br><span class="small muted"><?php echo $e( __( 'Kurulum kimliği' ) ); ?> <code><?php echo $e( (string) $c['pfx'] ); ?>…</code></span><?php endif; ?><?php if ( $warn ) : ?><br><span class="pill warn"><?php echo $e( __( 'Olası taklit' ) ); ?></span> <span class="small"><?php echo $e( __( 'Aynı adresi başka bir kurulum da bildirdi. Anahtar vermeden önce sitenin sizde olduğunu doğrulayın.' ) ); ?></span><?php endif; ?></td>
						<td><?php echo $this->client_access( (string) $cid, $c, $pending ); ?></td>
						<td class="small"><?php echo ! empty( $c['cc'] ) ? '<b class="cc">' . $e( $c['cc'] ) . '</b>' . $e( self::country_name( (string) $c['cc'] ) ) : '<span class="muted">—</span>'; ?></td>
						<td class="small muted"><?php echo $e( trim( ( $c['wp'] ? 'WP ' . $c['wp'] : '' ) . ( $c['php'] ? ' · PHP ' . $c['php'] : '' ) ) ); ?><?php if ( ! empty( $c['upd'] ) ) : ?><br><?php echo isset( $c['pk']['flx-setup'] ) ? 'Flux Setup' : 'Flux Updater'; ?> <?php echo $e( $c['upd'] ); ?><?php endif; ?></td>
						<td class="n" title="<?php echo $e( implode( ', ', array_keys( (array) ( $c['pk'] ?? array() ) ) ) ); ?>"><?php echo self::n( count( (array) ( $c['pk'] ?? array() ) ) ); ?></td>
						<td class="n"><?php echo self::n( $c['n'] ?? 0 ); ?></td>
						<td class="small"><?php echo $e( self::ago( (int) ( $c['first'] ?? 0 ) ) ); ?></td>
						<td class="small"><?php echo $e( self::ago( (int) ( $c['last'] ?? 0 ) ) ); ?></td>
						<td class="pick"><input type="checkbox" form="forget-form" name="cid[]" value="<?php echo $e( (string) $cid ); ?>" aria-label="<?php echo $e( __( 'Seç' ) ); ?>"></td>
					</tr>
				<?php endforeach; ?>
			</table></div>
			<form method="post" id="forget-form" class="row" hidden onsubmit="return confirm(<?php echo $e( json_encode( __( 'Seçilen kayıtlar bağlanan siteler listesinden silinsin mi? Anahtarlar etkilenmez; kurulum yeniden denetlerse yeni satır olarak görünür.' ), JSON_UNESCAPED_UNICODE ) ); ?>)">
				<?php echo $this->hidden( 'forget_clients' ); ?>
				<button class="btn danger sm" data-label="<?php echo $e( __( 'Seçilenleri listeden sil (%s)' ) ); ?>"></button>
			</form>
			<p id="client-more" hidden><button type="button" class="btn sec sm" data-label="<?php echo $e( __( 'Tümünü göster (%s)' ) ); ?>"></button></p>
			<script>
			(function () {
				var card = document.getElementById('clients'), tabs = document.getElementById('client-tabs');
				if (!card || !tabs) return;
				var rows = Array.prototype.slice.call(card.querySelectorAll('table tr[data-f]')), cur = 'all', all = false, LIMIT = 15;
				var more = document.getElementById('client-more'), btn = more.querySelector('button');
				function apply() {
					var shown = 0, total = 0;
					rows.forEach(function (r) {
						var ok = (' ' + r.getAttribute('data-f') + ' ').indexOf(' ' + cur + ' ') >= 0;
						if (ok) total++;
						var vis = ok && (all || shown < LIMIT);
						if (vis) shown++;
						r.hidden = !vis;
					});
					more.hidden = all || total <= LIMIT;
					btn.textContent = btn.getAttribute('data-label').replace('%s', total);
					Array.prototype.forEach.call(tabs.querySelectorAll('a'), function (a) { a.setAttribute('aria-selected', a.getAttribute('data-f') === cur ? 'true' : 'false'); });
				}
				tabs.addEventListener('click', function (ev) {
					var a = ev.target.closest ? ev.target.closest('a[data-f]') : null;
					if (!a) return;
					ev.preventDefault();
					cur = a.getAttribute('data-f'); all = false; apply();
				});
				btn.addEventListener('click', function () { all = true; apply(); });
				var ff = document.getElementById('forget-form'), fb = ff.querySelector('button'), pickAll = document.getElementById('client-all');
				function picks() { return Array.prototype.slice.call(card.querySelectorAll('input[name="cid[]"]')); }
				function sync() {
					var n = picks().filter(function (c) { return c.checked; }).length;
					ff.hidden = n === 0;
					fb.textContent = fb.getAttribute('data-label').replace('%s', n);
				}
				card.addEventListener('change', function (ev) { if (ev.target && ev.target.name === 'cid[]') sync(); });
				pickAll.addEventListener('change', function () {
					picks().forEach(function (c) { if (!c.closest('tr').hidden) c.checked = pickAll.checked; });
					sync();
				});
				tabs.addEventListener('click', function () {
					pickAll.checked = false;
					picks().forEach(function (c) { if (c.closest('tr').hidden) c.checked = false; });
					sync();
				});
				apply();
			})();
			</script>
			<?php endif; ?>
			<p class="small muted"><?php echo __( 'Zorunlu kayıt yalnız site adresi ve ülkedir. IP saklanmaz: ülke, istek anında IP\'den bulunur (Cloudflare arkasındaysa CF-IPCountry, değilse sunucudaki ülke veritabanı) ve yalnız ülke kodu tutulur. Bulunamazsa ve site izin verdiyse WordPress saat diliminden. WordPress/PHP sürümü yalnız kullanım verisi izniyle.' ); ?></p>
		</div>
		<?php
		$this->view_geo_traffic( $S, $catalog );
		$this->view_resources();
	}

	/** Yerel geliştirme/test adresi mi (localhost, 127.x, .local, .test, ddev, lando)? */
	private static function is_local_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		return '' !== $host && (bool) preg_match( '/^(localhost|::1|127\.\d+\.\d+\.\d+|.*\.(localhost|local|test|ddev\.site|lndo\.site))$/', $host );
	}

	/** "Bağlanan siteler" erişim hücresi: anahtarlı/pasif ise anahtar satırına bağlantı, kurulum kaydındaysa "Anahtar ver". */
	private function client_access( string $cid, array $c, array $pending ): string {
		$e = array( __CLASS__, 'e' );
		if ( ! empty( $c['key'] ) ) {
			$hash = '';
			foreach ( array_keys( (array) $this->config['sites'] ) as $h ) {
				if ( 'k' . substr( (string) $h, 0, 15 ) === $cid ) {
					$hash = (string) $h;
					break;
				}
			}
			$pill = ! empty( $c['off'] ) ? '<span class="pill err">' . $e( __( 'Pasif' ) ) . '</span>' : '<span class="pill ok">' . $e( __( 'Anahtarlı' ) ) . '</span>';
			return '' !== $hash ? '<a href="#' . $e( self::key_anchor( $hash ) ) . '" title="' . $e( __( 'Anahtar ayarları' ) ) . '">' . $pill . '</a>' : $pill;
		}
		$out  = '<span class="pill muted">Public</span>';
		$ih   = (string) ( $c['ih'] ?? '' );
		$bound = Stats::bound_install( $cid, $c );
		if ( '' !== $ih && isset( $pending[ $ih ] ) && $bound ) {
			return '<a href="#' . $e( self::key_anchor( $pending[ $ih ] ) ) . '"><span class="pill warn">' . $e( __( 'Teslim bekliyor' ) ) . '</span></a>';
		}
		if ( $bound ) {
			return $out . '<form method="post" class="inline give">' . $this->hidden( 'issue_key' ) . '<input type="hidden" name="client" value="' . $e( $cid ) . '"><button class="btn sm">' . $e( __( 'Anahtar ver' ) ) . '</button></form>';
		}
		if ( '' === $ih ) {
			return $out . '<br><span class="small muted" title="' . $e( __( 'Otomatik anahtar teslimi için sitede Flux Setup (veya Flux Updater 1.7.0+) gerekir.' ) ) . '">' . $e( __( 'Flux Setup gerekli' ) ) . '</span>';
		}
		return $out . '<br><span class="small muted">' . $e( __( 'Anahtar, kurulum kimliğiyle gelen kayda verilir. Site bir kez daha denetleyince o satır oluşur.' ) ) . '</span>';
	}

	/** Ülke trafiği: her ülkeden site, kontrol, indirme, veri, engellenen; satır açılınca paketler. */
	private function view_geo_traffic( array $S, array $catalog ): void {
		$e   = array( __CLASS__, 'e' );
		$geo = $S['geo'];
		$st  = $this->server->geo()->status();
		?>
		<div class="card" id="countries">
			<div class="row" style="justify-content:space-between">
				<h2><?php echo __( 'Ülke trafiği' ); ?></h2>
				<span class="small muted"><?php echo $e( _f( '%1$s ülke · %2$s engellenen istek', self::n( count( array_diff_key( $geo, array( '?' => 0 ) ) ) ), self::n( $S['totals']['blocked'] ) ) ); ?></span>
			</div>
			<?php if ( ! $st['ok'] ) : ?>
				<p class="small"><span class="pill warn"><?php echo __( 'Ülke veritabanı yok' ); ?></span> <?php echo __( 'Cloudflare arkasında değilseniz ülkeler bilinmiyor görünür.' ); ?> <a href="#security"><?php echo __( 'Veritabanını indir' ); ?></a></p>
			<?php endif; ?>
			<?php if ( ! $geo ) : ?>
				<p class="empty"><?php echo __( 'Bu aralıkta kayıt yok.' ); ?></p>
			<?php else : ?>
			<?php
			$gmax = 1;
			foreach ( $geo as $r ) {
				$gmax = max( $gmax, $r['checks'] + $r['downloads'] );
			}
			?>
			<div class="table-wrap"><table class="bars geo">
				<tr><th><?php echo __( 'Ülke' ); ?></th><th class="n"><?php echo __( 'Site' ); ?></th><th class="n hide-sm"><?php echo __( 'Kontrol' ); ?></th><th class="n"><?php echo __( 'İndirme' ); ?></th><th class="n hide-sm"><?php echo __( 'Veri' ); ?></th><th class="n"><?php echo __( 'Engellenen' ); ?></th><th class="hide-sm"><?php echo __( 'En çok inen' ); ?></th></tr>
				<?php
				$i = 0;
				foreach ( $geo as $cc => $r ) :
					$top = array();
					foreach ( array_slice( $r['pk_dl'], 0, 3, true ) as $slug => $n ) {
						$top[] = ( $catalog[ $slug ]['name'] ?? $slug ) . ' ' . self::n( $n );
					}
					$more = ++$i > 12;
					$has  = $r['pk_dl'] || $r['pk_inst'];
					?>
					<tr class="geo-row<?php echo $more ? ' more' : ''; ?><?php echo $has ? ' has' : ''; ?>"<?php echo $more ? ' hidden' : ''; ?> data-k="<?php echo $e( $cc ); ?>"<?php echo $has ? ' tabindex="0" aria-expanded="false"' : ''; ?>>
						<td class="lbl"><span class="bar" style="width:<?php echo round( ( $r['checks'] + $r['downloads'] ) / $gmax * 100, 1 ); ?>%"></span><span class="txt"><?php if ( '?' !== $cc ) : ?><b class="cc"><?php echo $e( $cc ); ?></b><?php endif; ?><?php echo $e( self::country_name( (string) $cc ) ); ?><?php echo $has ? ' <i class="chev" aria-hidden="true">›</i>' : ''; ?></span></td>
						<td class="n"><?php echo self::n( $r['sites'] ); ?></td>
						<td class="n hide-sm"><?php echo self::n( $r['checks'] ); ?></td>
						<td class="n"><?php echo self::n( $r['downloads'] ); ?></td>
						<td class="n hide-sm"><?php echo $e( self::size( (int) $r['bytes'] ) ); ?></td>
						<td class="n"><?php echo $r['blocked'] ? '<span class="blk">' . self::n( $r['blocked'] ) . '</span>' : '<span class="muted">0</span>'; ?></td>
						<td class="small muted hide-sm"><?php echo $e( implode( ' · ', $top ) ?: '—' ); ?></td>
					</tr>
					<?php if ( $has ) : ?>
					<tr class="geo-detail" hidden data-for="<?php echo $e( $cc ); ?>"><td colspan="7">
						<table class="mini pk">
							<tr><th><?php echo __( 'Paket' ); ?></th><th class="n"><?php echo __( 'Kurulu site' ); ?></th><th class="n"><?php echo __( 'İndirme' ); ?></th></tr>
							<?php
							$slugs = array_keys( $r['pk_inst'] + $r['pk_dl'] );
							usort(
								$slugs,
								static function ( $a, $b ) use ( $r ) {
									return array( $r['pk_inst'][ $b ] ?? 0, $r['pk_dl'][ $b ] ?? 0 ) <=> array( $r['pk_inst'][ $a ] ?? 0, $r['pk_dl'][ $a ] ?? 0 );
								}
							);
							foreach ( $slugs as $slug ) :
								?>
								<tr><td><?php echo $e( $catalog[ $slug ]['name'] ?? $slug ); ?> <span class="muted small"><?php echo $e( $slug ); ?></span></td><td class="n"><?php echo self::n( $r['pk_inst'][ $slug ] ?? 0 ); ?></td><td class="n"><?php echo self::n( $r['pk_dl'][ $slug ] ?? 0 ); ?></td></tr>
							<?php endforeach; ?>
						</table>
					</td></tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</table></div>
			<?php if ( count( $geo ) > 12 ) : ?>
				<p><button type="button" class="btn sec sm" onclick="document.querySelectorAll('table.geo tr.geo-row.more').forEach(function(r){r.hidden=false});this.remove()"><?php echo $e( _f( 'Tümünü göster (%s)', self::n( count( $geo ) ) ) ); ?></button></p>
			<?php endif; ?>
			<?php endif; ?>
			<p class="small muted"><?php echo __( 'Kontrol ve indirmeler her istekte sayılır; kullanım verisi izni gerekmez. Site ve kurulu paket sayısı, bu aralıkta kontrol yapan sitelerden. Satıra tıklayınca o ülkedeki paketler açılır.' ); ?></p>
		</div>
		<?php
	}

	/** Güvenlik: acil durdurma, anahtarsız dağıtım, ülke erişimi, ülke veritabanı. */
	private function view_security( array $args ): void {
		$e       = array( __CLASS__, 'e' );
		$lock    = ! empty( $this->config['lockdown'] );
		$puboff  = ! empty( $this->config['public_off'] );
		$haspub  = (bool) $this->server->public_repos() || (bool) $this->server->public_packages();
		$mode    = (string) ( $this->config['geo_mode'] ?? 'off' );
		$list    = $this->server->geo_countries();
		$st      = $this->server->geo()->status();
		$me      = $this->server->geo()->request_country();
		$confirm = static function ( string $msg ) use ( $e ): string {
			return ' onsubmit="return confirm(' . $e( json_encode( $msg, JSON_UNESCAPED_UNICODE ) ) . ')"';
		};
		?>
		<div class="sec-head" id="security"><h2 class="sec"><?php echo __( 'Güvenlik' ); ?></h2></div>
		<div class="grid">
			<div class="card">
				<h2><?php echo __( 'Dağıtım anahtarları' ); ?></h2>
				<div class="switch-row">
					<div>
						<b><?php echo __( 'Acil durdurma' ); ?></b> <?php echo $lock ? '<span class="pill err">' . $e( __( 'Durduruldu' ) ) . '</span>' : '<span class="pill ok">' . $e( __( 'Dağıtım açık' ) ) . '</span>'; ?>
						<p class="small muted"><?php echo __( 'Tüm güncelleme kontrolleri, paket ve uygulama indirmeleri 503 ile durur (anahtarlı siteler dahil). Panel ve webhook çalışmaya devam eder.' ); ?></p>
					</div>
					<form method="post"<?php echo $confirm( $lock ? __( 'Dağıtım yeniden açılsın mı?' ) : __( 'Tüm dağıtım durdurulsun mu? Hiçbir site güncelleme alamaz.' ) ); ?>>
						<?php echo $this->hidden( 'save_switch' ); ?><input type="hidden" name="switch" value="lockdown"><input type="hidden" name="on" value="<?php echo $lock ? '' : '1'; ?>">
						<button class="btn sm <?php echo $lock ? '' : 'danger'; ?>"><?php echo $lock ? __( 'Dağıtımı aç' ) : __( 'Tümünü durdur' ); ?></button>
					</form>
				</div>
				<div class="switch-row">
					<div>
						<b><?php echo __( 'Anahtarsız dağıtım' ); ?></b> <?php echo $puboff ? '<span class="pill err">' . $e( __( 'Kapalı' ) ) . '</span>' : ( $haspub ? '<span class="pill ok">' . $e( __( 'Açık' ) ) . '</span>' : '<span class="pill muted">' . $e( __( 'Public depo yok' ) ) . '</span>' ); ?>
						<p class="small muted"><?php echo __( 'Kapatınca anahtarsız ve pasif anahtarlı istekler (public paketler, latest.zip indirme butonu, masaüstü/mobil uygulama) 401 alır. Aktif anahtarlı siteler etkilenmez. Panelden verilen anahtarın teslimi sürer.' ); ?></p>
					</div>
					<form method="post"<?php echo $confirm( $puboff ? __( 'Anahtarsız dağıtım yeniden açılsın mı?' ) : __( 'Anahtarsız dağıtım kapatılsın mı? Anahtarı olmayan siteler ve uygulamalar güncelleme alamaz.' ) ); ?>>
						<?php echo $this->hidden( 'save_switch' ); ?><input type="hidden" name="switch" value="public_off"><input type="hidden" name="on" value="<?php echo $puboff ? '' : '1'; ?>">
						<button class="btn sm <?php echo $puboff ? '' : 'danger'; ?>"><?php echo $puboff ? __( 'Anahtarsız dağıtımı aç' ) : __( 'Anahtarsızları kapat' ); ?></button>
					</form>
				</div>
				<p class="small muted"><?php echo __( 'Her değişiklik erişim günlüğüne yazılır.' ); ?></p>
			</div>

			<div class="card">
				<h2><?php echo __( 'Ülke veritabanı' ); ?></h2>
				<?php if ( $st['ok'] ) : ?>
					<p><span class="pill ok"><?php echo __( 'Kurulu' ); ?></span> <span class="small"><?php echo $e( trim( $st['type'] . ' · ' . self::size( $st['size'] ) ) ); ?></span></p>
					<table class="mini">
						<tr><td><?php echo __( 'Kaynak' ); ?></td><td class="n"><?php echo $e( $st['source'] ?: '—' ); ?></td></tr>
						<tr><td><?php echo __( 'Veri tarihi' ); ?></td><td class="n"><?php echo $st['built'] ? $e( gmdate( 'Y-m-d', $st['built'] ) ) : '—'; ?></td></tr>
						<tr><td><?php echo __( 'İndirildi' ); ?></td><td class="n"><?php echo $e( self::ago( $st['at'] ) ); ?></td></tr>
					</table>
				<?php else : ?>
					<p><span class="pill warn"><?php echo __( 'Yok' ); ?></span> <span class="small"><?php echo __( 'İndirin ya da .mmdb dosyası yükleyin.' ); ?></span></p>
				<?php endif; ?>
				<?php if ( '' !== $st['error'] ) : ?>
					<p class="small"><span class="pill err"><?php echo __( 'Son deneme başarısız' ); ?></span> <span class="muted"><?php echo $e( $st['error'] ); ?></span></p>
				<?php endif; ?>
				<div class="res-line"><span><?php echo __( 'Sizin isteğiniz' ); ?></span><b><?php echo '' !== $me['cc'] ? '<b class="cc">' . $e( $me['cc'] ) . '</b>' . $e( self::country_name( $me['cc'] ) ) . ' <span class="muted small">(' . $e( 'cf' === $me['src'] ? 'Cloudflare' : __( 'veritabanı' ) ) . ')</span>' : '<span class="muted">' . $e( __( 'Bilinmiyor' ) ) . '</span>'; ?></b></div>
				<div class="row" style="margin-top:8px">
					<form method="post"><?php echo $this->hidden( 'geo_update' ); ?><button class="btn sm"><?php echo $st['ok'] ? __( 'Şimdi güncelle' ) : __( 'Veritabanını indir' ); ?></button></form>
					<?php if ( $st['ok'] ) : ?>
					<form method="post"<?php echo $confirm( __( 'Ülke veritabanı silinsin mi?' ) ); ?>><?php echo $this->hidden( 'geo_delete' ); ?><button class="btn sec sm"><?php echo __( 'Sil' ); ?></button></form>
					<?php endif; ?>
				</div>
				<details style="margin-top:10px"><summary class="small"><?php echo __( 'Dosya yükle ya da IP dene' ); ?></summary>
					<form method="post" enctype="multipart/form-data" class="row" style="margin-top:8px">
						<?php echo $this->hidden( 'geo_upload' ); ?>
						<input type="file" name="mmdb" accept=".mmdb,.gz" required style="flex:1;min-width:180px">
						<button class="btn sec sm"><?php echo __( 'Yükle' ); ?></button>
					</form>
					<p class="small muted"><?php echo __( 'DB-IP "IP to Country Lite" (.mmdb ya da .mmdb.gz) ya da MaxMind GeoLite2-Country.mmdb.' ); ?></p>
					<form method="post" class="row">
						<?php echo $this->hidden( 'geo_lookup' ); ?>
						<input type="text" name="ip" placeholder="8.8.8.8" value="<?php echo $e( $args['geo_lookup'][0] ?? '' ); ?>" style="flex:1;min-width:140px" autocomplete="off">
						<button class="btn sec sm"><?php echo __( 'Ülkesini bul' ); ?></button>
					</form>
					<?php if ( isset( $args['geo_lookup'] ) ) : ?>
						<?php $lc = $args['geo_lookup'][1]; ?>
						<p class="small"><?php echo null === $lc ? $e( __( 'Geçerli bir IP adresi girin.' ) ) : ( '' !== $lc ? '<b class="cc">' . $e( $lc ) . '</b>' . $e( self::country_name( $lc ) ) : $e( __( 'Bulunamadı' ) ) ); ?></p>
					<?php endif; ?>
				</details>
				<p class="small muted"><?php echo __( 'IP harici bir servise gönderilmez; arama bu sunucuda yapılır. Veritabanı ayda bir kendiliğinden yenilenir.' ); ?> <a href="https://db-ip.com" rel="noopener" target="_blank">IP Geolocation by DB-IP</a> (CC BY 4.0)</p>
			</div>
		</div>

		<div class="card" id="geo-rule">
			<h2><?php echo __( 'Ülke erişimi' ); ?></h2>
			<form method="post">
				<?php echo $this->hidden( 'save_geo' ); ?>
				<div class="seg-radio">
					<?php foreach ( array( 'off' => __( 'Kapalı' ), 'deny' => __( 'Seçilen ülkeleri engelle' ), 'allow' => __( 'Yalnız seçilen ülkelere izin ver' ) ) as $k => $l ) : ?>
						<label><input type="radio" name="geo_mode" value="<?php echo $e( $k ); ?>" <?php echo $mode === $k ? 'checked' : ''; ?>> <?php echo $e( $l ); ?></label>
					<?php endforeach; ?>
				</div>
				<label><?php echo __( 'Ülkeler' ); ?></label>
				<div class="chips cc-pick">
					<input type="hidden" name="geo_countries" value="<?php echo $e( implode( ',', $list ) ); ?>">
					<?php foreach ( $list as $cc ) : ?>
						<span class="chip" data-v="<?php echo $e( $cc ); ?>"><b class="cc"><?php echo $e( $cc ); ?></b><?php echo $e( self::country_name( $cc ) ); ?><button type="button" aria-label="<?php echo $e( _f( '%s kaldır', $cc ) ); ?>">×</button></span>
					<?php endforeach; ?>
					<input type="text" class="chip-in" list="cc-list" autocomplete="off" placeholder="<?php echo $e( __( 'Ülke ekle… (ad ya da TR gibi kod)' ) ); ?>">
				</div>
				<datalist id="cc-list">
					<?php
					$opts = array();
					foreach ( self::ISO as $cc ) {
						$opts[ $cc ] = self::country_name( $cc );
					}
					asort( $opts );
					foreach ( $opts as $cc => $name ) {
						echo '<option value="' . $e( $cc . ' · ' . $name ) . '">';
					}
					?>
				</datalist>
				<label class="check"><input type="checkbox" name="geo_keyed_exempt" value="1" <?php echo ! empty( $this->config['geo_keyed_exempt'] ) ? 'checked' : ''; ?>> <?php echo __( 'Aktif anahtarlı siteler muaf (yalnız anahtarsız istekler kurala tabi)' ); ?></label>
				<label class="check"><input type="checkbox" name="geo_auto" value="1" <?php echo ! empty( $this->config['geo_auto'] ) ? 'checked' : ''; ?>> <?php echo __( 'Ülke veritabanını ayda bir kendiliğinden güncelle' ); ?></label>
				<p class="small muted"><?php echo __( 'Engellenen istek 403 (region_blocked) alır ve yalnız ülke koduyla sayılır. Ülkesi bulunamayan istek "engelle" kipinde geçer, "yalnız izin ver" kipinde engellenir. Kural güncelleme kontrolü, paket ve uygulama indirmelerine uygulanır; panel etkilenmez.' ); ?></p>
				<?php if ( 'allow' === $mode && '' !== $me['cc'] && ! in_array( $me['cc'], $list, true ) ) : ?>
					<p class="small"><span class="pill warn"><?php echo $e( _f( '%s listede yok', $me['cc'] ) ); ?></span> <?php echo __( 'Kendi ülkenizdeki anahtarsız siteler de engellenir.' ); ?></p>
				<?php endif; ?>
				<p><button class="btn"><?php echo __( 'Kaydet' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	private static function meter( float $used, float $total, string $tone = '' ): string {
		$pct = $total > 0 ? min( 100, $used / $total * 100 ) : 0;
		$cls = $tone ? $tone : ( $pct >= 90 ? 'err' : ( $pct >= 75 ? 'warn' : 'ok' ) );
		return '<div class="meter ' . $cls . '"><i style="width:' . round( $pct, 1 ) . '%"></i></div>';
	}

	/**
	 * Kaynaklar bölümü sayfayı bekletmez: sayfa önce boş bir kabukla açılır, içerik (disk gezintisi,
	 * GitHub kotası) ayrı istekle gelir. JS kapalıysa ya da istek başarısızsa bağlantı sayfayı yeniler.
	 */
	private function view_resources(): void {
		?>
		<div id="resources-lazy" data-src="<?php echo self::e( '?ajax=resources' ); ?>">
			<div class="sec-head" id="resources"><h2 class="sec"><?php echo __( 'Kaynaklar' ); ?></h2></div>
			<div class="card"><p class="small muted"><?php echo __( 'Yükleniyor…' ); ?></p></div>
		</div>
		<script>
		(function () {
			var box = document.getElementById('resources-lazy');
			if (!box || !window.fetch) return;
			fetch(location.pathname + box.getAttribute('data-src'), { credentials: 'same-origin' })
				.then(function (r) { if (!r.ok) throw 0; return r.text(); })
				.then(function (h) { box.innerHTML = h; })
				.catch(function () { box.querySelector('.card').innerHTML = '<p class="small muted"><?php echo self::e( __( 'Kaynaklar yüklenemedi.' ) ); ?> <a href="">' + <?php echo json_encode( __( 'Yenile' ), JSON_UNESCAPED_UNICODE ); ?> + '</a></p>'; });
		})();
		</script>
		<?php
	}

	private function view_resources_body(): void {
		$e  = array( __CLASS__, 'e' );
		$R  = $this->server->resources();
		$zs = $this->server->zip_stats();
		$gh = $this->server->github_rate();
		$used = max( 0, $R['disk_total'] - $R['disk_free'] );
		// Paylaşımlı hosting'de PHP fiziksel makinenin diskini görür (TB'larca); hesabın kotası değildir.
		$shared = $R['disk_total'] > 2 * 1024 ** 4;
		$parts = array(
			'zips'  => array( __( 'Zip dosyaları' ), '#2563eb' ),
			'cache' => array( __( 'GitHub önbelleği' ), '#0d9488' ),
			'stats' => array( __( 'İstatistik' ), '#7c3aed' ),
			'logs'  => array( __( 'Günlük' ), '#d97706' ),
			'other' => array( __( 'Ayarlar ve diğer' ), '#94a3b8' ),
		);
		$age = $R['cache_at'] ? time() - $R['cache_at'] : 0;
		?>
		<div class="sec-head" id="resources"><h2 class="sec"><?php echo __( 'Kaynaklar' ); ?></h2></div>
		<div class="grid3">
			<div class="card">
				<h2><?php echo __( 'Depolama' ); ?></h2>
				<?php if ( $R['disk_total'] > 0 && $shared ) : ?>
					<div class="res-line"><span><?php echo __( 'Makine diski (paylaşımlı)' ); ?></span><b><?php echo $e( _f( '%s boş', self::size( (int) $R['disk_free'] ) ) ); ?></b></div>
					<p class="small muted"><?php echo __( 'Paylaşımlı hosting\'de PHP sunucudaki tüm hesapların ortak diskini görür; bu sizin kotanız değil. Kotayı hosting panelinden (Hostinger: hPanel › Hesap kaynakları) görün.' ); ?></p>
				<?php elseif ( $R['disk_total'] > 0 ) : ?>
					<div class="res-line"><span><?php echo __( 'Disk' ); ?></span><b><?php echo $e( self::size( (int) $used ) ); ?> / <?php echo $e( self::size( (int) $R['disk_total'] ) ); ?></b></div>
					<?php echo self::meter( $used, $R['disk_total'] ); ?>
					<p class="small muted"><?php echo $e( _f( '%s boş', self::size( (int) $R['disk_free'] ) ) ); ?></p>
				<?php endif; ?>
				<div class="res-line"><span><?php echo __( 'Sunucu verisi (data/)' ); ?></span><b><?php echo $e( self::size( (int) $R['data_total'] ) ); ?></b></div>
				<div class="stack">
					<?php foreach ( $parts as $k => $p ) : ?>
						<?php if ( $R['data_total'] > 0 && $R['data'][ $k ] > 0 ) : ?><i style="width:<?php echo max( 1, round( $R['data'][ $k ] / $R['data_total'] * 100, 1 ) ); ?>%;background:<?php echo $p[1]; ?>" title="<?php echo $e( $p[0] ); ?>"></i><?php endif; ?>
					<?php endforeach; ?>
				</div>
				<table class="mini">
					<?php foreach ( $parts as $k => $p ) : ?>
						<tr><td><i class="dot" style="background:<?php echo $p[1]; ?>"></i><?php echo $e( $p[0] ); ?><?php echo 'zips' === $k ? ' <span class="muted">(' . (int) $zs['files'] . ')</span>' : ''; ?></td><td class="n"><?php echo $e( self::size( (int) $R['data'][ $k ] ) ); ?></td></tr>
					<?php endforeach; ?>
				</table>
				<div class="row">
					<form method="post"><?php echo $this->hidden( 'prune_zips' ); ?><button class="btn sec sm"><?php echo __( 'Eski zipleri temizle' ); ?></button></form>
					<form method="post" onsubmit="return confirm(<?php echo $e( json_encode( __( 'Erişim günlüğü silinsin mi?' ), JSON_UNESCAPED_UNICODE ) ); ?>)"><?php echo $this->hidden( 'clear_log' ); ?><button class="btn sec sm"><?php echo __( 'Günlüğü temizle' ); ?></button></form>
				</div>
			</div>
			<div class="card">
				<h2>GitHub API</h2>
				<?php if ( ! empty( $gh['limit'] ) ) : ?>
					<div class="res-line"><span><?php echo __( 'API kotası (saatlik)' ); ?></span><b><?php echo self::n( $gh['remaining'] ); ?> / <?php echo self::n( $gh['limit'] ); ?></b></div>
					<?php echo self::meter( $gh['limit'] - $gh['remaining'], $gh['limit'] ); ?>
					<p class="small muted"><?php echo $e( _f( 'Kullanılan %1$s · yenilenme %2$s UTC', self::n( $gh['limit'] - $gh['remaining'] ), gmdate( 'H:i', (int) $gh['reset'] ) ) ); ?><?php echo '' === (string) $this->config['github_token'] ? $e( __( ' · token yok, IP kotası' ) ) : ''; ?></p>
				<?php else : ?>
					<p class="small"><span class="pill warn"><?php echo __( 'Okunamadı' ); ?></span> <?php echo $e( $gh['error'] ?? '' ); ?></p>
				<?php endif; ?>
				<div class="res-line"><span><?php echo __( 'Paket önbelleği' ); ?></span><b><?php echo $R['cache_at'] ? $e( self::ago( $R['cache_at'] ) ) : __( 'boş' ); ?></b></div>
				<?php echo self::meter( min( $age, $R['cache_ttl'] ), max( 1, $R['cache_ttl'] ), 'ok' ); ?>
				<p class="small muted"><?php echo $e( _f( 'Her %d dakikada bir GitHub\'dan yenilenir; webhook gelirse hemen.', (int) round( $R['cache_ttl'] / 60 ) ) ); ?></p>
			</div>
			<div class="card">
				<h2>PHP</h2>
				<table class="mini">
					<tr><td><?php echo __( 'Sürüm' ); ?></td><td class="n"><?php echo $e( $R['php'] ); ?></td></tr>
					<tr><td><?php echo __( 'Bellek sınırı' ); ?></td><td class="n"><?php echo $e( '-1' === $R['memory'] ? __( 'sınırsız' ) : $R['memory'] ); ?></td></tr>
					<tr><td><?php echo __( 'Bu sayfanın en yüksek belleği' ); ?></td><td class="n"><?php echo $e( self::size( (int) $R['peak'] ) ); ?></td></tr>
					<tr><td><?php echo __( 'Süre sınırı' ); ?></td><td class="n"><?php echo $R['max_time'] ? _f( '%d sn', (int) $R['max_time'] ) : __( 'sınırsız' ); ?></td></tr>
					<tr><td>cURL</td><td class="n"><?php echo $e( $R['curl'] ?: __( 'yok' ) ); ?></td></tr>
					<?php if ( is_array( $R['load'] ) ) : ?>
						<tr><td><?php echo $shared ? __( 'Makine yükü, paylaşımlı (1/5/15 dk)' ) : __( 'Sunucu yükü (1/5/15 dk)' ); ?></td><td class="n"><?php echo $e( implode( ' / ', array_map( static function ( $x ) { return I18n::num( $x, 2 ); }, $R['load'] ) ) ); ?></td></tr>
					<?php endif; ?>
					<tr><td><?php echo __( 'intl (ülke adları)' ); ?></td><td class="n"><?php echo class_exists( '\Locale' ) ? __( 'var' ) : __( 'yok' ); ?></td></tr>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Depo seçici: seçilenler etiket olarak görünür, × ile kaldırılır; açılır listede
	 * GitHub'dan gelen depolar. Değer gizli alanda virgülle gider.
	 *
	 * @param string $mode private | public | app
	 */
	private function repo_chips( string $name, string $value, string $mode, bool $single = false ): void {
		$list = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ) ) );
		?>
		<div class="chips" data-mode="<?php echo self::e( $mode ); ?>"<?php echo $single ? ' data-single="1"' : ''; ?>>
			<input type="hidden" name="<?php echo self::e( $name ); ?>" value="<?php echo self::e( implode( ', ', $list ) ); ?>">
			<?php foreach ( $list as $r ) : ?>
				<span class="chip" data-v="<?php echo self::e( $r ); ?>"><?php echo self::e( $r ); ?><button type="button" aria-label="<?php echo self::e( _f( '%s kaldır', $r ) ); ?>">×</button></span>
			<?php endforeach; ?>
			<input type="text" class="chip-in" autocomplete="off" placeholder="<?php echo $single ? __( 'Depo seçin' ) : __( 'Depo ekle…' ); ?>">
			<div class="chip-dd" hidden></div>
		</div>
		<?php
	}

	/**
	 * Private erişim: "tümü" ya da seçim. Seçimde her private depo için "depodaki tümü"
	 * (sonradan eklenen paketler dahil) ve depo altında tek tek paketler.
	 */
	private function packages_field( array $catalog, $current, array $repos = array() ): void {
		$all    = '*' === $current;
		$sel    = $all ? array() : (array) $current;
		$rsel   = array_map( 'strtolower', $repos );
		$id     = 'p' . bin2hex( random_bytes( 3 ) );
		$groups = array();
		foreach ( $this->server->private_repos() as $r ) {
			$groups[ strtolower( $r ) ] = array( 'repo' => $r, 'items' => array() );
		}
		foreach ( $catalog as $slug => $r ) {
			if ( ! empty( $r['public'] ) ) {
				continue;
			}
			$k = strtolower( (string) ( $r['repo'] ?? '' ) );
			if ( ! isset( $groups[ $k ] ) ) {
				$groups[ $k ] = array( 'repo' => (string) ( $r['repo'] ?? '' ), 'items' => array() );
			}
			$groups[ $k ]['items'][ $slug ] = $r;
		}
		?>
		<label><?php echo __( 'Private erişim' ); ?> <span class="muted small"><?php echo __( '(public paketler her siteye açık)' ); ?></span></label>
		<select name="scope" onchange="document.getElementById('<?php echo self::e( $id ); ?>').style.display=this.value==='all'?'none':'block'">
			<option value="all" <?php echo $all ? 'selected' : ''; ?>><?php echo __( 'Tüm private paketler (yeni eklenenler dahil)' ); ?></option>
			<option value="some" <?php echo $all ? '' : 'selected'; ?>><?php echo __( 'Seçilen depolar ve paketler' ); ?></option>
		</select>
		<div class="scope" id="<?php echo self::e( $id ); ?>" style="display:<?php echo $all ? 'none' : 'block'; ?>">
			<?php if ( ! $groups ) : ?>
				<p class="small muted"><?php echo __( 'Private depo yok.' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $groups as $k => $g ) : ?>
				<?php $whole = in_array( $k, $rsel, true ); ?>
				<fieldset class="repo-grp<?php echo $whole ? ' whole' : ''; ?>">
					<label class="repo-all"><input type="checkbox" name="repos[]" value="<?php echo self::e( $g['repo'] ); ?>" <?php echo $whole ? 'checked' : ''; ?> onchange="this.closest('fieldset').classList.toggle('whole',this.checked)"> <b><?php echo self::e( $g['repo'] ); ?></b> <span class="muted small"><?php echo self::e( _f( 'tümü, %d paket + sonradan eklenenler', count( $g['items'] ) ) ); ?></span></label>
					<div class="checks">
						<?php foreach ( $g['items'] as $slug => $r ) : ?>
							<label><input type="checkbox" name="packages[]" value="<?php echo self::e( $slug ); ?>" <?php echo ( in_array( $slug, $sel, true ) || in_array( $slug, self::UPDATER_SLUGS, true ) ) ? 'checked' : ''; ?> <?php echo in_array( $slug, self::UPDATER_SLUGS, true ) ? 'disabled' : ''; ?>> <?php echo self::e( $r['name'] ); ?></label>
						<?php endforeach; ?>
					</div>
				</fieldset>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private function view_key_test( string $key, array $catalog, array $stable, array $states ): void {
		$e     = array( __CLASS__, 'e' );
		$hash  = hash( 'sha256', $key );
		$found = null;
		foreach ( (array) $this->config['sites'] as $h => $conf ) {
			if ( hash_equals( strtolower( (string) $h ), $hash ) ) {
				$found = $conf;
				break;
			}
		}
		echo '<div class="card"><h2>' . $e( __( 'Anahtar testi' ) ) . '</h2>';
		if ( ! $found ) {
			echo '<p><span class="pill err">' . $e( __( 'Geçersiz' ) ) . '</span> ' . $e( __( 'Bu anahtar kayıtlı bir siteye ait değil.' ) ) . '</p></div>';
			return;
		}
		$off     = isset( $found['active'] ) && ! $found['active'];
		$site    = array(
			'packages' => $found['packages'] ?? array(),
			'repos'    => (array) ( $found['repos'] ?? array() ),
			'channel'  => ( $found['channel'] ?? 'stable' ) === 'beta' ? 'beta' : 'stable',
			'anon'     => $off,
		);
		$visible = array();
		foreach ( ( 'beta' === $site['channel'] ? $catalog : $stable ) as $slug => $r ) {
			if ( $this->server->can_see( $site, $r ) ) {
				$visible[] = $r['name'] . ' ' . $r['version'];
			}
		}
		$seen = $states[ $hash ]['last_seen'] ?? '';
		echo '<p>' . ( $off ? '<span class="pill err">' . $e( __( 'Pasif' ) ) . '</span> ' : '' ) . '<span class="pill ok">' . $e( __( 'Geçerli' ) ) . '</span> <b>' . $e( $found['name'] ?? '' ) . '</b> · ' . ( 'beta' === $site['channel'] ? __( 'Beta dahil' ) : __( 'Kararlı' ) ) . '</p>';
		echo '<p class="small">' . $e( _f( 'Görebileceği paketler (%d):', count( $visible ) ) ) . ' ' . $e( implode( ', ', $visible ) ?: '—' ) . '</p>';
		echo '<p class="small">' . $e( $seen ? _f( 'Site en son %s bağlandı.', $seen ) : __( 'Site henüz bağlanmadı: WordPress › Setup › Ayarlar › "Bağlantıyı test et".' ) ) . '</p>';
		echo '</div>';
	}

	/** Virgülle ayrılmış depo listesi. $allow_empty: boş liste "-" olarak saklanır (kapalı). $max: en çok kaç depo. */
	private function clean_repos( string $value, string $key, bool $allow_empty = false, int $max = 0 ): string {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', $value ) as $repo ) {
			$repo = trim( preg_replace( '#^https?://github\.com/#', '', trim( $repo ) ), '/' );
			if ( preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
				$out[] = $repo;
			}
		}
		if ( ! $out ) {
			return $allow_empty ? '-' : (string) ( $this->config[ $key ] ?? '' );
		}
		$out = array_values( array_unique( $out ) );
		return implode( ', ', $max ? array_slice( $out, 0, $max ) : $out );
	}
}
