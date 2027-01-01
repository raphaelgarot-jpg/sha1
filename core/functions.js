/**
 * A.S.H.E.S. 2026 - Fonctions JavaScript Core
 */

// --- ÉTAT GLOBAL ---
window.isTaskModalOpen = false;

// ==========================================
// AUTO-REFRESH INVISIBLE (AJAX)
// ==========================================
// .loading : ordre de volets en cours d'envoi, le refresh effacerait son affichage
const isPageBusy = () => window.isTaskModalOpen || document.querySelector('.container .loading');

function startAutoRefresh() {
    if (!document.querySelector('.container')) return;
    setInterval(refreshContainer, 10000);
}

// Recharge la page en arrière-plan et remplace le contenu du premier .container
function refreshContainer() {
    if (isPageBusy()) return Promise.resolve();

    return fetch(window.location.href, { cache: "no-store" })
        .then(response => {
            if (!response.ok) throw new Error("Erreur réseau");
            return response.text();
        })
        .then(html => {
            if (isPageBusy()) return;

            const doc = new DOMParser().parseFromString(html, "text/html");
            const newContainer = doc.querySelector('.container');
            const currentContainer = document.querySelector('.container');

            if (newContainer && currentContainer) {
                currentContainer.innerHTML = newContainer.innerHTML;
                applyExpectedStates();
            }
        })
        .catch(error => {
            console.warn("Erreur silencieuse lors du refresh AJAX:", error);
        });
}

// ==========================================
// CONTRÔLE DES APPAREILS (STECKDOSEN / LIGHTS)
// ==========================================
// État demandé, affiché d'avance tant que le cache MQTT ne l'a pas confirmé (ligne rougeoyante).
// Passé ce délai, l'état réel reprend la main : un PC met du temps à s'éteindre ou à démarrer,
// et certains modules ne publient leur état qu'une fois par minute.
const EXPECTED_STATE_MS = 90000;
// PC : il faut en plus attendre la prochaine mesure de Zabbix
const EXPECTED_PC_STATE_MS = 180000;
const expectedStates = new Map();
const deviceKey = btn => btn.getAttribute('data-ip') + '|' + btn.getAttribute('data-relay');

function expectDeviceState(btn, state) {
    const delay = btn.getAttribute('data-type') === 'pc' ? EXPECTED_PC_STATE_MS : EXPECTED_STATE_MS;
    expectedStates.set(deviceKey(btn), { state, until: Date.now() + delay });
}

// Après chaque refresh : le HTML reçu peut encore contenir l'ancien état
function applyExpectedStates() {
    document.querySelectorAll('.switch[data-state]').forEach(btn => {
        const expected = expectedStates.get(deviceKey(btn));
        if (!expected) return;
        if (btn.getAttribute('data-state') === expected.state || Date.now() > expected.until) {
            expectedStates.delete(deviceKey(btn));
        } else {
            updateDeviceUI(btn, btn.closest('.device'), expected.state);
        }
    });
}

