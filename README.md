# 🐦‍🔥 A.S.H.E.S. 2026 (Advanced Smart Home Energy & Supervision)

> Previously **S.H.A. (Smart Home Architecture)** — An ultra-fast, highly custom, lightweight smart home dashboard designed for centralized control, energy monitoring, and household management.

---

## ⚠️ Disclaimer, Portability & Language Note (Personal Project)

This repository is a personal project, custom-built to match the physical, hardware, and architectural setup of a specific residence.

### 🤖 AI-Assisted Development
Yes, I extensively use various AI models (Gemini, Claude, Devstral, Qwen, etc.) throughout this codebase. This project serves as my hands-on laboratory to learn and experiment AI-driven software engineering and Linux-administration.

### 🌐 Language Note
The interface is in **French**, but you will still encounter **German** terminology in the codebase: file names, configuration keys and sensor names (e.g., *Steckdose, Heizung, Strom, Keller*). This reflects my personal environment as a French national residing in Germany!

### 🛡️ Security & Feedback
While this is a personal home architecture project, feel free to open an issue or share feedback if you spot any obvious security vulnerabilities, leaks, or unhidden confidential information that may have escaped the `.gitignore` rules or that would have escaped my attention.

### 📌 Why this project is not "Plug & Play" for other homes:
1. **Excluded Config Files & Data (`.gitignore`)**: For privacy and security reasons, all files containing IP addresses, API keys, MQTT credentials, hardware topologies (`config/app.conf`, `config/home_structure.conf`, `config/devices.json`), and private data (`data/tasks.json`) **are not synchronized** on GitHub.
2. **Specific Hardware Coupling**: The code relies on a precise heterogeneous hardware fleet (Tasmota plugs, Shelly Gen1/Gen2/Gen3, OpenBeken dimmers, Govee BLE sensors, MAX! EQ-3 thermostats via a Cube flashed with a-culfw, Daikin units via the Onecta cloud, ITGW 433MHz RF gateway, Netatmo weather station, Android ADB gateways, Windows PCs with RPC/WOL).
3. **Rigid Logical Mapping**: Energy subtraction rules and room hierarchies are directly bound to the electrical schematics and physical network layout of the home.

---

## 🚀 Overview & Architecture

The A.S.H.E.S. architecture relies on **instantaneous refreshing with minimal latency (< 10ms)** without full page reloads. Real-time state is shared through a single JSON cache file, written atomically by the Python workers and read by the PHP pages. It lives on the server's M.2 SSD (it used to be kept in RAM to spare the SD card).

```
   ┌─────────────────────────────────────────────────────────┐
   │                 IoT Devices & Services                  │
   │   (Tasmota, Shelly, OpenBeken, Govee BLE, MAX! valves,  │
   │    Daikin cloud, Netatmo, 433 MHz shutters, PCs, ADB)   │
   └───────────────────────────┬─────────────────────────────┘
                               │ MQTT / HTTP / 868 MHz / UDP
                               ▼
   ┌─────────────────────────────────────────────────────────┐
   │              Python Workers (Docker + cron)             │
   │  (sha_cache_builder, sha_monitor, maxcube_cul_daemon,   │
   │   daikin_daemon, netatmo_fetch)                         │
   └───────────────────────────┬─────────────────────────────┘
                               │ State files  ▲ Command files
                               ▼              │
   ┌─────────────────────────────────────────────────────────┐
   │                JSON Files in data/ (SSD)                │
   │  (sha_live, heiz_cul_out, daikin, weather, tasks ...)   │
   └───────────────────────────┬─────────────────────────────┘
                               │ Ultra-fast Read
                               ▼
   ┌─────────────────────────────────────────────────────────┐
   │              PHP 8.2 Web Interface / JS Core            │
   │ (Accueil, Prises & Lumières, Volets, Météo, Chauffage,  │
   │  Électricité, Ménage)                                   │
   └─────────────────────────────────────────────────────────┘
```

Plugs and lights are switched directly by PHP (MQTT, Tasmota HTTP, Wake-on-LAN, Windows RPC); only heating and air conditioning go through command files.

### 🐳 Containers

Everything runs in Docker behind Nginx Proxy Manager. The compose file lives outside this repository.

| Container | Role |
|---|---|
| `apps-custom` | Apache + PHP 8.2 |
| `sha-worker` | Live cache (`sha_cache_builder.py`) and appliance monitoring (`sha_monitor.py`) |
| `ashes_heating_worker_cul` | MAX! heating over a CUL (`maxcube_cul_daemon.py`) |
| `ashes_daikin_worker` | Daikin air conditioners (`daikin_daemon.py`) |
| `mosquitto` | MQTT broker |

`netatmo_fetch.py` and the shutter schedule run from the host's crontab.

---

## ✨ Main Features

