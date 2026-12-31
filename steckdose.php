<?php
// Actions AJAX traitées AVANT header.php : la réponse doit être du JSON pur
ini_set('display_errors', 0);
require_once("core/functions.php");
handle_device_action();

include("header.php");

$rooms = parse_ini_file('config/home_structure.conf', true);
$defaults = $rooms['Defaults'] ?? [];
$live_data = get_sha_live_cache();
$tas_cache = $live_data['devices'] ?? [];
$rendered_cards_html = "";
$device_states = []; // Nom de l'appareil => ON/OFF, pour le statut des scénarios

if (is_array($rooms)) {
    foreach ($rooms as $name => $data) {
        if ($name == 'System' || $name == 'Defaults') continue;
        $dev_list = [];
        $room_active_count = 0;

        $all_raw_devices = array_merge($data['devices'] ?? [], $data['pcs'] ?? []);

        foreach ($all_raw_devices as $dev) {
            $parts = explode('|', $dev);
            if (count($parts) < 4) continue;
            list($type, $ip, $relay_or_mac, $label) = $parts;

            // Sécurité : On ignore l'appareil s'il est explicitement marqué sans relais
            if (isset($parts[5]) && trim($parts[5]) === 'no_relay') {
                continue;
            }

            // 💡 CORRECTION HISTORIQUE : Extraction sécurisée du nom MQTT si disponible
            $mqtt_name = (isset($parts[5]) && trim($parts[5]) !== 'no_relay' && trim($parts[5]) !== 'dimmable') ? trim($parts[5]) : "";

            if (in_array($type, ['socket', 'light', 'light_p', 'pc', 'android'])) {
                $dev_data = $tas_cache[$ip] ?? null;
                $is_offline = true;
                $current_state = "OFF";

                // Détection de l'option Dimmable
                $is_dimmable = false;
                foreach($parts as $part) {
                    if(trim(strtolower($part)) === 'dimmable') {
                        $is_dimmable = true;
                    }
                }

                if ($dev_data !== null) {
                    if ($type === 'pc' || $type === 'android') {
                        $is_offline = false;
                        $current_state = strtoupper($dev_data['state'] ?? "OFF");
                    } else {
                        if (abs(time() - ($dev_data['last_seen'] ?? 0)) < 600) {
                            $is_offline = false;

                            // Lecture de l'état réel du relais (même à 0 Watt)
                            if (isset($dev_data['channel_states'][$relay_or_mac])) {
                                $current_state = strtoupper($dev_data['channel_states'][$relay_or_mac]);
                            } else {
                                $current_state = ($dev_data['power'] ?? 0) > 1.0 ? "ON" : "OFF";
                            }
                        }
                    }
                }

                if (!$is_offline && $current_state === "ON") $room_active_count++;
                $device_states[$label] = $current_state;
                $icon = $parts[4] ?? ($defaults[$type === 'light_p' ? 'light' : $type] ?? '💡');

                // 🟩 [A.S.H.E.S. MOD] COUPLAGE PERSISTANT DU DIMMER
                // On cherche d'abord 'dimmer' (valeur réelle, Python MQTT), puis 'brightness' (sauvegarde PHP locale), fallback à 100
                if (isset($dev_data['dimmer'])) {
                    $current_dimmer = intval($dev_data['dimmer']);
                } elseif (isset($dev_data['brightness'])) {
                    $current_dimmer = intval($dev_data['brightness']);
                } else {
                    $current_dimmer = 100;
                }

                $dev_list[] = [
                    'type' => $type, 'label' => $label, 'ip' => $ip, 'relay' => $relay_or_mac,
                    'icon' => $icon, 'state' => $current_state, 'offline' => $is_offline,
                    'dimmable' => $is_dimmable, 'dimmer' => $current_dimmer,
                    'mqtt_name' => $mqtt_name
                ];
            }
        }

        if (empty($dev_list)) continue;
        $is_wide = !empty($data['wide_display']);
        $card_class = $is_wide ? "room-card room-card-wide" : "room-card";
        $body_class = $is_wide ? "room-body grid-2-columns" : "room-body flex-column";

        $rendered_cards_html .= '<div class="' . $card_class . '">';
        $rendered_cards_html .= '  <div class="room-head"><div class="room-title"><span>' . ($data['icon'] ?? '🏠') . '</span> ' . strtoupper($name) . '</div><span class="badge badge-blue">🔌 ' . $room_active_count . ($room_active_count > 1 ? ' actifs' : ' actif') . '</span></div>';
        $rendered_cards_html .= '  <div class="' . $body_class . '">';

        foreach ($dev_list as $d) {
            $is_on = ($d['state'] === 'ON');
            $row_class = $d['offline'] ? "dev-row offline" : ($is_on ? "dev-row state-on" : "dev-row state-off");

            $rendered_cards_html .= '      <div class="' . $row_class . '">';
            $rendered_cards_html .= '          <span class="dev-name"><span>' . $d['icon'] . ' ' . $d['label'] . '</span>';

            $rendered_cards_html .= '          <span class="status-container">';
            $rendered_cards_html .= '              <span class="status-text ' . ($d['offline'] ? 'offline' : ($is_on ? 'on' : 'off')) . '">' . ($d['offline'] ? '⚠️ Hors ligne' : ($is_on ? '🟢 ON' : '⚫ OFF')) . '</span>';

            // Rendu de la tirette en ligne directe sans fioritures (si ON)
            if ($is_on && $d['dimmable']) {
                $rendered_cards_html .= '          <span class="direct-dimmer-block">';
                $rendered_cards_html .= '              <input type="range" min="0" max="100" value="' . $d['dimmer'] . '" class="dimmer-range" oninput="this.nextElementSibling.innerText = this.value + \'%\'" onchange="sendOBKDimmer(\'' . $d['ip'] . '\', \'dimmer\', this.value)">';
                $rendered_cards_html .= '              <span class="dimmer-percent">' . $d['dimmer'] . '%</span>';
                $rendered_cards_html .= '          </span>';
            }

            $rendered_cards_html .= '          </span></span>';
            $rendered_cards_html .= '          <button class="toggle-btn ' . ($is_on ? 'btn-on' : 'btn-off') . '" data-type="' . $d['type'] . '" data-ip="' . $d['ip'] . '" data-relay="' . $d['relay'] . '" data-mqtt="' . $d['mqtt_name'] . '" data-dimmable="' . ($d['dimmable'] ? '1' : '0') . '" data-state="' . $d['state'] . '" data-label="' . htmlspecialchars($d['label'], ENT_QUOTES) . '">' . ($is_on ? 'OFF' : 'ON') . '</button>';
            $rendered_cards_html .= '      </div>';
        }
        $rendered_cards_html .= '  </div></div>';
    }
}

