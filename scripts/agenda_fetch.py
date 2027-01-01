#!/usr/bin/env python3
"""Lit les agendas Google de config/agenda.conf (adresses iCal secrètes, lecture seule) et écrit data/agenda.json."""
import configparser
import json
import os
import re
import time
from datetime import datetime, timedelta, timezone
from urllib.parse import unquote
from zoneinfo import ZoneInfo

import requests
from dateutil.rrule import rruleset, rrulestr

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONF_FILE = os.path.join(ROOT, "config", "agenda.conf")
OUTPUT_FILE = os.path.join(ROOT, "data", "agenda.json")
LOCAL = ZoneInfo("Europe/Paris")
TYPES = ("rendez-vous", "rappel", "anniversaire")
HORIZON = timedelta(days=60)

def unescape(text):
    text = re.sub(r"\\(.)", lambda m: " " if m[1] in "nN" else m[1], text).strip()
    # Calendrier importé avec le mauvais codage : « GrÃ¼nabfall » -> « Grünabfall »
    if re.search("[ÃÂ]", text):
        for codec in ("cp1252", "latin-1"):
            try: return text.encode(codec).decode("utf-8")
            except UnicodeError: pass
    return text

def read_events(ics):
    """Liste des VEVENT : {nom: [(paramètres, valeur), …]}. Les blocs imbriqués (rappels VALARM) sont ignorés."""
    events, stack = [], []
    for line in re.sub(r"\r?\n[ \t]", "", ics).splitlines():
        match = re.match(r'([\w-]+)((?:;[\w-]+=(?:"[^"]*"|[^;:"]*))*):(.*)', line)
        if not match: continue
        name, params, value = match[1].upper(), match[2], match[3]
        if name == "BEGIN":
            stack.append(value.upper())
            if stack[-1] == "VEVENT": events.append({})
        elif name == "END":
            if stack: stack.pop()
        elif stack and stack[-1] == "VEVENT":
            params = dict(p.split("=", 1) for p in re.findall(r';([\w-]+=(?:"[^"]*"|[^;:"]*))', params))
            events[-1].setdefault(name, []).append((params, value))
    return events

def to_date(params, value):
    """Date iCal -> datetime. Une journée entière reste sans fuseau."""
    if "T" not in value: return datetime.strptime(value, "%Y%m%d")
    if value.endswith("Z"): return datetime.strptime(value, "%Y%m%dT%H%M%SZ").replace(tzinfo=timezone.utc)
    try: zone = ZoneInfo(params.get("TZID", "").strip('"'))
    except Exception: zone = LOCAL
    return datetime.strptime(value, "%Y%m%dT%H%M%S").replace(tzinfo=zone)

def to_dates(entries):
    return [to_date(params, v) for params, value in entries for v in value.split(",") if "/" not in v]

def localize(moment):
    return moment.astimezone(LOCAL) if moment.tzinfo else moment.replace(tzinfo=LOCAL)

def get_length(event, start, all_day):
    if "DTEND" in event: return to_date(*event["DTEND"][0]) - start
    if "DURATION" in event:
        m = re.match(r"P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?", event["DURATION"][0][1])
        if m:
            w, d, h, mi, s = (int(x or 0) for x in m.groups())
            return timedelta(weeks=w, days=d, hours=h, minutes=mi, seconds=s)
    return timedelta(days=1 if all_day else 0)

def get_starts(event, start, all_day, moved, first, last):
    """Débuts de l'événement entre deux dates, répétitions comprises, sans celles qui ont été déplacées ou supprimées."""
    if "RRULE" not in event and "RDATE" not in event: return [start]
    rules = rruleset()
    for _, rule in event.get("RRULE", []):
        if all_day:
            rule = re.sub(r"(UNTIL=\d{8})T\w+", r"\1", rule)
        else:
            # Avec une heure de début, UNTIL doit être en temps universel : une date seule vaut jusqu'à la fin du jour
            rule = re.sub(r"(UNTIL=\d{8})(?!T)", r"\1T235959Z", rule)
        rules.rrule(rrulestr(rule, dtstart=start))
    if "RRULE" not in event: rules.rdate(start)
    for moment in to_dates(event.get("RDATE", [])): rules.rdate(moment)
    skipped = {localize(d) for d in to_dates(event.get("EXDATE", []))} | moved
    if all_day: first, last = first.replace(tzinfo=None), last.replace(tzinfo=None)
    return [d for d in rules.between(first, last, inc=True) if localize(d) not in skipped]

def is_declined(event, owner):
    return any(unquote(value).lower() == "mailto:" + owner and params.get("PARTSTAT") == "DECLINED" for params, value in event.get("ATTENDEE", []))

