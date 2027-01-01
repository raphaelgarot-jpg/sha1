<?php
include("header.php");

// --- Données : les mêmes fonctions que les pages ---
$live_devices  = get_sha_live_cache()['devices'] ?? [];
$switch_rooms  = get_switch_rooms($rooms, $live_devices);
$shutter_rooms = get_shutter_rooms($rooms);
$climate_rooms = get_climate_rooms($rooms);
$climate       = get_climate_state();
$weather_rooms = get_weather_rooms($live_devices);
$forecast      = get_weather_forecast();
$power         = get_power_data($rooms, $live_devices);
$tasks         = load_tasks(__DIR__ . '/data/tasks.json') ?? [];
$goals         = get_daily_goals($tasks);
$goals_done    = count(array_filter($goals, fn($g) => $g['done']));
$cleanliness   = get_cleanliness(array_merge([], ...array_values(array_map('array_values', array_intersect_key($tasks, $rooms)))));

$router_ips = get_router_ips($rooms);
$network    = get_network_raw($router_ips, $rooms['System']['ip_Serveur_1'] ?? '');
$groups     = group_network_devices(forget_absent_devices(build_network_devices($network, $rooms, $live_devices)), $router_ips);
$watch      = get_watch_list($climate_rooms, $climate, $weather_rooms, $network, $groups, read_data('system_info.json'));
[$agenda_ready, $agenda_events, $agenda_warnings] = get_agenda();
[$flood_class, $flood_text, $flood_date, $flood_late] = get_flood_level($network['zabbix']['flood'] ?? null);

// Température de la maison : les pièces chauffées seulement, la véranda la fausserait
$temps = array_filter(array_map(fn($g) => $g['temp'], array_intersect_key($weather_rooms, array_filter($climate_rooms, fn($r) => $r['valves']))), fn($t) => $t !== null);
asort($temps);
$house_temp = $temps ? array_sum($temps) / count($temps) : null;
$outdoor = $weather_rooms['Aussen'] ?? null;
$active = array_sum(array_column($switch_rooms, 'active'));
$acked = count($groups['acked']);

// Plus gros consommateurs
$consumers = [];
foreach ($power['rooms'] as $name => $room) {
    foreach ($room['devices'] as $m) if (round($m['power'] ?? 0) > 0) $consumers[] = [$m['label'] . ' (' . $name . ')', $m['power']];
}
usort($consumers, fn($a, $b) => $b[1] <=> $a[1]);
$consumers = array_slice($consumers, 0, 5);

// Première pluie, neige ou orage des 12 prochaines heures
$rain = null;
foreach (array_slice($forecast['hours'], 0, 13) as $i => $hour) {
    if ($hour['code'] >= 51) { $rain = $hour['info']['label'] . ($i === 0 ? ' en ce moment' : ($hour['code'] >= 95 ? ' prévu vers ' : ' prévue vers ') . $hour['time']); break; }
}
$rain ??= $forecast['hours'] ? 'Pas de pluie prévue dans les 12 h' : 'Prévisions indisponibles';

// --- Morceaux communs aux deux rangements ---
$icon_of = fn($name) => $rooms[$name]['icon'] ?? '🏠';
$air = function(array $group) {
    $several = count($group['sensors']) > 1;
    $chips = $several ? '<span class="chip" title="Écart entre les sondes">Δ ' . format_temp($group['delta']) . '°C</span>' : render_sensor_chips($group);
    return '<div class="part"><div class="part-air"><div class="reading">' . format_temp($group['temp']) . '<span>°C</span></div><div class="chip-list">' . $chips . '</div></div>' . ($several ? render_probe_list($group) : '') . '</div>';
};
$shutters = fn($name) => implode('', array_map(fn($s) => render_shutter_row($s, '<span class="device-icon" aria-hidden="true">🪟</span><span class="device-name">Volet ' . esc($s['label']) . '</span>'), $shutter_rooms[$name]));
// Compteurs d'une pièce par nom : un interrupteur ou une climatisation reprend la mesure qui porte son nom
$meters = [];
foreach ($power['rooms'] as $name => $room) $meters[$name] = array_column($room['devices'], null, 'text');

