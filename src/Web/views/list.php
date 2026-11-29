<?php use App\Web\View; ?>
<h1>Actions</h1>
<details class="filter-panel"<?= $filters ? ' open' : '' ?>>
<summary>Filtres<?= $filters ? ' actifs' : '' ?></summary>
<form method="get" action="/" class="filters">
    <label>Catégorie
        <select name="category">
            <option value="">Toutes</option>
            <?php foreach (['Pro', 'Perso'] as $c): ?>
                <option value="<?= $c ?>"<?= ($filters['category'] ?? '') === $c ? ' selected' : '' ?>><?= $c ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Statut
        <select name="status">
            <option value="">Non terminées</option>
            <option value="all"<?= ($filters['status'] ?? '') === 'all' ? ' selected' : '' ?>>Toutes</option>
            <?php foreach (View::STATUS_LABELS as $value => $label): ?>
                <option value="<?= $value ?>"<?= ($filters['status'] ?? '') === $value ? ' selected' : '' ?>><?= View::h($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($filters): ?><a href="/">Réinitialiser</a><?php endif; ?>
</form>
</details>

<?php if ($tasks === []): ?>
    <p class="empty">Aucune tâche<?= $filters ? ' pour ces filtres' : '' ?>. <a href="/tasks/new">Créer la première</a>.</p>
<?php else: ?>
<div class="table-wrap task-table-wrap">
<table class="task-list task-table">
    <thead>
        <tr><th>Titre</th><th class="opt">Projet</th><th>Catégorie</th><th>Importance</th><th class="opt">Date butée</th><th class="opt">Durée</th><th>Statut</th><th class="opt">Planification</th><th class="opt">Prérequis</th><th class="opt">Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach ($tasks as $task): ?>
        <tr>
            <td><a href="/tasks/<?= (int) $task['id'] ?>"><?= View::h($task['title']) ?></a></td>
            <td class="opt project-name"><?= View::h($task['project'] ?? '') ?></td>
            <td><?= View::indicator('cat cat-' . strtolower($task['category']), strtolower($task['category']), $task['category']) ?></td>
            <td><?= View::indicator('imp imp-' . strtolower($task['importance']), 'importance-' . strtolower($task['importance']), $task['importance']) ?></td>
            <td class="opt <?= View::dueDateClass($task) ?>">
                <?= View::h(View::date($task['due_date'])) ?>
                <?php if ($task['recurrence']): ?><small title="Périodicité">↻ <?= View::h(View::RECURRENCE_LABELS[$task['recurrence']]) ?></small><?php endif; ?>
            </td>
            <td class="opt"><?= View::h(View::duration($task['duration_minutes'])) ?></td>
            <td><?php require __DIR__ . '/_badge.php'; ?></td>
            <td class="opt"><?php if ($task['scheduled_start'] !== null): ?>
                <?= View::h(View::dateTime($task['scheduled_start'])) ?> – <?= View::h(View::dateTime($task['scheduled_end'])) ?>
                <?php if ($task['overdue']): ?><small>Créneau dépassé</small><?php endif; ?>
            <?php endif; ?></td>
            <td class="opt">
                <?php foreach ($task['requirements'] as $req): ?>
                    <a class="req st-<?= View::h($req['status']) ?>" href="/tasks/<?= (int) $req['id'] ?>"><?= View::h($req['title']) ?></a>
                <?php endforeach; ?>
            </td>
            <td class="opt"><div class="actions">
                <?php $back = 'list'; require __DIR__ . '/_status_form.php'; ?>
                <a class="btn-small icon-action has-tooltip" href="/tasks/<?= (int) $task['id'] ?>/edit" aria-label="Modifier"><?= View::iconContent('edit', 'Modifier') ?></a>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
