# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A.S.H.E.S. (formerly S.H.A.) is a smart home dashboard for one specific house: PHP 8.2 pages, vanilla JS, and Python daemons that talk to devices over MQTT, HTTP, 868 MHz radio (MAX! heating) and 433 MHz (roller shutters). There is no build step, linter, test suite or framework.

**This directory is the live deployment.** It is bind-mounted into the running containers, so saving a PHP/JS/CSS file changes production immediately. Running the control scripts or calling the action endpoints operates real hardware.

All text shown on the site and in notifications is French, as are room and device names; keep new UI text in French. File names, config keys, MQTT and Netatmo names are still German, and comments and logs mix both.

## Runtime

The stack is defined outside this repo in `/opt/zabbix-docker/docker-compose.yml`:

| Container | Runs | Project path inside |
|---|---|---|
| `apps-custom` | Apache + PHP | `/var/www/html/sha` |
| `sha-worker` | `sha_cache_builder.py` and `sha_monitor.py` | `/var/www/html/sha` |
| `ashes_heating_worker_cul` | `maxcube_cul_daemon.py` | `/app` |
| `ashes_daikin_worker` | `daikin_daemon.py` | `/app` |
| `mosquitto` | MQTT broker | n/a |

`sha-worker` stops when either of its two scripts crashes, so that Docker restarts it.

`netatmo_fetch.py` (every 5 minutes) and `agenda_fetch.py` (every 15) run from the host's root crontab, using the `/opt/zabbix-docker/apps/sha` path. The shutter schedule is also in that crontab and calls `scripts/sendst.php`.

The project root therefore has three possible paths. `sha_cache_builder.py`, `sha_monitor.py` and parts of the PHP hardcode `/var/www/html/sha`; prefer paths derived from `__file__` / `__DIR__` in new code.

## Commands

```bash
# Syntax checks (the only automated verification available)
docker exec apps-custom php -l /var/www/html/sha/heiz.php
python3 -c "import ast,sys; ast.parse(open(sys.argv[1]).read())" scripts/sha_cache_builder.py

# Python daemons do not reload: restart after editing
docker restart sha-worker
docker restart ashes_heating_worker_cul
docker restart ashes_daikin_worker

# Daikin: one-time OAuth login (interactive), then list units and their IDs
python3 scripts/daikin.auth.py
python3 scripts/daikin_daemon.py --list

docker logs --tail 50 -f ashes_heating_worker_cul

# Interactive console for the MAX! Cube 2 (pairing, sniffer, valve control)
python3 scripts/cube.py

# Reset ownership and permissions
scripts/fix_rights.sh
```

Changes to Python or system dependencies belong in `/opt/zabbix-docker/{apps,sha-worker}.Dockerfile`, followed by `docker compose build` there. `sha-worker` pins `paho-mqtt<2.0.0`.

## Architecture

Daemons and pages communicate only through JSON files in `data/`. The home page also reads every file marked with *:

| File | Writer | Readers |
|---|---|---|
| `sha_live.json` * | `sha_cache_builder.py` | most pages, `sha_monitor.py` |
| `sha_monitor_state_{wm,gs}.json` * | `sha_monitor.py` | `strom.php` |
| `sha_critical_state.json` | `sha_monitor.py` | itself, after a restart |
| `heiz_cul_out.json` * | CUL daemon | `heiz.php` |
| `heiz_cmd.json` | `heiz.php` (via `handle_heating_action()`) | CUL daemon, which deletes it once read |
| `daikin.json` * | `daikin_daemon.py` | `heiz.php` |
| `daikin_cmd_*.json` | `heiz.php` (via `queue_daikin_command()`), one file per command | `daikin_daemon.py`, which deletes them once read |
| `weather.json` * | `netatmo_fetch.py` | `weather.php`, `heiz.php`, `co2_check.php` |
| `network_cache.json` * | `get_network_raw()` | `router.php` |
| `system_info.json` * | `system_info.py` | `info.php` |
| `network_seen.json` * | `forget_absent_devices()` | `router.php` |
| `network_ack.json` * | `update_network_acks()` | `router.php` |
| `agenda.json` * | `agenda_fetch.py` | none |
| `notifications.json` | `send_push()` (`sha_monitor.py`, `test_notif.py`) | `notifications.php` |
| `dimmer_states.json` | `handle_device_action()` | merged in by `get_sha_live_cache()` |
| `tasks.json` * | `handle_task_ajax_request()` | `task.php` |