function initDeviceToggles() {
    document.addEventListener('click', function(event) {
        var btn = event.target.closest('.toggle-btn, .switch');
        
        // Stoppe l'exécution si ce n'est pas un contrôleur d'appareil
        if (!btn || !btn.hasAttribute('data-state')) return;

        var ip = btn.getAttribute('data-ip');
        var relay = btn.getAttribute('data-relay');
        var currentState = btn.getAttribute('data-state');
        var label = btn.getAttribute('data-label');
        var type = btn.getAttribute('data-type') || 'socket'; 
        var mqtt_name = btn.getAttribute('data-mqtt') || '';  

        var nextAction = (currentState === 'ON') ? 'OFF' : 'ON';
        var devRow = btn.closest('.dev-row, .device');

        if (nextAction === 'OFF') {
            var confirmCut = confirm("⚠️ Sécurité A.S.H.E.S. : veux-tu vraiment ÉTEINDRE « " + label + " » ?");
            if (!confirmCut) return;
        }

        if (btn.classList.contains('switch')) {
            expectDeviceState(btn, nextAction);
            updateDeviceUI(btn, devRow, nextAction);
        } else {
            btn.style.opacity = "0.5";
        }
        btn.disabled = true;

        var formData = new FormData();
        formData.append('action', nextAction);
        formData.append('ip', ip);
        formData.append('relay', relay);
        formData.append('type', type);        
        formData.append('mqtt_name', mqtt_name); 

        // La climatisation passe par la file d'ordres de heiz.php
        var request = (type === 'klima')
            ? fetch(`heiz.php?ajax_cmd=1&fct=power&id=klima_${ip}&temp=${nextAction}`)
            : fetch('steckdose.php', { method: 'POST', body: formData });

        request
        .then(response => {
            if (!response.ok) throw new Error("Erreur HTTP " + response.status);
            return response.text();
        })
        .then(text => {
            btn.style.opacity = "1";
            btn.disabled = false;

            var data;
            try {
                data = JSON.parse(text);
            } catch(e) {
                data = { success: false, message: "Ungültige Serverantwort." };
            }

            if (data.success) {
                updateDeviceUI(btn, devRow, data.new_state || nextAction);
            } else {
                expectedStates.delete(deviceKey(btn));
                updateDeviceUI(btn, devRow, currentState);
                alert("❌ Échec : " + (data.message || "Erreur de communication."));
            }
        })
        .catch(error => {
            btn.style.opacity = "1";
            btn.disabled = false;
            // Résultat inconnu : on revient à l'état d'avant le clic, le refresh de 10s fera foi
            expectedStates.delete(deviceKey(btn));
            updateDeviceUI(btn, devRow, currentState);
            alert("❌ Échec : " + error.message);
        });
    });
}

// ==========================================
// SCÉNARIOS (BOUTONS GROUPÉS DE STECKDOSEN)
// ==========================================
// Les noms doivent correspondre aux labels de home_structure.conf ; wait est en secondes.
// marker : appareil dont l'état indique si le scénario est actif (repris dans steckdose.php)
const SCENARIOS = {
    gaming: {
        marker: 'Lumière gaming Raf',
        confirmOff: "⚠️ Arrêter le mode Gaming ? PC Raf et PC Écrans vont s'éteindre immédiatement, les données non enregistrées seront perdues.",
        on: [
            { label: 'PC Raf', action: 'ON' },
            { label: 'PC Écrans', action: 'ON' },
            { label: 'Lumière bureau Raf', action: 'OFF' },
            { label: 'Lumière gaming Raf', action: 'ON' },
            { wait: 10 },
            { label: 'Écran FireTV', action: 'ON' }
        ],
        off: [
            { label: 'PC Raf', action: 'OFF' },
            { label: 'PC Écrans', action: 'OFF' },
            { label: 'Lumière gaming Raf', action: 'OFF' },
            { label: 'Écran FireTV', action: 'OFF' }
        ]
    }
};
let scenarioRunning = false;

async function runScenario(name) {
    if (scenarioRunning) return;

    const scenario = SCENARIOS[name];
    const findBtn = label => [...document.querySelectorAll('.switch[data-state]')]
        .find(b => b.getAttribute('data-label') === label);
    const isActive = findBtn(scenario.marker)?.getAttribute('data-state') === 'ON';
    if (isActive && !confirm(scenario.confirmOff)) return;
    scenarioRunning = true;

    // Le rafraîchissement auto remplace la carte : on la recherche à chaque message
    const show = text => {
        const desc = document.querySelector(`#scenario-${name} small`);
        if (desc) desc.textContent = text;
    };
    const errors = [];

    for (const step of isActive ? scenario.off : scenario.on) {
        if (step.wait) {
            for (let s = step.wait; s > 0; s--) {
                show(`⏳ Encore ${s} s …`);
                await new Promise(resolve => setTimeout(resolve, 1000));
            }
            continue;
        }

        show(`${step.label} → ${step.action}`);
        try {
            const btn = findBtn(step.label);
            if (!btn) throw new Error('introuvable');

            const body = new FormData();
            body.append('action', step.action);
            body.append('ip', btn.getAttribute('data-ip'));
            body.append('relay', btn.getAttribute('data-relay'));
            body.append('type', btn.getAttribute('data-type'));

            const response = await fetch('steckdose.php', { method: 'POST', body });
            const data = await response.json();
            if (!data.success) throw new Error(data.message || 'Erreur de communication');

            const current = findBtn(step.label);
            if (current) {
                expectDeviceState(current, step.action);
                updateDeviceUI(current, current.closest('.device'), step.action);
            }
        } catch (err) {
            // Un appareil en panne ne bloque pas la suite du scénario
            errors.push(`${step.label}: ${err.message}`);
        }
    }

    scenarioRunning = false;
    show(errors.length ? '⚠️ Terminé avec des erreurs' : '✅ Terminé');
    if (errors.length) alert('❌ Échec :\n' + errors.join('\n'));
}