/** Titre d'une carte ; sur téléphone, il la replie (initHome() dans functions.js) */
$head = fn($icon, $title, $badges) => '<div class="card-head room-head-bar"><span class="icon-tile" aria-hidden="true"><span>' . $icon . '</span></span><h2><button type="button" class="room-toggle" aria-expanded="false">' . esc($title) . '</button></h2>' . $badges . '</div>';
/** Carte d'une pièce, toutes fonctions confondues */
$room_card = function($name) use ($rooms, $icon_of, $air, $head, $shutters, $meters, $switch_rooms, $shutter_rooms, $climate_rooms, $climate, $weather_rooms, $power) {
    $group = $weather_rooms[$name === 'Jardin' ? 'Aussen' : $name] ?? null;
    $room_meters = $meters[$name] ?? [];
    $take_meter = function($label) use (&$room_meters) {
        $key = mb_strtolower($label);
        $watts = $room_meters[$key]['power'] ?? null;
        unset($room_meters[$key]);
        return $watts;
    };
    $klima = $climate_rooms[$name]['klimas'][0]['label'] ?? null;
    $klima_power = $klima !== null ? $take_meter($klima) : null;
    $rows = '';
    foreach ($switch_rooms[$name]['devices'] ?? [] as $d) $rows .= render_switch_row($d, $take_meter($d['label']));
    $rows .= implode('', array_map('render_power_row', $room_meters));
    $wide = !empty($rooms[$name]['wide_display']);
    $badges = ($group ? '<span class="badge badge-ember badge-temp">' . format_temp($group['temp']) . '°</span>' : '') . (isset($power['rooms'][$name]) ? render_power_badge($power['rooms'][$name]['total']) : '');
?>
    <section class="card<?= $group && $group['outdoor'] ? ' card-outdoor' : '' ?>">
        <?= $head($icon_of($name), $name, $badges) ?>
        <div class="room-content<?= $wide ? ' room-big' : '' ?>">
            <?= $wide ? '<div>' : '' ?>
            <?= $group ? $air($group) : '' ?>
            <?php if (isset($climate_rooms[$name])): ?><div class="part"><?php render_climate_parts($name, $climate_rooms[$name], $climate, $klima_power); ?></div><?php endif; ?>
            <?php if (isset($shutter_rooms[$name])): ?><div class="part"><ul class="device-list"><?= $shutters($name) ?></ul></div><?php endif; ?>
            <?= $wide ? '</div><div>' : '' ?>
            <?php if ($rows): ?><div class="part part-devices"><ul class="device-list"><?= $rows ?></ul></div><?php endif; ?>
            <?= $wide ? '</div>' : '' ?>
        </div>
    </section>
<?php
};
/** Une pièce dans une carte de la vue par fonction */
$fn_room = fn($name, $content, $extra = '') => '<div class="fn-room"><h3><span aria-hidden="true">' . $icon_of($name) . '</span>' . esc($name) . $extra . '</h3>' . $content . '</div>';

// Pièces qui ont quelque chose à montrer : chauffées d'abord, puis celles qui ont une sonde, puis les autres
$shown = array_filter(array_keys($rooms), fn($n) => isset($climate_rooms[$n]) || isset($switch_rooms[$n]) || isset($shutter_rooms[$n]) || isset($power['rooms'][$n]) || isset($weather_rooms[$n]) || ($n === 'Jardin' && $outdoor));
$rank = fn($n) => isset($climate_rooms[$n]) ? 0 : ($n === 'Jardin' || isset($weather_rooms[$n]) ? 1 : 2);
usort($shown, fn($a, $b) => $rank($a) <=> $rank($b));
$wide_rooms = array_filter($shown, fn($n) => !empty($rooms[$n]['wide_display']));

$pages = ['steckdose.php' => ['🔌', 'Prises'], 'rolladen.php' => ['🪟', 'Volets'], 'weather.php' => ['☁️', 'Météo'], 'heiz.php' => ['🔥', 'Chauffage'], 'strom.php' => ['⚡', 'Électricité'], 'router.php' => ['🌐', 'Réseau'], 'task.php' => ['🧹', 'Ménage'], 'info.php' => ['ℹ️', 'Info']];
?>

