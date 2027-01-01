<?php
// Acquittement traité AVANT header.php : la réponse doit être du JSON pur
ini_set('display_errors', 0);
require_once("core/functions.php");
if ($_SERVER['REQUEST_METHOD'] === 'POST') handle_network_ack_request($_POST);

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
$acks = get_network_acks($devices);

// acked : absents acquittés, sortis des cartes « Hors ligne » et « Statut inconnu »
$groups = ['offline' => [], 'online' => [], 'unknown' => [], 'acked' => []];
$names_by_ip = [];
$router_devices = [];
foreach ($devices as $d) {
    foreach ($d['ips'] as $ip) $names_by_ip[$ip] = $d['name'];
    // Les routeurs ont déjà leur propre carte en haut de la page
    $own_ips = array_intersect($d['ips'], $router_ips);
    foreach ($own_ips as $ip) $router_devices[$ip] = $d;
    $d['acked'] = $acks[network_ack_key($d)] ?? null;
    if (!$own_ips) $groups[$d['acked'] ? 'acked' : $d['status']][] = $d;
}
$critical_icon = '<i title="Appareil critique : notification s\'il passe hors ligne">⚡</i> ';
// Si Zabbix ne répond pas, tous les appareils sembleraient en manquer
$not_in_zabbix = fn($d) => !$network['zabbix']['error'] && empty($d['zabbix'])
    ? '<span class="chip chip-warn" title="Aucun hôte actif avec cette adresse IP dans Zabbix : ni ping, ni alerte">Pas dans Zabbix</span>' : '';
$group_info = [
    'offline' => ['title' => 'Hors ligne',     'card' => ' card-bad',   'counter' => $groups['offline'] ? ' counter-bad' : ''],
    'online'  => ['title' => 'En ligne',       'card' => '',            'counter' => ' counter-good'],
    'unknown' => ['title' => 'Statut inconnu', 'card' => ' card-muted', 'counter' => ''],
    'acked'   => ['title' => 'Acquittés',      'card' => ' card-muted', 'counter' => '']
];
?>

