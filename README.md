<div align="center">

**English** · [Türkçe](README.tr.md)

# FluxWP Update Server

A small PHP server that turns GitHub releases into WordPress updates. Sites running **FluxWP Panel** (flx-setup) see your private and public themes and plugins on the normal **Dashboard › Updates** screen.

![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white) ![No database](https://img.shields.io/badge/database-none-2fbf8f) ![Shared hosting](https://img.shields.io/badge/runs%20on-shared%20hosting-21759b) ![Docker](https://img.shields.io/badge/Docker-optional-2496ed?logo=docker&logoColor=white)

</div>

The official FluxWP server is `https://updater.fluxwp.com`. The same code runs your own server.

- **Public repositories**: packages are served to everyone, no key needed.
- **Private repositories**: packages are served only with a **site key**, limited to the packages assigned to that key.

There are no default repositories. You pick them in /admin › GitHub; a repository added only to Public is served without a key. The GitHub token stays on this server and never reaches the sites.

```
GitHub repositories (push → Actions → <slug>-v<version> release + <slug>.zip)
        │ token (private repositories, Contents: Read-only)
        ▼
update server   /admin (panel) · /v1/check · /v1/download/<slug>/<version>.zip · /v1/app/* · /v1/expo/* · /v1/webhook
        ▲ no key: public packages · X-FluxWP-Site-Key: + the key's private packages
WordPress sites (FluxWP Panel)
```

Everything is set in the **/admin** panel; `config.php` is not needed.

## Install (shared hosting, zip)

1. Create a subdomain (e.g. `updater.example.com`) as a plain PHP 7.4+ site and turn on SSL.
2. Download `flx-update-server.zip` from [Releases](../../releases/latest) and extract it into the subdomain's root folder.
3. Open `https://<subdomain>/admin` and complete **First-time setup** (setup token + username + password). The token is `FLX_UPDATE_SETUP_TOKEN` (at least 16 characters). If you do not set it, the server creates one, writes it once to the PHP error log (the Docker log) and to `data/.setup-token` (mode 0600, not served). It is not shown on the page. An account that already exists is unchanged.
4. **GitHub** card: pick the private and public repositories, paste the token, then *Save and test*. It should show **Connected**.
   Token: GitHub › Settings › Developer settings › Fine-grained tokens, only the private repositories, **Contents: Read-only**. Public-only servers need no token.
5. **Add site**: name, private packages (all or selected), channel, then *Generate key*. The key is shown **once**; copy it and check it with *Test this key*.
6. On the WordPress site: install `flx-setup.zip` once, open **Setup › Settings**, paste the key and *Save and check*. The plugin uses `https://updater.fluxwp.com` by default; enter your own address if you run your own server. A site without a key sees only public packages.
7. Optional, **instant publish**: *Generate secret*, copy it once, then add it to the package repository under Settings › Secrets › Actions as `UPDATE_WEBHOOK_SECRET`. The panel and the admin API show only the last four characters after that. Without it a new version shows up within 5 minutes.

To upgrade, extract the new zip over the old one. Settings live in `data/settings.json`, which is not in the zip. `data/` must be writable.

### Check

- `https://<server>/` returns `{"ok":true,…,"configured":true,"public":true}`
- `https://<server>/data/settings.json` returns 403
- `https://<server>/admin` shows the login page

## Features

### Site keys

- Only the key's sha256 is stored. A lost key cannot be recovered: delete the site and add it again.
- **Issue a key to a connected site:** under Overview › Connected sites, each keyless install is its own row. The record follows the install ID FluxWP Panel sends, not the address in the request. "Issue key" binds the key to that row. The next check that presents exactly that install ID receives the key once; the handout is then cleared, and it expires after 24 hours if it is not claimed. If more than one install ID reports the same address, those rows are marked so you can verify the site before issuing a key. Each row shows when it was first and last seen, and a short prefix of the install ID. Needs FluxWP Panel 1.7.0+ (the install ID is random per server, not derived from the site).
- **Enable/disable:** "Disable" turns a key off. A disabled key still identifies the site but only unlocks public packages; the site shows "key disabled on server".
- **Scope:** "All private packages", or selected repositories and packages. Ticking "all" for a repository also covers packages added later. A new key starts with no private access (the panel still adds Flux Setup to a custom selection). A site record with no `packages` field does not see private packages; `"*"` still means all of them.

### Panel

- **Overview:** sites that checked for updates in the last 7/30/90 days (with and without a key), checks, downloads, data sent, a daily chart, installs per package, a country map and the connected sites. Stored in `data/stats.json` (daily totals 120 days, sites 180 days after last seen). Each check is appended to `data/stats.journal` and folded into that file in batches, and again when the panel or the admin API reads statistics. The last folded sequence is stored, so a journal left behind by a crash is not counted twice. IPs are not stored; the country is looked up from the request's IP while it is handled (see *Countries and security* below).
- **Resources:** disk, `data/` breakdown, GitHub API quota, package cache age, PHP limits. Old zips and the access log are cleaned from here.
- **Repository picker:** private, public and app repositories are chosen as tags from the list GitHub returns for the token. Type `owner/repo` and press Enter to add one that is not listed.
- **Language:** English (default) and Turkish, switched with EN/TR at the top.

### Packages

- Public packages are served without a key, except beta versions. With a key, the key's private packages are added to the same response.
- If a repository cannot be read, its packages come from the last known list and the GitHub card shows "Unreadable".
- When the cached package list expires, one request re-reads GitHub. Every other request keeps serving the previous list and does not wait. If there is no list yet, the others wait up to 20 seconds for that one read instead of calling GitHub themselves. A failed read keeps the previous list and tries again after 30 seconds. The webhook and Reload packages still force a new read.
- `/v1/check` returns `requires_plugins` for every package (the `Requires Plugins:` header), so FluxWP Panel can install missing plugins together.
- A version containing `-` (e.g. `1.3.0-beta.1`) is visible only on the beta channel.

### Setup wizard (1.13.0)

The server configures wizard categories and each package's `category`, `order` and `rec` (recommended) fields in /admin › Packages and /admin › Categories. Private packages never appear in the wizard. Descriptions, SVG icons, galleries and publisher links come exclusively from the repository's GitHub catalog described below; the updater mirrors and distributes them.

Placement comes with each release, so adding a package never needs a server update: the release workflow writes the plugin header lines `Flux Category:` (category key), `Flux Order:` (number) and `Flux Recommended:` (yes/no) into the release's `flx-meta` note. A value set in /admin › Packages overrides the header; only values that differ from it are saved. Older releases without these lines fall back to the built-in table in `lib/catalog-meta.php`, which is no longer extended.

**Off** (/admin › Packages, or `pkg[<slug>][off]` through the admin API action `save_pkg_meta`) stops serving a package to every site: it is left out of checks, rollback versions and downloads. Sites that have it keep running their installed copy. The panel keeps listing it so it can be switched back on.

### Zip storage

`data/zips` keeps the last 5 versions of each package. A stored zip of the expected size is not downloaded again, including when several requests arrive together. An older version is fetched from the GitHub release again and deleted 24 hours after its last download. Cleanup runs after each download and once an hour; the limits are in /admin › Files. Nothing is deleted while GitHub is unreachable.

### Privacy: what a site sends

Every `/v1/check` carries the installed FluxWP packages and versions, the FluxWP Panel version, a random install ID (one per server, not derived from the site) and the site key if there is one. This is what updates need.

FluxWP Panel 1.0.8+ adds the site address, WordPress and PHP version, time zone and language only when the admin opted in ("Help us improve FluxWP" in the setup wizard or FluxWP Panel › Settings), and sends `"usage": false` otherwise. Without opt-in the server stores none of those and identifies the site by its install ID. The country code is derived from the request's IP regardless of opt-in (the IP is not stored). A check that presents an install ID folds any older keyless row with that same install ID into its record. A different install ID is stored beside it and does not replace it. Older clients without the `usage` field are treated as opted in. Keyless rows are capped so a flood of install IDs cannot grow the statistics file without limit.

IP addresses are not written to the statistics or to `data/access.log`. A failed key attempt records the country only. Login and key failures are counted for 10 minutes under a salted hash that is not the IP; `access.log` drops lines older than 90 days. Daily counters are kept 120 days, site records 180 days after the last check.

### App updates

Choose **FluxWP desktop repository** under /admin › GitHub for `fluxapp-v<version>` releases. This is separate from the generic app repository (`v<version>`) and WordPress package repositories. For the official app, select `FluxWP/FluxWP`. Leaving it empty preserves the legacy first-private-repository fallback.

- **Mobile/desktop app:** releases tagged `v<version>` in the app repository (panel › GitHub › App repository). File names decide the platform: `*windows*`, `*macos*`, `*.apk`, `*ios*`.
- **FluxWP desktop:** `fluxapp-v<version>` releases in the package repository (or `FLX_UPDATE_FLUXAPP_REPO`). File names carry the brand: `fluxapp-<brand>-<version>-macos-universal.dmg`, `.app.tar.gz`, `.app.tar.gz.sig` and `fluxapp-<brand>-<version>-windows-x64-setup.exe`, `-setup.exe.sig`, `.msi`, `fluxapp-<brand>-<version>-linux-x64.AppImage`, `.AppImage.sig`, `-linux-x64.deb` (uploaded by `fluxapp-desktop.yml` in FluxWP/FluxWP). The app asks the `tauri` endpoint and installs signed bundles in the background.

### Mobile OTA updates: Expo (1.16.0)

Self-hosted [Expo Updates protocol v1](https://docs.expo.dev/technical-specs/expo-updates-1/) for the FluxWP mobile app, instead of EAS Update. The app (`expo-updates`) asks `GET /v1/expo/<brand>/manifest` with `expo-platform`, `expo-runtime-version` and `expo-channel-name`; assets are content-addressed under `/v1/expo/<brand>/assets/<sha256>.<ext>`.

- **Signing happens in CI, not here.** GitHub Actions signs each manifest and directive with the code signing private key; this server stores and serves the signed bytes. A compromised server cannot push unsigned code: the app verifies against the certificate embedded in it.
- **Publishing:** /admin › Mobile OTA updates › *Generate publish key* (or `FLX_UPDATE_OTA_KEY`). CI sends it as `X-FluxWP-OTA-Key` to `POST /v1/expo/<brand>/assets/missing`, `/assets/<sha256>`, `/publish` and `/rollback`. Optionally paste the certificate (or `FLX_UPDATE_OTA_CERT`): a publish signed with another key is then rejected. Assets are checked against their sha256 and must point to this server.
- **Serving:** the newest update per channel/platform/runtime, a signed `noUpdateAvailable` when the device already runs it or nothing matches, and a signed `rollBackToEmbedded` after a rollback. The panel shows each slot with the served update, the last device check, runtimes devices ask for without an update, and the last 8 updates; *Apply* serves an earlier one again or pauses.
- Device checks follow the emergency stop, keyless switch and country rules like the other app endpoints. Publishing works during an emergency stop, like the webhook. Admin API: `GET /v1/admin/ota`; actions `save_ota_cert`, `ota_activate` (`gen_ota_key` stays on /admin).
- **Beta:** publish to the `beta` channel, then pick devices or site users (`site#userID`) under Mobile OTA updates › Beta; they get it first, *Promote to stable* gives it to everyone. The app sends a random device code, the model and its accounts' `site#userID` (no names or e-mails) with each check.
- **Desktop panel bundle (1.23.0):** the FluxWP desktop app (Tauri) asks the same endpoint with `expo-platform: macos`, `windows` or `linux`. The runtime is the fingerprint of the Rust shell, the launch asset is `index.html` and each asset's `key` is its path in the web bundle. The shell verifies the signature with the same OTA certificate, so CI publishes desktop updates with the same keys (`Desktop OTA update` workflow in FluxWP/FluxWP). Beta lists, *Promote to stable*, *Apply* and rollback work the same. Assets are served with `Content-Security-Policy: sandbox`, so an uploaded HTML file never runs as a page on this server.
- Storage: `data/expo/<brand>/` (state, updates, shared assets). Assets no update uses any more are deleted.

### Admin API: manage from another panel (1.12.0)

`/v1/admin/*` lets another admin panel (for example a WordPress site) show and change everything on this panel: overview, countries, connected sites (issue keys), keyed sites (add, edit access, disable, delete, test), packages, GitHub, instant publish, security switches and country access, files and resources. Requests carry the key in `X-FluxWP-Manager-Key` (or `Authorization: Bearer`).

1. /admin › **Admin API** › name it, *Generate manager key*. The key (`flxm_…`) is shown once; only its sha256 is stored (`manager_keys` in `data/settings.json`).
2. In the other panel: enter the server address + manager key.

The key reaches every setting and statistic, except creating manager keys and uploading the country database file; those stay on /admin. Changing the panel password over the API also needs the current password (`current_password`). Delete a key on /admin to cut its access at once. Actions over the key are written to `data/access.log` as `manager:<name>`. The admin API keeps working during an emergency stop and ignores country rules.

### Package ownership (1.24.0)

A package is served only from the repository that owns it. The owner is recorded in `data/owners.json` the first time the package is read; on upgrade that is the repository serving it today. If another source repository publishes a release with the same slug, that release is not served at all, whatever its version: not in checks, downloads, signatures, rollback versions or previews. This keeps write access to one repository from becoming a way to ship updates for packages that live in another.

- /admin shows a warning and lists such releases under **Packages**. If you moved the package to that repository yourself, press *Make this repository the owner*; if you did not, review that repository and who can write to it. Admin API: action `set_owner` (`slug`, `repo`); `settings` returns `pkg_owners` and `owner_conflicts`.
- Moving a package between repositories therefore takes one click on /admin. Until then the old repository's releases keep being served.
- A blocked release is logged once in `data/access.log` as `owner-block`. Owners are recorded only when every repository was read; a repository that is removed from the sources frees its packages.
- Release signatures bind the slug, version and file, not the repository. Ownership is what ties a slug to a repository on this server.

### Package moved to a private repository (1.12.1)

When a slug has releases in a private repository, its old releases in a public repository are ignored: the package no longer installs without a key, only the private copy is offered to keys that allow it. To keep such a package keyless, add its slug to *Public packages*. Since 1.24.0 this applies while the package has no recorded owner; once the public repository owns it, set the private repository as owner on /admin (see *Package ownership*).

### Site address and country (1.10.2)

Every update check records the site address (scheme + host, plus subdirectory; no query) and the country code, regardless of the usage-data opt-in, like a strictly necessary cookie. The address comes from the request body or WordPress's User-Agent. IPs are never stored. WordPress/PHP versions, time zone and locale still need the opt-in.

### Countries and security (1.10.0)

- **Country lookup:** every check and download is mapped to a country; only the country code and a counter are stored, the IP is never written anywhere or sent to an outside service. Source: `CF-IPCountry` when the request really comes from a Cloudflare IP (the header is ignored otherwise, so it cannot be spoofed), else the local database `data/geo/country.mmdb` (DB-IP IP to Country Lite, CC BY 4.0). The panel downloads it and refreshes it monthly (db-ip.com, falling back to the jsDelivr/npm copy); a MaxMind GeoLite2-Country.mmdb can be uploaded too.
- **Traffic by country (Overview › Countries):** sites, checks, downloads, data, blocked requests and top packages per country; click a row for that country's packages (installed on, downloads).
- **Emergency stop:** `/v1/check`, package and app endpoints return `503` (`"code":"paused"`), keyed sites included. The panel and webhook keep working; `/v1/health` shows `"paused": true`.
- **Turn keyless off:** keyless requests and disabled keys, `latest.zip` and the app endpoints get `401` (`"code":"public_disabled"`). Sites with an active key are not affected; keys issued from the panel are still delivered.
- **Country access:** *Block selected countries* or *Allow only selected countries*. A blocked request gets `403` (`"code":"region_blocked"`). An unknown country passes in block mode and is blocked in allow mode. Sites with an active key are exempt by default.
- Security changes are written to `data/access.log`.

### GitHub-owned package previews (1.11.0)

The flow is **GitHub → Updater → WordPress**. Manage descriptions, publisher links, icons and gallery references in each package repository's `catalog/packages.json`. There is no second editing/upload surface in the updater. **GitHub package previews** shows synchronization status and provides an authenticated refresh action.

For each configured repository, the updater reads the latest catalog commit on its default branch. It caches text and links; media is downloaded from GitHub on first use, verified against its immutable Git blob and served from this server's `/v1/media/` endpoint. GitHub credentials and private source paths never reach the client. Temporary GitHub failures preserve the last good manifest.

- Package checks include `desc`, `website`, `gallery` and `icons`; regional locale codes such as `pt-br` are preserved. `shots` remains a first-image alias for older clients.
- Galleries support JPEG/PNG/WebP; icons may also use sanitized SVG. Raster files are re-encoded; SVG scripts, event handlers and remote resources are removed. Each source asset is limited to 8 MB.
- Private repositories use the configured GitHub token. Metadata and media are distributed only for packages authorized for the requesting site. Signed URLs expire after seven days, and disabling a site/removing its package permission revokes existing URLs.
- Protected caches live in `data/preview-catalogs/` and `data/preview-media/` and survive server upgrades. A new catalog revision automatically selects new blob references. PHP GD, DOM/XML and cURL are required.

The main FluxWP repository's `tools/readme-media/README.md` documents capture and catalog generation. Private package catalogs and media are committed only to their own private repositories.


## Endpoints

| | |
|---|---|
| `GET /v1/health` | status |
| `POST /v1/check` | no key: public packages; with a site key: plus allowed private packages. Wrong key: 403 |
| `GET /v1/download/<slug>/<version>.zip` | public package without a key, private package with a site key; cached in `data/zips` |
| `GET /v1/download/<slug>/<version>.zip.sig` | Ed25519 signature of that zip (release asset `<slug>.zip.sig`, made by GitHub Actions), same access as the zip; 404 `unsigned` if the release has none |
| `GET /v1/download/<slug>/latest.zip` | latest stable version the caller may see (for website download buttons); public without a key, private still needs a site key unless the package is ticked under GitHub › **Public packages** (e.g. `flx-setup` for the fluxwp.com download button) |
| `GET /v1/app/latest?channel=stable\|beta` | public; latest app version and platform files |
| `GET /v1/app/download/<tag>/<file>` | public; 302 to GitHub's short-lived download URL |
| `GET /v1/fluxapp/<brand>/latest?channel=stable\|beta` | public; latest FluxWP desktop (dmg, setup.exe, msi + update bundle) |
| `GET /v1/fluxapp/<brand>/download/<macos\|windows\|windows-msi>` | public; stable link, 302 to the latest installer (for download buttons) |
| `GET /v1/fluxapp/<brand>/tauri/<target>/<arch>/<version>` | public; Tauri updater format (`darwin` → `.app.tar.gz`, `windows` → `setup.exe`), 204 if there is no newer version |
| `GET /v1/fluxapp/download/<tag>/<file>` | public; 302 to the GitHub download URL |
| `GET /v1/media/<slug>/<blob-id>.<ext>?expires=&site=&sig=` | Authorized, expiring GitHub icon or gallery image from `/v1/check`; served from the updater cache |
| `POST /v1/webhook` | signed with `X-Hub-Signature-256`; clears the release cache |
| `GET /v1/admin/info\|overview\|resources\|settings\|repos` | manager key (`X-FluxWP-Manager-Key` or `Authorization: Bearer`); panel data as JSON, `?lang=tr\|en`, `overview?r=7\|30\|90` |
| `POST /v1/admin/action` | manager key; runs a panel action, body `{"action":"save_switch","switch":"lockdown","on":"1"}` (same fields as the panel forms). Errors: 401 `manager_key_invalid`, 429 `rate_limited`, 400 `action_denied`, 422 validation. `GET /v1/admin/settings` returns `webhook_secret` empty and `webhook_secret_hint` as the last four characters; `gen_webhook` returns the full secret once |
| `POST /v1/admin/test-key` | manager key; `{"key":"flxu_…"}` → valid, active, visible packages |
| `GET /admin` | admin panel (`/status` redirects here) |

## Docker / Coolify (optional)

Build pack **Dockerfile**, persistent storage `/var/www/html/data`. Settings can still be entered in /admin; environment variables work too, and panel values override them.

| Variable | Description |
|---|---|
| `FLX_UPDATE_GITHUB_TOKEN` | GitHub token |
| `FLX_UPDATE_REPO` | private repositories, comma separated |
| `FLX_UPDATE_PUBLIC_REPOS` | public repositories, comma separated (empty: no keyless updates) |
| `FLX_UPDATE_APP_REPO` | app repository (tags `v<version>`) |
| `FLX_UPDATE_FLUXAPP_REPO` | FluxWP desktop repository, if not the package repository |
| `FLX_UPDATE_SITES` | JSON: `{"<sha256>":{"name":"…","packages":"*","channel":"stable"}}` (read-only in the panel) |
| `FLX_UPDATE_WEBHOOK_SECRET` | webhook secret (stored value is not shown again) |
| `FLX_UPDATE_ADMIN_USER` / `FLX_UPDATE_ADMIN_PASSWORD` | panel login (instead of first setup); `FLX_UPDATE_ADMIN_PASSWORD_HASH` takes a `password_hash()` value |
| `FLX_UPDATE_SETUP_TOKEN` | first-run setup token, at least 16 characters; if empty, one is written to the PHP error log and `data/.setup-token` |
| `FLX_UPDATE_BASE_URL` | taken from the request if empty |
| `FLX_UPDATE_CACHE_TTL` | release cache in seconds (300) |
| `FLX_UPDATE_DATA_DIR` | default `./data` |
| `FLX_UPDATE_LANG` | panel default language: `en` (default) or `tr` |

An old `config.php` keeps working: its password logs in and its sites show read-only in the panel.

### Keep the GitHub token safe

- Use a **fine-grained** token limited to the package repositories with *Contents: Read-only* and an expiry date. Even if it leaks, nothing can be written with it.
- The token is stored in `data/settings.json`. The best place for `data/` is outside the web root: set `FLX_UPDATE_DATA_DIR` (or `data_dir` in `config.php`) and move the folder. Inside the web root it is closed by `.htaccess`; on nginx add the rule below. /admin shows a red warning when the file can be opened from the internet.
- The panel shows only the last four characters; the site endpoints never return the token.

### Nginx

```
location ~ ^/(config\.php|config\.sample\.php|lib/|data/|bin/|tests/|Dockerfile|docker-compose\.yml|[^/]+\.md$|\.) { deny all; }
location / { try_files $uri /index.php$is_args$args; }
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass php; }
```

## Troubleshooting

| Symptom | Where to look |
|---|---|
| "Could not resolve host" on the site | Wrong server address, or the subdomain/DNS is not there yet. Official server: `https://updater.fluxwp.com` |
| "Invalid site key" on the site | /admin › *Test an existing key*; add the site again if it was deleted |
| "HTTP 502" on the site | Is the GitHub card red? The token expired or is wrong |
| New version does not show up | Did the package repository's Actions run pass? /admin › *Reload packages* |
| Logs | `data/access.log`, PHP error log |

## Maintainers

FluxWP Update Server is led and maintained by **Ahmet Yılmaz** ([@sharkpaw](https://github.com/sharkpaw)).

<table><tr><td align="center"><a href="https://github.com/sharkpaw"><img src="https://github.com/sharkpaw.png?size=120" width="64" alt="Ahmet Yılmaz"><br><b>Ahmet Yılmaz</b></a><br><sub>Project lead · Maintainer</sub></td></tr></table>

### Contributors

Issues and pull requests are welcome. Contributors will be listed here.
