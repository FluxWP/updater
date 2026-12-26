<div align="center">

[English](README.md) · **Türkçe**

# FluxWP Update Server

GitHub release'lerini WordPress güncellemesine çeviren küçük bir PHP sunucusu. **FluxWP Panel** (flx-setup) kurulu siteler private ve public tema ve eklentilerinizi WordPress'in normal **Başlangıç › Güncellemeler** ekranında görür.

![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white) ![Veritabanı yok](https://img.shields.io/badge/veritaban%C4%B1-yok-2fbf8f) ![Paylaşımlı hosting](https://img.shields.io/badge/payla%C5%9F%C4%B1ml%C4%B1-hosting-21759b) ![Docker](https://img.shields.io/badge/Docker-iste%C4%9Fe%20ba%C4%9Fl%C4%B1-2496ed?logo=docker&logoColor=white)

</div>

FluxWP'nin resmi sunucusu `https://updater.fluxwp.com`. Aynı kodla kendi sunucunuzu kurabilirsiniz.

- **Public depolar**: paketler herkese **anahtarsız** sunulur.
- **Private depolar**: paketler yalnız **site anahtarıyla**, anahtara tanımlı paketler kadar görünür.

Varsayılan depo yoktur; depolar /admin › GitHub kartından seçilir. Yalnız Public'e eklenen depo anahtarsız dağıtılır. GitHub token yalnız bu sunucuda durur, sitelere gitmez.

```
GitHub depoları (push → Actions → <slug>-v<sürüm> release + <slug>.zip)
        │ token (private depolar, Contents: Read-only)
        ▼
update server   /admin (panel) · /v1/check · /v1/download/<slug>/<sürüm>.zip · /v1/app/* · /v1/expo/* · /v1/webhook
        ▲ anahtarsız: public paketler · X-FluxWP-Site-Key: + anahtarın private paketleri
WordPress siteleri (FluxWP Panel)
```

Tüm ayarlar **/admin** panelinden girilir; `config.php` gerekmez.

## Kurulum (paylaşımlı hosting, zip)

1. Bir subdomain açın (ör. `updater.example.com`, normal PHP 7.4+ sitesi) ve SSL'i açın.
2. [Releases](../../releases/latest) sayfasından `flx-update-server.zip`'i indirip subdomain'in kök klasörüne açın.
3. `https://<subdomain>/admin` adresinde **İlk kurulum**'u yapın (kurulum anahtarı + kullanıcı adı + parola). Anahtar `FLX_UPDATE_SETUP_TOKEN` (en az 16 karakter). Vermezseniz sunucu bir kez üretip PHP hata günlüğüne (Docker günlüğü) ve `data/.setup-token` dosyasına yazar (0600, webden açılmaz). Sayfada gösterilmez. Yönetici hesabı zaten varsa kurulum açılmaz.
4. **GitHub** kartı: private ve public depoları seçin, token'ı yapıştırın, *Kaydet ve test et*. **Bağlı** görünmeli.
   Token: GitHub › Settings › Developer settings › Fine-grained tokens, yalnız private depolar, **Contents: Read-only**. Yalnız public depo sunacaksanız token gerekmez.
5. **Site ekle**: ad, private paketler (hepsi ya da seçili), kanal, *Anahtar üret*. Anahtar **bir kez** gösterilir; kopyalayıp *Bu anahtarı test et* ile deneyin.
6. Sitede: `flx-setup.zip`'i bir kez kurun, **Setup › Ayarlar**'da anahtarı yapıştırıp *Kaydet ve kontrol et*. Eklentinin varsayılan sunucusu `https://updater.fluxwp.com`; kendi sunucunuz varsa adresini yazın. Anahtarsız site yalnız public paketleri görür.
7. İsteğe bağlı, **anında yayın**: *Secret üret*, bir kez kopyalayın, sonra paket deposunda Settings › Secrets › Actions'a `UPDATE_WEBHOOK_SECRET` adıyla ekleyin. Sonrasında panel ve yönetici API'si yalnız son dört karakteri gösterir. Yoksa yeni sürüm en geç 5 dakikada görünür.

Güncellemek için yeni zip'i üstüne açın. Ayarlar zip'te olmayan `data/settings.json`'da durur. `data/` yazılabilir olmalı.

### Kontrol

- `https://<sunucu>/` → `{"ok":true,…,"configured":true,"public":true}`
- `https://<sunucu>/data/settings.json` → 403
- `https://<sunucu>/admin` → giriş sayfası

## Özellikler

### Site anahtarları

- Sunucuda anahtarın yalnız sha256'sı durur. Kaybedilen anahtar geri alınamaz; siteyi silip yeniden ekleyin.
- **Bağlı siteye anahtar ver:** Genel bakış › Bağlanan siteler'de anahtarsız her kurulumun kendi satırı vardır. Kayıt, istekteki adresten değil, FluxWP Panel'in gönderdiği kurulum kimliğinden türer. "Anahtar ver" anahtarı o satıra bağlar. Anahtarı, tam o kurulum kimliğini sunan bir sonraki kontrol bir kez alır; teslim sonra silinir, 24 saat içinde alınmazsa düşer. Aynı adresi birden fazla kurulum kimliği bildirirse bu satırlar işaretlenir; anahtar vermeden önce siteyi doğrulayın. Her satırda ilk görülme, son görülme ve kurulum kimliğinin kısa ön eki vardır. FluxWP Panel 1.7.0+ gerekir (kurulum kimliği sunucu başına rastgeledir, siteden türetilmez).
- **Aktif/pasif:** pasif anahtarlı site tanınır ama yalnız public paketleri görür; sitede "anahtar sunucuda pasif" yazar.
- **Kapsam:** "Tüm private paketler" ya da seçilen depolar ve paketler. Bir depoda "tümü" işaretlenirse sonradan eklenen paketler de girer. Yeni anahtar private paket görmez (paneldeki özel seçime Flux Setup yine eklenir). `packages` alanı olmayan kayıt private paket görmez; `"*"` hâlâ tümüdür.

### Panel

- **Genel bakış:** son 7/30/90 günde güncelleme denetleyen siteler (anahtarlı ve anahtarsız), kontrol, indirme, aktarılan veri, günlük grafik, paket başına kurulum, ülke haritası ve bağlanan siteler. `data/stats.json`'da durur (günlük toplamlar 120 gün, siteler son görülmeden 180 gün). Her denetim `data/stats.journal` dosyasına eklenir ve toplu olarak, ayrıca panel ya da yönetici API istatistiği okuyunca, bu dosyaya katlanır. Son katlanan sıra numarası saklanır; çökme yüzünden kesilmemiş günlük ikinci kez sayılmaz. IP saklanmaz; ülke istek anında IP'den bulunur (aşağıda *Ülke ve güvenlik*).
- **Kaynaklar:** disk, `data/` dağılımı, GitHub API kotası, paket önbelleğinin yaşı, PHP sınırları. Eski zipler ve erişim günlüğü buradan temizlenir.
- **Depo seçici:** private, public ve uygulama depoları, token'ın gördüğü listeden etiket olarak seçilir. Listede olmayan `owner/repo` yazılıp Enter ile eklenir.
- **Dil:** İngilizce (varsayılan) ve Türkçe; üstteki EN/TR ile değişir.

### Paketler

- Public paketler anahtarsız sunulur, beta sürümleri hariç. Anahtar varsa aynı yanıta anahtarın private paketleri eklenir.
- Bir depo okunamazsa paketleri son bilinen listeden gelir, GitHub kartında "Okunamadı" çıkar.
- Paket listesinin önbelleği dolunca tek istek GitHub'ı yeniden okur. Diğer istekler önceki listeyi beklemeden sunar. Liste hiç yoksa diğerleri o okumayı en çok 20 saniye bekler, GitHub'a kendileri gitmez. Okuma başarısızsa önceki liste kalır ve 30 saniye sonra yeniden denenir. Webhook ve "Paketleri yeniden oku" yine hemen okutur.
- `/v1/check` her paket için `requires_plugins` döndürür (`Requires Plugins:` başlığı); FluxWP Panel eksik eklentileri birlikte kurar.
- Sürümünde `-` olan (ör. `1.3.0-beta.1`) yalnız beta kanalında görünür.

### Kurulum sihirbazı (1.13.0)

Sihirbaz kategorileri ve paketlerin `category`, `order`, `rec` (önerilen) alanları /admin › Paketler ve /admin › Kategoriler'den ayarlanır. Private paketler sihirbazda görünmez. Açıklamalar, SVG ikonlar, galeriler ve site bağlantıları yalnız aşağıda anlatılan GitHub kataloğundan gelir; Updater bunları önbelleğe alıp dağıtır.

Yer bilgisi her sürümle gelir, bu yüzden yeni paket eklemek sunucu güncellemesi gerektirmez: release workflow eklenti başlığındaki `Flux Category:` (kategori anahtarı), `Flux Order:` (sayı) ve `Flux Recommended:` (yes/no) satırlarını release notunun `flx-meta` kısmına yazar. /admin › Paketler'de ayarlanan değer başlığı ezer; yalnız başlıktan farklı olan değer kaydedilir. Bu satırlar olmayan eski sürümler `lib/catalog-meta.php` içindeki eski tabloya düşer; o tabloya artık paket eklenmez.

**Kapalı** (/admin › Paketler ya da yönetici API'sinde `save_pkg_meta` eylemiyle `pkg[<slug>][off]`) paketi hiçbir siteye vermez: kontrol, geri alma sürümleri ve indirmeden çıkar. Kurulu olduğu siteler mevcut kopyayı çalıştırmaya devam eder. Panelde listelenmeye devam eder, yeniden açılabilir.

### Zip saklama

`data/zips` paket başına son 5 sürümü tutar. Beklenen boyutta duran zip yeniden indirilmez; aynı anda gelen istekler de bekleyen kopyayı kullanır. Daha eski sürüm istenirse GitHub release'ten yeniden alınır ve son indirmeden 24 saat sonra silinir. Temizlik her indirmeden sonra ve saatte bir çalışır; sınırlar /admin › Dosyalar'da. GitHub okunamazken hiçbir dosya silinmez.

### Uygulama güncellemeleri

- **Mobil/masaüstü uygulama:** uygulama deposundaki `v<sürüm>` release'leri (panel › GitHub › Uygulama deposu). Dosya adı platformu belirler: `*windows*`, `*macos*`, `*.apk`, `*ios*`.
- **FluxWP masaüstü:** paket deposundaki (ya da `FLX_UPDATE_FLUXAPP_REPO`) `fluxapp-v<sürüm>` release'leri. Dosya adı markayı taşır: `fluxapp-<marka>-<sürüm>-macos-universal.dmg`, `.app.tar.gz`, `.app.tar.gz.sig` ve `fluxapp-<marka>-<sürüm>-windows-x64-setup.exe`, `-setup.exe.sig`, `.msi` (FluxWP/FluxWP `fluxapp-desktop.yml` yükler). Uygulama `tauri` ucunu sorar, imzalı paketi arka planda kurar.

### Gizlilik: site ne gönderir

Her `/v1/check` isteğinde kurulu FluxWP paketleri ve sürümleri, FluxWP Panel sürümü, rastgele kurulum kimliği (sunucu başına bir tane, siteden türetilmez) ve varsa site anahtarı gider. Güncelleme için gereken bu kadar.

FluxWP Panel 1.0.8+ site adresini, WordPress ve PHP sürümünü, saat dilimini ve dili yalnız yönetici izin verdiyse ekler (kurulum sihirbazında ya da FluxWP Panel › Ayarlar'da "Ürünü geliştirmemize yardımcı olun"); izin yoksa `"usage": false` gönderir. İzin yokken sunucu bunların hiçbirini saklamaz ve siteyi kurulum kimliğiyle tanır. Ülke kodu izinden bağımsız olarak isteğin IP'sinden çıkarılır (IP saklanmaz). Kurulum kimliği sunan bir denetim, aynı kimliğe ait eski anahtarsız kaydı (adrese bağlı kalmış olan dahil) kendi kaydına katar. Farklı bir kurulum kimliği yanına yazılır, eskisinin yerine geçmez. `usage` alanı göndermeyen eski istemciler izinli sayılır. Anahtarsız satırların sayısı sınırlıdır; kurulum kimliği seli istatistik dosyasını sınırsız büyütemez.

IP adresi istatistiklere ve `data/access.log`'a yazılmaz. Hatalı anahtar denemesinde yalnız ülke kodu durur. Giriş ve anahtar hataları 10 dakika boyunca, IP olmayan tuzlu bir özette sayılır; `access.log` 90 günden eski satırları siler. Günlük sayaçlar 120 gün, site kayıtları son denetimden sonra 180 gün saklanır.

### Mobil OTA güncellemeleri: Expo (1.16.0)

FluxWP mobil uygulaması için EAS Update yerine kendi barındırdığımız Expo Updates protokolü v1. Uygulama `GET /v1/expo/<marka>/manifest` ister (`expo-platform`, `expo-runtime-version`, `expo-channel-name`); varlıklar içerik adresli `/v1/expo/<marka>/assets/<sha256>.<uzantı>`.

- **İmza CI'da atılır, sunucuda değil.** Özel anahtar GitHub Actions'ta durur; sunucu imzalı baytları saklayıp sunar. Sunucu ele geçse bile imzasız kod gönderilemez, uygulama içindeki sertifikayla doğrular.
- **Yayın:** /admin › Mobil OTA güncellemeleri › *Yayın anahtarı üret* (ya da `FLX_UPDATE_OTA_KEY`). CI bunu `X-FluxWP-OTA-Key` ile `POST /v1/expo/<marka>/assets/missing`, `/assets/<sha256>`, `/publish`, `/rollback` uçlarına gönderir. Sertifika panele yapıştırılırsa (ya da `FLX_UPDATE_OTA_CERT`) başka anahtarla imzalı yayın reddedilir.
- **Sunum:** kanal/platform/runtime başına en yeni güncelleme; cihaz zaten onu çalıştırıyorsa ya da eşleşme yoksa imzalı `noUpdateAvailable`; geri dönüşten sonra imzalı `rollBackToEmbedded`. Panelde her satırda sunulan güncelleme, cihazın son sorduğu an, yayını olmayan runtime'lar ve son 8 güncelleme; *Uygula* eskisini yeniden sunar ya da durdurur.
- **Beta:** `beta` kanalına yayınla, Mobil OTA › Beta altında cihaz ya da site kullanıcısı (`site#kullanıcıNo`) seç; onlar önce alır, *Kararlıya al* herkese açar. Uygulama her kontrolde rastgele cihaz kodu, model ve hesapların `site#kullanıcıNo` bilgisini gönderir (ad/e-posta yok).
- **Masaüstü panel paketi (1.23.0):** FluxWP masaüstü uygulaması (Tauri) aynı uca `expo-platform: macos`, `windows` ya da `linux` ile sorar. Runtime Rust kabuğunun parmak izi, ana varlık `index.html`, her varlığın `key` değeri web paketindeki yolu. Kabuk imzayı aynı OTA sertifikasıyla doğrular; CI masaüstü güncellemesini aynı anahtarlarla yayınlar (FluxWP/FluxWP'de `Desktop OTA update` iş akışı). Beta listeleri, *Kararlıya al*, *Uygula* ve geri alma aynı çalışır. Varlıklar `Content-Security-Policy: sandbox` ile sunulur; yüklenen HTML bu sunucuda sayfa olarak çalışmaz.
- Cihaz istekleri acil durdurma, anahtarsız dağıtım ve ülke kuralına uyar; yayın webhook gibi acil durdurmada da çalışır. Yönetici API'si: `GET /v1/admin/ota`.

### Yönetici API'si: başka bir panelden yönetim (1.12.0)

`/v1/admin/*` bu paneldeki her şeyi başka bir yönetim panelinden (ör. bir WordPress sitesi) gösterip değiştirmeyi sağlar: genel bakış, ülkeler, bağlanan siteler (anahtar ver), anahtarlı siteler (ekle, erişimi düzenle, pasif yap, sil, test et), paketler, GitHub, anında yayın, güvenlik anahtarları ve ülke erişimi, dosyalar ve kaynaklar. İstek anahtarı `X-FluxWP-Manager-Key` (ya da `Authorization: Bearer`) başlığında taşır.

1. /admin › **Yönetici API** › ad verip *Yönetici anahtarı üret*. Anahtar (`flxm_…`) bir kez gösterilir; yalnız sha256 özeti saklanır (`data/settings.json` içinde `manager_keys`).
2. Diğer panelde: sunucu adresi + yönetici anahtarı girilir.

Anahtar tüm ayarlara ve istatistiklere erişir; yönetici anahtarı üretme ve ülke veritabanı dosyası yükleme /admin'de kalır. Panel parolasını API'den değiştirmek için mevcut parola da gerekir (`current_password`). /admin'de anahtarı silince erişim hemen kesilir. Anahtarla yapılan işlemler `data/access.log`'a `manager:<ad>` olarak yazılır. Yönetici API'si acil durdurmada da çalışır, ülke kuralına takılmaz.

### Paket sahipliği (1.24.0)

Bir paketi yalnız sahibi depo dağıtır. Sahip, paket ilk okunduğunda `data/owners.json` dosyasına yazılır; güncellemede bu, paketi bugün dağıtan depodur. Başka bir kaynak depo aynı slug'la sürüm çıkarırsa o sürüm, numarası ne olursa olsun hiç dağıtılmaz: kontrolde, indirmede, imzada, geri alma sürümlerinde ve tanıtımda yoktur. Böylece bir depoya yazma yetkisi, başka depodaki paketlere güncelleme gönderme yolu olmaz.

- /admin uyarı gösterir ve bu sürümleri **Paketler** altında listeler. Paketi o depoya siz taşıdıysanız *Sahibi bu depo yap*'a basın; taşımadıysanız o depoyu ve yazma yetkisi olanları kontrol edin. Yönetici API'si: `set_owner` işlemi (`slug`, `repo`); `settings` yanıtında `pkg_owners` ve `owner_conflicts`.
- Yani bir paketi depolar arasında taşımak /admin'de tek tık ister. O zamana kadar eski deponun sürümleri dağıtılmaya devam eder.
- Engellenen sürüm `data/access.log` dosyasına bir kez `owner-block` olarak yazılır. Sahipler yalnız bütün depolar okunduğunda kaydedilir; kaynaklardan çıkarılan deponun paketleri serbest kalır.
- Paket imzası slug, sürüm ve dosyaya bağlıdır, depoya değil. Slug'ı bu sunucuda bir depoya bağlayan şey sahipliktir.

### Private depoya taşınan paket (1.12.1)

Bir slug'ın private depoda release'i varsa public depodaki eski release'leri yok sayılır: paket artık anahtarsız kurulmaz, yalnız private kopyası izinli anahtarlara sunulur. Anahtarsız kalması isteniyorsa slug *Herkese açık paketler* listesine yazılır. 1.24.0'dan beri bu kural paketin kayıtlı sahibi yokken geçerlidir; paketin sahibi public depoysa /admin'de private depoyu sahip yapın (bkz. *Paket sahipliği*).

### Site adresi ve ülke (1.10.2)

Her güncelleme denetimi, kullanım verisi izninden bağımsız olarak site adresini (şema + host, varsa alt dizin; sorgu yok) ve ülke kodunu kaydeder; zorunlu çerez gibi. Adres istek gövdesinden ya da WordPress User-Agent'ından alınır. IP hiç saklanmaz. WordPress/PHP sürümü, saat dilimi ve dil yine izin ister.

### Ülke ve güvenlik (1.10.0)

- **Ülke tespiti:** her kontrol ve indirmede isteğin ülkesi bulunur, yalnız ülke kodu ve sayaç saklanır; IP hiçbir yere yazılmaz ve harici servise gönderilmez. Kaynak: istek gerçekten Cloudflare IP'sinden geliyorsa `CF-IPCountry` (başka yerden gelen sahte başlık yok sayılır), değilse sunucudaki ülke veritabanı `data/geo/country.mmdb` (DB-IP IP to Country Lite, CC BY 4.0). Veritabanı panelden indirilir ve ayda bir kendiliğinden yenilenir (db-ip.com, olmazsa jsDelivr/npm kopyası); MaxMind GeoLite2-Country.mmdb de elle yüklenebilir.
- **Ülke trafiği (Genel bakış › Ülkeler):** ülke başına site, kontrol, indirme, veri, engellenen istek ve en çok inen paketler; satıra tıklayınca o ülkedeki paketler (kurulu site, indirme).
- **Acil durdurma:** tüm `/v1/check`, paket ve uygulama uçları `503` (`"code":"paused"`) döner, anahtarlı siteler dahil. Panel ve webhook çalışır. `/v1/health` `"paused": true` gösterir.
- **Anahtarsız dağıtımı kapat:** anahtarsız ve pasif anahtarlı istekler, `latest.zip` ve uygulama uçları `401` (`"code":"public_disabled"`) alır; aktif anahtarlı siteler etkilenmez, panelden verilen anahtarın teslimi sürer.
- **Ülke erişimi:** *Seçilen ülkeleri engelle* ya da *Yalnız seçilen ülkelere izin ver*. Engellenen istek `403` (`"code":"region_blocked"`) alır. Ülkesi bulunamayan istek engelle kipinde geçer, izin kipinde engellenir. Varsayılan olarak aktif anahtarlı siteler muaftır.
- Güvenlik değişiklikleri `data/access.log`'a yazılır.

### GitHub kaynaklı paket tanıtımları (1.11.0)

Akış **GitHub → Updater → WordPress** şeklindedir. Açıklamalar, site bağlantıları, ikonlar ve galeri referansları paket depolarındaki `catalog/packages.json` dosyalarında yönetilir. Updater panelinde ikinci bir düzenleme/yükleme alanı yoktur; **GitHub package previews** bölümünde eşitleme durumunu görebilir ve yeniden eşitleyebilirsiniz.

Updater, yapılandırılmış her deponun varsayılan dalındaki son katalog commit'ini okur. Metin ve bağlantıları önbelleğe alır; görselleri ve ikonları ilk kullanımda GitHub'dan indirir, değişmez Git blob özetiyle doğrular ve kendi `/v1/media/` adresinden dağıtır. GitHub token'ı ve private depo yolları istemciye verilmez. GitHub geçici olarak erişilemezse son başarılı katalog korunur.

- `desc`, `website`, `gallery` ve `icons` alanları paket kontrolüyle gelir; bölgesel `pt-br` gibi dil kodları korunur. `shots`, eski istemciler için ilk görseli taşır.
- Galeriler JPEG/PNG/WebP, ikonlar ayrıca güvenli SVG kullanabilir. Raster dosyalar yeniden kodlanır; SVG betikleri, olayları ve dış kaynakları kaldırılır. Görsel başına 8 MB sınırı vardır.
- Özel depolar aynı yapılandırılmış GitHub token'ıyla okunur; tanıtım ve medya yalnız site anahtarının görebildiği paketler için dağıtılır. İmzalı adresler yedi gün geçerlidir. Anahtarın kapatılması/paket izninin kaldırılması mevcut adresleri de engeller.
- Önbellek korunan `data/preview-catalogs/` ve `data/preview-media/` altındadır; sunucu ZIP'i bunları silmez. Yeni bir katalog revizyonu yeni dosya özetlerini otomatik kullanır. PHP GD, DOM/XML ve cURL uzantıları gerekir.

Katalog üretme ve yeni ekran çekme akışı ana FluxWP deposunun `tools/readme-media/README.md` belgesindedir. Private paketlerin kataloğu ve medyası yalnız kendi private depolarına commit edilir.


## Uç noktalar

| | |
|---|---|
| `GET /v1/health` | durum |
| `POST /v1/check` | anahtarsız: public paketler; site anahtarıyla: + izinli private paketler. Yanlış anahtar 403 |
| `GET /v1/download/<slug>/<sürüm>.zip` | public paket anahtarsız, private paket site anahtarıyla; `data/zips`'te saklanır |
| `GET /v1/download/<slug>/<sürüm>.zip.sig` | O zip'in Ed25519 imzası (GitHub Actions'ın ürettiği `<slug>.zip.sig` asset'i), zip ile aynı erişim; imzasız sürümde 404 `unsigned` |
| `GET /v1/app/latest?channel=stable\|beta` | herkese açık; uygulamanın son sürümü ve platform dosyaları |
| `GET /v1/app/download/<tag>/<dosya>` | herkese açık; GitHub'ın kısa ömürlü indirme adresine 302 |
| `GET /v1/fluxapp/<marka>/latest?channel=stable\|beta` | herkese açık; FluxWP masaüstü son sürümü (dmg, setup.exe, msi + güncelleme paketi) |
| `GET /v1/fluxapp/<marka>/download/<macos\|windows\|windows-msi>` | herkese açık; kalıcı bağlantı, son kurulum dosyasına 302 (indirme düğmeleri için) |
| `GET /v1/fluxapp/<marka>/tauri/<target>/<arch>/<sürüm>` | herkese açık; Tauri updater biçimi (`darwin` → `.app.tar.gz`, `windows` → `setup.exe`), yeni sürüm yoksa 204 |
| `GET /v1/fluxapp/download/<tag>/<dosya>` | herkese açık; GitHub indirme adresine 302 |
| `GET /v1/media/<slug>/<blob-id>.<ext>?expires=&site=&sig=` | `/v1/check` yanıtındaki, izin denetimli ve süreli GitHub ikonu veya galeri görseli; Updater önbelleğinden dağıtılır |
| `POST /v1/webhook` | `X-Hub-Signature-256` imzalı; release önbelleğini boşaltır |
| `GET /v1/admin/info\|overview\|resources\|settings\|repos` | yönetici anahtarı (`X-FluxWP-Manager-Key` ya da `Authorization: Bearer`); panel verisi JSON, `?lang=tr\|en`, `overview?r=7\|30\|90` |
| `POST /v1/admin/action` | yönetici anahtarı; panel işlemi çalıştırır, gövde `{"action":"save_switch","switch":"lockdown","on":"1"}` (panel formlarıyla aynı alanlar). Hatalar: 401 `manager_key_invalid`, 429 `rate_limited`, 400 `action_denied`, 422 doğrulama. `GET /v1/admin/settings` `webhook_secret` alanını boş, `webhook_secret_hint` alanını son dört karakter döner; `gen_webhook` secret'ın tamamını bir kez döner |
| `POST /v1/admin/test-key` | yönetici anahtarı; `{"key":"flxu_…"}` → geçerli mi, aktif mi, görünen paketler |
| `GET /admin` | yönetim paneli (`/status` buraya yönlenir) |

## Docker / Coolify (isteğe bağlı)

Build pack **Dockerfile**, kalıcı depolama `/var/www/html/data`. Ayarlar yine /admin'den girilir; ortam değişkenleri de olur, panel değerleri onları ezer.

| Değişken | Açıklama |
|---|---|
| `FLX_UPDATE_GITHUB_TOKEN` | GitHub token |
| `FLX_UPDATE_REPO` | private depolar, virgülle |
| `FLX_UPDATE_PUBLIC_REPOS` | public depolar, virgülle (boşsa anahtarsız güncelleme kapalı) |
| `FLX_UPDATE_APP_REPO` | uygulama deposu (tag `v<sürüm>`) |
| `FLX_UPDATE_FLUXAPP_REPO` | FluxWP masaüstü deposu, paket deposundan ayrıysa |
| `FLX_UPDATE_SITES` | JSON: `{"<sha256>":{"name":"…","packages":"*","channel":"stable"}}` (panelde salt okunur) |
| `FLX_UPDATE_WEBHOOK_SECRET` | webhook secret (kayıtlı değer bir daha gösterilmez) |
| `FLX_UPDATE_ADMIN_USER` / `FLX_UPDATE_ADMIN_PASSWORD` | panel girişi (ilk kurulum yerine); `FLX_UPDATE_ADMIN_PASSWORD_HASH` `password_hash()` çıktısı alır |
| `FLX_UPDATE_SETUP_TOKEN` | ilk kurulum anahtarı, en az 16 karakter; boşsa PHP hata günlüğüne ve `data/.setup-token` dosyasına yazılır |
| `FLX_UPDATE_BASE_URL` | boşsa istekten bulunur |
| `FLX_UPDATE_CACHE_TTL` | release önbelleği, sn (300) |
| `FLX_UPDATE_DATA_DIR` | varsayılan `./data` |
| `FLX_UPDATE_LANG` | panelin varsayılan dili: `en` (varsayılan) ya da `tr` |

Eski `config.php` çalışmaya devam eder: parolasıyla giriş yapılır, siteleri panelde salt okunur görünür.

### GitHub token'ını koruyun

- **Fine-grained** token kullanın: yalnız paket depoları, *Contents: Read-only* ve bitiş tarihi. Sızsa bile onunla hiçbir şey yazılamaz.
- Token `data/settings.json` içinde durur. `data/` için en iyi yer web kökünün dışıdır: `FLX_UPDATE_DATA_DIR` (ya da `config.php` içinde `data_dir`) verip klasörü taşıyın. Web kökünün içindeyken `.htaccess` kapatır; nginx'te aşağıdaki kuralı ekleyin. Dosya internetten açılabiliyorsa /admin kırmızı uyarı gösterir.
- Panel yalnız son dört karakteri gösterir; site uçları token'ı hiçbir zaman vermez.

### Nginx

```
location ~ ^/(config\.php|config\.sample\.php|lib/|data/|bin/|tests/|Dockerfile|docker-compose\.yml|[^/]+\.md$|\.) { deny all; }
location / { try_files $uri /index.php$is_args$args; }
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass php; }
```

## Sorun giderme

| Belirti | Bakılacak yer |
|---|---|
| Sitede "Could not resolve host" | Sunucu adresi yanlış ya da subdomain/DNS henüz yok. Resmi sunucu: `https://updater.fluxwp.com` |
| Sitede "Site anahtarı geçersiz" | /admin › *Var olan bir anahtarı test et*; site silindiyse yeniden ekleyin |
| Sitede "HTTP 502" | /admin › GitHub kartı kırmızı mı: token süresi dolmuş/yanlış |
| Yeni sürüm görünmüyor | Paket deposunun Actions işi yeşil mi; /admin › *Paketleri yeniden oku* |
| Kayıtlar | `data/access.log`, PHP hata günlüğü |

## Geliştirici

FluxWP Update Server, **Ahmet Yılmaz** ([@sharkpaw](https://github.com/sharkpaw)) tarafından yürütülmekte ve geliştirilmektedir.

<table><tr><td align="center"><a href="https://github.com/sharkpaw"><img src="https://github.com/sharkpaw.png?size=120" width="64" alt="Ahmet Yılmaz"><br><b>Ahmet Yılmaz</b></a><br><sub>Proje lideri · Maintainer</sub></td></tr></table>

### Katkıda bulunanlar

Issue ve pull request'ler açıktır. Katkıda bulunanlar burada listelenecek.

### FluxWP masaüstü kaynağı (1.10.1)

/admin › GitHub içindeki **FluxWP masaüstü deposu**, `fluxapp-v<sürüm>` yayınlarını okur. Resmî uygulama için `FluxWP/FluxWP` seçin. Bu alan, `v<sürüm>` etiketli genel uygulama deposundan ve WordPress paket kaynaklarından ayrıdır. Boş bırakılınca eski ilk-private-depo davranışı korunur.
