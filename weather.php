<?php
include("header.php");

// --- 1. LECTURE DES COORDONNÉES DEPUIS CONFIG/APP.CONF ---
$app_conf_path = __DIR__ . '/config/app.conf';
$lat = null;
$lon = null;

if (file_exists($app_conf_path)) {
    $app_config = parse_ini_file($app_conf_path, true);
    if (isset($app_config['location'])) {
        if (!empty($app_config['location']['lat'])) {
            $lat = trim($app_config['location']['lat'], '"\' ');
        }
        if (!empty($app_config['location']['lon'])) {
            $lon = trim($app_config['location']['lon'], '"\' ');
        }
    }
}

// Fallback de sécurité (Hamburg)
$lat = $lat ?? 53.5500;
$lon = $lon ?? 10.0000;

// --- 2. GESTION DU CACHE FILE LOCALE (OPEN-METEO 15 MIN) ---
$cache_file = __DIR__ . '/data/openmeteo_cache.json';
$cache_ttl  = 900; // 15 minutes
$cloud_raw  = false;

if (!file_exists($cache_file) || (time() - filemtime($cache_file)) > $cache_ttl) {
    $open_meteo_url = "https://api.open-meteo.com/v1/forecast?latitude={$lat}&longitude={$lon}&current_weather=true&hourly=temperature_2m,relative_humidity_2m,weathercode&timezone=Europe%2FBerlin&forecast_days=2";
    $ctx = stream_context_create(['http' => ['timeout' => 3]]);
    $fetched_data = @file_get_contents($open_meteo_url, false, $ctx);
    
    if ($fetched_data) {
        $cloud_raw = $fetched_data;
        @file_put_contents($cache_file, $fetched_data);
    }
}

if (!$cloud_raw && file_exists($cache_file)) {
    $cloud_raw = @file_get_contents($cache_file);
}

$api_data = $cloud_raw ? json_decode($cloud_raw, true) : [];

$cloud_temp = isset($api_data['current_weather']['temperature']) ? number_format($api_data['current_weather']['temperature'], 1, '.', '') : '--';
$cloud_wind = isset($api_data['current_weather']['windspeed']) ? round($api_data['current_weather']['windspeed'], 1) : '--';
$cloud_code = $api_data['current_weather']['weathercode'] ?? null;

$current_hour = (int)date('H');
$cloud_hum    = isset($api_data['hourly']['relative_humidity_2m'][$current_hour]) ? $api_data['hourly']['relative_humidity_2m'][$current_hour] : '--';

if (!function_exists('get_wmo_weather_info')) {
    function get_wmo_weather_info($code) {
        if ($code === null) return ['label' => 'N/A', 'icon' => '☁️'];
        $code = (int)$code;
        switch ($code) {
            case 0: return ['label' => 'Dégagé', 'icon' => '☀️'];
            case 1: case 2: case 3: return ['label' => 'Nuageux', 'icon' => '🌤️'];
            case 45: case 48: return ['label' => 'Brouillard', 'icon' => '🌫️'];
            case 51: case 53: case 55:
            case 61: case 63: case 65:
            case 80: case 81: case 82: return ['label' => 'Pluie', 'icon' => '🌧️'];
            case 71: case 73: case 75:
            case 85: case 86: return ['label' => 'Neige', 'icon' => '❄️'];
            case 95: case 96: case 99: return ['label' => 'Orage', 'icon' => '⛈️'];
            default: return ['label' => 'Météo', 'icon' => '☁️'];
        }
    }
}

$wmo_info = get_wmo_weather_info($cloud_code);

// --- 3. RÉCUPÉRATION DES DONNÉES LOCALES (NETATMO) ---
$weather_file = __DIR__ . '/data/weather.json';
$weather_json = file_exists($weather_file) ? json_decode(@file_get_contents($weather_file), true) : [];
$all_sensors = [];

if (is_array($weather_json)) {
    foreach ($weather_json as $mod) {
        $raw_name = $mod['name'] ?? '';
        if ($raw_name === 'Regenwasser') continue;

        $name = $raw_name;
        if ($name === "Station (Innen)") $name = "Esszimmer";
        if ($name === "Keller") $name = "Arbeitszimmer";
        if ($name === "WG") $name = "Wintergarten";

        $mod['display_name'] = $name;
        $mod['sensor_label'] = 'Netatmo';
        if (isset($mod['temp']) && is_numeric($mod['temp'])) {
            $mod['temp'] = (float)$mod['temp'];
        }
        $all_sensors[] = $mod;
    }
}

