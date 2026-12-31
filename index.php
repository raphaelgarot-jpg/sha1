<?php
include("header.php");
?>

<div class="nav-tiles">
    <a href="steckdose.php" class="tile"><span class="tile-icon">🔌</span><span class="tile-label">Prises</span></a>
    <a href="rolladen.php" class="tile"><span class="tile-icon">🪟</span><span class="tile-label">Volets</span></a>
    <a href="weather.php"  class="tile"><span class="tile-icon">☁️</span><span class="tile-label">Météo</span></a>
    <a href="heiz.php"     class="tile"><span class="tile-icon">🔥</span><span class="tile-label">Chauffage</span></a>
    <a href="strom.php"    class="tile"><span class="tile-icon">⚡</span><span class="tile-label">Électricité</span></a>
    <a href="router.php"   class="tile"><span class="tile-icon">🌐</span><span class="tile-label">Réseau</span></a>
    <a href="task.php"   class="tile"><span class="tile-icon">🧹</span><span class="tile-label">Ménage</span></a>
    <a href="info.php"     class="tile"><span class="tile-icon">ℹ️</span><span class="tile-label">Info</span></a>
</div>

<div class="container">
    <div class="index-intro">
        <h2>Tableau de bord / Pièces</h2>
    </div>

    <div class="room-grid">
        <?php foreach ($rooms as $name => $data): 
            if (in_array($name, ['System', 'Defaults'])) continue;
            // Déterminer si la carte doit être large (ex: Bureau)
            $is_wide = (isset($data['wide_display']) && $data['wide_display']) ? 'wide' : '';
            
            // Simulation des données (en attendant le branchement réel)
            $temp = "--"; 
            $hum = "--";
        ?>
            <div class="room-card <?= $is_wide ?>">
                <div class="room-head">
                    <div class="room-title">
                        <span class="index-icon"><?= $data['icon'] ?? '🏠' ?></span> 
                        <?= strtoupper($name) ?>
                    </div>
                    
                    <div class="room-badges">
                        <span class="badge index-temp">🌡️ <?= $temp ?>°</span>
                    </div>
                </div>

                <div class="room-body index-body">
                    <div class="index-count">
                        <div>
                            <?php 
                                if (!empty($data['devices'])) {
                                    $nb = count($data['devices']);
                                    echo $nb . ($nb > 1 ? " appareils configurés" : " appareil configuré");
                                } else {
                                    echo "Aucun appareil";
                                }
                            ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php include("footer.php"); ?>