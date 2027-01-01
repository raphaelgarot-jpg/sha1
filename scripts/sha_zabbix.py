"""Lecture de Zabbix, commune à sha_cache_builder.py et sha_monitor.py. Le site ne pingue rien lui-même."""
import requests

ZABBIX_URL = "http://zabbix-web:8080/api_jsonrpc.php"
# Une mesure plus vieille ne dit plus rien de l'état actuel (même limite que fetch_zabbix() en PHP)
MAX_AGE = 900
# Les Echo ne répondent pas au ping : ncalexa.sh teste leur port à la place
PING_KEYS = ("icmpping", "ncalexa.sh")

def zabbix_call(token, method, params):
    res = requests.post(ZABBIX_URL, timeout=5, headers={"Authorization": f"Bearer {token}"},
                        json={"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).json()
    if "error" in res:
        raise RuntimeError(res["error"].get("data") or res["error"].get("message"))
    return res["result"]

def fetch_pings(token, hostids, now):
    """{hostid: True/False} ; un hôte sans mesure récente est absent du résultat."""
    if not hostids:
        return {}
    items = zabbix_call(token, "item.get", {"output": ["hostid", "key_", "lastvalue", "lastclock"], "hostids": list(hostids),
                                            "search": {"key_": list(PING_KEYS)}, "searchByAny": True})
    return {i["hostid"]: float(i["lastvalue"]) > 0 for i in items
            if i["key_"].split("[")[0] in PING_KEYS and now - int(i["lastclock"]) <= MAX_AGE}

def fetch_pings_by_ip(token, ips, now):
    """{ip: True/False} ; une adresse absente de Zabbix, ou sans mesure récente, est absente du résultat."""
    hosts = zabbix_call(token, "host.get", {"output": ["hostid"], "selectInterfaces": ["ip"], "filter": {"status": 0}})
    hostids = {i["ip"]: h["hostid"] for h in hosts for i in h["interfaces"] if i["ip"] in ips}
    pings = fetch_pings(token, set(hostids.values()), now)
    return {ip: pings[h] for ip, h in hostids.items() if h in pings}
