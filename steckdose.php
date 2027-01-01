<?php
// Actions AJAX traitées AVANT header.php : la réponse doit être du JSON pur
ini_set('display_errors', 0);
require_once("core/functions.php");
handle_device_action();

include("header.php");

$switch_rooms = get_switch_rooms($rooms, get_sha_live_cache()['devices'] ?? []);
?>
<div class="ember">
    <div class="action-grid">
        <?= render_gaming_button($switch_rooms) ?>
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
        <?php foreach ($switch_rooms as $name => $room): ?>
        <section class="card<?= $room['wide'] ? ' card-wide' : '' ?>">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $room['icon'] ?></span></span><h2><?= esc($name) ?></h2><?= render_active_badge($room['active']) ?></div>
            <ul class="device-list"><?= implode('', array_map('render_switch_row', $room['devices'])) ?></ul>
        </section>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>
