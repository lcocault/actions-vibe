<?php use App\Web\View; ?>
<h1>Agenda</h1>
<div class="agenda-nav">
    <a class="btn-small" href="/agenda?semaine=<?= View::h($previousWeek) ?>">← Semaine précédente</a>
    <strong>Semaine <?= View::h($week) ?></strong>
    <a class="btn-small" href="/agenda?semaine=<?= View::h($nextWeek) ?>">Semaine suivante →</a>
</div>
<?php if ($week !== $todayWeek): ?>
    <p><a href="/agenda?semaine=<?= View::h($todayWeek) ?>">Aujourd'hui</a></p>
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
            <?php $start = new \DateTimeImmutable($isTask ? $item['scheduled_start'] : $item['starts_at']); ?>
            <?php $end = new \DateTimeImmutable($isTask ? $item['scheduled_end'] : $item['ends_at']); ?>
            <article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>">
                <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= View::h($item['category']) ?></span>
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
