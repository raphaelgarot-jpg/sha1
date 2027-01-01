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
        $card_class = !empty($data['wide_display']) ? "card card-wide" : "card";
        $badge_class = $room_active_count ? "badge badge-ember" : "badge badge-ember badge-none";
        // Mêmes textes que updateRoomBadge() dans functions.js
        $badge_text = $room_active_count ? '🔥 ' . $room_active_count . ($room_active_count > 1 ? ' actifs' : ' actif') : 'Inactif';

        $rendered_cards_html .= '<section class="' . $card_class . '">';
        $rendered_cards_html .= '  <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>' . ($data['icon'] ?? '🏠') . '</span></span><h2>' . $name . '</h2><span class="' . $badge_class . '">' . $badge_text . '</span></div>';
        $rendered_cards_html .= '  <ul class="device-list">';

        foreach ($dev_list as $d) {
            $is_on = ($d['state'] === 'ON');
            $label = htmlspecialchars($d['label'], ENT_QUOTES);
            $row_class = $d['offline'] ? "device offline" : ($is_on ? "device on" : "device");

            $rendered_cards_html .= '      <li class="' . $row_class . '">';
            $rendered_cards_html .= '          <span class="device-icon" aria-hidden="true">' . $d['icon'] . '</span><span class="device-name">' . $label . '</span>';

            if ($d['offline']) {
                $rendered_cards_html .= '      <span class="offline-tag">Hors ligne</span>';
            } elseif ($d['dimmable']) {
                // Toujours présent : le CSS ne le montre que si l'appareil est allumé
                $rendered_cards_html .= '      <span class="dimmer">';
                $rendered_cards_html .= '          <input type="range" min="0" max="100" value="' . $d['dimmer'] . '" class="dimmer-range" aria-label="Intensité ' . $label . '" oninput="this.nextElementSibling.innerText = this.value + \'%\'" onchange="sendOBKDimmer(\'' . $d['ip'] . '\', \'dimmer\', this.value)">';
                $rendered_cards_html .= '          <span class="dimmer-percent">' . $d['dimmer'] . '%</span>';
                $rendered_cards_html .= '      </span>';
            }

            $rendered_cards_html .= '          <button type="button" class="switch" role="switch" aria-checked="' . ($is_on ? 'true' : 'false') . '" aria-label="' . $label . '"' . ($d['offline'] ? ' disabled' : '') . ' data-type="' . $d['type'] . '" data-ip="' . $d['ip'] . '" data-relay="' . $d['relay'] . '" data-mqtt="' . $d['mqtt_name'] . '" data-state="' . $d['state'] . '" data-label="' . $label . '"></button>';
            $rendered_cards_html .= '      </li>';
        }
        $rendered_cards_html .= '  </ul></section>';
    }
}

// Statut du mode Gaming. La Fire TV n'est pas prise en compte : son état n'est pas lisible sans adb.
$is_on = fn($label) => ($device_states[$label] ?? 'OFF') === 'ON';
$gaming_devices = ['PC Raf', 'PC Écrans', 'Lumière gaming Raf'];
$gaming_on = count(array_filter($gaming_devices, $is_on));
// [texte affiché, valeur de aria-pressed dont dépend la couleur]
if ($gaming_on === 0) {
    $gaming_status = ['🌑 INACTIF', 'false'];
} elseif ($gaming_on === count($gaming_devices) && !$is_on('Lumière bureau Raf')) {
    $gaming_status = ['🔥 ACTIF', 'true'];
} else {
    $gaming_status = ['🌗 PARTIEL', 'mixed'];
}
// Même repère que SCENARIOS.gaming.marker dans functions.js : décide de l'effet du clic
$gaming_hint = $is_on('Lumière gaming Raf') ? 'Cliquer pour arrêter' : 'Cliquer pour démarrer';
?>
<div class="ember">
    <div class="action-grid">
        <button type="button" class="action-card" id="scenario-gaming" onclick="runScenario('gaming')" aria-pressed="<?= $gaming_status[1] ?>">
            <b>🎮 Gaming</b> <span class="action-mode"><?= $gaming_status[0] ?></span>
            <small><?= $gaming_hint ?></small>
        </button>
        <button type="button" class="action-card">
            <b>⚙️ Option 2</b>
            <small>Action groupée 2</small>
        </button>
        <button type="button" class="action-card">
            <b>💡 Option 3</b>
            <small>Action groupée 3</small>
        </button>
    </div>

    <div class="card-grid">
        <?= $rendered_cards_html ?>
    </div>
</div>

<?php include("footer.php"); ?>