`tasks.json` is user data with no other source. Always go through `load_tasks()` / `save_tasks()` while holding the lock taken in `handle_task_ajax_request()`: they refuse to overwrite an unreadable file and keep copies in `data/tasks_backups/`. The others are caches or state.

**Live cache.** `sha_cache_builder.py` subscribes to `#` and dispatches on topic shape: Govee BLE, then Tasmota (`tele/`, `stat/`), then OpenBeken / Shelly Gen1, then Shelly Gen2+. Entries in `devices` are keyed by **IP**, except Govee sensors, which are keyed by **MAC**. For most devices the IP is learned from payloads or from a `192_168_x_y` fragment in the MQTT name, so a device missing from the cache is often an IP-resolution problem. Negative power is clamped to 0 except for the `ip_verteiler_*` meters (read from `[System]` at startup), where it means solar export to the grid. Entries expire after 600 s, and pages use the same limit to show a device as offline. Most exceptions in this file are silently swallowed.

**Pings.** They all come from Zabbix; the site never pings a device itself. The Python side reads them through `scripts/sha_zabbix.py`, the PHP side through `fetch_zabbix()`. The state of a PC on `steckdose.php` is its Zabbix ping, so a PC missing from Zabbix always shows as off.

**Device control.** The JS posts to `steckdose.php`, and `handle_device_action()` in `core/functions.php` picks the protocol. It detects Shelly from the cached `mqtt_name`, before it looks at the posted `type`; `pc`, `android`, OpenBeken (`relay` starting with `obk`) and Tasmota HTTP follow in that order. Wake-on-LAN goes to a UDP relay on the host (port 9999), because containers cannot broadcast.

**Shutters.** `scripts/sendst.php` rejects a missing or invalid `state` and runs `senditgw433.py`, which sends the UDP frame and then queries the 433 MHz gateway. Success means the gateway is reachable; the shutters give no feedback. A global "off" (open) deliberately skips channel D 1.

**Heating.** `heiz.php` gets its rooms from `get_climate_rooms()`. It blocks the thermostat controls while `cul_status` is not `CONNECTED`, because an order left in `heiz_cmd.json` would only be sent when the Cube comes back. The daemon writes that status when it starts and connects, not when a connection is lost later, so each device also shows how long it has been silent (after one day). The daemon ignores the `scan` order.

**Daikin.** `daikin_daemon.py` uses the Onecta cloud API, which allows 200 requests per day including commands. It therefore polls every 15 minutes, plus once shortly after a command, and `heiz.php` shows a unit as offline after 40 minutes. In `home_structure.conf` a `klima` entry is `klima|ip|onecta_device_id|relay|label|icon`; `heiz.php` recognises the ID by its UUID format and the relay field is optional and unused. A failed command is reported in the unit's `error` field, since the page only knows the command was queued.

**Appliances.** `sha_monitor.py` reports a cycle as finished only after the power has stayed under the threshold for `end_delay_seconds` (optional key in `app.conf`, 180 by default), because the washing machine often dips below it mid-cycle.

**Critical devices.** Every minute `sha_monitor.py` also reads the hosts of the Zabbix group `Critique` (token from `[zabbix]` in `app.conf`) and sends one push when a host has been offline for 5 minutes. Missing or old measurements never count as offline, and a host already offline when first seen is not reported. Its result line is logged only when it changes.

