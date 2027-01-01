<?php
// Ordres traités AVANT header.php : la réponse doit être du JSON pur
ini_set('display_errors', 0);
require_once("core/functions.php");
handle_heating_action();

include("header.php");

$climate = get_climate_state();
?>

<div class="ember">

    <section class="card cube-card">
        <div class="card-head">
            <span class="icon-tile" aria-hidden="true"><span>♨️</span></span><h2>Cube 2</h2>
            <button type="button" class="device-btn" onclick="triggerScan()"<?= $climate['cube_ok'] ? '' : ' disabled' ?>>Scan complet</button>
        </div>
        <?= render_cube_status($climate) ?>
    </section>

    <div class="card-grid climate-grid">
        <?php foreach (get_climate_rooms($rooms) as $name => $room): ?>
        <section class="card">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $room['icon'] ?></span></span><h2><?= esc($name) ?></h2></div>
            <?php render_climate_parts($name, $room, $climate); ?>
        </section>
        <?php endforeach; ?>
    </div>

</div>

<?php include("footer.php"); ?>
