<?php use App\Web\View; ?>
<h1>Projets</h1>
<p class="muted">La catégorie d'un projet (Pro ou Perso) s'applique à toutes ses tâches.</p>
<p><a class="btn" href="/projects/new">+ Nouveau projet</a></p>
<?php if ($projects === []): ?>
    <p class="empty">Aucun projet configuré.</p>
<?php else: ?>
<div class="table-wrap">
<table>
    <thead><tr><th>Nom</th><th>Catégorie</th><th>Tâches</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($projects as $p): ?>
        <tr>
            <td><a href="/projects/<?= (int) $p['id'] ?>"><?= View::h($p['name']) ?></a></td>
            <td><?= View::indicator('cat cat-' . strtolower($p['category']), strtolower($p['category']), $p['category']) ?></td>
            <td><?= (int) $p['task_count'] ?></td>
            <td class="actions">
                <a class="btn-small icon-action has-tooltip" href="/projects/<?= (int) $p['id'] ?>/edit" aria-label="Modifier"><?= View::iconContent('edit', 'Modifier') ?></a>
                <form method="post" action="/projects/<?= (int) $p['id'] ?>/delete" class="inline" onsubmit="return confirm('Supprimer ce projet ?');">
                    <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
                    <button type="submit" class="btn-small danger icon-action has-tooltip" aria-label="Supprimer"><?= View::iconContent('delete', 'Supprimer') ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
