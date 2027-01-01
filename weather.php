<?php
include("header.php");

$forecast = get_weather_forecast();
$weather_rooms = get_weather_rooms(get_sha_live_cache()['devices'] ?? []);
$outdoor = $weather_rooms['Aussen']['temp'] ?? null;
$gap = $outdoor !== null && $forecast['temp'] !== null ? format_temp(abs($outdoor - $forecast['temp'])) : '--';
?>

<div class="ember">

<section class="card weather-banner">
    <div class="card-head">
        <span class="icon-tile" aria-hidden="true"><span>☁️</span></span><h2>Open-Meteo</h2>
        <?php if ($forecast['age']): ?><span class="badge badge-ember badge-warn">⚠️ il y a <?= $forecast['age'] ?></span><?php endif; ?>
        <span class="badge badge-ember" title="Écart avec la station extérieure">Δ <?= $gap ?>°C</span>
    </div>
    <?= render_forecast($forecast) ?>
</section>

<div class="card-grid">
    <?php foreach ($weather_rooms as $name => $group):
        $several = count($group['sensors']) > 1;
        $icon = $group['outdoor'] ? ($rooms['Jardin']['icon'] ?? '🏡') : ($rooms[$name]['icon'] ?? '🌡️');
        $badge = $group['outdoor'] ? 'Extérieur' : ($several ? 'Δ ' . format_temp($group['delta']) . '°C' : 'Intérieur');
        // Plusieurs sondes : une carte large laisse la place au détail
        $class = $group['outdoor'] ? ' card-outdoor' : ($several && !empty($rooms[$name]['wide_display']) ? ' card-wide' : '');
    ?>
    <section class="card<?= $class ?>">
        <div class="card-head">
            <span class="icon-tile" aria-hidden="true"><span><?= $icon ?></span></span><h2><?= $group['outdoor'] ? 'Station A.S.H.E.S.' : esc($name) ?></h2>
            <span class="badge badge-ember"><?= $badge ?></span>
        </div>
        <div class="weather-body">
            <div class="reading"><?= format_temp($group['temp']) ?><span>°C</span></div>
            <?= $several ? render_probe_list($group) : '<div class="chip-list">' . render_sensor_chips($group) . '</div>' ?>
        </div>
    </section>
    <?php endforeach; ?>
</div>

</div>

<?php include("footer.php"); ?>