// --- 4. INTÉGRATION DU CAPTEUR TASMOTA BADEZIMMER (192.168.0.67) ---
$live_cache_file = __DIR__ . '/data/sha_live.json';
$live_devices = [];
if (file_exists($live_cache_file)) {
    $live_data = json_decode(@file_get_contents($live_cache_file), true);
    $live_devices = $live_data['devices'] ?? [];
}

$bz_ip = "192.168.0.67";
$bz_temp = $live_devices[$bz_ip]['temperature'] ?? null;
$bz_hum  = $live_devices[$bz_ip]['humidity'] ?? null;
$bz_dew  = $live_devices[$bz_ip]['dew_point'] ?? null;

if ($bz_temp === null || $bz_temp == 154) {
    $ctx = stream_context_create(['http' => ['timeout' => 1]]);
    $tasmota_raw = @file_get_contents("http://{$bz_ip}/cm?cmnd=Status%2010", false, $ctx);
    if ($tasmota_raw) {
        $tasmota_data = json_decode($tasmota_raw, true);
        $sns = $tasmota_data['StatusSNS']['SI7021'] ?? ($tasmota_data['SI7021'] ?? null);
        if ($sns) {
            $bz_temp = $sns['Temperature'] ?? null;
            $bz_hum  = $sns['Humidity'] ?? null;
            $bz_dew  = $sns['DewPoint'] ?? null;
        }
    }
}

if ($bz_temp !== null && $bz_temp != 154) {
    $all_sensors[] = [
        'name'         => 'Badezimmer_Tasmota',
        'display_name' => 'Badezimmer',
        'sensor_label' => 'Tasmota',
        'type'         => 'Indoor',
        'temp'         => is_numeric($bz_temp) ? (float)$bz_temp : null,
        'hum'          => $bz_hum ?? '--',
        'dew'          => $bz_dew,
        'battery'      => null // Alimenté par câble
    ];
}

// --- 5. INTÉGRATION DES CAPTEURS GOVEE BLE DEPUIS LA RAM ---
if (!empty($live_devices)) {
    foreach ($live_devices as $mac => $dev_info) {
        $mqtt_name = $dev_info['mqtt_name'] ?? '';
        if (stripos($mqtt_name, 'govee_') === 0) {
            $raw_room = ucfirst(str_replace('_', ' ', substr($mqtt_name, 6)));
            $g_temp = $dev_info['temperature'] ?? null;
            $all_sensors[] = [
                'name'         => $mqtt_name,
                'display_name' => $raw_room,
                'sensor_label' => $raw_room,
                'type'         => 'Indoor',
                'temp'         => ($g_temp !== null && is_numeric($g_temp)) ? (float)$g_temp : null,
                'hum'          => $dev_info['humidity'] ?? '--',
                'battery'      => isset($dev_info['battery']) ? (int)$dev_info['battery'] : null,
            ];
        }
    }
}

// --- 6. REGROUPEMENT PAR PIÈCE & MAPPING DES SOUS-CAPTEURS ---
// Permet d'associer plusieurs sondes (ex: Bureau Top/Mid/Bas) à une même pièce
$room_mapping = [
    'bureau top' => ['room' => 'Arbeitszimmer', 'label' => 'Top'],
    'bureau mid' => ['room' => 'Arbeitszimmer', 'label' => 'Mid'],
    'bureau bas' => ['room' => 'Arbeitszimmer', 'label' => 'Bas'],
];

// Ordre de tri souhaité des sous-capteurs dans une pièce multi-sondes
$sub_order = ['Netatmo' => 1, 'Top' => 2, 'Mid' => 3, 'Bas' => 4];

$grouped_rooms = [];
$local_temp = null;

