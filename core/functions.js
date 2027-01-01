/**
 * A.S.H.E.S. 2026 - Fonctions JavaScript Core
 */

// ==========================================
// AUTO-REFRESH INVISIBLE (AJAX)
// ==========================================
// .loading : ordre en cours d'envoi (volets, chauffage), le refresh effacerait son affichage
let setpointEditUntil = 0; // consigne de chauffage en cours de choix (heiz.php)
const isPageBusy = () => Date.now() < setpointEditUntil || document.querySelector('.task-dialog[open], .container .loading');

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
                showHomeState();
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

// L'accueil montre le même appareil deux fois (par pièce et par fonction) : toutes ses lignes suivent
function setDeviceState(btn, state) {
    document.querySelectorAll('.switch[data-state]').forEach(b => {
        if (deviceKey(b) === deviceKey(btn)) updateDeviceUI(b, b.closest('.device'), state);
    });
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
        var btn = event.target.closest('.switch');
        
        // Stoppe l'exécution si ce n'est pas un contrôleur d'appareil
        if (!btn || !btn.hasAttribute('data-state')) return;

        var ip = btn.getAttribute('data-ip');
        var relay = btn.getAttribute('data-relay');
        var currentState = btn.getAttribute('data-state');
        var label = btn.getAttribute('data-label');
        var type = btn.getAttribute('data-type') || 'socket'; 
        var mqtt_name = btn.getAttribute('data-mqtt') || '';  

        var nextAction = (currentState === 'ON') ? 'OFF' : 'ON';

        if (nextAction === 'OFF') {
            var confirmCut = confirm("⚠️ Sécurité A.S.H.E.S. : veux-tu vraiment ÉTEINDRE « " + label + " » ?");
            if (!confirmCut) return;
        }

        expectDeviceState(btn, nextAction);
        setDeviceState(btn, nextAction);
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
            btn.disabled = false;

            var data;
            try {
                data = JSON.parse(text);
            } catch(e) {
                data = { success: false, message: "Ungültige Serverantwort." };
            }

            if (data.success) {
                setDeviceState(btn, data.new_state || nextAction);
            } else {
                expectedStates.delete(deviceKey(btn));
                setDeviceState(btn, currentState);
                alert("❌ Échec : " + (data.message || "Erreur de communication."));
            }
        })
        .catch(error => {
            btn.disabled = false;
            // Résultat inconnu : on revient à l'état d'avant le clic, le refresh de 10s fera foi
            expectedStates.delete(deviceKey(btn));
            setDeviceState(btn, currentState);
            alert("❌ Échec : " + error.message);
        });
    });
}

// ==========================================
// SCÉNARIOS (BOUTONS GROUPÉS DE STECKDOSEN)
// ==========================================
// Les noms doivent correspondre aux labels de home_structure.conf ; wait est en secondes.
// marker : appareil dont l'état indique si le scénario est actif (repris dans render_gaming_button())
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
                setDeviceState(current, step.action);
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

// Interrupteur .switch dans une ligne .device (steckdose.php, climatisations de heiz.php)
function updateDeviceUI(btn, devRow, state) {
    if (devRow.classList.contains('offline')) return; // état inconnu : le refresh fera foi
    const isOn = state === 'ON';
    btn.setAttribute('data-state', isOn ? 'ON' : 'OFF');
    btn.setAttribute('aria-checked', isOn);
    devRow.classList.toggle('wait', expectedStates.has(deviceKey(btn)));
    devRow.classList.toggle('on', isOn);
    updateRoomBadge(devRow.closest('.card'));
}

// Mêmes textes que render_active_badge()
function updateRoomBadge(card) {
    const count = card.querySelectorAll('.device.on').length;
    const badge = card.querySelector('.badge-active');
    if (!badge) return; // heiz.php, cartes des pièces de l'accueil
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
    overlay.className = 'scan-overlay ember';
    overlay.innerHTML = '<span class="phoenix" aria-hidden="true"></span><b>Scan complet du Cube…</b>';
    document.body.appendChild(overlay);
    setTimeout(() => { window.location.href = "heiz.php?scan=1"; }, 150);
}

// Consigne choisie mais pas encore envoyée : le refresh la remplacerait par l'ancienne
['focusin', 'change'].forEach(type => document.addEventListener(type, e => {
    if (e.target.matches('.setpoint')) setpointEditUntil = Date.now() + 30000;
}));

// Dépose un ordre (temp, mode) ; true si le serveur l'a accepté
async function sendClimateOrder(control, fct, id, value) {
    control.disabled = true;
    control.classList.add('loading');
    try {
        const response = await fetch(`heiz.php?ajax_cmd=1&fct=${fct}&id=${id}&temp=${encodeURIComponent(value)}`);
        const data = await response.json();
        if (!data.success) throw new Error(data.message || "Erreur de communication.");
        return true;
    } catch (err) {
        alert("❌ Ordre non transmis : " + err.message);
        return false;
    } finally {
        control.disabled = false;
        control.classList.remove('loading');
    }
}

async function setRoomTemperature(id, btn) {
    const ok = await sendClimateOrder(btn, 'temp', id, btn.parentElement.querySelector('.setpoint').value);
    if (!ok) return;
    setpointEditUntil = 0;
    btn.textContent = '✓';
    setTimeout(() => { btn.textContent = 'OK'; }, 1500);
}

function setKlimaMode(id, select) {
    sendClimateOrder(select, 'mode', id, select.value);
}

