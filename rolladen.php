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

<div class="container">

    <?php if (!empty($shutter_rooms)): ?>
    <div class="room-card roll-central">
        <div class="room-title">
            <span>🪟</span> COMMANDE CENTRALE
        </div>
        <div class="roll-central-buttons">
            <button onclick="sendRoll('all', '1', 'off', this)" class="toggle-btn btn-on">▲ OUVRIR</button>
            <button onclick="sendRoll('all', '1', 'on', this)" class="toggle-btn btn-off">▼ FERMER</button>
        </div>
    </div>
    <?php endif; ?>

    <div class="room-grid">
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
            <div class="room-card">
                <div class="room-head">
                    <div class="room-title">
                        <span><?= $data['icon'] ?? '🪟' ?></span> <?= strtoupper($name) ?>
                    </div>
                </div>
                <div class="room-body roll-body">
                    <?php foreach ($shutters as $shutter):
                        $parts = explode('|', $shutter);
                        if(count($parts) < 2) continue;
                        $ip = $parts[0]; $relay = $parts[1]; $label = $parts[2] ?? 'Volet';
                    ?>
                        <div class="roll-row">
                            <div class="roll-name"><?= $label ?></div>
                            <div class="roll-buttons">
                                <button onclick="sendRoll('<?= $ip ?>', '<?= $relay ?>', 'off', this)" class="toggle-btn btn-on">▲ OUVRIR</button>
                                <button onclick="sendRoll('<?= $ip ?>', '<?= $relay ?>', 'on', this)" class="toggle-btn btn-off">▼ FERMER</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>