<?php
// Ordres traités AVANT header.php : la réponse doit être du JSON pur
require_once("core/functions.php");

$tasks_file = __DIR__ . '/data/tasks.json';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    handle_task_ajax_request($tasks_file, $_POST);
}

$all_tasks = load_tasks($tasks_file); // null : fichier illisible
$tasks_by_room = $all_tasks ?? [];

// Objectifs du jour : choisis une fois par jour, puis gardés
$daily_file = __DIR__ . '/data/daily_tasks_cache.json';
$daily = json_decode((string)@file_get_contents($daily_file), true);
$picked = ($daily['date'] ?? '') === date('Y-m-d') ? ($daily['tasks'] ?? []) : [];
if (!$picked && ($picked = pick_daily_tasks($tasks_by_room))) {
    file_put_contents($daily_file, json_encode(['date' => date('Y-m-d'), 'tasks' => $picked], JSON_PRETTY_PRINT));
}
// Faits si la tâche a été validée aujourd'hui ; les tâches supprimées disparaissent
$goals = [];
foreach ($picked as $goal) {
    $t = $tasks_by_room[$goal['room']][$goal['id']] ?? null;
    if ($t !== null) $goals[] = ['label' => $t['label'], 'room' => $goal['room'], 'done' => $t['last_done'] >= strtotime('today')];
}
$goals_done = count(array_filter($goals, fn($g) => $g['done']));

include("header.php");

// Score d'une pièce et de la maison : moyenne des tâches, pondérée par leur effort
$average = fn($sum, $effort) => $effort > 0 ? round($sum / $effort) : 100;
$cards = [];
$total = ['sum' => 0, 'effort' => 0];
foreach ($rooms as $name => $data) {
    if ($name === 'System' || $name === 'Defaults') continue;
    $tasks = $tasks_by_room[$name] ?? [];
    $sum = $effort_sum = 0;
    foreach ($tasks as &$t) {
        $t['effort'] = max(1, min(5, (int)($t['effort'] ?? 1)));
        $t['score'] = get_task_score($t);
        // Une tâche très en retard compte au pire pour -100 % ; le tri utilise le score réel
        $sum += max(-100, $t['score']) * $t['effort'];
        $effort_sum += $t['effort'];
    }
    unset($t);
    uasort($tasks, fn($a, $b) => [$a['score'], $a['effort']] <=> [$b['score'], $b['effort']]);
    $total['sum'] += $sum;
    $total['effort'] += $effort_sum;
    $cards[$name] = ['icon' => $data['icon'] ?? '🏠', 'wide' => !empty($data['wide_display']), 'score' => $average($sum, $effort_sum), 'tasks' => $tasks];
}
// Maison en premier, puis les pièces qui ont le plus de tâches
uksort($cards, fn($a, $b) => [$b === 'Maison', count($cards[$b]['tasks'])] <=> [$a === 'Maison', count($cards[$a]['tasks'])]);

$house_score = $average($total['sum'], $total['effort']);
$units = ['d' => 'j', 'w' => 'sem', 'm' => 'mois'];
$text = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES);
/** Barre de propreté ; hachurée en dessous de 0 % */
$bar = fn($score) => '<div class="gauge-bar' . ($score < 0 ? ' gauge-debt' : '') . '"><div style="width: ' . max(0, min(100, $score)) . '%;"></div></div>';
?>

