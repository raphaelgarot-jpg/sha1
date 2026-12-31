<?php
include("header.php");

// Routeurs déclarés dans [System] ; le premier est le principal (DHCP)
$router_ips = [];
foreach ($rooms['System'] ?? [] as $key => $value) {
    if (strpos($key, 'ip_routeur_') === 0 && filter_var($value, FILTER_VALIDATE_IP)) $router_ips[] = $value;
}

$network = get_network_raw($router_ips, $rooms['System']['ip_Serveur_1'] ?? '');
$devices = build_network_devices($network, $rooms, get_sha_live_cache()['devices'] ?? []);
$devices = forget_absent_devices($devices);

$free_ips = count_free_ips($network, $devices);

$groups = ['offline' => [], 'online' => [], 'unknown' => []];
$names_by_ip = [];
$router_devices = [];
foreach ($devices as $d) {
    foreach ($d['ips'] as $ip) $names_by_ip[$ip] = $d['name'];
    // Les routeurs ont déjà leur propre carte en haut de la page
    $own_ips = array_intersect($d['ips'], $router_ips);
    foreach ($own_ips as $ip) $router_devices[$ip] = $d;
    if (!$own_ips) $groups[$d['status']][] = $d;
}
$critical_icon = ' <span title="Appareil critique : notification s\'il passe hors ligne">⚡</span>';
$group_info = [
    'offline' => ['icon' => '🔴', 'title' => 'Hors ligne'],
    'online'  => ['icon' => '🟢', 'title' => 'En ligne'],
    'unknown' => ['icon' => '⚪', 'title' => 'Statut inconnu']
];
?>

<div class="container">

    <div class="sha-counters-grid net-counters">
        <?php foreach (['online' => 'text-green', 'offline' => 'net-red', 'unknown' => 'net-grey'] as $status => $class): ?>
        <div class="room-card strom-counter">
            <div class="strom-counter-name"><?= mb_strtoupper($group_info[$status]['title']) ?></div>
            <div class="strom-counter-value <?= $class ?>"><?= count($groups[$status]) ?></div>
        </div>
        <?php endforeach; ?>
        <div class="room-card strom-counter" title="<?= $free_ips ? "Plage DHCP .{$free_ips['range'][0]} à .{$free_ips['range'][1]}, moins les appareils en ligne" : 'Le routeur principal ne donne pas sa plage DHCP' ?>">
            <div class="strom-counter-name">IP DISPONIBLES</div>
            <div class="strom-counter-value"><?= $free_ips['free'] ?? '--' ?></div>
        </div>
    </div>

    <?php if ($network['zabbix']['error']): ?>
        <div class="room-card net-notice">⚠️ <?= htmlspecialchars($network['zabbix']['error']) ?></div>
    <?php endif; ?>

    <div class="room-card net-card">
        <div class="room-head">
            <div class="room-title"><span>📡</span> ROUTEURS</div>
        </div>
        <div class="room-body net-list">
            <?php foreach ($network['routers'] as $ip => $router): ?>
            <div class="dev-row net-row">
                <div class="net-main">
                    <div class="net-name"><?= $router['reachable'] ? '🟢' : '🔴' ?> <?= htmlspecialchars(($names_by_ip[$ip] ?? '') ?: 'Routeur') ?><?= !empty($router_devices[$ip]['zabbix']['critical']) ? $critical_icon : '' ?></div>
                    <div class="net-sub"><?= htmlspecialchars(implode(' · ', array_filter([$ip, $router_devices[$ip]['mac'] ?? '']))) ?></div>
                    <?php foreach ($router['reachable'] ? ($router_devices[$ip]['zabbix']['alerts'] ?? []) : [] as $alert): ?>
                        <div class="net-alert">⚠️ <?= htmlspecialchars($alert) ?></div>
                    <?php endforeach; ?>
                </div>
                <div class="net-info">
                    <?php if (!$router['reachable']): ?>
                        <span class="badge-info badge-orange">Ne répond pas</span>
                    <?php elseif (!$router['login']): ?>
                        <span class="badge-info badge-orange">Accès refusé</span>
                    <?php else: ?>
                        <span class="badge-info badge-blue">📶 <?= count($router['wifi']) ?> en Wi-Fi</span>
                    <?php endif; ?>
                    <?php if (($router_devices[$ip]['zabbix']['ms'] ?? null) !== null): ?><span class="net-sub">⏱️ <?= $router_devices[$ip]['zabbix']['ms'] ?> ms</span><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php foreach ($groups as $status => $list): if (!$list) continue; ?>
    <div class="room-card net-card">
        <div class="room-head">
            <div class="room-title"><span><?= $group_info[$status]['icon'] ?></span> <?= mb_strtoupper($group_info[$status]['title']) ?></div>
            <span class="badge badge-blue"><?= count($list) ?></span>
        </div>
        <div class="room-body net-list">
            <?php foreach ($list as $d): ?>
            <div class="dev-row net-row">
                <div class="net-main">
                    <div class="net-name"><?= htmlspecialchars($d['name'] ?: ($d['label'] ?: 'Appareil sans nom')) ?><?= !empty($d['zabbix']['critical']) ? $critical_icon : '' ?></div>
                    <?php if ($d['label'] && $d['name']): ?><div class="net-label"><?= htmlspecialchars($d['label']) ?></div><?php endif; ?>
                    <div class="net-sub"><?= htmlspecialchars(implode(' · ', array_filter([implode(', ', $d['ips']), $d['mac']]))) ?></div>
                    <?php foreach ($status === 'offline' ? [] : ($d['zabbix']['alerts'] ?? []) as $alert): // hors ligne : l'alerte répéterait le statut ?>
                        <div class="net-alert">⚠️ <?= htmlspecialchars($alert) ?></div>
                    <?php endforeach; ?>
                </div>
                <div class="net-info">
                    <?php if ($d['wifi']): $signal = $d['wifi']['signal']; ?>
                        <span class="badge-info <?= ($signal !== null && $signal < -75) ? 'badge-orange' : 'badge-blue' ?>">📶 <?= $signal === null ? '--' : (int)$signal ?> dBm</span>
                        <span class="net-sub"><?= htmlspecialchars(($names_by_ip[$d['wifi']['router']] ?? '') ?: $d['wifi']['router']) ?> · <?= $d['wifi']['band'] ?></span>
                    <?php endif; ?>
                    <?php if (($d['zabbix']['ms'] ?? null) !== null): ?><span class="net-sub">⏱️ <?= $d['zabbix']['ms'] ?> ms</span><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

</div>

<?php include("footer.php"); ?>