function updateDeviceUI(btn, devRow, state) {
    const isOn = state === 'ON';

    // Nouveau design (steckdose.php) : interrupteur dans une ligne .device
    if (btn.classList.contains('switch')) {
        if (devRow.classList.contains('offline')) return; // état inconnu : le refresh fera foi
        btn.setAttribute('data-state', isOn ? 'ON' : 'OFF');
        btn.setAttribute('aria-checked', isOn);
        devRow.classList.toggle('wait', expectedStates.has(deviceKey(btn)));
        devRow.classList.toggle('on', isOn);
        updateRoomBadge(devRow.closest('.card'));
        return;
    }

    // Ancien design (climatisation dans heiz.php)
    btn.setAttribute('data-state', isOn ? 'ON' : 'OFF');
    btn.className = isOn ? "toggle-btn btn-on" : "toggle-btn btn-off";
    btn.textContent = isOn ? "OFF" : "ON";
    if (devRow) devRow.className = isOn ? "dev-row state-on" : "dev-row state-off";
}

// Mêmes textes que le rendu PHP de steckdose.php
function updateRoomBadge(card) {
    const count = card.querySelectorAll('.device.on').length;
    const badge = card.querySelector('.badge');
    badge.textContent = count ? `🔥 ${count} ${count > 1 ? 'actifs' : 'actif'}` : 'Inactif';
    badge.classList.toggle('badge-none', !count);
}

function sendOBKDimmer(ip, action, value) {
    const formData = new FormData();
    formData.append('ip', ip);
    formData.append('action', action);
    formData.append('value', value);

    fetch('steckdose.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            alert("❌ Échec du variateur : " + (data.message || "Erreur de communication."));
            return;
        }
        console.log('S.H.A. Gradation envoyée :', action, value + '%');
    })
    .catch(err => {
        console.error('Erreur gradation S.H.A. :', err);
    });
}

// ==========================================
// VOLETS ROULANTS (ROLLÄDEN)
// ==========================================
// La ligne (ou le bouton central) rougeoie pendant l'envoi : plusieurs secondes pour une commande globale.
// Les volets ne renvoient pas d'état, un succès dit seulement que la passerelle 433 MHz répond.
function sendRoll(master, slave, state, btn) {
    const target = btn.closest('.device') || btn;
    const setSending = sending => {
        btn.disabled = sending;
        btn.classList.toggle('loading', sending);
        target.classList.toggle('wait', sending);
    };

    setSending(true);
    fetch(`scripts/sendst.php?master=${master}&slave=${slave}&state=${state}&return=rolladen&ajax=1`)
    .then(response => response.json())
    .then(data => {
        if (data.status !== 'success') throw new Error(data.message || "Erreur de communication.");
        setTimeout(() => setSending(false), 500);
    })
    .catch(err => {
        setSending(false);
        alert("❌ Volets : " + err.message);
    });
}

// ==========================================
// RÉSEAU : ACQUITTEMENT D'UN APPAREIL HORS LIGNE
// ==========================================
function toggleNetworkAck(btn) {
    const body = new FormData();
    body.append('action', btn.getAttribute('aria-pressed') === 'true' ? 'unack' : 'ack');
    body.append('key', btn.getAttribute('data-key'));

    btn.disabled = true;
    fetch('router.php', { method: 'POST', body })
        .then(response => response.json())
        .then(data => {
            if (!data.success) throw new Error(data.message || "Erreur de communication.");
            return refreshContainer(); // l'appareil change de carte
        })
        .catch(err => alert("❌ Acquittement : " + err.message))
        .finally(() => { btn.disabled = false; });
}

