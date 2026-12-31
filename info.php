<?php
include("header.php");

// Écrit une fois par jour par scripts/system_info.py
$info = json_decode((string)@file_get_contents(__DIR__ . '/data/system_info.json'), true);
$groups = is_array($info) ? $info['groups'] : [];
$info_age = is_array($info) ? time() - $info['time'] : null;

$levels = [
    'ok'      => ['title' => 'À jour',        'class' => 'text-green', 'icon' => '🟢'],
    'warn'    => ['title' => 'Pas à jour',    'class' => 'info-warn',  'icon' => '🟠'],
    'danger'  => ['title' => 'Exploit connu', 'class' => 'net-red',    'icon' => '🔴'],
    'unknown' => ['title' => 'Non vérifié',   'class' => 'net-grey',   'icon' => '⚪']
];
$counts = array_count_values(array_column(array_merge([], ...array_column($groups, 'items')), 'level'));

/** Liens vers les fiches des failles, les 3 plus récentes en premier */
$cve_links = function(array $cves) {
    $links = array_map(fn($cve) => '<a href="https://nvd.nist.gov/vuln/detail/' . urlencode($cve) . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($cve) . '</a>', array_slice($cves, 0, 3));
    return implode(', ', $links) . (count($cves) > 3 ? ' et ' . (count($cves) - 3) . ' de plus' : '');
};
?>

<div class="container">

    <?php if (!$groups): ?>
        <div class="room-card net-notice">⚠️ Aucune donnée : scripts/system_info.py n'a pas encore été lancé.</div>
    <?php else: ?>

    <div class="sha-counters-grid net-counters">
        <?php foreach ($levels as $level => $l): ?>
        <div class="room-card strom-counter">
            <div class="strom-counter-name"><?= mb_strtoupper($l['title']) ?></div>
            <div class="strom-counter-value <?= $l['class'] ?>"><?= $counts[$level] ?? 0 ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if ($info_age > 2 * 86400): ?>
        <div class="room-card net-notice">⚠️ Dernière vérification il y a <?= floor($info_age / 86400) ?> jours : ces informations ne sont plus sûres.</div>
    <?php endif; ?>
    <?php if ($info['errors']): ?>
        <div class="room-card net-notice">⚠️ Certaines sources n'ont pas répondu : la vérification est incomplète.</div>
    <?php endif; ?>

    <?php foreach ($groups as $group): ?>
    <div class="room-card net-card">
        <div class="room-head">
            <div class="room-title"><span><?= $group['icon'] ?></span> <?= htmlspecialchars(mb_strtoupper($group['title'])) ?></div>
            <?php if ($group['ip']): ?><span class="badge badge-blue"><?= htmlspecialchars($group['ip']) ?></span><?php endif; ?>
        </div>
        <div class="room-body net-list">
            <?php foreach ($group['items'] as $item): ?>
            <div class="dev-row net-row">
                <div class="net-main">
                    <div class="net-name"><?= $levels[$item['level']]['icon'] ?> <?= htmlspecialchars($item['name']) ?></div>
                    <?php $sub = array_filter([$item['model'] ?? '', ($item['ip'] ?? '') !== $item['name'] ? ($item['ip'] ?? '') : '']); ?>
                    <?php if ($sub): ?><div class="net-sub"><?= htmlspecialchars(implode(' · ', $sub)) ?></div><?php endif; ?>
                    <?php if ($item['attacked']): ?><div class="net-alert net-red">🚨 Déjà utilisé dans de vraies attaques : <?= $cve_links($item['attacked']) ?></div><?php endif; ?>
                    <?php if ($item['exploit']): ?><div class="net-alert net-red">⚠️ Code d'attaque public : <?= $cve_links($item['exploit']) ?></div><?php endif; ?>
                    <?php foreach ($item['notes'] as $note): ?><div class="net-sub <?= $item['level'] === 'unknown' ? '' : 'info-warn' ?>"><?= htmlspecialchars($note) ?></div><?php endforeach; ?>
                </div>
                <div class="net-info">
                    <span class="badge-info <?= ['ok' => 'badge-blue', 'warn' => 'badge-orange', 'danger' => 'info-badge-red'][$item['level']] ?? '' ?>"><?= htmlspecialchars($item['version'] ?: '--') ?></span>
                    <?php if ($item['latest']): ?><span class="net-sub">→ <?= htmlspecialchars($item['latest']) ?></span><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

    <div class="net-sub info-footer">Vérifié le <?= date('d/m/Y à H:i', $info['time']) ?> · Sources : endoflife.date, GitHub, Debian, NVD, CISA, Exploit-DB</div>
    <?php endif; ?>

</div>

<?php include("footer.php"); ?>
