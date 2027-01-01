"""Envoi des notifications push à tous les appareils enregistrés, commun à sha_monitor.py et test_notif.py."""
import fcntl
import json
import os
import time
from urllib.parse import urlparse
from pywebpush import webpush, WebPushException

ROOT_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONFIG_DIR = os.path.join(ROOT_DIR, "config")
SUB_FILE = os.path.join(CONFIG_DIR, "devices.json")
PEM_FILE = os.path.join(CONFIG_DIR, "private_key.pem")
VAPID_SUB = "mailto:admin@rgsv.fr"
# Durée pendant laquelle le service garde la notification d'un appareil injoignable (navigateur fermé, téléphone éteint)
TTL = 6 * 3600
# Journal affiché par notifications.php, du plus ancien au plus récent
LOG_FILE = os.path.join(ROOT_DIR, "data", "notifications.json")
LOG_MAX = 200

def log_push(title, message, devices, error=None):
    """Ajoute une notification au journal. Un échec ici ne doit jamais gêner les envois."""
    try:
        # Verrou : sha_monitor.py et test_notif.py peuvent écrire en même temps
        with open(LOG_FILE + ".lock", "w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            try:
                with open(LOG_FILE, "r") as f:
                    entries = json.load(f)
            except (FileNotFoundError, ValueError):
                entries = []
            entries.append({"time": int(time.time()), "title": title, "body": message, "devices": devices, "error": error})
            tmp_file = LOG_FILE + ".tmp"
            with open(tmp_file, "w") as f:
                json.dump(entries[-LOG_MAX:], f, indent=2, ensure_ascii=False)
            os.replace(tmp_file, LOG_FILE)
    except Exception as e:
        print(f"⚠️ Journal des notifications non mis à jour : {type(e).__name__}")

def send_push(title, message, badge=1):
    """Renvoie (envoyées, appareils). Un échec est noté dans le journal et n'empêche pas les envois suivants."""
    try:
        with open(SUB_FILE, "r") as f:
            subs = json.load(f)
    except (OSError, ValueError) as e:
        print(f"⚠️ Notification impossible, liste des appareils illisible : {type(e).__name__}")
        log_push(title, message, [], "Liste des appareils illisible")
        return 0, 0
    if isinstance(subs, dict): subs = [subs]

    payload = json.dumps({"title": title, "body": message, "badge": badge})
    devices = []
    for number, sub in enumerate(subs, 1):
        # Le journal ne montre que le nom du service : l'adresse complète permet d'écrire à l'appareil
        service = "service inconnu"
        name = error = None
        try:
            name = sub.get("name")
            service = urlparse(sub["endpoint"]).netloc
            # Un dictionnaire neuf par appareil : webpush() y inscrit l'adresse du service, qui diffère entre Apple et Mozilla
            webpush(subscription_info=sub, data=payload, vapid_private_key=PEM_FILE,
                    vapid_claims={"sub": VAPID_SUB}, ttl=TTL, timeout=10)
            print(f"✅ Notification acceptée, appareil {number} ({service})")
        except WebPushException as e:
            # « is not None » : une réponse en erreur vaut False
            code = e.response.status_code if e.response is not None else "sans réponse"
            hint = ", abonnement expiré" if code in (404, 410) else ""
            error = f"Refusée : {code}{hint}"
            print(f"⚠️ Notification refusée, appareil {number} ({service}) : {code}{hint}")
        except Exception as e:
            error = f"Non envoyée : {type(e).__name__}"
            print(f"⚠️ Notification non envoyée, appareil {number} ({service}) : {type(e).__name__}")
        devices.append({"number": number, "name": name, "service": service, "error": error})
    log_push(title, message, devices)
    return sum(d["error"] is None for d in devices), len(subs)
