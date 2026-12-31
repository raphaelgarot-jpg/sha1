#!/usr/bin/env python3
import json
import os
import time
import configparser
import requests
from pywebpush import webpush, WebPushException

# --- CHEMINS LOGIQUES SHA ---
APP_CONF = "/var/www/html/sha/config/app.conf"
RAM_LIVE_FILE = "/var/www/html/sha/data/sha_live.json"
SUB_FILE = "/var/www/html/sha/config/devices.json"
PEM_FILE = "/var/www/html/sha/config/private_key.pem"

VAPID_CLAIMS = {"sub": "mailto:admin@rgsv.fr"}

# Une machine passe souvent sous le seuil en plein cycle : elle n'est finie qu'après ce délai (secondes).
# Réglable par machine avec "end_delay_seconds" dans app.conf.
DEFAULT_END_DELAY = 180
# Prise absente du cache : au-delà, le cycle est abandonné (le cache met jusqu'à 5 min à se remplir au démarrage)
OFFLINE_GRACE = 900

# Appareils critiques : les hôtes de ce groupe Zabbix déclenchent une notification quand ils passent hors ligne
ZABBIX_URL = "http://zabbix-web:8080/api_jsonrpc.php"
CRITICAL_GROUP = "Critique"
CRITICAL_STATE_FILE = "/var/www/html/sha/data/sha_critical_state.json"
CRITICAL_INTERVAL = 60
# Durée hors ligne avant de prévenir, pour ignorer les courtes coupures du Wi-Fi
CRITICAL_DELAY = 180
# Une mesure plus vieille ne dit plus rien de l'état actuel (même limite que router.php)
CRITICAL_MAX_AGE = 900

# 1. CHARGEMENT CONFIG
config = configparser.ConfigParser()
config.read(APP_CONF)

# Configuration de la mémoire des deux machines
machines = {}

for section, key_name, label, emoji in [
    ('MONITORING_WASCHMASCHINE', 'wm', 'Machine à laver', '🧺'),
    ('MONITORING_GESCHIRRSPUEHLER', 'gs', 'Lave-vaisselle', '🍽️')
]:
    if config.has_section(section) and config.getboolean(section, 'enabled', fallback=False):
        state_file = f"/var/www/html/sha/data/sha_monitor_state_{key_name}.json"
        
        # Valeurs par défaut
        m_data = {
            "key": key_name,
            "label": label,
            "emoji": emoji,
            "ip": config.get(section, 'ip').strip('"'),
            "threshold": config.getfloat(section, 'threshold_watts'),
            "min_cycle": config.getint(section, 'min_cycle_duration'),
            "alert_time": config.getint(section, 'alert_display_duration'),
            "end_delay": config.getint(section, 'end_delay_seconds', fallback=DEFAULT_END_DELAY),
            "state": "IDLE",
            "cycle_start_time": 0,
            "finished_time": 0,
            "low_since": 0,
            "last_power_time": int(time.time()),
            "state_file": state_file
        }
        
        # Rechargement de l'état persistant si existant
        if os.path.exists(state_file):
            try:
                with open(state_file, "r") as f:
                    saved = json.load(f)
                    m_data["state"] = saved.get("state", "IDLE")
                    m_data["cycle_start_time"] = saved.get("cycle_start_time", 0)
                    m_data["finished_time"] = saved.get("finished_time", 0)
            except: pass
            
        machines[key_name] = m_data

# 2. FONCTION DE NOTIFICATION
def send_push_notification(title, message):
    if not os.path.exists(SUB_FILE) or not os.path.exists(PEM_FILE):
        return
    try:
        with open(SUB_FILE, "r") as f:
            subs = json.load(f)
        if isinstance(subs, dict): subs = [subs]
        payload = {"title": title, "body": message, "badge": 1}
        for sub_info in subs:
            try:
                webpush(subscription_info=sub_info, data=json.dumps(payload), vapid_private_key=PEM_FILE, vapid_claims=VAPID_CLAIMS)
            except WebPushException: pass
    except Exception: pass

