<?php
include("header.php");

$live_devices = get_sha_live_cache()['devices'] ?? [];
if (!$live_devices) {
    die("<div class='ember'><div class='card alert-card'>
            <h3>⚠️ Erreur critique : cache A.S.H.E.S. hors ligne</h3>
            <p>Le fichier de cache est vide, invalide ou introuvable. Le conteneur <code>sha-worker</code> est probablement arrêté.</p>
         </div></div>");
}
$power = get_power_data($rooms, $live_devices);
?>

<div class="ember">

    <section class="card power-total">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>⚡</span></span><h2>Consommation totale</h2></div>
        <?= render_power_total($power) ?>
    </section>

    <div class="action-grid"><?= render_power_counters($power, 'card ') ?></div>

    <div class="card-grid">
        <?php foreach ($power['rooms'] as $name => $room): ?>
        <section class="card<?= $room['wide'] ? ' card-wide' : '' ?>">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $room['icon'] ?></span></span><h2><?= esc($name) ?></h2><?= render_power_badge($room['total']) ?></div>
            <ul class="device-list"><?= implode('', array_map('render_power_row', $room['devices'])) ?></ul>
        </section>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>
