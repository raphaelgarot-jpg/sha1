<?php
include("header.php");

$shutter_rooms = get_shutter_rooms($rooms);
?>

<div class="ember">
    <?php if ($shutter_rooms): ?>
    <div class="action-grid action-grid-2">
        <?php // La chambre (canal D 1) est exclue de l'ouverture globale dans scripts/sendst.php ?>
        <button type="button" class="action-card" onclick="sendRoll('all', '1', 'off', this)">
            <b>▲ Tout ouvrir</b>
            <small>Sauf la chambre</small>
        </button>
        <button type="button" class="action-card" onclick="sendRoll('all', '1', 'on', this)">
            <b>▼ Tout fermer</b>
            <small>Tous les volets</small>
        </button>
    </div>
    <?php endif; ?>

    <div class="card-grid">
        <?php foreach ($shutter_rooms as $name => $shutters): ?>
        <section class="card">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $rooms[$name]['icon'] ?? '🪟' ?></span></span><h2><?= esc($name) ?></h2></div>
            <ul class="device-list"><?php foreach ($shutters as $s) echo render_shutter_row($s, '<span class="device-name">' . esc($s['label']) . '</span>'); ?></ul>
        </section>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>
