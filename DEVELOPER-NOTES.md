# DFY License System — developer notes

Handoff for anyone (or any AI chat) continuing **DFY License Hub** and **DFY License Manager**.
Read this, `README.md` and `dfy-license-hub/readme.txt` first, run the tests, then change code.
The code is the source of truth: if this file and the code disagree, trust the code and fix this file.

This repository is **public**: never commit license keys, passwords, tokens, the real hub address
(`dfy-license-manager/hub-config.php`), customer names/emails, Asana links or site lists.

## 1. What it is

Two WordPress plugins that manage the premium plugin licenses BuddyBoss DFY (Done-For-You) gives each client for **one year**.

| Plugin | Version | Installed on | Job |
|---|---|---|---|
| **DFY License Hub** | **1.16.0** | ONE internal BuddyBoss site (wp-admin menu **DFY Licenses**); address only in `hub-config.php` (not in Git) | List of DFY sites, encrypted agency keys, start/end dates, daily checks, reminder emails, removes licenses from vendors directly as a backup |
| **DFY License Manager** | **1.11.1** | EVERY DFY client site (build sites and the clients' live domains) | Connects to the hub by itself, activates or takes over the licenses, removes them after the year, shows the customer a popup/notice |

Vendors handled (slug → label), defined in `shared/class-dfy-license-remote.php` `VENDORS`:
`elementor-pro` Elementor Pro · `gravityforms` Gravity Forms · `learndash` LearnDash LMS · `wp-fusion` WP Fusion ·
`automatorwp-pro` AutomatorWP Pro · `uncanny-automator-pro` Uncanny Automator Pro (code still supports it, but it was removed from the hub's Licenses page in 1.15.0) ·
`wp-all-import-pro` WP All Import Pro · `restrict-content-pro` Restrict Content Pro (SolidWP).

## 2. Repository

- GitHub `jakir-git/dfy-license-system`. `main` = Hub 1.15.0 / Manager 1.11.1; branch `hub-1.16.0-agent-rest` = Hub 1.16.0 (DFY Agent REST) until it is merged.
- `dist/` (built zips) and `dfy-license-manager/hub-config.php` are gitignored. After a fresh clone:
  `cp dfy-license-manager/hub-config.example.php dfy-license-manager/hub-config.php` and set the hub address
  (`https://<hub site>/wp-json/dfy-lh/v1/`) before `./build.sh`.

### Repo layout
```
README.md                     overview + setup + tests
build.sh                      copies shared/*.php into both plugins, zips to dist/<plugin>-<version>.zip
shared/                       class-dfy-crypto.php, class-dfy-license-remote.php  (EDIT HERE, not the copies in includes/)
dfy-license-hub/
  dfy-license-hub.php         bootstrap, version const DFY_LH_VERSION, upgrade routines, cron hooks
  readme.txt                  day-to-day how-to for the DFY team
  assets/admin.css
  includes/class-lh-store.php   DB table {prefix}dfy_lh_sites, settings, encrypted licenses
  includes/class-lh-engine.php  the rules: clock, warnings, expiry, removal, reminders
  includes/class-lh-rest.php    REST endpoints the client sites call
  includes/class-lh-agent-rest.php  DFY Agent REST: add a site / read its status (1.16.0)
  includes/class-lh-admin.php   wp-admin UI (Sites / Licenses / Settings, Add-site popup, actions)
  includes/class-lh-email.php   designed HTML reminder email (booking button)
  includes/class-lh-asana.php   fills customer name/email from an Asana project link
dfy-license-manager/
  dfy-license-manager.php     bootstrap, DFY_LM_VERSION, REST /dfy-lm/v1/challenge + /ping, cron, deactivation hook
  hub-config.example.php      template; real hub-config.php is gitignored but shipped in the zip
  hub-config.php              (gitignored) defines DFY_LM_DEFAULT_HUB = the hub's REST address
  uninstall.php               last-chance removal + deletes options
  includes/class-lm-client.php  connect / auto_connect / heartbeat / remove_all / signed HTTP
  includes/class-lm-vendors.php per-vendor activate, deactivate, detect, fingerprint, evidence of first setup
  includes/class-lm-admin.php   Settings → DFY Licenses page, expiry popup + notice, deactivate confirm
tests/license/                plain-PHP tests (run, admin-actions, admin-smoke, agent-rest) with WordPress + vendor stubs (no WordPress needed)
```

## 3. Build, test, release

On the original Mac PHP was not on PATH; Local's PHP was used:
```bash
PHP="$HOME/Library/Application Support/Local/lightning-services/php-8.2.29+0/bin/darwin-arm64/bin/php"
cd <checkout>/dfy-license-system
"$PHP" tests/license/run.php .            # 146 passed (end-to-end hub + manager in one process)
"$PHP" tests/license/admin-actions.php .  # 16 passed
"$PHP" tests/license/admin-smoke.php .    # "hub site ok"
"$PHP" tests/license/agent-rest.php .     # 21 passed (DFY Agent REST, Hub 1.16.0)
./build.sh                                 # needs dfy-license-manager/hub-config.php
```
Release steps used so far: bump the version in **both** places of the plugin file (header `Version:` and the `define`),
run all tests, `./build.sh`, give the user the zip, user uploads it on the site, check it in the browser, then commit + push **only when the user says "push"**.
Before pushing, scan the diff for secrets/customer data (emails, client names, dev URLs, keys).

## 4. How it works

### Connection (no code copying needed)
1. DFY team: hub → **+ Add site** popup (Site URL, Asana project link, name, customer name + email). Status `pending`.
2. Hub immediately POSTs `?rest_route=/dfy-lm/v1/ping` on the client site. Manager (if active) runs `auto_connect()`:
   creates a random challenge (transient `dfy_lm_challenge`, 2 min), POSTs `claim` to the hub with its URLs, installed plugins, vendor meta and "evidence".
3. Hub finds the `pending` site with the same host (www ignored) and reads the challenge back from the **registered** URL
   (`/dfy-lm/v1/challenge`, POST + random `nc` param to dodge LiteSpeed/Cloudflare caches). Match → `attach()`: site secret handed out,
   licenses sent, 1-year clock starts, status `active`.
4. If the plugin was installed later it connects by itself (activation hook, then `admin_init` retries every 10 min via `dfy_lm_claim_wait`).
5. Backup: connection code `DFY1.<base64 {hub,id,token}>` from the site page → paste into the Manager (`/connect`). Used when the site answers on a different address.
- Hub address on the client: `DFY_LM_HUB` in wp-config, else `DFY_LM_DEFAULT_HUB` from `hub-config.php`. Hub must be https (localhost allowed).
- Both plugins add their public endpoints to BuddyBoss `bb_exclude_endpoints_from_restriction` (Private REST APIs).

### Hub REST (`/wp-json/dfy-lh/v1/`)
`connect` (token) · `claim` (challenge read-back) · `heartbeat` (signed) · `event` (signed "I removed my licenses").

Signature: headers `X-DFY-Site`, `X-DFY-Time`, `X-DFY-Signature` = `DFY_Crypto::sign(secret, time, body)`; ±15 min clock window.
Bad signature → Manager wipes its hub/secret ("Removed from DFY License Hub") and will auto-connect again if re-added.

**DFY Agent (1.16.0, `class-lh-agent-rest.php`):** `POST agent/sites` {site_url, asana?, label?, client?, email?} adds a site exactly like "+ Add site" (duplicate check, reopen closed entry, Asana fill, new token, ping); an existing open entry is returned unchanged with `existing: true`. `GET agent/sites?url=` returns status. Auth: Administrator Application Password (Basic); `X-DFY-Agent-Auth` header fallback when the host drops Authorization; `DFY_LH_AGENT_REST_DISABLE` in wp-config turns it off. Response: id, existing, label, site_url, status, connected, licenses_active, connection_code (only while not connected), hub_link.

### Check-ins
- Manager cron `dfy_lm_check` twice daily, plus a wp-admin safety net once a day, plus `dfy_lm_check_soon` 30 s after Elementor's license option changes.
- Heartbeat sends each license's state (`active` / `inactive` / `replaced` / `missing` / plugin deactivated), installed plugins, vendor meta, keys it just took over (`send_keys`, once), evidence, version.
- Hub answers `expires_at`, `command` (`''` / `remove` / `copy`), `test_mode`, `adopt`, `contact`, and new `licenses` for DFY plugins installed after connecting.
- **Keys are never stored by the Manager**; only a fingerprint per license in `ours`. Hub stores keys encrypted.
- **Adopt / take over:** licenses already active on the site (activated by hand by the team) are taken over for 30 days after the clock starts
  (older projects: 30 days after connecting), so they are removed after the year too. After that, new licenses are the customer's own.
- **Replaced:** customer put in their own key → state `replaced`, left alone. Gravity Forms: one license per site, so the customer's key releases ours.
- **Staging/local copies** (same secret, different host): ignored by the hub (`command: copy`, logged once), Manager stays passive (`is_copy()`).

### The year and removal (hub `class-lh-engine.php`)
- `term_days` 365. `set_start()` sets `start_at` + `expires_at`; sources: `connected`, `manual`, `detected`, `completed`.
- Daily cron `dfy_lh_daily` → `DFY_LH_Engine::daily()`:
  - team warnings at `warn_days` "30,7" (email to `notify_email`), customer reminder emails at 30 and 7 days,
  - expired → the site removes its own licenses at next check-in (command `remove`); after `grace_days` 2 the hub removes them from each vendor directly (`remote_remove`),
  - silent site: alert after `silent_alert` 3 days, remote removal after `silent_remove` 7 days (0 = never).
- **Test mode** (`test_mode`, ON by default): expired sites are only logged ("Test mode: would now remove …"); manual "Deactivate licenses" still works.
- **Keep licenses** flag (`flags.keep_licenses`): older projects (start date detected on the site or from the completed list) are never removed automatically; `expires_at` is not sent to them.
- Customer deactivates/deletes the Manager early → licenses removed straight away (deactivation hook / uninstall.php), reported via `event`.
- After removal the Manager **stays installed and connected**, shows the licenses as deactivated with a notice; hub "Activate licenses" turns them on again
  (new 1-year period if already expired).
- Elementor Pro (Agency plan) is **Connect & Activate only** (`CONNECT_ONLY`): no key is sent; team uses Elementor → License → Connect & Activate with the DFY account,
  Manager takes it over within a minute; after the year it deactivates and disconnects only the DFY Elementor account (`el_accounts`), keeping the customer's own.
- Restrict Content Pro: hub stores the **SolidWP username + password** (Licenses page); it sends the site a SolidWP auth token made for that site (URL + WP version),
  never the password. RCP **3.3.x or older** has no SolidWP licensing → state `unlicensed` with "update to 3.5 or later" (`RCP_MSG`).
- Vendor removal calls in `DFY_License_Remote::remove()` mirror each vendor plugin's own deactivate request (comment at the top of the file lists the source of each).

### Hub statuses and screens
- DB `status`: `pending` (Not connected yet) · `active` · `removed` (Licenses deactivated) · `reference` (completed site without the Manager; team removes licenses by hand, gets one summary email when years end).
- 1.15.0 list labels: Active / Expires soon (≤30 days, yellow) / Expired (red) / Not connected / Licenses removed. "Reference only" wording was removed from the UI.
- Tabs: **Sites** (search name/URL/Asana, filters by status and month/year of start/expiry/added, sortable dates, CSV export, import of reference lines),
  **Licenses** (agency keys; LearnDash also needs the account email; SolidWP username + password), **Settings**.
- Site actions (`admin_post_dfy_lh_site_action`, `do=`): `connect_now`, `set_start`, `edit`, `new_code`, `remove_now` (Deactivate licenses), `activate`, `track` (reference → tracked), `handled`, `remind` (send customer reminder now), `checkin`, `delete`.
- Other admin-post actions: `add_site`, `save_licenses`, `save_settings`, `run_now`, `import`, `export`, `asana_fill`, `cron_test` (Settings → send test email through WP-Cron).
- Settings keys (`dfy_lh_settings`): term_days, warn_days, notify_email, grace_days, silent_alert, silent_remove, test_mode, contact_url, asana_token (encrypted), customer_mail (`off` | `test` → all go to customer_test_to | `live`), customer_test_to.

### Storage
- Hub table `{prefix}dfy_lh_sites`: label, site_url, asana_project, status, token_enc, secret_enc, urls (json), meta_enc (encrypted vendor details + keys the site reported), plugins (json state per vendor), start_at, start_source, expires_at, last_seen, command, flags (json), log (json, last 150), created_at.
- Hub options: `dfy_lh_settings`, `dfy_lh_licenses` (encrypted keys), `dfy_lh_db_version`, `dfy_lh_key_id`, `dfy_lh_last_run`, `dfy_lh_cron_test`.
- Encryption: `DFY_Crypto`; key = `DFY_LICENSE_ENC_KEY` in wp-config if defined (recommended), else WordPress salts. Adding/changing the constant re-encrypts everything once (`maybe_reencrypt`).
- Manager option `dfy_lm` (hub, site_id, encrypted secret, home, expires_at, test_mode, ours, plugins, send_keys, el_accounts, connected_at, last_ok, last_error, ended, contact) + `dfy_lm_last_removal`, `dfy_lm_claim_error`.
- Upgrade routines run on `plugins_loaded` when `dfy_lh_db_version` differs (1.1.0 heal start dates, 1.8.0 clear Elementor key, 1.11.0 mark older projects keep_licenses).

## 5. Version history
| Commit | Date | Hub | Manager | Main change |
|---|---|---|---|---|
| e0b5f32 | 2026-11-18 | – | – | first commit of both plugins (earlier versions were built before Git) |
| f60e96b | 2026-11-18 | 1.11.0 | 1.9.1 | customer details, CSV export, older-project safety (keep licenses) |
| 33581c8 | 2026-11-18 | 1.12.0 | 1.10.0 | DFY_LICENSE_ENC_KEY switch-over, WP-Cron check, reminders |
| 6a50a6b | 2026-11-18 | 1.13.0 | – | designed HTML reminder email with booking button |
| af93c8e | 2026-11-19 | 1.15.0 | 1.11.1 | BuddyBoss-colored admin UI, Active/Expires soon/Expired labels, Add-site popup, website in reminder email, Uncanny Automator Pro dropped from Licenses page, Restrict Content Pro via SolidWP login; 1.11.1 = clearer "update RCP to 3.5+" message |
| (branch) | 2026-12-20 | 1.16.0 | – | DFY Agent REST routes `agent/sites` + `tests/license/agent-rest.php` |

## 6. Rules (must follow)
- **Never** put license keys, SolidWP password, Asana token/links, customer names/emails, `hub-config.php`, CSV exports or client data in Git, chat output, or test fixtures.
  They live only in the hub database. `.gitignore` already blocks hub-config.php, dist/, *.zip, *.csv, *.sql, exports/, ref/.
- **Never type passwords** into the hub or client sites; the user signs in and enters credentials themselves. In the browser, ask the user to sign in when a login page appears.
- Edit `shared/` (not the copies in each plugin's `includes/`), then `build.sh` copies them.
- Keep test mode ON on the hub unless the user explicitly says to turn it off.
- Don't change live sites unless asked; deliver a zip and let the user upload and test.
- Commit/push only when Jakir says so. Scan every diff for secrets/customer data before pushing (this repo is public).
- Write plain, short user-facing messages (the user prefers simple wording).

## 7. Continuing in a new chat

"Continue the DFY License System (Hub 1.16.0 + Manager 1.11.1) from GitHub `jakir-git/dfy-license-system`. Read DEVELOPER-NOTES.md first."
Then clone, check out the newest branch, recreate `hub-config.php`, run the four tests, and only then change code.
