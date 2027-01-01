#!/usr/bin/env python3
"""Versions des serveurs, routeurs et applications, avec les mises à jour et les failles connues.

À lancer sur l'hôte (cron root, une fois par jour) : il interroge Docker, apt, le NAS et les serveurs distants (SSH, lecture seule) et les routeurs,
puis des sources publiques, et écrit data/system_info.json pour info.php.
Seuls des noms de produits sont envoyés aux sources publiques, jamais une donnée de la maison.
"""
import configparser
import csv
import io
import json
import os
import re
import subprocess
import sys
import time
import zlib
from concurrent.futures import ThreadPoolExecutor
from datetime import date

import apt_pkg
import requests

BASE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT_FILE = os.path.join(BASE_DIR, "data", "system_info.json")
APP_CONF = os.path.join(BASE_DIR, "config", "app.conf")
BACKUP_CONF = "/etc/sha_backup.conf"
HOME_CONF = os.path.join(BASE_DIR, "config", "home_structure.conf")

EOL_URL = "https://endoflife.date/api/{}.json"
GITHUB_URL = "https://api.github.com/repos/{}/tags?per_page=30"
KEV_URL = "https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json"
EXPLOITDB_URL = "https://gitlab.com/exploit-database/exploitdb/-/raw/main/files_exploits.csv"
NVD_URL = "https://services.nvd.nist.gov/rest/json/cves/2.0"
DEBSECAN_URL = "https://security-tracker.debian.org/tracker/debsecan/release/1/{}"
# Applications cherchées sur les serveurs lus par SSH : paquet source Debian -> nom affiché.
# Pas Bind, Samba ni PostgreSQL : leurs bibliothèques sont souvent installées sans le serveur
SERVER_APPS = {"apache2": "Apache", "nginx": "Nginx", "mariadb": "MariaDB",
               "redis": "Redis", "openssh": "OpenSSH", "zabbix": "Agent Zabbix", "postfix": "Postfix", "dovecot": "Dovecot",
               "fail2ban": "Fail2ban", "wireguard": "WireGuard", "openvpn": "OpenVPN"}
# Sans clé, la NVD accepte 5 requêtes par 30 secondes
NVD_DELAY = 6.5

apt_pkg.init_system()
http = requests.Session()
http.headers["User-Agent"] = "Mozilla/5.0"


def run(*cmd):
    """Sortie d'une commande, ou "" si elle échoue."""
    try:
        res = subprocess.run(cmd, capture_output=True, text=True, timeout=30, env={**os.environ, "LC_ALL": "C"})
        return (res.stdout + res.stderr).strip() if res.returncode == 0 else ""
    except (OSError, subprocess.SubprocessError):
        return ""


def find(pattern, text):
    m = re.search(pattern, text or "")
    return m.group(1) if m else None


def vkey(version):
    return tuple(int(n) for n in re.findall(r"\d+", version or ""))