### 1. 🔌 Prises & Lumières (Device Control)
- **Multi-protocol**: Native support for Tasmota, Shelly Gen1/2/3 (RPC), OpenBeken, and virtual switches.
- **Dynamic Dimming**: Management of Dimmers (OpenBeken & Shelly Dimmer 2) with persistent state saving.
- **PC & Media Management**: Wake-On-LAN startup (via Docker UDP relay) and remote shutdown for Windows (net RPC) / Android (ADB keyevents).

### 2. ⚡ Électricité (Energy Monitoring & Self-Consumption)
- **Real-Time Telemetry**: Instant readout of main meters (Shelly 3EM / Pro 3EM) and PV solar production.
- **Automated Calculations**:
  - **Coverage Rate** (%): Ratio of identified room/device consumption relative to the whole-house consumption.
  - **Solar Autarky** (%): Percentage of total consumption covered by PV solar production.
- **Smart Cross-Subtraction**: Automatic deduction of sub-device power draw from sub-meters to prevent double counting (e.g., Family PC power deducted from Network Rack block).

### 3. 🔥 Chauffage (Climate & Thermal Subsystem)
- **MAX! EQ-3 Control**: Decoupled Python daemon (`scripts/maxcube_cul_daemon.py`) driving a Cube flashed with a-culfw, fed by JSON command tickets (`data/heiz_cmd.json`). It replaces the former Node.js daemon (`scripts/maxcube_daemon.js`), kept for reference only.
- **Daikin Control**: `scripts/daikin_daemon.py` reads and controls two units through the Onecta cloud API (200 requests per day, so one poll every 15 minutes).
- **Setpoint Management**: Temperature adjustments, tempered BOOST mode, and automatic window-open detection.

### 4. 🧹 Ménage (Task Manager & Cleanliness Score)
- **Dynamic Cleanliness Engine**: Room-by-room and global cleanliness score calculation (100% down to -100% for overdue tasks), calculated based on task effort level (1–5) and time elapsed against defined frequencies.
- **Daily Targets**: Automated daily selection cached on disk (`data/daily_tasks_cache.json`), balancing quick wins and heavier chores.
- **Modern Modal UI**: Add/edit tasks seamlessly without reloads, including manual updates of last-accomplished timestamps (`datetime-local`).

### 5. 🪟 Volets & ☁️ Météo / CO2
- **Roller Shutters**: 433MHz UDP frame transmission via ITGW gateway.
- **Netatmo Weather & Air Quality**: Automated indoor CO2 tracking (`Keller`), plus indoor sensors (Netatmo, Govee, Tasmota).
- **CO2 Fan Regulation** *(currently disabled)*: `scripts/co2_check.php` can drive an extractor fan and a Wemos MAX7219 display, but its cron job is switched off.

### 6. 🔔 PWA & Native Push Notifications
- **iOS/Android PWA Support**: Installable standalone web app (`manifest.json`, `sw.js`), featuring iOS fullscreen mode handling.
- **WebPush (pywebpush)**: Native push alerts (appliance cycle completion for washer/dishwasher, critical thresholds).

---

## 📁 Project Structure

```
sha/
├── assets/
│   └── css/style.css        # Centralized styling (Ashes Theme / Charcoal & Orange)
├── core/
│   ├── functions.php        # Backend engine (live cache access, AJAX handlers)
│   └── functions.js         # Frontend engine (10s auto-refresh, Task modal, Event handlers)
├── config/
│   ├── app.conf             # Sensitive config (MQTT, Auth, API) [NOT SYNCHRONIZED]
│   └── home_structure.conf # Room hierarchy & device mapping [NOT SYNCHRONIZED]
├── data/
│   ├── sha_live.json        # Live device cache [NOT SYNCHRONIZED]
│   └── tasks.json           # Household tasks database [NOT SYNCHRONIZED]
├── scripts/
│   ├── sha_cache_builder.py # Python daemon listening to MQTT & pinging network
│   ├── sha_monitor.py       # Appliance cycle monitoring & Push alerting
│   ├── maxcube_cul_daemon.py # MAX! heating daemon (a-culfw Cube)
│   ├── cube.py              # Interactive console for the Cube (pairing, sniffer)
│   ├── daikin_daemon.py     # Daikin Onecta daemon
│   ├── netatmo_fetch.py     # Netatmo polling (host cron)
│   ├── sendst.php           # Shutter endpoint, sends through senditgw433.py
│   └── fix_rights.sh        # Dynamic permissions reset script
├── index.php                # Main dashboard
├── steckdose.php            # Plugs / Dimmers / PC control
├── strom.php                # Power consumption monitoring
├── heiz.php                 # Heating & air conditioning
├── rolladen.php             # Roller shutters
├── weather.php              # Weather and room climate
└── task.php                 # Household task manager
```

---