<div class="ember">

    <?php if ($all_tasks === null): ?>
        <div class="card notice house-card">⚠️ Fichier des tâches illisible. Les modifications sont bloquées ; copies de secours dans data/tasks_backups.</div>
    <?php endif; ?>

    <section class="card house-card <?= get_task_level($house_score) ?><?= $house_score < 0 ? ' card-bad' : '' ?>">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>🧹</span></span><h2>Propreté générale</h2></div>
        <div class="house-body">
            <div class="house-score">
                <div class="reading"><?= $house_score ?><span>%</span></div>
                <?php if ($house_score < 0): ?><small>Dette</small><?php endif; ?>
            </div>
            <div class="house-main">
                <?= $bar($house_score) ?>
                <?php if ($goals): ?>
                <div class="goals">
                    <b><?= $goals_done === count($goals) ? '🎉 Objectifs du jour terminés !' : "🎯 Objectifs du jour ($goals_done/" . count($goals) . ')' ?></b>
                    <?php foreach ($goals as $goal): ?>
                    <span class="chip<?= $goal['done'] ? ' goal-done' : '' ?>"><?= $goal['done'] ? '✅ ' : '' ?><span><?= $text($goal['label']) ?></span> <small><?= $text($goal['room']) ?></small></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <div class="card-grid">
        <?php foreach ($cards as $name => $card): ?>
        <section class="card<?= $card['wide'] ? ' card-wide' : '' ?>" data-room="<?= $text($name) ?>">
            <div class="<?= get_task_level($card['score']) ?>">
                <div class="card-head">
                    <span class="icon-tile" aria-hidden="true"><span><?= $card['icon'] ?></span></span><h2><?= $text($name) ?></h2>
                    <span class="badge badge-ember badge-level"><?= $card['score'] ?> %</span>
                    <button type="button" class="round-btn" onclick="promptNewTask(this)" title="Nouvelle tâche" aria-label="Nouvelle tâche : <?= $text($name) ?>">+</button>
                </div>
                <div class="room-gauge"><?= $bar($card['score']) ?></div>
            </div>
            <ul class="entry-list">
                <?php foreach ($card['tasks'] as $id => $t):
                    $freq = $t['freq_value'] ?? $t['freq'] ?? 1;
                    $unit = isset($units[$t['freq_unit'] ?? '']) ? $t['freq_unit'] : 'd';
                    $comment = $t['comment'] ?? '';
                    $label = $text($t['label']);
                ?>
                <li class="entry task <?= get_task_level($t['score']) ?>" data-id="<?= $text($id) ?>" data-label="<?= $label ?>" data-effort="<?= $t['effort'] ?>" data-freq="<?= $text($freq) ?>" data-unit="<?= $unit ?>" data-comment="<?= $text($comment) ?>" data-last-done="<?= (int)$t['last_done'] ?>">
                    <div class="entry-main">
                        <div class="entry-name"><?= $label ?></div>
                        <?php if ($comment !== ''): ?><div class="entry-label">💬 <?= $text($comment) ?></div><?php endif; ?>
                        <div class="entry-sub"><i class="task-stars" role="img" aria-label="Effort <?= $t['effort'] ?> sur 5"><?= str_repeat('⭐', $t['effort']) ?></i> <span title="Fréquence"><i>🔄</i> <?= $text($freq) . ' ' . $units[$unit] ?></span> <span title="Temps depuis la dernière fois"><i>⌛</i> <?= round((time() - $t['last_done']) / 86400, 1) ?> j</span></div>
                        <?= $bar($t['score']) ?>
                    </div>
                    <div class="task-actions">
                        <button type="button" class="round-btn task-done" onclick="doneTask(this)" title="Fait !" aria-label="Fait : <?= $label ?>">✓</button>
                        <button type="button" class="round-btn" onclick="editTask(this)" title="Modifier" aria-label="Modifier : <?= $label ?>"><i>✏️</i></button>
                        <button type="button" class="round-btn task-delete" onclick="deleteTask(this)" title="Supprimer" aria-label="Supprimer : <?= $label ?>"><i>🗑️</i></button>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endforeach; ?>
    </div>

    <?php // <dialog> : Échap et le blocage de la page sont gérés par le navigateur ?>
    <dialog id="taskModal" class="card task-dialog" aria-labelledby="modalTitle">
        <div class="card-head"><span class="icon-tile" aria-hidden="true"><span>🧹</span></span><h2 id="modalTitle">Tâche</h2></div>
        <form id="taskForm" onsubmit="submitTaskForm(event)">
            <input type="hidden" name="action">
            <input type="hidden" name="room">
            <input type="hidden" name="id">
            <label>Titre <input type="text" name="label" required class="field"></label>
            <div class="form-row">
                <label>Effort (1 à 5) <input type="number" name="effort" min="1" max="5" value="1" required class="field"></label>
                <label>Fréquence <input type="number" name="freq_value" min="1" value="1" required class="field"></label>
                <label>Unité
                    <select name="freq_unit" class="field">
                        <option value="d">Jours</option>
                        <option value="w">Semaines</option>
                        <option value="m">Mois</option>
                    </select>
                </label>
            </div>
            <label>Dernière fois <input type="datetime-local" name="last_done" required class="field"></label>
            <label>Commentaire (facultatif) <input type="text" name="comment" class="field"></label>
            <div class="form-actions">
                <button type="button" class="device-btn" onclick="this.closest('dialog').close()">Annuler</button>
                <button type="submit" class="device-btn btn-primary">Enregistrer</button>
            </div>
        </form>
    </dialog>

</div>

<?php include("footer.php"); ?>
