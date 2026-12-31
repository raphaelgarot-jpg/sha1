</main> 
<?php
// Lecture du fichier de version généré par les hooks Git
$version_path = __DIR__ . '/data/version.txt'; 
$display_version = "v0.8.x";

if (file_exists($version_path)) {
    $content = trim(file_get_contents($version_path));
    if (!empty($content)) { $display_version = htmlspecialchars($content); }
}
?>

<footer class="sha-footer">
    <div class="footer-container">
        <div class="footer-left">
            <span class="ashes-glossary">A.S.H.E.S.</span> 🐦‍🔥 <span>2027</span> 
        </div>
        
        <div class="footer-right">
            <span class="status-item">⚙️ <?php echo $display_version; ?></span>
            <span class="status-item" title="Temps de génération de la page par le serveur">⚡ <?php echo round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000); ?> ms</span>
            <span class="status-item">🕒 <?php echo date('H:i'); ?></span>
        </div>
    </div>
</footer>
</body> 
</html>