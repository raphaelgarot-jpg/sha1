<?php
// Ordres traités AVANT header.php : la réponse doit être du JSON pur
ini_set('display_errors', 0);
require_once("core/functions.php");
handle_heating_action();

include("header.php");

// Cube 2 (radio 868 MHz des thermostats et contacts), climatisations Daikin et températures Netatmo
$cul = get_maxcube_live_data(__DIR__ . '/data/heiz_cul_out.json');
$cube = $cul['system'];
$cube_ok = ($cube['cul_status'] ?? '') === 'CONNECTED';
$daikin = json_decode((string)@file_get_contents(__DIR__ . '/data/daikin.json'), true) ?: [];
$room_temps = [];
foreach (json_decode((string)@file_get_contents(__DIR__ . '/data/weather.json'), true) ?: [] as $sensor) {
    if (isset($sensor['name'], $sensor['temp'])) $room_temps[mb_strtolower(get_sensor_room(trim($sensor['name'])))] = round((float)$sensor['temp'], 1);
}

$valve_modes = ['AUTO' => 'Auto', 'MANUAL' => 'Manuel', 'VACATION' => 'Vacances', 'BOOST' => 'Boost'];
$klima_modes = ['heating' => 'Chauffage', 'cooling' => 'Clim', 'auto' => 'Auto', 'dry' => 'Déshum.', 'fanOnly' => 'Ventil.'];

$degrees = fn($value) => is_numeric($value) ? number_format($value, 1) . '<span>°</span>' : '--';
/** Choix de la consigne, par demi-degré */
$setpoint_select = function($current, $min, $max, $disabled, $label) {
    $html = '<select class="field setpoint" aria-label="Consigne ' . htmlspecialchars($label, ENT_QUOTES) . '"' . ($disabled ? ' disabled' : '') . '>';
    if ($current === null) $html .= '<option>--</option>';
    for ($t = $min; $t <= $max; $t += 0.5) {
        $value = number_format($t, 1, '.', '');
        $html .= "<option value=\"$value\"" . ($current !== null && abs($t - $current) < 0.1 ? ' selected' : '') . ">$value °C</option>";
    }
    return $html . '</select>';
};
/** Un thermostat ou un contact muet depuis plus d'un jour : son dernier état ne dit plus rien */
$silence = function($live) {
    if (empty($live['last_seen'])) return 'Aucun message reçu';
    return time() - $live['last_seen'] > 86400 ? 'Muet depuis ' . format_age($live['last_seen']) : null;
};
?>