**Push notifications.** They all go through `send_push()` in `scripts/sha_push.py`, which needs a fresh `vapid_claims` dictionary per device: `webpush()` writes the push service's address into it, and Mozilla or Apple refuses a signature made for the other. An unreachable device gets the notification for up to 6 hours. Failures are logged with the service name only, never the full address, which would let anyone write to the device. Every push is also recorded with its result per device in `data/notifications.json` (last 200), shown by `notifications.php`, which is only linked from the menu. A device's name is asked when it subscribes and stored as `name` in `devices.json`; using the menu's "Notifications" button again renames it. Test with `docker exec sha-worker python3 test_notif.py`, which notifies every device.

**Network page.** `router.php` merges the OpenWrt routers (`ip_routeur_*` in `[System]`, the first being the DHCP server) with Zabbix, both read-only, using `[openwrt]` and `[zabbix]` in `app.conf`. The free-address counter needs the `dhcp` config readable by the `ashes` rpcd account on the main router, and shows `--` without it. Likewise the router cards need `system.info` (uptime, load, memory) on each router; OpenWrt does not report its number of processors, so `fetch_openwrt()` derives it from the chip name to turn the load into a percentage. Raw data is cached for 60 s. A device is online only on direct evidence (Wi-Fi association, recent MQTT message, Zabbix ping); a silent wired device stays "Statut inconnu", because the router cannot tell whether it is off. For the PCs and the Fire TV, a recent cache entry proves nothing, since the cache builder dates it at every pass: only the Zabbix ping counts. A device that no active Zabbix host matches is marked "Pas dans Zabbix". An absent device can be acknowledged (`network_ack.json`, by MAC, or by IP without one): it then moves to its own card, and the acknowledgement is dropped when the page next sees it online. This does not affect the push notifications of `sha_monitor.py`. Devices are matched to Zabbix hosts by IP. Routers remember devices long after they left, without a date, so `forget_absent_devices()` records when each MAC was last present and hides it after 7 days, unless Zabbix or `home_structure.conf` knows it. Without a DHCP lease, a silent device that has no name or no IPv4 address is hidden at once; a named one keeps the delay, because some present devices use a fixed IP and have no lease.

**Info page.** `scripts/system_info.py` runs on the host as root, because it needs Docker, apt and the root SSH key for the NAS (read-only commands, port taken from `/etc/sha_backup.conf`). Each `[serveur_*]` section of `app.conf` (`nom`, `host`, `port`, `user`) adds a remote Debian or Ubuntu server read the same way. It compares installed versions with endoflife.date, GitHub and Debian, and looks up vulnerabilities in NVD, the Debian tracker, CISA KEV and Exploit-DB; a run takes over a minute because NVD limits requests. Orange means outdated, red means a known exploit. A source that does not answer must give "Non vérifié", never "À jour". Kernels are only checked against KEV, since nearly every kernel fix gets a CVE. Only product names go to the public sources.

**Home page.** `index.php` shows every device twice, in a by-room and a by-function view. It has no logic of its own: the data (`get_switch_rooms()`, `get_shutter_rooms()`, `get_weather_rooms()`, `get_power_data()`, `get_climate_state()`, `group_network_devices()`...) and the rows (`render_*()`) come from `core/functions.php`, shared with the dedicated pages, so a fix there applies to both. Its orders go to `steckdose.php`, `heiz.php` and `scripts/sendst.php`; it has no endpoint. `setDeviceState()` in the JS updates all rows of a device. The chosen view and the cards unfolded on a phone are kept in `localStorage` and applied again after each refresh (`showHomeState()`). The house temperature averages only rooms with a thermostat, which leaves out the Véranda. The flood level is the Zabbix item `testhochwasser.sh["4"]`, fetched by `fetch_zabbix()` with the pings: it is the class of an NLWKN groundwater station, greyed when older than 24 h.

**Agenda.** `agenda_fetch.py` reads the Google calendars listed in `config/agenda.conf`, one section each (`type`, `url`), through their secret iCal address: read-only, no OAuth. That address gives access to the whole calendar, so it must never be logged or shown. The script expands the repetitions itself with `dateutil`, 60 days ahead; a calendar that fails keeps its last events and shows a warning on the home page after an hour. In an `anniversaire` calendar, a birth year at the end of the title becomes an age.

