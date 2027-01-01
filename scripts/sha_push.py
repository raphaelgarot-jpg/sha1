"""Envoi des notifications push à tous les appareils enregistrés, commun à sha_monitor.py et test_notif.py."""
import json
import os
from urllib.parse import urlparse
from pywebpush import webpush, WebPushException

CONFIG_DIR = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "config")
SUB_FILE = os.path.join(CONFIG_DIR, "devices.json")
PEM_FILE = os.path.join(CONFIG_DIR, "private_key.pem")
VAPID_SUB = "mailto:admin@rgsv.fr"
# Durée pendant laquelle le service garde la notification d'un appareil injoignable (navigateur fermé, téléphone éteint)
TTL = 6 * 3600

def send_push(title, message, badge=1):
    """Renvoie (envoyées, appareils). Un échec est noté dans le journal et n'empêche pas les envois suivants."""
    try:
        with open(SUB_FILE, "r") as f:
            subs = json.load(f)
    except (OSError, ValueError) as e:
        print(f"⚠️ Notification impossible, liste des appareils illisible : {type(e).__name__}")
        return 0, 0
    if isinstance(subs, dict): subs = [subs]

    payload = json.dumps({"title": title, "body": message, "badge": badge})
    sent = 0
    for number, sub in enumerate(subs, 1):
        # Le journal ne montre que le nom du service : l'adresse complète permet d'écrire à l'appareil
        service = "service inconnu"
        try:
            service = urlparse(sub["endpoint"]).netloc
            # Un dictionnaire neuf par appareil : webpush() y inscrit l'adresse du service, qui diffère entre Apple et Mozilla
            webpush(subscription_info=sub, data=payload, vapid_private_key=PEM_FILE,
                    vapid_claims={"sub": VAPID_SUB}, ttl=TTL, timeout=10)
            sent += 1
            print(f"✅ Notification acceptée, appareil {number} ({service})")
        except WebPushException as e:
            # « is not None » : une réponse en erreur vaut False
            code = e.response.status_code if e.response is not None else "sans réponse"
            hint = ", abonnement expiré" if code in (404, 410) else ""
            print(f"⚠️ Notification refusée, appareil {number} ({service}) : {code}{hint}")
        except Exception as e:
            print(f"⚠️ Notification non envoyée, appareil {number} ({service}) : {type(e).__name__}")
    return sent, len(subs)
