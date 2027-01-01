<?php
include("header.php");

// --- FILTRAGE PIÈCES ---
$shutter_rooms = [];
foreach ($rooms as $name => $data) {
    if ($name == 'System' || $name == 'Defaults') continue;
    if (isset($data['shutter']) || !empty($data['devices'])) {
        $has_shutter = isset($data['shutter']);
        if (!$has_shutter && !empty($data['devices'])) {
            foreach ($data['devices'] as $dev) {
                if (strpos($dev, 'shutter|') !== false) { $has_shutter = true; break; }
            }
        }
        if ($has_shutter) $shutter_rooms[$name] = $data;
    }
}
?>

<div class="ember">
    <?php if (!empty($shutter_rooms)): ?>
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
        <?php foreach ($shutter_rooms as $name => $data):
            $shutters = isset($data['shutter']) ? (is_array($data['shutter']) ? $data['shutter'] : [$data['shutter']]) : [];
            if (!empty($data['devices'])) {
                foreach ($data['devices'] as $dev) {
                    if (strpos($dev, 'shutter|') !== false) {
                        $parts = explode('|', $dev);
                        $shutters[] = $parts[1] . '|' . $parts[2] . '|' . ($parts[3] ?? 'Volet');
                    }
                }
            }
            ?>
            <section class="card">
                <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $data['icon'] ?? '🪟' ?></span></span><h2><?= $name ?></h2></div>
                <ul class="device-list">
                    <?php foreach ($shutters as $shutter):
                        $parts = explode('|', $shutter);
                        if(count($parts) < 2) continue;
                        $ip = $parts[0]; $relay = $parts[1]; $label = htmlspecialchars($parts[2] ?? 'Volet', ENT_QUOTES);
                    ?>
                        <li class="device">
                            <span class="device-name"><?= $label ?></span>
                            <button type="button" class="device-btn" onclick="sendRoll('<?= $ip ?>', '<?= $relay ?>', 'off', this)" aria-label="Ouvrir : <?= $label ?>">▲ Ouvrir</button>
                            <button type="button" class="device-btn" onclick="sendRoll('<?= $ip ?>', '<?= $relay ?>', 'on', this)" aria-label="Fermer : <?= $label ?>">▼ Fermer</button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>