# 3. MACHINE À ÉTATS D'UN APPAREIL
def end_cycle(m, now):
    """Fin de cycle : la durée s'arrête au moment où la puissance est tombée, pas à la fin du délai."""
    duration = m["low_since"] - m["cycle_start_time"]
    m["low_since"] = 0
    if duration >= m["min_cycle"]:
        print(f"🎉 {m['label']} terminé ! Durée : {duration}s. Notification envoyée.")
        m["state"] = "FINISHED"
        m["finished_time"] = now
        send_push_notification(f"A.S.H.E.S. {m['emoji']}", f"{m['label']} : cycle terminé ! ✨")
    else:
        print(f"💨 {m['label']} arrêté prématurément ({duration}s). Retour à l'état IDLE.")
        m["state"] = "IDLE"
        m["cycle_start_time"] = 0

def update_machine(m, power, now):
    """Fait avancer l'état de la machine. power = None si la prise est absente du cache."""
    if power is not None:
        m["last_power_time"] = now

    if m["state"] == "IDLE":
        if power is not None and power >= m["threshold"]:
            print(f"{m['emoji']} {m['label']} vient de démarrer ({power}W). Passage en RUNNING.")
            m["state"] = "RUNNING"
            m["cycle_start_time"] = now
            m["low_since"] = 0

    elif m["state"] == "RUNNING":
        if power is None:
            # Prise muette : on ne sait pas si le cycle est fini, donc pas de notification
            if now - m["last_power_time"] >= OFFLINE_GRACE:
                print(f"📡 {m['label']} : prise hors ligne en plein cycle. Retour à l'état IDLE.")
                m["state"] = "IDLE"
                m["cycle_start_time"] = 0
                m["low_since"] = 0
        elif power >= m["threshold"]:
            m["low_since"] = 0
        elif not m["low_since"]:
            m["low_since"] = now
        elif now - m["low_since"] >= m["end_delay"]:
            end_cycle(m, now)

    elif m["state"] == "FINISHED":
        if (now - m["finished_time"]) >= m["alert_time"]:
            print(f"⏰ Fenêtre d'alerte expirée pour {m['label']}. Nettoyage.")
            m["state"] = "IDLE"
            m["finished_time"] = 0
            m["cycle_start_time"] = 0
        elif power is not None and power >= m["threshold"]:
            m["state"] = "RUNNING"
            m["cycle_start_time"] = now
            m["finished_time"] = 0
            m["low_since"] = 0

def write_state(m, power, now):
    """Écriture puis renommage : strom.php ne lit jamais un fichier incomplet."""
    output_state = {
        "target_ip": m["ip"],
        "state": m["state"],
        "current_power": power or 0.0,
        "cycle_start_time": m["cycle_start_time"],
        "finished_time": m["finished_time"],
        "time_left_display": max(0, m["alert_time"] - (now - m["finished_time"])) if m["state"] == "FINISHED" else 0
    }
    tmp_file = m["state_file"] + ".tmp"
    with open(tmp_file, "w") as f:
        json.dump(output_state, f, indent=2)
    os.replace(tmp_file, m["state_file"])