def get_birthday(title, year):
    """« Camille 1992 » -> « Camille, 34 ans ». Sans année à la fin, le titre reste tel quel."""
    match = re.fullmatch(r"(.*\S)[\s,(]+((?:19|20)\d\d)\)?", title)
    age = year - int(match[2]) if match else 0
    return f"{match[1].rstrip(' ,')}, {age} an{'s' if age > 1 else ''}" if age > 0 else title

def get_upcoming(ics, kind, owner, now):
    """Événements en cours ou à venir jusqu'à HORIZON : [{title, start, end, all_day}], dates en secondes."""
    events = read_events(ics)
    moved = {}
    for event in events:
        if "RECURRENCE-ID" in event and "UID" in event:
            moved.setdefault(event["UID"][0][1], set()).add(localize(to_date(*event["RECURRENCE-ID"][0])))

    upcoming = []
    for event in events:
        # Un événement illisible ne doit pas cacher les autres
        try:
            if event.get("STATUS", [({}, "")])[0][1] == "CANCELLED" or is_declined(event, owner): continue
            start = to_date(*event["DTSTART"][0])
            all_day = start.tzinfo is None and "T" not in event["DTSTART"][0][1]
            length = get_length(event, start, all_day)
            known = moved.get(event["UID"][0][1], set()) if "UID" in event and "RECURRENCE-ID" not in event else set()
            title = unescape(event.get("SUMMARY", [({}, "")])[0][1]) or "Sans titre"
            for begin in get_starts(event, start, all_day, known, now - length - timedelta(days=1), now + HORIZON):
                # Une journée entière se compte en dates, le changement d'heure n'y change rien
                begin, end = localize(begin), localize(begin + length)
                if end.timestamp() <= now.timestamp() or begin > now + HORIZON: continue
                upcoming.append({"title": get_birthday(title, begin.year) if kind == "anniversaire" else title,
                                 "start": int(begin.timestamp()), "end": int(end.timestamp()), "all_day": all_day})
        except Exception as e:
            print(f"⚠️ Événement ignoré : {type(e).__name__}")
    return sorted(upcoming, key=lambda e: (e["start"], e["title"]))

def fetch(url):
    """Renvoie (texte, None) ou (None, erreur). L'adresse donne accès à l'agenda : elle ne doit jamais être affichée."""
    url = re.sub(r"^webcal:", "https:", url)
    if not url.startswith("https://"): return None, "adresse invalide"
    # Google propose plusieurs adresses au même endroit : celle de la page web est souvent copiée à la place
    if "calendar.google.com" in url and "/ical/" not in url: return None, "mauvaise adresse, il faut l'adresse secrète iCal"
    try:
        res = requests.get(url, timeout=20, headers={"User-Agent": "Mozilla/5.0"})
    except requests.RequestException:
        return None, "ne répond pas"
    if res.status_code != 200: return None, f"refusé par Google ({res.status_code})"
    text = res.content.decode("utf-8", "replace")
    return (text, None) if text.lstrip("\ufeff").startswith("BEGIN:VCALENDAR") else (None, "adresse invalide")

def main():
    # Sans interpolation : les adresses contiennent des « % »
    config = configparser.ConfigParser(interpolation=None)
    config.read(CONF_FILE, encoding="utf-8")
    try:
        with open(OUTPUT_FILE, encoding="utf-8") as f: before = json.load(f)["calendars"]
    except (OSError, ValueError, KeyError, TypeError):
        before = {}

    calendars = {}
    for name in config.sections():
        url = config.get(name, "url", fallback="").strip("\"' ")
        if not url: continue
        kind = config.get(name, "type", fallback=TYPES[0]).strip("\"' ").lower()
        if kind not in TYPES: kind = TYPES[0]
        ics, error = fetch(url)
        if error:
            # Les événements déjà connus restent affichés
            calendars[name] = {**before.get(name, {"updated": None, "events": []}), "type": kind, "error": error}
            print(f"⚠️ {name} : {error}")
            continue
        owner = unquote((re.search(r"/ical/([^/]+)/", url) or ["", ""])[1]).lower()
        calendars[name] = {"type": kind, "updated": int(time.time()), "error": None,
                           "events": get_upcoming(ics, kind, owner, datetime.now(LOCAL))}

    tmp_file = OUTPUT_FILE + ".tmp"
    with open(tmp_file, "w", encoding="utf-8") as f:
        json.dump({"updated": int(time.time()), "calendars": calendars}, f, ensure_ascii=False, indent=2)
    os.replace(tmp_file, OUTPUT_FILE)

if __name__ == "__main__":
    main()
