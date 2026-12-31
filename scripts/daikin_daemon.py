#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
S.H.A. 2026 - Démon Daikin Onecta (climatisation / chauffage)

- Lit l'état des unités via l'API cloud Onecta et l'écrit dans data/daikin.json.
- Exécute les ordres déposés par heiz.php (un fichier data/daikin_cmd_*.json par ordre).
- Jetons OAuth2 : config/daikin_tokens.json, créé une fois par scripts/daikin.auth.py.

L'API est limitée à 200 requêtes par jour, ordres compris : ne pas descendre
POLL_INTERVAL sans refaire le calcul (15 min = 96 requêtes par jour).

Usage : daikin_daemon.py          lance le démon
        daikin_daemon.py --list   affiche les unités et leur ID, puis quitte
"""

import configparser
import glob
import json
import os
import sys
import time
from datetime import datetime

import requests

BASE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
APP_CONF = os.path.join(BASE_DIR, "config", "app.conf")
TOKEN_FILE = os.path.join(BASE_DIR, "config", "daikin_tokens.json")
OUT_FILE = os.path.join(BASE_DIR, "data", "daikin.json")
CMD_GLOB = os.path.join(BASE_DIR, "data", "daikin_cmd_*.json")

TOKEN_URL = "https://idp.onecta.daikineurope.com/v1/oidc/token"
API_URL = "https://api.onecta.daikineurope.com"

POLL_INTERVAL = 900     # relevé normal
CONFIRM_DELAY = 60      # relevé de contrôle après un ordre
RETRY_DELAY = 300       # après une erreur réseau ou serveur
CMD_MAX_AGE = 300       # un ordre plus vieux est ignoré (démon arrêté entre-temps)
ONE_DAY = 86400


class DaikinError(Exception):
    """Erreur à afficher telle quelle dans les logs et sur la page."""


class RateLimited(DaikinError):
    pass


class AuthRequired(DaikinError):
    """Jetons absents ou refusés : il faut relancer scripts/daikin.auth.py."""


def log(msg):
    print(f"{datetime.now():[%Y-%m-%d %H:%M:%S]} {msg}", flush=True)


def write_json(path, data, mode=0o644):
    tmp = path + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        json.dump(data, f, indent=2, ensure_ascii=False)
    os.replace(tmp, path)


# ==============================================================================
# 1. CLIENT ONECTA (OAUTH2 + API)
# ==============================================================================

class OnectaClient:
    def __init__(self):
        self.blocked_until = 0
        self.rejected_mtime = None

    def _credentials(self):
        config = configparser.ConfigParser(interpolation=None)
        config.read(APP_CONF, encoding="utf-8")
        try:
            return tuple(config.get("api_keys", key).strip("\"'; ")
                         for key in ("daikin_client_id", "daikin_secret"))
        except configparser.Error as e:
            raise AuthRequired(f"Identifiants Daikin manquants dans app.conf : {e}")

    def _access_token(self, force_refresh=False):
        try:
            mtime = os.path.getmtime(TOKEN_FILE)
            with open(TOKEN_FILE, encoding="utf-8") as f:
                tokens = json.load(f)
        except (OSError, ValueError):
            raise AuthRequired("Jetons Daikin absents : lancer scripts/daikin.auth.py")

        # Jetons déjà refusés : inutile d'insister tant que le fichier n'a pas changé
        if mtime == self.rejected_mtime:
            raise AuthRequired("Jetons Daikin refusés : relancer scripts/daikin.auth.py")

        if not force_refresh and tokens.get("expires_at", 0) > time.time() + 60:
            return tokens["access_token"]

        client_id, client_secret = self._credentials()
        resp = requests.post(TOKEN_URL, timeout=15, data={
            "grant_type": "refresh_token",
            "client_id": client_id,
            "client_secret": client_secret,
            "refresh_token": tokens.get("refresh_token", ""),
        })
        if resp.status_code in (400, 401, 403):
            self.rejected_mtime = mtime
            raise AuthRequired(f"Jetons Daikin refusés (HTTP {resp.status_code}) : relancer scripts/daikin.auth.py")
        if resp.status_code != 200:
            raise DaikinError(f"Renouvellement du jeton impossible (HTTP {resp.status_code})")

        # Le refresh_token peut changer à chaque renouvellement : toujours sauvegarder
        tokens.update(resp.json())
        tokens["expires_at"] = int(time.time()) + int(tokens.get("expires_in", 3600))
        write_json(TOKEN_FILE, tokens, 0o600)
        return tokens["access_token"]

    def request(self, method, path, body=None):
        if time.time() < self.blocked_until:
            until = datetime.fromtimestamp(self.blocked_until)
            raise RateLimited(f"Quota Daikin atteint, reprise à {until:%H:%M}")

        for attempt in range(2):
            token = self._access_token(force_refresh=attempt > 0)
            resp = requests.request(method, API_URL + path, json=body, timeout=20,
                                    headers={"Authorization": f"Bearer {token}"})
            if resp.status_code != 401:
                break

        if resp.status_code == 429:
            # Insister pendant le blocage le prolonge
            try:
                wait = int(resp.headers.get("Retry-After", ""))
            except ValueError:
                wait = 3600
            self.blocked_until = time.time() + max(60, min(wait, ONE_DAY))
            raise RateLimited(f"Quota Daikin atteint, pause de {wait} s")
        if resp.status_code not in (200, 204):
            raise DaikinError(f"API Daikin HTTP {resp.status_code} : {resp.text[:150]}")

        remaining = resp.headers.get("X-RateLimit-Remaining-day")
        if remaining is not None and remaining.isdigit() and int(remaining) < 20:
            log(f"⚠️ [API] Plus que {remaining} requêtes pour aujourd'hui")
        return resp.json() if resp.content else None


# ==============================================================================
# 2. LECTURE DES DONNÉES ONECTA
# ==============================================================================

def climate_point(device):
    for point in device.get("managementPoints", []):
        if point.get("managementPointType") == "climateControl":
            return point
    return None


def char_value(container, name):
    return (container.get(name) or {}).get("value")


def setpoint_of(point):
    """Consigne du mode en cours, ou None (les modes dry et fanOnly n'en ont pas)."""
    modes = (char_value(point, "temperatureControl") or {}).get("operationModes", {})
    setpoints = modes.get(char_value(point, "operationMode"), {}).get("setpoints", {})
    return setpoints.get("roomTemperature")


def summarize(device, fetched_at, error=None):
    """Convertit une unité au format lu par heiz.php."""
    point = climate_point(device)
    setpoint = setpoint_of(point) or {}
    sensors = char_value(point, "sensoryData") or {}
    return {
        "name": char_value(point, "name") or device["id"],
        "online": char_value(device, "isCloudConnectionUp") is not False,
        "last_seen": int(fetched_at),
        "state": "ON" if char_value(point, "onOffMode") == "on" else "OFF",
        "mode": char_value(point, "operationMode"),
        "modes": (point.get("operationMode") or {}).get("values", []),
        "room_temp": char_value(sensors, "roomTemperature"),
        "outdoor_temp": char_value(sensors, "outdoorTemperature"),
        "soll": setpoint.get("value"),
        "min": setpoint.get("minValue"),
        "max": setpoint.get("maxValue"),
        "step": setpoint.get("stepValue"),
        "fault": bool(char_value(point, "isInErrorState")),
        "error": error,
    }


# ==============================================================================
# 3. DÉMON
# ==============================================================================

class Daemon:
    def __init__(self):
        self.client = OnectaClient()
        self.devices = {}
        self.errors = {}
        self.fetched_at = 0
        self.next_poll = 0
        self.last_error = None

    def save(self):
        write_json(OUT_FILE, {
            dev_id: summarize(dev, self.fetched_at, self.errors.get(dev_id))
            for dev_id, dev in self.devices.items()
        })

    def poll(self):
        data = self.client.request("GET", "/v1/gateway-devices")
        self.devices = {d["id"]: d for d in data if climate_point(d)}
        self.fetched_at = time.time()
        self.save()

    def execute(self, cmd):
        device = self.devices[cmd["id"]]
        point = climate_point(device)
        fct, value = cmd.get("fct"), cmd.get("value")
        path = None

        if fct == "power":
            name, target, value = "onOffMode", point.get("onOffMode"), str(value).lower()
        elif fct == "mode":
            name, target = "operationMode", point.get("operationMode")
        elif fct == "temp":
            name, target, value = "temperatureControl", setpoint_of(point), float(value)
            path = f"/operationModes/{char_value(point, 'operationMode')}/setpoints/roomTemperature"
        else:
            raise DaikinError(f"Ordre inconnu : {fct}")

        if not target or not target.get("settable"):
            raise DaikinError("Réglage indisponible dans le mode actuel")
        if "values" in target and value not in target["values"]:
            raise DaikinError(f"Valeur refusée : {value}")
        if fct == "temp" and not target.get("minValue", value) <= value <= target.get("maxValue", value):
            raise DaikinError(f"Consigne hors limites ({target['minValue']}-{target['maxValue']} °C)")

        body = {"value": value}
        if path:
            body["path"] = path
        self.client.request(
            "PATCH",
            f"/v1/gateway-devices/{device['id']}/management-points/{point['embeddedId']}/characteristics/{name}",
            body)

        # Accepté : on affiche la nouvelle valeur sans attendre le prochain relevé
        target["value"] = value
        self.next_poll = min(self.next_poll, time.time() + CONFIRM_DELAY)
        log(f"✅ [CMD] {char_value(point, 'name') or device['id']} : {fct} = {value}")

    def process_commands(self):
        for path in sorted(glob.glob(CMD_GLOB)):
            try:
                with open(path, encoding="utf-8") as f:
                    cmd = json.load(f)
            except (OSError, ValueError) as e:
                log(f"⚠️ [CMD] Ordre illisible : {e}")
                cmd = None
            os.remove(path)

            if not isinstance(cmd, dict):
                continue
            if time.time() - cmd.get("timestamp", 0) > CMD_MAX_AGE:
                log("⚠️ [CMD] Ordre périmé ignoré")
                continue
            dev_id = cmd.get("id")
            if dev_id not in self.devices:
                log(f"⚠️ [CMD] Unité inconnue : {dev_id}")
                continue

            try:
                self.execute(cmd)
                self.errors.pop(dev_id, None)
            except (DaikinError, requests.RequestException, ValueError) as e:
                message = str(e) if isinstance(e, DaikinError) else "Daikin injoignable"
                log(f"❌ [CMD] {message} ({type(e).__name__})")
                self.errors[dev_id] = message
            self.save()

    def step(self):
        self.process_commands()
        if time.time() < self.next_poll:
            return
        try:
            self.poll()
            self.next_poll = time.time() + POLL_INTERVAL
            if self.last_error is not None:
                log("✅ [API] Connexion rétablie")
            self.last_error = None
        except AuthRequired as e:
            self.report(str(e))
            self.next_poll = time.time() + 30   # lecture locale seulement, sans appel à l'API
        except RateLimited as e:
            self.report(str(e))
            self.next_poll = self.client.blocked_until
        except (DaikinError, requests.RequestException) as e:
            self.report(str(e))
            self.next_poll = time.time() + RETRY_DELAY

    def report(self, message):
        """Journalise une erreur une seule fois tant qu'elle ne change pas."""
        if message != self.last_error:
            log(f"❌ [API] {message}")
            self.last_error = message

    def run(self):
        log("🚀 Démon Daikin Onecta démarré")
        while True:
            try:
                self.step()
            except Exception as e:
                log(f"💥 [ERREUR] {type(e).__name__} : {e}")
                self.next_poll = time.time() + RETRY_DELAY
            time.sleep(1)


def list_devices():
    data = OnectaClient().request("GET", "/v1/gateway-devices")
    for device in data:
        if climate_point(device):
            info = summarize(device, time.time())
            print(f"{device['id']}  {info['name']}  {info['state']}  {info['mode']}  {info['room_temp']} °C")


if __name__ == "__main__":
    if "--list" in sys.argv[1:]:
        try:
            list_devices()
        except (DaikinError, requests.RequestException) as e:
            sys.exit(f"❌ {e}")
    else:
        Daemon().run()