<div class="ember">

    <section class="card cube-card">
        <div class="card-head">
            <span class="icon-tile" aria-hidden="true"><span>♨️</span></span><h2>Cube 2</h2>
            <button type="button" class="device-btn" onclick="triggerScan()"<?= $cube_ok ? '' : ' disabled' ?>>Scan complet</button>
        </div>
        <div class="cube-body">
            <span class="chip<?= $cube_ok ? '' : ' chip-warn' ?>"><?= $cube_ok ? 'Connecté' : 'Injoignable' ?></span>
            <span class="chip">Quota radio : <?= $cube_ok ? (int)$cube['duty_val'] . ' %' : '--' ?></span>
            <span class="chip" title="<?= htmlspecialchars($cube['firmware']) ?>">Modem : <?= htmlspecialchars(preg_match('/V [\d.]+ [\w-]+/', $cube['firmware'], $m) ? $m[0] : $cube['firmware']) ?></span>
            <?php if ($cube_ok && !empty($cube['updated_at'])): ?><span class="chip">Mis à jour le <?= date('d/m à H:i', $cube['updated_at']) ?></span><?php endif; ?>
        </div>
        <?php if (!$cube_ok): ?>
            <div class="entry-alert cube-alert">⚠️ Les thermostats et les fenêtres ne sont plus suivis, leur dernier état connu est affiché. Les ordres de chauffage sont bloqués jusqu'au retour du Cube.</div>
        <?php endif; ?>
    </section>

    <div class="card-grid climate-grid">
        <?php foreach (get_climate_rooms($rooms) as $name => $room): ?>
        <section class="card">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $room['icon'] ?></span></span><h2><?= htmlspecialchars($name) ?></h2></div>
            <?php // Chaque partie a sa rangée, commune aux cartes voisines : thermostats, climatisations et fenêtres restent alignés ?>
            <?php if ($room['valves']): ?>
            <div class="climate-valves">
                <?php foreach ($room['valves'] as $rf => $valve):
                    $live = $cul['devices'][$rf] ?? null;
                    $silent = $silence($live);
                    $window_open = !empty($live['win']);
                    $boost = !empty($live['boost']);
                    $locked = !$cube_ok || $window_open || $boost;
                    $soll = $live ? (float)($live['soll'] ?? 20) : null;
                    $status = match (true) {
                        $live === null        => 'En attente',
                        !empty($live['err'])  => 'Erreur',
                        $window_open          => 'Fenêtre ouverte',
                        $boost                => 'Boost',
                        default               => $valve_modes[$live['mode'] ?? 'AUTO'] ?? $live['mode']
                    };
                    $heating = $live && !$silent && (int)($live['valve_pos'] ?? 0) > 0;
                ?>
                <div class="device climate-row<?= $heating ? ' on' : '' ?>">
                    <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($valve['icon']) ?></span>
                    <span class="device-name"><?= htmlspecialchars($valve['label']) ?><?php if ($silent): ?><small><?= $silent ?></small><?php endif; ?></span>
                    <?php if (!empty($live['batt'])): ?><span class="chip chip-warn" role="img" aria-label="Pile faible" title="Pile faible">🪫</span><?php endif; ?>
                    <span class="chip<?= $live === null || !empty($live['err']) || $window_open || $boost ? ' chip-warn' : '' ?>"><?= htmlspecialchars($status) ?></span>
                </div>
                <div class="climate-panel">
                    <?php $old = $silent ? 'climate-old' : ''; // la mesure vient de Netatmo, pas du thermostat ?>
                    <div class="climate-values">
                        <div><small>Mesure</small><b><?= $degrees($room_temps[mb_strtolower($name)] ?? null) ?></b></div>
                        <div class="<?= $old ?>"><small>Ouverture</small><b><?= empty($live['last_seen']) ? '--' : htmlspecialchars($live['valve_pos'] ?? '--') ?></b></div>
                        <div class="climate-target <?= $old ?>"><small>Consigne</small><b><?= $degrees($soll) ?></b></div>
                    </div>
                    <div class="climate-controls">
                        <?= $setpoint_select($soll ?? 20.0, 5, 30, $locked, $valve['label'] . ' ' . $name) ?>
                        <button type="button" class="device-btn" onclick="setRoomTemperature('<?= $rf ?>', this)"<?= $locked ? ' disabled' : '' ?>>OK</button>
                        <button type="button" class="device-btn" onclick="triggerRoomBoost('<?= $rf ?>', this)"<?= $locked ? ' disabled' : '' ?>><?= $boost ? 'Boost actif' : 'Boost' ?></button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($room['klimas']): ?>
            <div class="climate-klimas">
                <?php foreach ($room['klimas'] as $klima):
                    $id = $klima['id'];
                    $unit = $daikin[$id] ?? [];
                    // Relevé toutes les 15 min (quota de l'API Daikin) : hors ligne après 2 relevés manqués
                    $online = !empty($unit['online']) && abs(time() - ($unit['last_seen'] ?? 0)) < 2400;
                    $state = strtoupper($unit['state'] ?? 'OFF');
                    $mode = $unit['mode'] ?? '';
                    $soll = isset($unit['soll']) ? (float)$unit['soll'] : null; // pas de consigne en déshumidification / ventilation
                    $error = $unit['error'] ?? (!empty($unit['fault']) ? "Défaut signalé par l'unité" : null);
                    $label = htmlspecialchars($klima['label'], ENT_QUOTES);
                ?>
                <div class="device climate-row<?= $online ? ($state === 'ON' ? ' on' : '') : ' offline' ?>">
                    <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($klima['icon']) ?></span>
                    <span class="device-name"><?= $label ?></span>
                    <?php if (!$online): ?><span class="offline-tag">Hors ligne</span><?php endif; ?>
                    <button type="button" class="switch" role="switch" aria-checked="<?= $state === 'ON' ? 'true' : 'false' ?>" aria-label="<?= $label ?> <?= htmlspecialchars($name, ENT_QUOTES) ?>" data-type="klima" data-ip="<?= $id ?>" data-relay="<?= htmlspecialchars($klima['relay'], ENT_QUOTES) ?>" data-state="<?= htmlspecialchars($state) ?>" data-label="<?= $label ?>"<?= $online ? '' : ' disabled' ?>></button>
                </div>
                <div class="climate-panel">
                    <?php if ($online && $error): ?><div class="entry-alert">⚠️ <?= htmlspecialchars($error) ?></div><?php endif; ?>
                    <div class="climate-values<?= $online ? '' : ' climate-old' ?>">
                        <div><small>Pièce</small><b><?= $degrees($unit['room_temp'] ?? null) ?></b></div>
                        <div class="climate-target"><small>Consigne</small><b><?= $degrees($soll) ?></b></div>
                    </div>
                    <div class="climate-controls">
                        <select class="field" aria-label="Mode <?= $label ?> <?= htmlspecialchars($name, ENT_QUOTES) ?>" onchange="setKlimaMode('klima_<?= $id ?>', this)"<?= $online ? '' : ' disabled' ?>>
                            <?php foreach ($unit['modes'] ?? [] as $m): ?>
                            <option value="<?= htmlspecialchars($m) ?>"<?= $m === $mode ? ' selected' : '' ?>><?= htmlspecialchars($klima_modes[$m] ?? $m) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= $setpoint_select($soll, (float)($unit['min'] ?? 16), (float)($unit['max'] ?? 30), !$online || $soll === null, $klima['label'] . ' ' . $name) ?>
                        <button type="button" class="device-btn" onclick="setRoomTemperature('klima_<?= $id ?>', this)"<?= $online && $soll !== null ? '' : ' disabled' ?>>OK</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($room['windows']): ?>
            <div class="climate-windows">
                <?php foreach ($room['windows'] as $rf => $window):
                    $live = $cul['devices'][$rf] ?? null;
                    $silent = $silence($live);
                ?>
                <div class="device climate-row">
                    <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($window['icon']) ?></span>
                    <span class="device-name"><?= htmlspecialchars($window['label']) ?><?php if ($silent): ?><small><?= $silent ?></small><?php endif; ?></span>
                    <?php if (!empty($live['batt'])): ?><span class="chip chip-warn" role="img" aria-label="Pile faible" title="Pile faible">🪫</span><?php endif; ?>
                    <span class="chip<?= !empty($live['is_open']) ? ' chip-warn' : '' ?>"><?= empty($live['last_seen']) ? '--' : (!empty($live['is_open']) ? 'Ouvert' : 'Fermé') ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>

</div>

<?php include("footer.php"); ?>