# --- SOURCES PUBLIQUES ---
class Sources:
    """Chaque source renvoie None si elle ne répond pas : l'information manque, ce n'est pas un « tout va bien »."""

    def __init__(self):
        self.cache = {}
        self.errors = set()
        self.last_nvd = 0

    def get(self, name, url, **kw):
        for attempt in range(3):
            try:
                res = http.get(url, timeout=60, **kw)
                if res.status_code == 200:
                    return res
            except requests.RequestException:
                pass
            time.sleep(5 * (attempt + 1))
        self.errors.add(name)
        return None

    def cached(self, key, load):
        if key not in self.cache:
            try:
                self.cache[key] = load()
            except (ValueError, KeyError, zlib.error) as e:
                print(f"⚠️ {key} : {type(e).__name__} {e}", file=sys.stderr)
                self.errors.add(str(key))
                self.cache[key] = None
        return self.cache[key]

    def eol(self, product):
        def load():
            res = self.get("endoflife.date", EOL_URL.format(product))
            return res and res.json()
        return self.cached(("eol", product), load)

    def tags(self, repo):
        def load():
            res = self.get("GitHub", GITHUB_URL.format(repo))
            return res and [t["name"].lstrip("v") for t in res.json() if re.fullmatch(r"v?\d+(\.\d+)+", t["name"])]
        return self.cached(("tags", repo), load)

    def exploited(self):
        """CVE dont la CISA a constaté l'utilisation dans de vraies attaques."""
        def load():
            res = self.get("CISA", KEV_URL)
            return res and {v["cveID"] for v in res.json()["vulnerabilities"]}
        return self.cached("kev", load)

    def public_exploits(self):
        """CVE avec un code d'attaque publié sur Exploit-DB."""
        def load():
            res = self.get("Exploit-DB", EXPLOITDB_URL)
            return res and {c for row in csv.DictReader(io.StringIO(res.text)) for c in row["codes"].split(";") if c.startswith("CVE-")}
        return self.cached("exploitdb", load)

    def nvd(self, cpe, only_kev=False):
        def load():
            found, start = [], 0
            while True:
                time.sleep(max(0, self.last_nvd + NVD_DELAY - time.time()))
                params = {"virtualMatchString": cpe, "startIndex": start}
                url = NVD_URL + ("?hasKev" if only_kev else "")
                res = self.get("NVD", url, params=params)
                self.last_nvd = time.time()
                if res is None:
                    return None
                data = res.json()
                found += [v["cve"] for v in data["vulnerabilities"]]
                start += data["resultsPerPage"]
                if start >= data["totalResults"] or not data["resultsPerPage"]:
                    return found
        return self.cached(("nvd", cpe, only_kev), load)

    def debsecan(self, suite):
        """{paquet source: [(cve, corrigé en unstable, autres versions saines, correctif disponible)]}"""
        def load():
            res = self.get("Debian", DEBSECAN_URL.format(suite))
            if res is None:
                return None
            lines = zlib.decompress(res.content).decode("utf-8", "replace").split("\n")
            if lines[0] != "VERSION 1":
                raise ValueError("format inconnu")
            end = lines.index("", 1)
            names = [line.split(",", 1)[0] for line in lines[1:end]]
            vulns = {}
            for line in lines[end + 1:lines.index("", end + 1)]:
                package, index, flags, unstable, others = line.split(",", 4)
                if flags[0] == "S":
                    vulns.setdefault(package, []).append((names[int(index)], unstable, others.split(), flags[3] == "F"))
            return vulns
        return self.cached(("debsecan", suite), load)


src = Sources()


# --- ANALYSE DES FAILLES ---
def cpe_matches(match, cpe, version):
    if not match["vulnerable"] or not match["criteria"].startswith(cpe + ":"):
        return False
    exact = match["criteria"].split(":")[5]
    if exact == "-":
        return False
    if exact != "*":
        return vkey(exact) == version and match["criteria"].split(":")[6] in ("*", "-")
    if not any(k.startswith("version") for k in match):
        # Aucune limite de version : fiche trop vague pour en tirer une alerte
        return False
    return (vkey(match.get("versionStartIncluding", "0")) <= version
            and not ("versionStartExcluding" in match and version <= vkey(match["versionStartExcluding"]))
            and not ("versionEndIncluding" in match and version > vkey(match["versionEndIncluding"]))
            and not ("versionEndExcluding" in match and version >= vkey(match["versionEndExcluding"])))


def is_affected(cve, cpe, version):
    for conf in cve.get("configurations", []):
        nodes = conf["nodes"]
        if not any(cpe_matches(m, cpe, version) for n in nodes for m in n["cpeMatch"]):
            continue
        # Faille qui n'existe que sous Windows : rien ne tourne sous Windows ici
        others = [m["criteria"] for n in nodes for m in n["cpeMatch"] if not m["vulnerable"]]
        if conf.get("operator") == "AND" and others and all(":microsoft:" in c for c in others):
            continue
        return True
    return False


def rate_cves(cves):
    """Trie {cve: code d'attaque signalé par la NVD} en attaques constatées, codes publics et autres."""
    kev, public = src.exploited(), src.public_exploits()
    result = {"attacked": [], "exploit": [], "other": 0, "complete": kev is not None and public is not None}
    for cve, tagged in sorted(cves.items(), reverse=True):
        if cve in (kev or ()):
            result["attacked"].append(cve)
        elif tagged or cve in (public or ()):
            result["exploit"].append(cve)
        else:
            result["other"] += 1
    return result


def check_nvd(cpe, version, only_kev=False):
    entries = src.nvd(cpe, only_kev)
    if entries is None:
        return None
    version = vkey(version)
    return rate_cves({c["id"]: any("Exploit" in r.get("tags", []) for r in c.get("references", []))
                      for c in entries if c.get("vulnStatus") != "Rejected" and is_affected(c, cpe, version)})