<div class="ember home">

    <nav class="home-nav" aria-label="Pages">
        <?php foreach ($pages as $url => [$icon, $title]): ?>
        <a class="card" href="<?= $url ?>"><span class="icon-tile" aria-hidden="true"><span><?= $icon ?></span></span><span class="name"><?= $title ?></span></a>
        <?php endforeach; ?>
    </nav>

    <section class="card">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>🏡</span></span><h2>Tableau de bord</h2></div>
        <div class="dash-figures">
            <div><div class="reading"><?= format_temp($house_temp) ?><span>°C</span></div><small>Dans la maison</small></div>
            <div><div class="reading"><?= format_temp($outdoor['temp'] ?? $forecast['temp']) ?><span>°C</span></div><small>Dehors<?= $outdoor ? '' : ' (Open-Meteo)' ?></small></div>
            <div><div class="reading"><?= $live_devices ? round($power['used']) : '--' ?><span>W</span></div><small>Consommation</small></div>
            <div><div class="reading"><?= $live_devices ? round($power['solar']) : '--' ?><span>W</span></div><small>Solaire</small></div>
            <div><div class="reading"><?= $active ?></div><small><?= $active > 1 ? 'Prises ou lumières allumées' : 'Prise ou lumière allumée' ?></small></div>
            <div><div class="reading"><?= count($groups['offline']) ?></div><small>Hors ligne<?= $acked ? ", $acked acquitté" . ($acked > 1 ? 's' : '') : '' ?></small></div>
            <div class="dash-word <?= $flood_class ?>" title="Hochwasser Klassifikation"><div class="reading"><?= esc($flood_text) ?></div><small>Niveau de crue</small><?php if ($flood_date): ?><small class="dash-date"><?= $flood_date ?><?= $flood_late ? "<br>Pas à jour depuis $flood_late" : '' ?></small><?php endif; ?></div>
        </div>
        <div class="dash-cols">
            <div>
                <h3>À surveiller</h3>
                <ul class="dash-list">
                    <?php foreach ($watch as [$serious, $title, $detail]): ?>
                    <li><span class="dot dot-<?= $serious ? 'offline' : 'warn' ?>"></span><span class="what"><?= esc($title) ?><?php if ($detail !== ''): ?><small><?= esc($detail) ?></small><?php endif; ?></span></li>
                    <?php endforeach; ?>
                    <?php if (!$watch): ?><li><span class="dot dot-online"></span><span class="what">Rien à signaler</span></li><?php endif; ?>
                </ul>
            </div>
            <div>
                <h3>Plus gros consommateurs</h3>
                <?php foreach ($consumers as [$title, $watts]): ?>
                <div class="gauge"><div class="gauge-head"><span><?= esc($title) ?></span><b><?= round($watts) ?> W</b></div><div class="gauge-bar"><div style="width: <?= round($watts / $consumers[0][1] * 100) ?>%;"></div></div></div>
                <?php endforeach; ?>
                <?php if (!$consumers): ?><ul class="dash-list"><li><span class="what">Aucune mesure</span></li></ul><?php endif; ?>
            </div>
            <div>
                <h3>Aujourd'hui</h3>
                <ul class="dash-list">
                    <li><span class="what"><?= $rain ?></span></li>
                    <?php if ($temps): ?>
                    <li><span class="what">Pièce la plus chaude<small><?= esc(array_key_last($temps)) ?></small></span><b><?= format_temp(end($temps)) ?>°</b></li>
                    <li><span class="what">Pièce la plus froide<small><?= esc(array_key_first($temps)) ?></small></span><b><?= format_temp(reset($temps)) ?>°</b></li>
                    <?php endif; ?>
                    <li><span class="what">Propreté<?= $cleanliness < 0 ? '<small>Dette</small>' : '' ?></span><b class="dash-level <?= get_task_level($cleanliness) ?>"><?= $cleanliness ?> %</b></li>
                    <?php if ($goals): ?><li><span class="what">Ménage du jour<small><?= esc(implode(', ', array_map(fn($g) => ($g['done'] ? '✅ ' : '') . $g['label'] . ' (' . mb_strtolower($g['room']) . ')', $goals))) ?></small></span><b><?= $goals_done ?>/<?= count($goals) ?></b></li><?php endif; ?>
                </ul>
            </div>
            <div>
                <h3>Agenda</h3>
                <ul class="dash-list">
                    <?php foreach ($agenda_events as [$icon, $title, $when]): ?>
                    <li><span class="event-icon" aria-hidden="true"><?= $icon ?></span><span class="what"><?= esc($title) ?><small><?= esc($when) ?></small></span></li>
                    <?php endforeach; ?>
                    <?php if (!$agenda_events && !$agenda_warnings): ?><li><span class="what"><?= $agenda_ready ? 'Rien de prévu' : 'Agenda pas encore connecté' ?></span></li><?php endif; ?>
                    <?php foreach ($agenda_warnings as $warning): ?><li><span class="dot dot-warn"></span><span class="what"><small><?= esc($warning) ?></small></span></li><?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>

    <div class="action-grid home-actions">
        <?php // La chambre (canal D 1) est exclue de l'ouverture globale dans scripts/sendst.php ?>
        <button type="button" class="action-card" onclick="sendRoll('all', '1', 'off', this)"><b><i>🪟</i> Volets ▲</b><small>Tout ouvrir, sauf la chambre</small></button>
        <button type="button" class="action-card" onclick="sendRoll('all', '1', 'on', this)"><b><i>🪟</i> Volets ▼</b><small>Tout fermer</small></button>
        <?= render_gaming_button($switch_rooms) ?>
        <div class="view-switch" role="group" aria-label="Ranger les informations"><button type="button" data-view="piece" aria-pressed="true">Par pièce</button><button type="button" data-view="fonction" aria-pressed="false">Par fonction</button></div>
    </div>

    <?php // Les deux rangements sont dans la page ; le CSS montre celui que cet appareil a choisi ?>
    <div class="view view-piece">
        <?php foreach ($wide_rooms as $name) $room_card($name); ?>
        <div class="home-rooms"><?php foreach (array_diff($shown, $wide_rooms) as $name) $room_card($name); ?></div>
    </div>

    <div class="view view-fonction">
        <section class="card">
            <?= $head('💡', 'Prises et lumières', render_active_badge($active)) ?>
            <div class="room-content"><div class="fn-body">
                <?php foreach ($switch_rooms as $name => $room):
                    $rows = '';
                    foreach ($room['devices'] as $d) $rows .= render_switch_row($d, $meters[$name][mb_strtolower($d['label'])]['power'] ?? null);
                    echo $fn_room($name, '<ul class="device-list">' . $rows . '</ul>');
                endforeach; ?>
            </div></div>
        </section>
        <?php $count = count(array_merge([], ...array_values($shutter_rooms))); if ($count): ?>
        <section class="card">
            <?= $head('🪟', 'Volets', '<span class="badge badge-ember">' . $count . ' volet' . ($count > 1 ? 's' : '') . '</span>') ?>
            <div class="room-content"><div class="fn-body">
                <?php foreach ($shutter_rooms as $name => $_) echo $fn_room($name, '<ul class="device-list">' . $shutters($name) . '</ul>'); ?>
            </div></div>
        </section>
        <?php endif; ?>
        <section class="card">
            <?= $head('☁️', 'Météo et températures', '<span class="badge badge-ember">' . format_temp($house_temp) . '°</span>') ?>
            <div class="room-content">
                <div class="fn-lead"><h3>Open-Meteo<?php if ($forecast['age']): ?> <span class="chip chip-warn">⚠️ il y a <?= $forecast['age'] ?></span><?php endif; ?></h3><?= render_forecast($forecast) ?></div>
                <div class="fn-body">
                    <?php foreach (array_diff_key($weather_rooms, ['Aussen' => 1]) as $name => $group) echo $fn_room($name, $air($group)); ?>
                    <?= $outdoor ? $fn_room('Jardin', $air($outdoor)) : '' ?>
                </div>
            </div>
        </section>
        <section class="card">
            <?= $head('🔥', 'Chauffage et clim', '<span class="badge badge-ember' . ($climate['cube_ok'] ? '">Connecté' : ' badge-warn">Injoignable') . '</span>') ?>
            <div class="room-content">
                <div class="fn-lead"><h3>Cube 2</h3><?= render_cube_status($climate) ?></div>
                <div class="fn-body">
                    <?php foreach ($climate_rooms as $name => $room):
                        $klima = mb_strtolower($room['klimas'][0]['label'] ?? '');
                    ?>
                    <div class="fn-room"><h3><span aria-hidden="true"><?= $icon_of($name) ?></span><?= esc($name) ?></h3><?php render_climate_parts($name, $room, $climate, $meters[$name][$klima]['power'] ?? null); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <section class="card">
            <?= $head('⚡', 'Électricité', '<span class="badge badge-ember">' . ($live_devices ? round($power['used']) : '--') . ' W</span>') ?>
            <div class="room-content">
                <div class="fn-lead"><h3>Consommation totale</h3><?= render_power_total($power) ?><div class="power-split"><?= render_power_counters($power) ?></div></div>
                <div class="fn-body">
                    <?php foreach ($power['rooms'] as $name => $room) echo $fn_room($name, '<ul class="device-list">' . implode('', array_map('render_power_row', $room['devices'])) . '</ul>', '<b>⚡ ' . round($room['total']) . ' W</b>'); ?>
                </div>
            </div>
        </section>
    </div>

</div>

<?php include("footer.php"); ?>
