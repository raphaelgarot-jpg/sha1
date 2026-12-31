<?php
include("header.php");

// 1. Chargement de la configuration
$rooms = parse_ini_file('config/home_structure.conf', true);
$sys = $rooms['System'];
$defaults = $rooms['Defaults'] ?? [];

// 2. LECTURE DU CACHE RAM (Ultra-rapide avec détection d'erreur)
$cache_file = '/var/www/html/sha/data/sha_live.json';
$tas_cache = [];

if (!file_exists($cache_file) || filesize($cache_file) === 0) {
    die("<div class='container'><div class='room-card critical-box'>
            <h3>⚠️ Erreur critique : cache A.S.H.E.S. hors ligne</h3>
            <p>Le fichier de cache est vide ou introuvable. Le conteneur <code>sha-worker</code> est probablement arrêté.</p>
         </div></div>");
}

$json_content = @file_get_contents($cache_file);
$live_data = json_decode($json_content, true);

if (!is_array($live_data) || !isset($live_data['devices']) || empty($live_data['devices'])) {
    die("<div class='container'><div class='room-card critical-box'>
            <h3>⚠️ Erreur : Données de cache MQTT invalides</h3>
            <p>Le fichier de cache existe mais ne contient encore aucune mesure d'appareil valide.</p>
         </div></div>");
}

$tas_cache = $live_data['devices'];


// --- RECHERCHE DES ÉTATS ÉLECTROMÉNAGERS ---
$machine_badges = ['192.168.0.54' => '', '192.168.0.49' => ''];
$monitor_files = [
    '192.168.0.54' => '/var/www/html/sha/data/sha_monitor_state_wm.json',
    '192.168.0.49' => '/var/www/html/sha/data/sha_monitor_state_gs.json'
];

foreach ($monitor_files as $ip => $file) {
    if (file_exists($file)) {
        $monitor_data = json_decode(@file_get_contents($file), true);
        if (is_array($monitor_data)) {
            $state = $monitor_data['state'] ?? 'IDLE';
            if ($state === 'RUNNING') {
                $machine_badges[$ip] = " <span class='badge badge-blue machine-badge'>🔄 EN COURS</span>";
            } elseif ($state === 'FINISHED') {
                $time_left = $monitor_data['time_left_display'] ?? 0;
                if ($time_left > 0) {
                    $countdown_str = sprintf("%02dm", ceil($time_left / 60));
                    $machine_badges[$ip] = " <span class='badge machine-badge machine-badge-done'>✨ TERMINÉ ({$countdown_str})</span>";
                }
            }
        }
    }
}


// 3. Lecture des compteurs principaux (Shelly 3EM / Pro 3EM)
$v_haus = $tas_cache[$sys['ip_verteiler_haus']]['power'] ?? 0;
$v_bbh  = $tas_cache[$sys['ip_verteiler_bbh']]['power'] ?? 0;

// 4. Solaire (Lecture directe depuis le cache global)
$solar_watt = $tas_cache[$sys['ip_solar_tasmota']]['power'] ?? 0;


// 💡 4.5 PASSE DE PRÉ-CALCUL : Extraction des puissances temps réel pour soustractions croisées
$p_pc_famille = 0;
$p_bildschirm_raf = 0;
$p_licht_kommode = 0;
$p_badezimmer = 0;
$p_moniteur_bureau = 0; // 💡 AJOUT : Stockage temporaire de la puissance du moniteur bureau

foreach ($rooms as $r_name => $r_data) {
    if (in_array($r_name, ['System', 'Defaults'])) continue;
    if (!empty($r_data['devices']) && is_array($r_data['devices'])) {
        foreach ($r_data['devices'] as $dev) {
            $parts = explode('|', $dev);
            if (count($parts) < 4) continue;
            list($type, $ip, $relay, $label) = $parts;

            // On extrait la puissance brute pour analyse
            $dev_power = 0;
            $dev_data = $tas_cache[$ip] ?? null;
            if ($dev_data !== null && abs(time() - ($dev_data['last_seen'] ?? 0)) < 600) {
                if (isset($dev_data['channel_states']) && isset($dev_data['channels'][$relay])) {
                    $dev_power = $dev_data['channels'][$relay];
                } else {
                    $dev_power = $dev_data['power'] ?? 0.0;
                }
            }

            // Capture dynamique pour la soustraction Famille
            if (strpos(mb_strtolower($label), 'pc famille') !== false) {
                $p_pc_famille = $dev_power;
            }
            // Capture dynamique pour la soustraction Raf
            if (strpos(mb_strtolower($label), 'écrans raf') !== false) {
                $p_bildschirm_raf = $dev_power;
            }
            // Capture dynamique pour la soustraction Kommode
            if (strpos(mb_strtolower($label), 'lumière commode') !== false) {
                $p_licht_kommode = $dev_power;
            }
            // Capture dynamique pour la soustraction BZ
            if (strpos(mb_strtolower($label), 'lumière sdb') !== false) {
                $p_badezimmer = $dev_power;
            }
            // 💡 AJOUT : Capture dynamique pour le moniteur bureau via son IP ou son Label
            if ($ip === '192.168.0.64' || strpos(mb_strtolower($label), 'moniteur bureau') !== false) {
                $p_moniteur_bureau = $dev_power;
            }
        }
    }
}


// 5. Initialisation pour le calcul global
$sum_rooms_consumption = 0;
$rendered_cards_html = "";

foreach ($rooms as $name => $data) {
    if (in_array($name, ['System', 'Defaults'])) continue;

    $dev_list = [];
    $room_total = 0;

    if (!empty($data['devices']) && is_array($data['devices'])) {
        foreach ($data['devices'] as $dev) {
            $parts = explode('|', $dev);
            if (count($parts) < 4) continue;
            list($type, $ip, $relay, $label) = $parts;

            if ($type == 'socket' || $type == 'light_p') {
                $dev_data = $tas_cache[$ip] ?? null;
                $p = 0;
                $is_offline = true;

                if ($dev_data !== null && abs(time() - ($dev_data['last_seen'] ?? 0)) < 600) {
                    $is_offline = false;

                    if (isset($dev_data['channel_states']) && isset($dev_data['channels'][$relay])) {
                        $p = $dev_data['channels'][$relay];
                    } else {
                        $p = $dev_data['power'] ?? 0.0;
                    }

                    // 💡 SOUSTRACTION 1 : Le PC Famille est déduit de l'armoire réseau
                    if (strpos(mb_strtolower($label), 'armoire réseau') !== false) {
                        $p = max(0, $p - $p_pc_famille);
                    }

                    // 💡 SOUSTRACTION 2 : Les Écrans Raf sont déduits du PC Raf
                    if (strpos(mb_strtolower($label), 'pc raf') !== false) {
                        $p = max(0, $p - $p_bildschirm_raf);
                    }

                    // 💡 SOUSTRACTION 3 : La Kommode est déduite du réseau EG
                    if (strpos(mb_strtolower($label), 'réseau rez-de-chaussée') !== false) {
                        $p = max(0, $p - $p_licht_kommode);
                    }

                     // 💡 SOUSTRACTION 4 : La Lumière SdB est déduite de la Salle de bain
                    if (strpos(mb_strtolower($label), 'salle de bain') !== false) {
                        $p = max(0, $p - $p_badezimmer);
                    }

                    // 💡 AJOUT - SOUSTRACTION 4 : Le Moniteur Bureau est déduit du PC Bureau
                    if (strpos(mb_strtolower($label), 'pc bureau') !== false) {
                        $p = max(0, $p - $p_moniteur_bureau);
                    }
                }

                if (!$is_offline) {
                    $room_total += $p;
                    $sum_rooms_consumption += $p;
                }

                $icon = $parts[4] ?? ($defaults[$type] ?? '🔌');

                $display_label = $label;
                if (array_key_exists($ip, $machine_badges)) {
                    $display_label .= $machine_badges[$ip];
                }
                if ($is_offline) {
                    $display_label .= " <small class='offline-note'>⚠️ Hors ligne</small>";
                }

                $dev_list[] = [
                    'label' => $display_label,
                    'power' => $p,
                    'icon' => $icon,
                    'offline' => $is_offline
                ];
            }
        }
    }

    if (empty($dev_list)) continue;

    $is_wide = !empty($data['wide_display']);
    $card_class = $is_wide ? "room-card strom-wide" : "room-card";
    $body_class = $is_wide ? "grid-2-columns" : "flex-column";

    $rendered_cards_html .= '<div class="' . $card_class . '">';
    $rendered_cards_html .= '  <div class="room-head">';
    $rendered_cards_html .= '      <div class="room-title"><span>' . ($data['icon'] ?? '🏠') . '</span> ' . strtoupper($name) . '</div>';
    $rendered_cards_html .= '      <span class="badge badge-blue">⚡ ' . round($room_total) . ' W</span>';
    $rendered_cards_html .= '  </div>';
    $rendered_cards_html .= '  <div class="room-body ' . $body_class . '">';

    foreach ($dev_list as $d) {
        $power_class = ($d['offline']) ? 'power-value offline' : 'power-value';
        $power_display = ($d['offline']) ? '---' : round($d['power']);

        $rendered_cards_html .= '      <div class="dev-row">';
        $rendered_cards_html .= '          <span class="dev-name"><span>' . $d['icon'] . '</span> ' . $d['label'] . '</span>';
        $rendered_cards_html .= '          <span class="' . $power_class . '">' . $power_display . ' <small>W</small></span>';
        $rendered_cards_html .= '      </div>';
    }

    $rendered_cards_html .= '  </div>';
    $rendered_cards_html .= '</div>';
}

// 6. Calculs Globaux
// $v_haus est négatif quand le surplus solaire part vers le réseau
$gesamt_conso = max(0, $v_haus + $solar_watt);
$einspeisung = max(0, -$v_haus);
$abdeckung = ($gesamt_conso > 0) ? min(round(($sum_rooms_consumption / $gesamt_conso) * 100), 100) : 0;
// Sans compteur principal, l'autarcie est inconnue (0 W passerait pour 100 %)
$haus_online = isset($tas_cache[$sys['ip_verteiler_haus']]);
$autarkie = !$haus_online ? null : (($v_haus > 0) ? min(round(($solar_watt / $gesamt_conso) * 100), 100) : (($solar_watt > 0) ? 100 : 0));
?>

<div class="container">

    <div class="room-card strom-total">
        <div class="room-title"><span>⚡</span> CONSOMMATION TOTALE</div>
        <div class="strom-total-value">
            <?= round($gesamt_conso) ?> <span>Watts</span>
        </div>

        <div class="strom-gauge-first">
            <div class="strom-gauge-head">
                <div class="strom-gauge-label">Couverture (somme des pièces)</div>
                <div class="strom-gauge-value text-green"><?= $abdeckung ?>%</div>
            </div>
            <div class="strom-gauge-bar">
                <div class="fill-green" style="width: <?= $abdeckung ?>%;"></div>
            </div>
        </div>

        <div>
            <div class="strom-gauge-head">
                <div class="strom-gauge-label">Autonomie (solaire)</div>
                <div class="strom-gauge-value text-solar"><?= $autarkie ?? '--' ?>%</div>
            </div>
            <div class="strom-gauge-bar">
                <div class="fill-solar" style="width: <?= $autarkie ?? 0 ?>%;"></div>
            </div>
        </div>
    </div>

    <div class="sha-counters-grid">
        <div class="room-card strom-counter">
            <div class="strom-counter-name">TABLEAU MAISON<?= $einspeisung > 0 ? ' · INJECTION' : '' ?></div>
            <div class="strom-counter-value <?= $einspeisung > 0 ? 'text-green' : 'text-accent' ?>"><?= round($v_haus) ?> W</div>
        </div>
        <div class="room-card strom-counter">
            <div class="strom-counter-name">SOLAIRE</div>
            <div class="strom-counter-value text-solar"><?= round($solar_watt) ?> W</div>
        </div>
        <div class="room-card strom-counter">
            <div class="strom-counter-name">TABLEAU CABANON</div>
            <div class="strom-counter-value text-green"><?= round($v_bbh) ?> W</div>
        </div>
    </div>

    <div class="sha-main-grid">
        <?= $rendered_cards_html ?>
    </div>
</div>

<?php include("footer.php"); ?>