def check_debian(suite, packages):
    """packages = [(paquet source, version source)]. Seulement les failles déjà corrigées par Debian : une mise à jour suffit."""
    vulns = src.debsecan(suite)
    if vulns is None:
        return None
    found = {}
    for name, version in set(packages):
        # Paquets propres à Raspberry Pi : Debian ne suit pas leurs versions
        # Noyau : presque chaque correction y reçoit un numéro de faille ; il a sa propre ligne, limitée aux vraies attaques
        if "rpt" in version or "rpi" in version or name == "linux":
            continue
        for cve, unstable, others, fixed in vulns.get(name, []):
            if fixed and cve.startswith("CVE-") and version not in others \
                    and (not unstable or apt_pkg.version_compare(version, unstable) < 0):
                found[cve] = False
    return rate_cves(found)


# --- LIGNES DE LA PAGE ---
def make_item(name, version, latest=None, eol=None, security=None, notes=(), checked=True):
    """level : ok, warn (pas à jour), danger (attaque connue) ou unknown (vérification impossible)."""
    item = {"name": name, "version": version, "latest": None, "notes": list(notes), "attacked": [], "exploit": [], "level": "ok"}
    if not version:
        return {**item, "level": "unknown", "notes": item["notes"] or ["Version illisible"]}
    if item["notes"]:
        item["level"] = "warn"
    if latest and vkey(latest) > vkey(version):
        item["latest"] = latest
        item["level"] = "warn"
    if eol and eol <= date.today().isoformat():
        item["notes"].append("Plus maintenu depuis le " + "/".join(reversed(eol.split("-"))))
        item["level"] = "warn"
    if security:
        item["attacked"], item["exploit"] = security["attacked"], security["exploit"]
        if security["other"]:
            item["notes"].append(f"{security['other']} faille(s) connue(s) sans attaque publiée")
            item["level"] = "warn"
        if security["attacked"] or security["exploit"]:
            item["level"] = "danger"
    if checked and (security is None or not security["complete"]):
        item["notes"].append("Failles non vérifiées")
        if item["level"] == "ok":
            item["level"] = "unknown"
    return item


def product(name, version, eol_product=None, cpe=None, repo=None, only_kev=False):
    """Une application suivie par endoflife.date ou GitHub, et par la NVD."""
    if not version:
        return make_item(name, None)
    latest = eol = None
    known = False
    if eol_product:
        cycles = [c for c in src.eol(eol_product) or [] if vkey(version)[:len(vkey(c["cycle"]))] == vkey(c["cycle"])]
        if cycles:
            cycle = max(cycles, key=lambda c: len(vkey(c["cycle"])))
            latest, known = cycle.get("latest"), True
            eol = cycle["eol"] if isinstance(cycle["eol"], str) else None
    if repo:
        tags = src.tags(repo)
        if tags:
            latest, known = max(tags, key=vkey), True
    item = make_item(name, version, latest, eol, check_nvd(cpe, version, only_kev) if cpe else None, checked=bool(cpe))
    if not known:
        item["notes"].append("Dernière version inconnue")
        if item["level"] == "ok":
            item["level"] = "unknown"
    return item


def dpkg_sources(*prefix):
    out = run(*prefix, "dpkg-query", "-W", "-f", "${source:Package} ${source:Version}\\n")
    return [tuple(line.split(" ", 1)) for line in out.splitlines() if " " in line]