foreach ($all_sensors as $mod) {
    $raw = $mod['name'] ?? '';
    $d_name = $mod['display_name'] ?? 'Inconnu';
    $key_lower = strtolower(trim($d_name));

    if ($raw === 'Aussen') {
        $room_key = 'Aussen';
        $sub_label = 'Station';
        if (isset($mod['temp']) && is_numeric($mod['temp'])) {
            $local_temp = $mod['temp'];
        }
    } elseif (isset($room_mapping[$key_lower])) {
        $room_key = $room_mapping[$key_lower]['room'];
        $sub_label = $room_mapping[$key_lower]['label'];
    } else {
        $room_key = $d_name;
        $sub_label = $mod['sensor_label'] ?? $d_name;
    }

    // Gestion de l'alimentation
    if ($d_name === 'Esszimmer' || $raw === 'Station (Innen)') {
        $battery = null; // Secteur
    } elseif (array_key_exists('battery', $mod)) {
        $battery = $mod['battery'];
    } else {
        $battery = 100;
    }

    $mod['resolved_label'] = $sub_label;
    $mod['resolved_battery'] = $battery;

    if (!isset($grouped_rooms[$room_key])) {
        $grouped_rooms[$room_key] = [
            'room_name' => $room_key,
            'is_garten' => ($room_key === 'Aussen'),
            'sensors'   => []
        ];
    }
    $grouped_rooms[$room_key]['sensors'][] = $mod;
}

// Placement de la station extérieure ('Aussen') en 1ère position
if (isset($grouped_rooms['Aussen'])) {
    $aussen_group = $grouped_rooms['Aussen'];
    unset($grouped_rooms['Aussen']);
    $grouped_rooms = ['Aussen' => $aussen_group] + $grouped_rooms;
}

$ecart = ($local_temp !== null && is_numeric($cloud_temp)) 
    ? number_format(abs($local_temp - (float)$cloud_temp), 1, '.', '') 
    : '--';
?>

<!-- 🌤️ BANDEAU OPEN-METEO -->
<div class="room-card weather-card-full">
    <div class="room-head">
        <div class="room-title">
            <span>☁️</span> OPEN-METEO
        </div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <span class="badge badge-yellow">Δ <?= $ecart; ?>°C</span>
            <span class="badge badge-blue">Prévisions</span>
        </div>
    </div>
    <div class="weather-body">
        <div style="display: flex; justify-content: space-around; align-items: center; flex-wrap: wrap; gap: 15px;">
            <div class="temp-display" style="min-width: 220px;">
                <div class="temp-val"><?= $cloud_temp; ?><span class="temp-unit">°C</span></div>
            </div>
            <div class="info-row">
                <div class="badge-info badge-blue"><?= $wmo_info['icon']; ?> <?= $wmo_info['label']; ?></div>
                <div class="badge-info badge-blue">💧 HUM: <?= $cloud_hum; ?>%</div>
                <div class="badge-info badge-blue">💨 VENT: <?= $cloud_wind; ?> km/h</div>
            </div>
        </div>
        <div class="forecast-grid">
            <?php 
            for($i = 1; $i <= 4; $i++): 
                $target_hour = $current_hour + $i;
                $ft = isset($api_data['hourly']['temperature_2m'][$target_hour]) 
                    ? number_format($api_data['hourly']['temperature_2m'][$target_hour], 1, '.', '') 
                    : '--'; 
                $f_code = $api_data['hourly']['weathercode'][$target_hour] ?? null;
                $f_icon = get_wmo_weather_info($f_code)['icon'];
            ?>
            <div class="forecast-item">
                <div class="forecast-time"><?= date("H:00", strtotime("+$i hour")); ?></div>
                <div class="forecast-temp"><?= $f_icon; ?> <?= $ft; ?>°</div>
            </div>
            <?php endfor; ?>
        </div>
    </div>
</div>