// ==========================================
// SYSTÈME CLIMATIQUE (HEIZUNG)
// ==========================================
function triggerScan() {
    const overlay = document.createElement('div');
    overlay.style = 'display:flex; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(35,28,27,0.96); z-index:99999; flex-direction:column; justify-content:center; align-items:center; color:#f7f5f5; font-family: "Segoe UI", system-ui, sans-serif;';
    overlay.innerHTML = `
        <div style="font-size:4.5rem; animation:volcanicRotation 2.5s linear infinite; margin-bottom:20px; filter: drop-shadow(0 0 15px rgba(255,145,0,0.3));">⚙️</div>
        <div style="text-align:center;">
            <h2 style="font-size:1.2rem; font-weight:900; letter-spacing:2px; color:var(--orange); text-transform:uppercase; margin:0 0 5px 0;">SCAN COMPLET DU CUBE...</h2>
            <p style="font-size:0.8rem; color:#bcaaa4; margin:0 0 15px 0;">Synchronisation des vannes radio EQ-3</p>
            <div style="font-size:2.5rem; color:var(--red); font-weight:900;"><span id="scan-timer">11</span>s</div>
        </div>
        <style>
            @keyframes volcanicRotation { from { transform:rotate(0deg) } to { transform:rotate(360deg) } }
        </style>
    `;
    document.body.appendChild(overlay);
    
    let countdown = 11;
    const interval = setInterval(() => { 
        countdown--; 
        if (countdown >= 0) {
            const timerEl = document.getElementById('scan-timer');
            if(timerEl) timerEl.innerText = countdown;
        } else {
            clearInterval(interval);
        }
    }, 1000);
    
    setTimeout(() => { 
        window.location.href = "heiz.php?scan=1"; 
    }, 150);
}

function setRoomTemperature(rfId, tempValue, event) {
    const btn = event.currentTarget;
    const originalText = btn.innerText;
    
    btn.innerText = "⏳";
    btn.disabled = true;

    fetch(`heiz.php?ajax_cmd=1&fct=temp&id=${rfId}&temp=${tempValue}`)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                btn.innerText = "✓";
                btn.style.background = "var(--green)";
                setTimeout(() => {
                    btn.innerText = originalText;
                    btn.style.background = "";
                    btn.disabled = false;
                }, 1200);
            }
        })
        .catch(err => {
            btn.innerText = "❌";
            console.error("Erreur d'envoi de consigne :", err);
        });
}

function setKlimaMode(id, select) {
    select.disabled = true;
    fetch(`heiz.php?ajax_cmd=1&fct=mode&id=${id}&temp=${encodeURIComponent(select.value)}`)
        .then(res => res.json())
        .then(data => {
            if (!data.success) throw new Error(data.message);
        })
        .catch(err => alert("❌ Mode non transmis : " + err.message))
        .finally(() => { select.disabled = false; });
}

function triggerRoomBoost(rfId, event) {
    const btn = event.currentTarget;
    btn.innerText = "BOOST...";
    btn.classList.add("active");
    btn.disabled = true;

    fetch(`heiz.php?ajax_cmd=1&fct=mode&id=${rfId}&temp=BOOST`)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                console.log(`Ordre Boost enregistré pour la vanne ${rfId}`);
            }
        })
        .catch(err => {
            btn.innerText = "BOOST";
            btn.classList.remove("active");
            btn.disabled = false;
            console.error("Erreur d'activation Boost :", err);
        });
}

// ==========================================
// HAUSHALT (TÂCHES) - GESTION MODALE
// ==========================================
function formatToDatetimeLocal(timestamp) {
    if (!timestamp) return ''; 
    const d = new Date(timestamp * 1000);
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    return d.toISOString().slice(0, 16);
}

