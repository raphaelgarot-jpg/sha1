</main> 
<?php
// Lecture du fichier de version généré par les hooks Git
$version_path = __DIR__ . '/data/version.txt'; 
$display_version = "v0.8.x";

if (file_exists($version_path)) {
    $content = trim(file_get_contents($version_path));
    if (!empty($content)) { $display_version = htmlspecialchars($content); }
}
// La date, entre parenthèses, est masquée sur téléphone : le pied de page y tient sur une ligne
$display_version = preg_replace('/ (\(.*\))$/', ' <span class="footer-date">$1</span>', $display_version);
?>

<footer class="sha-footer">
    <div class="footer-container">
        <div class="footer-left">
            <span class="phoenix" aria-hidden="true"></span><span><span class="ashes-glossary">A.S.H.E.S.</span> 2027</span>
        </div>
        
        <div class="footer-right">
            <span><i aria-hidden="true">⚙️</i> <?php echo $display_version; ?></span>
            <span title="Temps de génération de la page par le serveur"><i aria-hidden="true">⚡</i> <?php echo round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000); ?> ms</span>
            <span title="Heure de chargement"><i aria-hidden="true">🕐</i> <?php echo date('H:i'); ?></span>
        </div>
    </div>
</footer>
</body> 
</html>