<div class="ember">

    <div class="action-grid action-grid-4">
        <?php foreach (['online', 'offline', 'unknown'] as $status): ?>
        <div class="card counter<?= $group_info[$status]['counter'] ?>">
            <span><?= $group_info[$status]['title'] ?></span>
            <b><?= count($groups[$status]) ?></b>
            <?php if ($status === 'offline' && $groups['acked']): ?><small>+ <?= count($groups['acked']) ?> acquitté<?= count($groups['acked']) > 1 ? 's' : '' ?></small><?php endif; ?>
        </div>
        <?php endforeach; ?>
        <div class="card counter" title="<?= $free_ips ? "Plage DHCP .{$free_ips['range'][0]} à .{$free_ips['range'][1]}, moins les appareils en ligne" : 'Le routeur principal ne donne pas sa plage DHCP' ?>">
            <span>IP disponibles</span>
            <b><?= $free_ips['free'] ?? '--' ?></b>
        </div>
    </div>

    <div class="stack">
    <?php if ($network['zabbix']['error']): ?>
        <div class="card notice">⚠️ <?= htmlspecialchars($network['zabbix']['error']) ?></div>
    <?php endif; ?>

    <div class="router-grid">
        <?php foreach ($network['routers'] as $ip => $router):
            $zabbix = $router_devices[$ip]['zabbix'] ?? [];
            $sys = $router['system'] ?? [];
            $uptime = $sys['uptime'] ?? null;
            // 100 % : tous les processeurs sont occupés
            $load = isset($sys['load'], $sys['cpus']) ? round(100 * $sys['load'][0] / $sys['cpus']) : null;
            $gauges = ['Charge' => [$load, 100], 'Mémoire' => [$sys['memory'] ?? null, 85]]; // valeur et seuil d'alerte, en %
        ?>
        <section class="card router-card<?= $router['reachable'] ? '' : ' card-bad' ?>">
            <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>📡</span></span><h2><?= !empty($zabbix['critical']) ? $critical_icon : '' ?><?= htmlspecialchars(($names_by_ip[$ip] ?? '') ?: 'Routeur') ?></h2><span class="dot dot-<?= $router['reachable'] ? 'online' : 'offline' ?>" role="img" aria-label="<?= $router['reachable'] ? 'En ligne' : 'Hors ligne' ?>"></span></div>
            <div class="router-body">
                <div class="entry-sub"><?= htmlspecialchars(implode(' · ', array_filter([$ip, $router_devices[$ip]['mac'] ?? '']))) ?></div>
                <?php if (!empty($sys['model'])): ?><div class="entry-sub"><?= htmlspecialchars($sys['model'] . ' · OpenWrt ' . $sys['version']) ?></div><?php endif; ?>
                <div class="chip-list">
                    <?php if (!$router['reachable']): ?>
                        <span class="chip chip-warn">Ne répond pas</span>
                    <?php elseif (!$router['login']): ?>
                        <span class="chip chip-warn">Accès refusé</span>
                    <?php else: ?>
                        <?php // Moins d'un jour : redémarrage récent, peut-être imprévu ?>
                        <span class="chip<?= $uptime !== null && $uptime < 86400 ? ' chip-warn' : '' ?>" title="<?= $uptime === null ? 'Droit system.info à ajouter au compte sur ce routeur' : 'Depuis le dernier redémarrage' ?>"><i>🔄</i> Allumé depuis <?= $uptime === null ? '--' : format_duration($uptime) ?></span>
                        <span class="chip"><i>📶</i> <?= count($router['wifi']) ?> en Wi-Fi</span>
                    <?php endif; ?>
                    <?= $not_in_zabbix($router_devices[$ip] ?? []) ?>
                    <?php if (($zabbix['ms'] ?? null) !== null): ?><span class="chip" title="Temps de réponse"><i>⏱️</i> <?= $zabbix['ms'] ?> ms</span><?php endif; ?>
                </div>
                <?php if ($router['login']): foreach ($gauges as $gauge_name => [$value, $limit]): ?>
                <div class="gauge<?= $value !== null && $value >= $limit ? ' gauge-warn' : '' ?>"<?= $gauge_name === 'Charge' && !empty($sys['load']) ? ' title="Load 1, 5 et 15 min : ' . implode(' · ', $sys['load']) . '"' : '' ?>>
                    <div class="gauge-head"><span><?= $gauge_name ?></span><b><?= $value ?? '--' ?> %</b></div>
                    <div class="gauge-bar"><div style="width: <?= min(100, $value ?? 0) ?>%;"></div></div>
                </div>
                <?php endforeach; endif; ?>
                <?php foreach ($router['reachable'] ? ($zabbix['alerts'] ?? []) : [] as $alert): ?>
                    <div class="entry-alert">⚠️ <?= htmlspecialchars($alert) ?></div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>

    <?php foreach ($groups as $status => $list): if (!$list) continue; ?>
    <section class="card<?= $group_info[$status]['card'] ?>">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span class="dot dot-<?= $status ?>"></span></span><h2><?= $group_info[$status]['title'] ?></h2><span class="badge badge-ember"><?= count($list) ?></span></div>
        <ul class="entry-list">
            <?php foreach ($list as $d): ?>
            <li class="entry">
                <div class="entry-main">
                    <div class="entry-name"><?= !empty($d['zabbix']['critical']) ? $critical_icon : '' ?><?= htmlspecialchars($d['name'] ?: ($d['label'] ?: 'Appareil sans nom')) ?></div>
                    <?php if ($d['label'] && $d['name']): ?><div class="entry-label"><?= htmlspecialchars($d['label']) ?></div><?php endif; ?>
                    <div class="entry-sub"><?= htmlspecialchars(implode(' · ', array_filter([implode(', ', $d['ips']), $d['mac']]))) ?></div>
                    <?= $not_in_zabbix($d) ?>
                    <?php if ($d['acked']): ?><div class="entry-sub">Acquitté le <?= date('d/m à H:i', $d['acked']) ?></div><?php endif; ?>
                    <?php foreach ($d['status'] === 'offline' ? [] : ($d['zabbix']['alerts'] ?? []) as $alert): // hors ligne : l'alerte répéterait le statut ?>
                        <div class="entry-alert">⚠️ <?= htmlspecialchars($alert) ?></div>
                    <?php endforeach; ?>
                </div>
                <div class="entry-side">
                    <?php if ($d['wifi']): $signal = $d['wifi']['signal']; ?>
                        <span class="chip<?= ($signal !== null && $signal < -75) ? ' chip-warn' : '' ?>"><i>📶</i> <?= $signal === null ? '--' : (int)$signal ?> dBm</span>
                        <span class="entry-sub"><?= htmlspecialchars(($names_by_ip[$d['wifi']['router']] ?? '') ?: $d['wifi']['router']) ?> · <?= $d['wifi']['band'] ?></span>
                    <?php endif; ?>
                    <?php if (($d['zabbix']['ms'] ?? null) !== null): ?><span class="entry-sub" title="Temps de réponse"><i>⏱️</i> <?= $d['zabbix']['ms'] ?> ms</span><?php endif; ?>
                    <?php if ($d['status'] !== 'online'): ?>
                        <button type="button" class="round-btn" aria-pressed="<?= $d['acked'] ? 'true' : 'false' ?>" data-key="<?= htmlspecialchars(network_ack_key($d)) ?>" onclick="toggleNetworkAck(this)" title="<?= $d['acked'] ? "Annuler l'acquittement" : "Acquitter : je sais qu'il est hors ligne" ?>" aria-label="Acquitter <?= htmlspecialchars($d['name'] ?: $d['label']) ?>">✓</button>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endforeach; ?>
    </div>

</div>

<?php include("footer.php"); ?>