# --- MACHINES ---
def main_server():
    items = []
    debian = run("cat", "/etc/debian_version")
    os_release = run("cat", "/etc/os-release")
    suite = find(r"VERSION_CODENAME=(\w+)", os_release)
    upgradable = [line for line in run("apt", "list", "--upgradable").splitlines() if "upgradable from" in line]
    security = [line for line in upgradable if "-security" in line]
    notes = []
    if upgradable:
        notes.append(f"{len(upgradable)} paquets à mettre à jour" + (f", dont {len(security)} de sécurité" if security else ""))
    cycle = next((c for c in src.eol("debian") or [] if c["cycle"] == debian.split(".")[0]), {})
    items.append(make_item("Debian", debian, cycle.get("latest"), cycle.get("eol") or None,
                           check_debian(suite, dpkg_sources()), notes))

    kernel = os.uname().release
    policy = run("apt-cache", "policy", "linux-image-rpi-" + kernel.split("-rpi-")[1]) if "-rpi-" in kernel else ""
    candidate = find(r"Candidate: (?:\d+:)?([\d.]+)", policy)
    installed = find(r"Installed: (?:\d+:)?([\d.]+)", policy)
    version = find(r"^([\d.]+)", kernel)
    notes = ["Redémarrage nécessaire"] if installed and vkey(installed) > vkey(version) else []
    items.append(make_item("Noyau Linux", version, candidate, None, check_nvd("cpe:2.3:o:linux:linux_kernel", version, True), notes))

    eeprom = run("sh", "-c", "rpi-eeprom-update; true")  # code 1 quand une mise à jour existe
    current = find(r"CURRENT:.*?\((\d{9,})\)", eeprom)
    latest = find(r"LATEST:.*?\((\d{9,})\)", eeprom)
    if current:
        day = lambda ts: time.strftime("%Y.%m.%d", time.localtime(int(ts)))
        items.append(make_item("Firmware Raspberry Pi", day(current), latest and day(latest), checked=False))

    items.append(product("Docker", run("docker", "version", "-f", "{{.Server.Version}}"), "docker-engine", "cpe:2.3:a:docker:docker"))
    return items


def containers():
    names = run("docker", "ps", "--format", "{{.Names}}").splitlines()
    ex = lambda c, *cmd: run("docker", "exec", c, *cmd) if c in names else ""
    php = "cpe:2.3:a:php:php"
    checks = [
        ("Apache (site)", find(r"Apache/([\d.]+)", ex("apps-custom", "apache2", "-v")), "apache-http-server", "cpe:2.3:a:apache:http_server", None),
        ("PHP (site)", find(r"^([\d.]+)", ex("apps-custom", "php", "-r", "echo PHP_VERSION;")), "php", php, None),
        ("Python (sha-worker)", find(r"Python ([\d.]+)", ex("sha-worker", "python3", "--version")), "python", "cpe:2.3:a:python:python", None),
        ("Python (chauffage)", find(r"Python ([\d.]+)", ex("ashes_heating_worker_cul", "python3", "--version")), "python", "cpe:2.3:a:python:python", None),
        ("Python (Daikin)", find(r"Python ([\d.]+)", ex("ashes_daikin_worker", "python3", "--version")), "python", "cpe:2.3:a:python:python", None),
        ("Mosquitto (MQTT)", find(r"mosquitto version ([\d.]+)", ex("mosquitto", "sh", "-c", "mosquitto -h; true")), None, "cpe:2.3:a:eclipse:mosquitto", "eclipse-mosquitto/mosquitto"),
        ("Zabbix", find(r"\(Zabbix\) ([\d.]+)", ex("zabbix-server", "zabbix_server", "-V")), "zabbix", "cpe:2.3:a:zabbix:zabbix", None),
        ("MariaDB", find(r"Ver ([\d.]+)", ex("zabbix-db", "mariadbd", "--version")), "mariadb", "cpe:2.3:a:mariadb:mariadb", None),
        ("Nginx Proxy Manager", ex("nginx-proxy-manager", "node", "-p", "require('/app/package.json').version"), None, "cpe:2.3:a:jc21:nginx_proxy_manager", "NginxProxyManager/nginx-proxy-manager"),
    ]
    items = [product(name, version, eol, cpe, repo) for name, version, eol, cpe, repo in checks]

    # Paquets Debian des images : une reconstruction de l'image les met à jour
    for name in names:
        release = ex(name, "cat", "/etc/os-release")
        if "ID=debian" not in release.splitlines():
            continue
        result = check_debian(find(r"VERSION_CODENAME=(\w+)", release), dpkg_sources("docker", "exec", name))
        items.append(make_item(f"Image {name}", "Debian " + ex(name, "cat", "/etc/debian_version"), security=result))
    return items


def debian_package(name, source, packages, suite, release):
    """Application installée par Debian : c'est sa base de sécurité qui compte, car Debian corrige sans changer de version."""
    installed = dict(packages)[source]
    short = lambda v: find(r"^(?:\d+:)?([\d.]+)", v)
    known = [v for _, _, others, _ in ((suite and src.debsecan(suite)) or {}).get(source, []) for v in others if f"deb{release}u" in v]
    latest = max(known, key=lambda v: vkey(short(v)), default=None)
    return make_item(name, short(installed), latest and short(latest), None, check_debian(suite, [(source, installed)]) if suite else None)


