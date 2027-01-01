<?php
include("header.php");

// Écrit une fois par jour par scripts/system_info.py
$info = json_decode((string)@file_get_contents(__DIR__ . '/data/system_info.json'), true);
$groups = is_array($info) ? $info['groups'] : [];
$info_age = is_array($info) ? time() - $info['time'] : null;

// dot, chip : couleurs de l'élément ; counter : couleur du compteur s'il n'est pas à zéro
$levels = [
    'ok'      => ['title' => 'À jour',        'dot' => 'dot-online',  'chip' => '',           'counter' => 'counter-good'],
    'warn'    => ['title' => 'Pas à jour',    'dot' => 'dot-warn',    'chip' => ' chip-warn', 'counter' => 'counter-warn'],
    'danger'  => ['title' => 'Exploit connu', 'dot' => 'dot-offline', 'chip' => ' chip-bad',  'counter' => 'counter-bad'],
    'unknown' => ['title' => 'Non vérifié',   'dot' => '',            'chip' => '',           'counter' => '']
];
$counts = array_count_values(array_column(array_merge([], ...array_column($groups, 'items')), 'level'));

/** Liens vers les fiches des failles, les 3 plus récentes en premier */
$cve_links = function(array $cves) {
    $links = array_map(fn($cve) => '<a href="https://nvd.nist.gov/vuln/detail/' . urlencode($cve) . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($cve) . '</a>', array_slice($cves, 0, 3));
    return implode(', ', $links) . (count($cves) > 3 ? ' et ' . (count($cves) - 3) . ' de plus' : '');
};
?>

<div class="ember">

    <?php if (!$groups): ?>
        <div class="card notice">⚠️ Aucune donnée : scripts/system_info.py n'a pas encore été lancé.</div>
    <?php else: ?>

    <div class="action-grid action-grid-4">
        <?php foreach ($levels as $level => $l): $count = $counts[$level] ?? 0; ?>
        <div class="card counter<?= $count ? ' ' . $l['counter'] : '' ?>">
            <span><?= $l['title'] ?></span>
            <b><?= $count ?></b>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="stack">
    <?php if ($info_age > 2 * 86400): ?>
        <div class="card notice">⚠️ Dernière vérification il y a <?= floor($info_age / 86400) ?> jours : ces informations ne sont plus sûres.</div>
    <?php endif; ?>
    <?php if ($info['errors']): ?>
        <div class="card notice">⚠️ Certaines sources n'ont pas répondu : la vérification est incomplète.</div>
    <?php endif; ?>

    <?php foreach ($groups as $group):
        $group_counts = array_count_values(array_column($group['items'], 'level'));
        $to_review = ($group_counts['warn'] ?? 0) + ($group_counts['danger'] ?? 0);
        // « À jour » seulement si tout a pu être vérifié
        $badge = match (true) {
            $to_review > 0                     => ['badge-warn', $to_review . ' à revoir'],
            empty($group_counts['ok'])         => ['badge-none', 'Non vérifié'],
            !empty($group_counts['unknown'])   => ['badge-none', 'Incomplet'],
            default                            => ['badge-good', 'À jour']
        };
    ?>
    <section class="card<?= !empty($group_counts['danger']) ? ' card-bad' : '' ?>">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span><?= $group['icon'] ?></span></span><h2><?= htmlspecialchars($group['title']) ?><?php if ($group['ip']): ?> <small><?= htmlspecialchars($group['ip']) ?></small><?php endif; ?></h2><span class="badge badge-ember <?= $badge[0] ?>"><?= $badge[1] ?></span></div>
        <ul class="entry-list">
            <?php foreach ($group['items'] as $item): $l = $levels[$item['level']]; ?>
            <li class="entry">
                <span class="dot <?= $l['dot'] ?>" role="img" aria-label="<?= $l['title'] ?>" title="<?= $l['title'] ?>"></span>
                <div class="entry-main">
                    <div class="entry-name"><?= htmlspecialchars($item['name']) ?></div>
                    <?php $sub = array_filter([$item['model'] ?? '', ($item['ip'] ?? '') !== $item['name'] ? ($item['ip'] ?? '') : '']); ?>
                    <?php if ($sub): ?><div class="entry-sub"><?= htmlspecialchars(implode(' · ', $sub)) ?></div><?php endif; ?>
                    <?php if ($item['attacked']): ?><div class="entry-alert entry-danger">🚨 Déjà utilisé dans de vraies attaques : <?= $cve_links($item['attacked']) ?></div><?php endif; ?>
                    <?php if ($item['exploit']): ?><div class="entry-alert entry-danger">⚠️ Code d'attaque public : <?= $cve_links($item['exploit']) ?></div><?php endif; ?>
                    <?php foreach ($item['notes'] as $note): ?><div class="<?= $item['level'] === 'unknown' ? 'entry-sub' : 'entry-alert' ?>"><?= htmlspecialchars($note) ?></div><?php endforeach; ?>
                </div>
                <div class="entry-side">
                    <span class="chip<?= $l['chip'] ?>"><?= htmlspecialchars($item['version'] ?: '--') ?></span>
                    <?php if ($item['latest']): ?><span class="entry-sub" title="Dernière version">→ <?= htmlspecialchars($item['latest']) ?></span><?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endforeach; ?>

    <div class="entry-sub info-sources">Vérifié le <?= date('d/m/Y à H:i', $info['time']) ?> · Sources : endoflife.date, GitHub, Debian, NVD, CISA, Exploit-DB</div>
    </div>
    <?php endif; ?>

</div>

<?php include("footer.php"); ?>