async function triggerRoomBoost(id, btn) {
    if (await sendClimateOrder(btn, 'mode', id, 'BOOST')) btn.textContent = 'Boost ✓';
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

// Ouvre le formulaire ; values : nom du champ => valeur
function openTaskForm(title, values) {
    const form = document.getElementById('taskForm');
    form.reset();
    for (const [name, value] of Object.entries(values)) form.elements[name].value = value;
    document.getElementById('modalTitle').textContent = title;
    document.getElementById('taskModal').showModal();
}

const taskRoom = btn => btn.closest('[data-room]').dataset.room;

function promptNewTask(btn) {
    const room = taskRoom(btn);
    openTaskForm('Nouvelle tâche : ' + room, { action: 'add', room, id: '', last_done: formatToDatetimeLocal(Math.floor(Date.now() / 1000)) });
}

function editTask(btn) {
    const room = taskRoom(btn), task = btn.closest('.task').dataset;
    openTaskForm('Modifier : ' + room, {
        action: 'edit', room, id: task.id, label: task.label, effort: task.effort,
        freq_value: task.freq, freq_unit: task.unit, comment: task.comment, last_done: formatToDatetimeLocal(task.lastDone)
    });
}

// Envoie une modification ; true si elle est enregistrée
async function postTask(body, btn) {
    btn.disabled = true; // un double clic créerait la tâche deux fois
    try {
        const response = await fetch('task.php', { method: 'POST', body });
        if (!response.ok) throw new Error("Erreur HTTP " + response.status);
        const data = await response.json().catch(() => { throw new Error("Réponse illisible du serveur."); });
        if (!data.success) throw new Error(data.message || "Erreur inconnue.");
        return true;
    } catch (err) {
        alert('❌ Non enregistré : ' + err.message);
        return false;
    } finally {
        btn.disabled = false;
    }
}

async function submitTaskForm(event) {
    event.preventDefault();
    const form = event.target;
    if (!await postTask(new FormData(form), event.submitter || form.querySelector('[type=submit]'))) return;
    form.closest('dialog').close();
    refreshContainer();
}

async function postTaskAction(action, btn) {
    const body = new FormData();
    body.append('action', action);
    body.append('room', taskRoom(btn));
    body.append('id', btn.closest('.task').dataset.id);
    if (await postTask(body, btn)) refreshContainer();
}

function doneTask(btn) {
    postTaskAction('done', btn);
}

function deleteTask(btn) {
    if (confirm(`Supprimer la tâche « ${btn.closest('.task').dataset.label} » ?`)) postTaskAction('delete', btn);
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

// Nom proposé à l'abonnement, d'après le navigateur
function guessDeviceName() {
    const ua = navigator.userAgent;
    return ['iPhone', 'iPad', 'Android', 'Windows', 'Mac', 'Linux'].find(name => ua.includes(name)) || '';
}

async function subscribeUser() {
    const PUBLIC_VAPID_KEY = 'BHcrWpFdWmmKDpda9RjhkoMwKQUuF1cAKjgYmJM1QDWvAdPNs9FkhW99xvIMXsIK7xGGAac_l5yHkmiD2bAXaKg';
    try {
        const registration = await navigator.serviceWorker.ready;
        const subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(PUBLIC_VAPID_KEY)
        });
        // Le nom permet de reconnaître l'appareil dans le journal ; Annuler garde celui déjà enregistré
        const name = prompt('Nom de cet appareil (affiché dans le journal des notifications) :', localStorage.getItem('deviceName') || guessDeviceName());
        if (name) localStorage.setItem('deviceName', name);
        const response = await fetch('scripts/save_sub.php', {
            method: 'POST',
            body: JSON.stringify({ ...subscription.toJSON(), name }),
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
// ACCUEIL : RANGEMENT ET CARTES REPLIABLES
// ==========================================
// Choix mémorisés sur chaque appareil. Le rangement est posé sur <html> dès maintenant, avant
// l'affichage, et survit aux refresh ; les cartes ne se replient que sur téléphone (voir le CSS).
const HOME_VIEW_KEY = 'ashes-rangement', HOME_OPEN_KEY = 'ashes-pieces-ouvertes';
document.documentElement.dataset.view = localStorage.getItem(HOME_VIEW_KEY) === 'fonction' ? 'fonction' : 'piece';

function getOpenCards() {
    try { return new Set(JSON.parse(localStorage.getItem(HOME_OPEN_KEY)) || []); } catch { return new Set(); }
}

// Au chargement et après chaque refresh
function showHomeState() {
    const open = getOpenCards(), view = document.documentElement.dataset.view;
    document.querySelectorAll('.room-toggle').forEach(b => b.setAttribute('aria-expanded', open.has(b.textContent)));
    document.querySelectorAll('.view-switch button').forEach(b => b.setAttribute('aria-pressed', b.dataset.view === view));
}

function initHome() {
    showHomeState();
    document.addEventListener('click', e => {
        const toggle = e.target.closest('.room-toggle'), choice = e.target.closest('.view-switch button');
        if (toggle) {
            const open = getOpenCards(), name = toggle.textContent;
            open.has(name) ? open.delete(name) : open.add(name);
            localStorage.setItem(HOME_OPEN_KEY, JSON.stringify([...open]));
        } else if (choice) {
            document.documentElement.dataset.view = choice.dataset.view;
            localStorage.setItem(HOME_VIEW_KEY, choice.dataset.view);
        } else return;
        showHomeState();
    });
}

// ==========================================
// AMORÇAGE
// ==========================================
document.addEventListener("DOMContentLoaded", initDeviceToggles);
document.addEventListener("DOMContentLoaded", startAutoRefresh);
document.addEventListener("DOMContentLoaded", initMenu);
document.addEventListener("DOMContentLoaded", initEmbers);
document.addEventListener("DOMContentLoaded", initHome);