def ssh_server(host, port="22", user="root"):
    """Serveur Debian ou Ubuntu lu par SSH, sans rien y modifier. Sa clé d'hôte doit déjà être connue de root."""
    script = ("export LC_ALL=C; cat /etc/debian_version; grep -E '^(ID|VERSION_ID|VERSION_CODENAME)=' /etc/os-release; echo KERNEL $(uname -r) $(uname -v); "
              "echo LISTS $(stat -c %Y /var/lib/apt/lists); echo UPGRADABLE $(apt list --upgradable 2>/dev/null | grep -c 'upgradable from'); "
              "echo NEXTCLOUD $(cat /var/www/nextcloud/version.php /var/www/html/nextcloud/version.php 2>/dev/null | grep OC_VersionString); "
              "echo IMAGE $(dpkg-query -W -f '${Version}' linux-image-$(dpkg --print-architecture) 2>/dev/null); "
              "echo RPI $(apt-cache policy linux-image-rpi-$(uname -r | sed 's/.*-rpi-//') 2>/dev/null); "
              "echo DOCKER $(docker version -f '{{.Server.Version}}' 2>/dev/null); "
              "echo PACKAGES; dpkg-query -W -f '${source:Package} ${source:Version}\\n'")
    out = run("ssh", "-p", port, "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes", "-o", "ConnectTimeout=8", f"{user}@{host}", script)
    if "PACKAGES" not in out:
        return [make_item("Système", None, notes=["Pas de réponse en SSH"])]

    head, tail = out.split("PACKAGES\n", 1)
    packages = [tuple(line.split(" ", 1)) for line in tail.splitlines() if " " in line]
    suite, release = find(r"VERSION_CODENAME=(\w+)", head), find(r'VERSION_ID="?(\d+)', head)

    notes = []
    upgradable = int(find(r"UPGRADABLE (\d+)", head) or 0)
    if upgradable:
        notes.append(f"{upgradable} paquets à mettre à jour")
    lists = int(find(r"LISTS (\d+)", head) or 0)
    if time.time() - lists > 7 * 86400:
        notes.append("Mises à jour plus recherchées depuis le " + time.strftime("%d/%m/%Y", time.localtime(lists)))
    if find(r"(?m)^ID=(\w+)", head) != "debian":
        # La base de sécurité de Debian ne vaut pas pour Ubuntu : versions et mises à jour seulement
        release = find(r'VERSION_ID="?([\d.]+)', head)
        cycle = next((c for c in src.eol("ubuntu") or [] if c["cycle"] == release), {})
        items = [make_item("Ubuntu", release, None, cycle.get("eol") or None, None, notes)]
        packages = [(name, version) for name, version in packages if name != "linux"]
        return items + server_apps(head, packages, None, None)
    cycle = next((c for c in src.eol("debian") or [] if c["cycle"] == release), {})
    items = [make_item("Debian", head.split("\n", 1)[0], cycle.get("latest"), cycle.get("eol") or None, check_debian(suite, packages), notes)]

    # Version complète, sans le préfixe « 1: » des paquets Raspberry Pi
    running = find(r"KERNEL .*Debian (?:\d+:)?(\d\S+)", head)
    kernel = find(r"^([\d.]+)", running)
    rpi = find(r"RPI (.+)", head)
    if rpi:
        installed, latest = find(r"Installed: (?:\d+:)?(\d\S+)", rpi), find(r"Candidate: (?:\d+:)?(\d\S+)", rpi)
    else:
        installed = find(r"IMAGE (\S+)", head)
        latest = max((v for _, _, others, _ in (src.debsecan(suite) or {}).get("linux", []) for v in others
                      if vkey(v)[:2] == vkey(kernel)[:2]), key=vkey, default=None)
    notes = ["Redémarrage nécessaire"] if vkey(installed) > vkey(running) else []
    items.append(make_item("Noyau Linux", kernel, latest and latest.split("-")[0], None,
                           check_nvd("cpe:2.3:o:linux:linux_kernel", kernel, True) if kernel else None, notes))

    return items + server_apps(head, packages, suite, release)


def server_apps(head, packages, suite, release):
    """Applications trouvées sur un serveur lu par SSH."""
    items = []
    nextcloud = find(r"OC_VersionString = '([\d.]+)", head)
    if nextcloud:
        items.append(product("Nextcloud", nextcloud, "nextcloud", "cpe:2.3:a:nextcloud:nextcloud_server"))
    docker = find(r"DOCKER (\d\S+)", head)
    if docker:
        items.append(product("Docker", docker, "docker-engine", "cpe:2.3:a:docker:docker"))
    for source in sorted({name for name, _ in packages}):
        name = SERVER_APPS.get(source) or ("PHP" if re.fullmatch(r"php\d\.\d", source) else None)
        if name:
            items.append(debian_package(name, source, packages, suite, release))
    return items


