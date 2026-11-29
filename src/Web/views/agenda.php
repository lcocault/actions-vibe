<?php use App\Web\View; ?>
<h1>Agenda</h1>
<form method="get" action="/agenda" class="filters">
    <input type="hidden" name="semaine" value="<?= View::h($week) ?>">
    <label>Catégorie
        <select name="categorie">
            <option value="">Toutes</option>
            <?php foreach (['Pro', 'Perso'] as $value): ?>
                <option value="<?= $value ?>"<?= $category === $value ? ' selected' : '' ?>><?= $value ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit">Filtrer</button>
    <?php if ($category !== null): ?><a href="/agenda?semaine=<?= View::h($week) ?>">Toutes</a><?php endif; ?>
</form>
<div class="agenda-nav">
    <?php $filter = $category === null ? '' : '&amp;categorie=' . rawurlencode($category); ?>
    <a class="btn-small" href="/agenda?semaine=<?= View::h($previousWeek) ?><?= $filter ?>">← Semaine précédente</a>
    <strong>Semaine <?= View::h($week) ?></strong>
    <a class="btn-small" href="/agenda?semaine=<?= View::h($nextWeek) ?><?= $filter ?>">Semaine suivante →</a>
</div>
<?php if ($week !== $todayWeek): ?>
    <p><a href="/agenda?semaine=<?= View::h($todayWeek) ?><?= $filter ?>">Aujourd'hui</a></p>
<?php endif; ?>
<?php if (!$hasItems): ?>
    <p class="empty">Aucune réunion ni tâche planifiée cette semaine.</p>
<?php else: ?>
<div class="agenda-days">
<?php foreach ($days as $day): ?>
    <section class="agenda-day">
        <h2><?= View::h($day['date']->format('D d/m')) ?></h2>
        <?php if ($day['items'] === []): ?>
            <p class="muted">Aucun élément</p>
        <?php endif; ?>
        <?php foreach ($day['items'] as $item): ?>
            <?php $isTask = $item['kind'] === 'task'; ?>
            <?php $start = new \DateTimeImmutable($item['starts_at']); ?>
            <?php $end = new \DateTimeImmutable($item['ends_at']); ?>
            <article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>">
                <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= View::indicator('cat cat-' . strtolower($item['category']), strtolower($item['category']), $item['category']) ?></span>
                <?php if ($isTask): ?><a href="/tasks/<?= (int) $item['id'] ?>"><?= View::h($item['title']) ?></a><?php else: ?><strong><?= View::h($item['title']) ?></strong><?php endif; ?>
                <small><?= View::h($start->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i')) ?>–<?= View::h($end->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i')) ?></small>
                <?php if ($isTask && $item['overdue']): ?><small class="overdue">Créneau dépassé</small><?php endif; ?>
                <?php if ($item['conflict']): ?><small class="overdue">Conflit avec <?= $isTask ? 'une réunion' : 'une tâche' ?></small><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
<?php endforeach; ?>
</div>
<?php endif; ?>