# 4. APPAREILS CRITIQUES (GROUPE ZABBIX)
def zabbix_call(token, method, params):
    res = requests.post(ZABBIX_URL, timeout=5, headers={"Authorization": f"Bearer {token}"},
                        json={"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).json()
    if "error" in res:
        raise RuntimeError(res["error"].get("data") or res["error"].get("message"))
    return res["result"]

def fetch_critical_hosts(token, now):
    """{hostid: {name, online}} ; online = None sans mesure récente. Renvoie None si le groupe est invisible."""
    groups = zabbix_call(token, "hostgroup.get", {"output": ["name"], "filter": {"name": [CRITICAL_GROUP]},
                                                  "selectHosts": ["name", "status"]})
    if not groups:
        return None
    hosts = {h["hostid"]: {"name": h["name"], "online": None} for h in groups[0]["hosts"] if h["status"] == "0"}
    if not hosts:
        return {}
    # Les Echo ne répondent pas au ping : ncalexa.sh teste leur port à la place
    items = zabbix_call(token, "item.get", {"output": ["hostid", "key_", "lastvalue", "lastclock"], "hostids": list(hosts),
                                            "search": {"key_": ["icmpping", "ncalexa.sh"]}, "searchByAny": True})
    for item in items:
        if item["key_"].split("[")[0] in ("icmpping", "ncalexa.sh") and now - int(item["lastclock"]) <= CRITICAL_MAX_AGE:
            hosts[item["hostid"]]["online"] = float(item["lastvalue"]) > 0
    return hosts

def update_critical(known, hosts, now):
    """Met à jour l'état mémorisé et renvoie les noms des appareils qui viennent de passer hors ligne."""
    gone = []
    for hostid in [h for h in known if h not in hosts]:
        del known[hostid]
    for hostid, host in hosts.items():
        if host["online"] is None:
            # Pas de mesure : ni en ligne, ni hors ligne
            if hostid in known:
                known[hostid]["down_since"] = 0
            continue
        # Déjà hors ligne à la première lecture : ce n'est pas un passage hors ligne
        state = known.setdefault(hostid, {"online": host["online"], "down_since": 0})
        state["name"] = host["name"]
        if host["online"]:
            if not state["online"]:
                print(f"🟢 {host['name']} est de nouveau en ligne.")
            state["online"] = True
            state["down_since"] = 0
        elif state["online"]:
            state["down_since"] = state["down_since"] or now
            if now - state["down_since"] >= CRITICAL_DELAY:
                state["online"] = False
                state["down_since"] = 0
                gone.append(host["name"])
    return gone

def load_critical_state():
    try:
        with open(CRITICAL_STATE_FILE, "r") as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}

def check_critical(token, known, now):
    """Une vérification complète. Renvoie le message d'état, affiché dans le journal quand il change."""
    try:
        hosts = fetch_critical_hosts(token, now)
    except Exception as e:
        return f"⚠️ Appareils critiques : Zabbix ne répond pas ({type(e).__name__})"
    if hosts is None:
        return f"⚠️ Groupe Zabbix « {CRITICAL_GROUP} » introuvable : droit de lecture à donner au compte du site"

    before = json.dumps(known)
    gone = update_critical(known, hosts, now)
    if json.dumps(known) != before:
        tmp_file = CRITICAL_STATE_FILE + ".tmp"
        with open(tmp_file, "w") as f:
            json.dump(known, f, indent=2, ensure_ascii=False)
        os.replace(tmp_file, CRITICAL_STATE_FILE)
    if gone:
        print(f"🔴 Hors ligne : {', '.join(gone)}. Notification envoyée.")
        send_push_notification("A.S.H.E.S. 🔴", f"Hors ligne : {', '.join(gone)}")
    return f"🛡️ {len(hosts)} appareil(s) critique(s) surveillé(s)"

# 5. BOUCLE PRINCIPALE UNIFIÉE (Analyse multi-appareils)
def main():
    token = config.get("zabbix", "api_token", fallback="", raw=True).strip("\"' ")
    if not machines and not token:
        print("ℹ️ Aucun monitoring activé dans app.conf.")
        return

    print(f"🚀 Moteur de règles S.H.A. activé pour : {', '.join([m['label'] for m in machines.values()]) or 'aucune machine'}...")
    critical_known = load_critical_state()
    critical_status = None
    next_critical = 0

    while True:
        try:
            time.sleep(2)
            now = int(time.time())

            if token and now >= next_critical:
                next_critical = now + CRITICAL_INTERVAL
                status = check_critical(token, critical_known, now)
                if status != critical_status:
                    print(status)
                    critical_status = status

            if not os.path.exists(RAM_LIVE_FILE):
                continue

            with open(RAM_LIVE_FILE, "r") as f:
                devices = json.load(f).get("devices", {})

            # Traitement indépendant de chaque machine enregistrée
            for m in machines.values():
                power = float(devices[m["ip"]].get("power", 0.0)) if m["ip"] in devices else None
                update_machine(m, power, now)
                write_state(m, power, now)

        except KeyboardInterrupt:
            break
        except Exception as e:
            print(f"⚠️ Erreur boucle moniteur : {e}")
            time.sleep(5)

if __name__ == "__main__":
    main()