def routers(ips, user, password):
    def ubus(ip, sid, obj, method, args):
        return http.post(f"http://{ip}/ubus", timeout=10, json={
            "jsonrpc": "2.0", "id": 1, "method": "call", "params": [sid, obj, method, args]}).json()

    items = []
    for ip in ips:
        try:
            sid = ubus(ip, "0" * 32, "session", "login", {"username": user, "password": password})["result"][1]["ubus_rpc_session"]
            answer = ubus(ip, sid, "system", "board", {})
        except (requests.RequestException, ValueError, KeyError, IndexError):
            items.append({**make_item(ip, None, notes=["Ne répond pas"]), "ip": ip})
            continue
        if "result" not in answer or len(answer["result"]) < 2:
            items.append({**make_item(ip, None, notes=["Droit de lecture à ajouter sur le routeur"]), "ip": ip})
            continue
        board = answer["result"][1]
        item = product(board.get("hostname") or ip, board["release"].get("version"), "openwrt", "cpe:2.3:o:openwrt:openwrt")
        items.append({**item, "ip": ip, "model": board.get("model", "")})
    return items


def main():
    app = configparser.ConfigParser(interpolation=None)
    app.read(APP_CONF)
    secret = lambda section, key: app.get(section, key, fallback="").strip("\"' ")
    system = {}
    in_system = False
    with open(HOME_CONF) as f:
        for line in f:
            if line.startswith("["):
                in_system = line.startswith("[System]")
            elif in_system and "=" in line:
                key, value = line.split("=", 1)
                system[key.strip()] = value.split(";")[0].strip().strip("\"'")

    # Les gros téléchargements en parallèle ; la NVD, limitée, est interrogée un produit à la fois
    with ThreadPoolExecutor(4) as pool:
        for job in [pool.submit(src.exploited), pool.submit(src.public_exploits), pool.submit(src.debsecan, "trixie"), pool.submit(src.debsecan, "bookworm")]:
            job.result()

    # Le NAS utilise l'accès SSH de la sauvegarde ; les serveurs distants viennent des sections [serveur_*] de app.conf
    nas_ip = system.get("ip_Serveur_2", "")
    nas_port = find(r'(?m)^REMOTE_PORT="?(\d+)', run("cat", BACKUP_CONF)) or "22"
    remote = []
    for section in app.sections():
        if section.startswith("serveur_") and secret(section, "host"):
            remote.append({"title": secret(section, "nom") or section[8:], "icon": "☁️", "ip": secret(section, "host"),
                           "items": ssh_server(secret(section, "host"), secret(section, "port") or "22", secret(section, "user") or "root")})

    router_ips = [v for k, v in system.items() if k.startswith("ip_routeur_")]
    groups = [
        {"title": "Serveur principal", "icon": "🖥️", "ip": system.get("ip_Serveur_1", ""), "items": main_server()},
        {"title": "Applications", "icon": "📦", "ip": system.get("ip_Serveur_1", ""), "items": containers()},
        {"title": "NAS", "icon": "🗄️", "ip": nas_ip, "items": ssh_server(nas_ip, nas_port)},
        *remote,
        {"title": "Routeurs", "icon": "📡", "ip": "", "items": routers(router_ips, secret("openwrt", "username"), secret("openwrt", "password"))},
    ]
    data = {"time": int(time.time()), "errors": sorted(src.errors), "groups": groups}
    tmp_file = OUT_FILE + ".tmp"
    with open(tmp_file, "w") as f:
        json.dump(data, f, indent=1, ensure_ascii=False)
    os.replace(tmp_file, OUT_FILE)

    if sys.stdout.isatty() or "--print" in sys.argv:
        for g in groups:
            print(f"== {g['title']}")
            for i in g["items"]:
                print(f"  {i['level']:8}{i['name']} {i['version']} -> {i['latest']} {i['notes']} attaquées={i['attacked']} code={i['exploit'][:6]}({len(i['exploit'])})")
        print("sources en erreur :", data["errors"])


if __name__ == "__main__":
    main()