<!-- 🌡️ GRILLE UNIFIÉE REGROUPÉE PAR PIÈCE -->
<div class="weather-grid">
    <?php if (!empty($grouped_rooms)): ?>
        <?php foreach ($grouped_rooms as $group):
            $sensors = $group['sensors'];
            $is_garten = $group['is_garten'];
            $room_name = $group['room_name'];
            $sensor_count = count($sensors);

            // Tri des sous-capteurs si plusieurs dans la même pièce
            if ($sensor_count > 1) {
                usort($sensors, function($a, $b) use ($sub_order) {
                    $oa = $sub_order[$a['resolved_label']] ?? 99;
                    $ob = $sub_order[$b['resolved_label']] ?? 99;
                    return $oa <=> $ob;
                });
            }

            // Calcul de la moyenne et du delta si multi-capteurs
            $valid_temps = [];
            foreach ($sensors as $s) {
                if (isset($s['temp']) && is_numeric($s['temp'])) {
                    $valid_temps[] = (float)$s['temp'];
                }
            }

            if ($sensor_count > 1 && count($valid_temps) > 0) {
                $avg_temp = number_format(array_sum($valid_temps) / count($valid_temps), 1, '.', '');
                $delta_temp = count($valid_temps) > 1 
                    ? number_format(max($valid_temps) - min($valid_temps), 1, '.', '') 
                    : '0.0';
            } else {
                $avg_temp = isset($valid_temps[0]) ? number_format($valid_temps[0], 1, '.', '') : '--';
                $delta_temp = null;
            }

            if ($is_garten) {
                $displayTitle = 'STATION S.H.A.';
                $badgeText = 'Extérieur';
                $badgeClass = 'badge-blue';
                $icon = $rooms['Garten']['icon'] ?? $rooms['Haus']['icon'] ?? '🏡';
                $card_extra_class = 'weather-card-outdoor';
            } else {
                $displayTitle = $room_name;
                $badgeText = ($sensor_count > 1) ? "Δ {$delta_temp}°C" : 'Intérieur';
                $badgeClass = ($sensor_count > 1) ? 'badge-yellow' : 'badge-blue';
                $icon = $rooms[$room_name]['icon'] ?? '🌡️';
                $card_extra_class = '';
            }
        ?>
        <div class="room-card weather-card <?= $card_extra_class; ?>">
            <div class="room-head">
                <div class="room-title">
                    <span><?= $icon; ?></span> <?= strtoupper(htmlspecialchars($displayTitle)); ?>
                </div>
                <span class="badge <?= $badgeClass; ?>"><?= $badgeText; ?></span>
            </div>

            <div class="weather-body">
                <div class="temp-display">
                    <div class="temp-val"><?= $avg_temp; ?><span class="temp-unit">°C</span></div>
                </div>

                <?php if ($sensor_count === 1): 
                    $s = $sensors[0];
                    $hum = $s['hum'] ?? '--';
                    $co2 = $s['co2'] ?? null;
                    $battery = $s['resolved_battery'];
                ?>
                    <!-- AFFICHAGE CLASSIQUE (1 CAPTEUR) -->
                    <div class="info-row">
                        <?php if ($battery !== null): ?>
                            <div class="badge-info <?= ($battery <= 20) ? 'badge-orange' : ''; ?>">
                                <?= ($battery <= 20) ? '🪫' : '🔋'; ?> <?= $battery; ?>%
                            </div>
                        <?php else: ?>
                            <div class="badge-info badge-blue" title="Alimenté par câble / Secteur">⚡ Secteur</div>
                        <?php endif; ?>

                        <div class="badge-info badge-blue">💧 HUM: <?= $hum; ?>%</div>

                        <?php if (!empty($co2)): ?>
                            <div class="badge-info <?= ($co2 > 1000) ? 'badge-orange' : ''; ?>">CO2: <?= $co2; ?> ppm</div>
                        <?php endif; ?>

                        <?php if ($is_garten): ?>
                            <div class="badge-info">📍 Sangenstedt</div>
                        <?php endif; ?>
                    </div>

                <?php else: ?>
                    <!-- AFFICHAGE MULTI-CAPTEURS (MOYENNE + DÉTAIL DES SONDES) -->
                    <div style="display: flex; flex-direction: column; gap: 6px; margin-top: 8px; width: 100%;">
                        <?php foreach ($sensors as $s): 
                            $st = (isset($s['temp']) && is_numeric($s['temp'])) ? number_format($s['temp'], 1, '.', '') . '°' : '--';
                            $sh = $s['hum'] ?? '--';
                            $sco2 = $s['co2'] ?? null;
                            $sbatt = $s['resolved_battery'];
                        ?>
                        <div style="display: flex; justify-content: space-between; align-items: center; padding: 5px 10px; background: rgba(255,255,255,0.04); border-radius: 6px; font-size: 0.85em;">
                            <span style="font-weight: 600; opacity: 0.9;"><?= htmlspecialchars($s['resolved_label']); ?></span>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span style="font-weight: bold; color: #f5b041;"><?= $st; ?></span>
                                <span style="opacity: 0.8;">💧<?= $sh; ?>%</span>
                                <?php if (!empty($sco2)): ?>
                                    <span style="<?= ($sco2 > 1000) ? 'color: #e67e22; font-weight: bold;' : 'opacity: 0.8;'; ?>">CO2:<?= $sco2; ?></span>
                                <?php endif; ?>
                                <?php if ($sbatt !== null): ?>
                                    <span style="font-size: 0.85em; opacity: 0.75;"><?= ($sbatt <= 20) ? '🪫' : '🔋'; ?><?= $sbatt; ?>%</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php include("footer.php"); ?>