function toggleTaskModal(state) {
    document.getElementById('taskModal').style.display = state ? 'flex' : 'none';
    window.isTaskModalOpen = state; 
}

function promptNewTask(room) {
    document.getElementById('taskForm').reset();
    document.getElementById('modalTitle').innerText = 'Nouvelle tâche : ' + room;
    document.getElementById('modalAction').value = 'add';
    document.getElementById('modalRoom').value = room;
    document.getElementById('modalId').value = '';
    
    document.getElementById('modalLastDone').value = formatToDatetimeLocal(Math.floor(Date.now() / 1000));
    toggleTaskModal(true);
}

function editTask(room, id, label, effort, freqVal, freqUnit, comment, lastDoneTs) {
    document.getElementById('modalTitle').innerText = 'Modifier : ' + room;
    document.getElementById('modalAction').value = 'edit';
    document.getElementById('modalRoom').value = room;
    document.getElementById('modalId').value = id;
    
    document.getElementById('modalLabel').value = label;
    document.getElementById('modalEffort').value = effort;
    document.getElementById('modalFreqVal').value = freqVal;
    document.getElementById('modalFreqUnit').value = freqUnit;
    document.getElementById('modalComment').value = comment;
    document.getElementById('modalLastDone').value = formatToDatetimeLocal(lastDoneTs);

    toggleTaskModal(true);
}

function submitTaskForm(e) {
    e.preventDefault();
    const formData = new FormData(document.getElementById('taskForm'));
    
    fetch(window.location.href, { method: 'POST', body: formData })
        .then(async (r) => {
            if (!r.ok) throw new Error("Erreur HTTP : " + r.status);
            const text = await r.text();
            try {
                return JSON.parse(text);
            } catch (err) {
                console.error("Réponse PHP corrompue (HTML/Erreur au lieu de JSON) :", text);
                throw new Error("PHP a renvoyé une erreur non-JSON. Regarde la console (F12).");
            }
        })
        .then(res => { 
            if (res && res.success) {
                toggleTaskModal(false);
                location.reload(); 
            } else {
                console.error("Erreur logique PHP :", res);
                alert('❌ Non enregistré : ' + (res && res.message ? res.message : 'erreur inconnue'));
            }
        })
        .catch(err => {
            console.error("Échec de la soumission AJAX :", err);
            alert(err.message);
        });
}

function postTaskAction(action, room, id) {
    const fd = new FormData();
    fd.append('action', action); fd.append('room', room); fd.append('id', id);
    fetch(window.location.href, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (!res.success) throw new Error(res.message);
            location.reload();
        })
        .catch(err => alert('❌ Non enregistré : ' + err.message));
}

function doneTask(room, id) {
    postTaskAction('done', room, id);
}

function deleteTask(room, id) {
    if (confirm('Supprimer cette tâche ?')) postTaskAction('delete', room, id);
}

// ==========================================
// UI & NOTIFICATIONS SÉCURISÉES (SERVICE WORKER)
// ==========================================
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
       navigator.serviceWorker.register('/sw.js')
            .then(registration => {
                console.log('Service Worker enregistré avec succès:', registration);
            })
            .catch(error => {
                console.error('Échec de l\'enregistrement du Service Worker:', error);
        });
    });
}

window.addEventListener('load', () => {
    if ('setAppBadge' in navigator) {
        navigator.setAppBadge(0).catch((error) => {
            console.error("Erreur nettoyage badge:", error);
        });
    }
});

function clearBadge() {
    if (navigator.clearAppBadge) {
        navigator.clearAppBadge().catch(e => console.error(e));
    }
}

async function subscribeUser() {
    const PUBLIC_VAPID_KEY = 'BHcrWpFdWmmKDpda9RjhkoMwKQUuF1cAKjgYmJM1QDWvAdPNs9FkhW99xvIMXsIK7xGGAac_l5yHkmiD2bAXaKg';
    try {
        const registration = await navigator.serviceWorker.ready;
        const subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(PUBLIC_VAPID_KEY)
        });
        const response = await fetch('scripts/save_sub.php', {
            method: 'POST',
            body: JSON.stringify(subscription),
            headers: { 'Content-Type': 'application/json' }
        });
        const result = await response.json();
        alert(result.message);
        if(typeof toggleSHA === "function") toggleSHA();
    } catch (e) {
        alert("Erreur abonnement : " + e.message);
        console.error(e);
    }
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    return Uint8Array.from([...rawData].map((char) => char.charCodeAt(0)));
}

