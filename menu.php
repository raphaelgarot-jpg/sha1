<?php
// Page affichée : surlignée dans le menu
$menu_current = basename($_SERVER['SCRIPT_NAME']);
$menu_pages = [
    'index.php'     => ['🏠', 'Accueil'],
    'steckdose.php' => ['🔌', 'Prises &amp; Lumières'],
    'rolladen.php'  => ['🪟', 'Volets'],
    'weather.php'   => ['☁️', 'Météo'],
    'heiz.php'      => ['🔥', 'Chauffage'],
    'strom.php'     => ['⚡', 'Électricité'],
    'router.php'    => ['🌐', 'Réseau'],
    'task.php'      => ['🧹', 'Ménage'],
];
?>
<dialog id="sidebar" class="sidebar" aria-labelledby="menu-title">
    <div class="menu-head">
        <h2 id="menu-title">MENU A.S.H.E.S.</h2>
        <button type="button" class="menu-close" onclick="toggleSHA()" aria-label="Fermer le menu">✕</button>
    </div>
    <nav>
        <?php foreach ($menu_pages as $menu_url => [$menu_icon, $menu_label]): ?>
        <a class="menu-item" href="<?= $menu_url ?>"<?= $menu_url === $menu_current ? ' aria-current="page"' : '' ?>><span class="icon-tile" aria-hidden="true"><span><?= $menu_icon ?></span></span><?= $menu_label ?></a>
        <?php endforeach; ?>
        <hr>
        <button type="button" class="menu-item menu-accent" onclick="subscribeUser()"><span class="icon-tile" aria-hidden="true"><span>🔔</span></span>Notifications</button>
        <a class="menu-item" href="notifications.php"<?= $menu_current === 'notifications.php' ? ' aria-current="page"' : '' ?>><span class="icon-tile" aria-hidden="true"><span>📜</span></span>Log notifications</a>
        <a class="menu-item" href="info.php"<?= $menu_current === 'info.php' ? ' aria-current="page"' : '' ?>><span class="icon-tile" aria-hidden="true"><span>ℹ️</span></span>Info</a>
        <button type="button" class="menu-item menu-danger" onclick="forcePurgeCache()"><span class="icon-tile" aria-hidden="true"><span>🧹</span></span>Vider cache S.H.A.</button>
        <hr>
        <div class="menu-item menu-setting"><span class="icon-tile" aria-hidden="true"><span>✨</span></span><span class="menu-setting-name">Braises animées</span><button type="button" class="switch" id="embers" role="switch" aria-label="Braises animées" aria-checked="true"></button></div>
    </nav>
</dialog>
