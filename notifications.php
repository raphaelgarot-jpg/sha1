<?php
include("header.php");

// Journal écrit par scripts/sha_push.py à chaque envoi
$days = get_notifications();
?>

<div class="ember">
    <div class="stack">
    <?php if (!$days): ?>
        <div class="card notice">Aucune notification envoyée depuis la création du journal.</div>
    <?php endif; ?>

    <?php foreach ($days as $day => $notifications): ?>
    <section class="card">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>🔔</span></span><h2><?= esc($day) ?></h2><span class="badge badge-ember"><?= count($notifications) ?></span></div>
        <ul class="entry-list notif-list">
            <?php foreach ($notifications as $n):
                $failed = count(array_filter(array_column($n['devices'], 'error')));
                [$dot, $status] = match (true) {
                    $failed === count($n['devices']) => ['dot-offline', 'Non envoyée'],
                    $failed > 0                      => ['dot-warn', 'Envoyée à une partie des appareils'],
                    default                          => ['dot-online', 'Envoyée']
                };
            ?>
            <li class="entry">
                <span class="dot <?= $dot ?>" role="img" aria-label="<?= $status ?>" title="<?= $status ?>"></span>
                <div class="entry-main">
                    <div class="entry-name"><?= esc($n['body']) ?></div>
                    <div class="entry-sub"><?= esc($n['title']) ?></div>
                    <?php if (!$n['devices']): ?><div class="entry-alert"><?= esc($n['error'] ?? 'Aucun appareil enregistré') ?></div><?php endif; ?>
                    <div class="chip-list">
                        <?php foreach ($n['devices'] as $d): ?>
                        <span class="chip<?= $d['error'] ? ' chip-bad' : '' ?>"><?= $d['error'] ? '⚠️ ' : '✓ ' ?><?= esc(get_push_device_name($d)) ?><?= $d['error'] ? ' · ' . esc($d['error']) : '' ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="entry-side"><span class="chip"><?= date('H:i', $n['time']) ?></span></div>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endforeach; ?>

    <div class="entry-sub info-sources">« Envoyée » : acceptée par le service push. Un appareil éteint la reçoit s'il se rallume dans les 6 heures.</div>
    </div>
</div>

<?php include("footer.php"); ?>