// Menu latéral : <dialog>, donc Échap et le blocage de la page sont gérés par le navigateur
function toggleSHA() {
    const menu = document.getElementById('sidebar');
    if (menu.open) menu.close(); else menu.showModal();
}

// Un clic à côté du menu le ferme
function initMenu() {
    const menu = document.getElementById('sidebar');
    menu.addEventListener('click', e => {
        if (e.target === menu && e.clientX < menu.getBoundingClientRect().left) menu.close();
    });
}

// Braises du fond : réglage mémorisé sur chaque appareil
function initEmbers() {
    const backdrop = document.querySelector('.backdrop');
    const btn = document.getElementById('embers');

    const show = on => {
        btn.setAttribute('aria-checked', on);
        backdrop.replaceChildren(...Array.from({ length: on ? 22 : 0 }, (_, k) => {
            const ember = document.createElement('i'), r = Math.random;
            const left = k % 2 ? r() * 26 : 74 + r() * 26; // sur les bords, pas derrière les cartes
            ember.style.cssText = `--x:${left}%;--s:${2 + r() * 3}px;--d:${11 + r() * 13}s;--w:${-r() * 24}s`;
            return ember;
        }));
    };

    show(localStorage.getItem('embers') !== 'off');
    btn.addEventListener('click', () => {
        const on = btn.getAttribute('aria-checked') !== 'true';
        localStorage.setItem('embers', on ? 'on' : 'off');
        show(on);
    });
}

document.addEventListener("click", function(e) {
    const glossary = e.target.closest('.ashes-glossary');
    
    if (glossary) {
        e.stopPropagation(); 
        document.querySelectorAll('.ashes-glossary').forEach(el => {
            if (el !== glossary) el.classList.remove('active');
        });
        glossary.classList.toggle('active');
    } else {
        document.querySelectorAll('.ashes-glossary').forEach(el => el.classList.remove('active'));
    }
});

// ==========================================
// COMPORTEMENT DE L'APPLICATION INSTALLÉE (IOS / PWA)
// ==========================================
const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;

if (isIOS) {
    document.addEventListener("visibilitychange", () => {
        if (document.visibilityState === "visible") {
            window.location.reload();
        }
    });
}

document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible" && typeof clearBadge === 'function') {
        clearBadge();
    }
});

if (("standalone" in window.navigator) && window.navigator.standalone) {
    document.addEventListener("click", function(e) {
        let element = e.target;
        while (element && element.nodeName !== "A") {
            element = element.parentNode;
        }
        if (element && element.href) {
            if (element.href.indexOf(location.hostname) !== -1) {
                e.preventDefault();
                window.location.href = element.href;
            }
        }
    }, false);
}

// ==========================================
// PURGE DU CACHE IOS & SERVICE WORKER
// ==========================================
function forcePurgeCache() {
    if (!confirm("⚠️ Réinitialiser le cache S.H.A. et recharger la page ?")) return;

    // 1. Désenregistrement des Service Workers
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistrations().then(registrations => {
            for (let registration of registrations) {
                registration.unregister();
            }
        });
    }

    // 2. Vidage des API Cache Storage (Cache API WebKit)
    if ('caches' in window) {
        caches.keys().then(names => {
            for (let name of names) {
                caches.delete(name);
            }
        });
    }

    // 3. Forcer le rechargement depuis le serveur
    setTimeout(() => {
        window.location.reload(true);
    }, 400);
}

// ==========================================
// AMORÇAGE
// ==========================================
document.addEventListener("DOMContentLoaded", initDeviceToggles);
document.addEventListener("DOMContentLoaded", startAutoRefresh);
document.addEventListener("DOMContentLoaded", initMenu);
document.addEventListener("DOMContentLoaded", initEmbers);