// Statut du mode Gaming. La Fire TV n'est pas prise en compte : son état n'est pas lisible sans adb.
$is_on = fn($label) => ($device_states[$label] ?? 'OFF') === 'ON';
$gaming_devices = ['PC Raf', 'PC Écrans', 'Lumière gaming Raf'];
$gaming_on = count(array_filter($gaming_devices, $is_on));
if ($gaming_on === 0) {
    $gaming_status = ['⚫ INACTIF', '#8e7d7b'];
} elseif ($gaming_on === count($gaming_devices) && !$is_on('Lumière bureau Raf')) {
    $gaming_status = ['🟢 ACTIF', 'var(--green)'];
} else {
    $gaming_status = ['🟡 PARTIEL', 'var(--yellow)'];
}
// Même repère que SCENARIOS.gaming.marker dans functions.js : décide de l'effet du clic
$gaming_hint = $is_on('Lumière gaming Raf') ? 'Cliquer pour arrêter' : 'Cliquer pour démarrer';
?>
<div class="container">
    <div class="macro-grid">
        <div class="macro-card" id="scenario-gaming" onclick="runScenario('gaming')" style="border-top-color: <?= $gaming_status[1] ?>;">
            <div class="macro-title">🎮 GAMING <span style="color: <?= $gaming_status[1] ?>;"><?= $gaming_status[0] ?></span></div>
            <div class="macro-desc"><?= $gaming_hint ?></div>
        </div>
        <div class="macro-card">
            <div class="macro-title">⚙️ OPTION 2</div>
            <div class="macro-desc">Action groupée 2</div>
        </div>
        <div class="macro-card">
            <div class="macro-title">💡 OPTION 3</div>
            <div class="macro-desc">Action groupée 3</div>
        </div>
    </div>

    <div id="main-grid" class="sha-main-grid">
        <?= $rendered_cards_html ?>
    </div>
</div>

<?php include("footer.php"); ?>