**Shared code.** PHP functions belong in `core/functions.php`, JS in `core/functions.js` and styles in `assets/css/style.css`; only values computed in PHP stay in `style=` attributes.

**Pages.** Each page includes `header.php`, which loads `core/functions.php` and parses the house config into `$rooms`, and ends with `footer.php`. `startAutoRefresh()` re-fetches the whole page every 10 s and replaces the `innerHTML` of the first `.container`, so listeners and state attached to elements inside it are lost. The refresh pauses while the task `<dialog>` is open, a `.loading` order is being sent or a heating setpoint is being chosen (`isPageBusy()`).

`header.php` emits HTML, so an AJAX handler that must return clean JSON has to run before the include. Every branch of `handle_device_action()` must emit JSON, because the JS reports an unparsable response as a failure. For MQTT, success only means the broker accepted the message, not that the device reacted.

`header.php` also disables error display. For a blank or truncated page, run `php -l` first.

## House configuration

`config/` is gitignored and holds secrets: `app.conf` (INI: MQTT, Windows, Netatmo, Cube2, monitoring thresholds), OAuth tokens, push subscriptions and the VAPID key.

`config/home_structure.conf` drives almost every page. It is an INI file with one section per room, plus the reserved sections `System` and `Defaults`, which every room loop must skip. Devices are pipe-separated strings in `devices[]` (and `pcs[]`):

```
type|ip|relay_or_mac|label|icon|options
```

- Types include `socket`, `light`, `light_p`, `pc`, `android`, `heizung`, `fensterkontakt`, `klima`.
- For `heizung` and `fensterkontakt`, the second field is a 6-hex-digit RF address. Both `type|rf|label|icon` and the 5-field form with the label in fourth position are accepted.
- The sixth field can be `no_relay` (metering only, hidden from `steckdose.php`), `dimmable`, or an MQTT name.

There is no shared parser: PHP pages and Python daemons each split these strings themselves, so a format change has to be made in all of them.

Some house-specific rules live in code instead:
- `get_power_data()` in `core/functions.php` subtracts sub-device consumption by matching **label text** (e.g. `pc famille`), so renaming a device can break the energy totals. The text searched for must be lowercase, because labels go through `mb_strtolower()`.
- `get_sensor_room()` in `core/functions.php` maps Netatmo, Govee and Tasmota sensor names to rooms.
- Renaming a room also means renaming its key in `data/tasks.json`, and `task.php` puts `Maison` first by name. Card width comes from `wide_display` in the config, not from the name.
- The Gaming scenario matches exact device labels, in both `SCENARIOS` (`core/functions.js`) and `render_gaming_button()` (`core/functions.php`).

## Access control

There is deliberately no login. `.htaccess` only admits clients whose `X-Real-IP`, set by the proxy, starts with `192.168.`, which includes the VPN. Never test `X-Forwarded-For`: clients can forge it. `.htaccess` also blocks `data/`, `logs/`, `backup/`, `.git/` and `node_modules/`, so a page cannot fetch a JSON file directly.

## Known traps

- `maxcube_daemon.js` (and `heiz_out.json`) is the retired Node heating worker; its compose service is commented out.
- `sha_live.json` is deliberately a regular file on the SSD. It used to be a symlink into `/dev/shm` to spare an SD card, so code comments still say "RAM"; do not move it back.
- A pre-commit hook (`.git/hooks/pre-commit`, not versioned) regenerates `data/version.txt`, shown in the footer: the build number counts commits since `BASE`, set in the hook together with `VERSION`; the short version in `header.php` is changed by hand. It must stay executable, or the version silently stops updating; `fix_rights.sh` skips `.git` for that reason.
- `adb` is not installed in the containers, so Android/Fire TV control and state detection do not work there.
