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
<?php if (!$hasItems): ?><p class="empty">Aucune réunion ni tâche planifiée cette semaine.</p><?php endif; ?>
<div class="agenda-calendar" role="group" aria-label="Calendrier hebdomadaire">
    <div class="agenda-calendar-corner" aria-hidden="true"></div>
    <div class="agenda-time-axis" aria-hidden="true">
        <?php foreach ($timeLabels as $hour): ?><span><?= sprintf('%02d:00', $hour) ?></span><?php endforeach; ?>
        <span class="agenda-time-end">21:00</span>
    </div>
    <?php foreach ($days as $index => $day): ?>
        <?php $dayColumn = (int) $index + 2; $dayId = 'agenda-day-' . $day['date']->format('Y-m-d'); ?>
        <section class="agenda-day" data-date="<?= View::h($day['date']->format('Y-m-d')) ?>" style="--day-column: <?= $dayColumn ?>" role="group" aria-labelledby="<?= View::h($dayId) ?>">
            <h2 id="<?= View::h($dayId) ?>"><?= View::h($day['date']->format('D d/m')) ?></h2>
            <?php if ($day['beforeItems'] !== []): ?>
                <div class="agenda-off-hours before" style="grid-column: var(--day-column); grid-row: 2">
                    <strong>Avant 07:00</strong>
                    <?php foreach ($day['beforeItems'] as $entry): ?>
                        <?php $item = $entry['item']; $isTask = $item['kind'] === 'task'; ?>
                        <?php $start = $entry['start']; $end = $entry['end']; ?>
                        <article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>">
                            <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= View::indicator('cat cat-' . strtolower($item['category']), strtolower($item['category']), $item['category']) ?></span>
                            <?php if ($isTask): ?><a href="/tasks/<?= (int) $item['id'] ?>"><?= View::h($item['title']) ?></a><?php else: ?><strong><?= View::h($item['title']) ?></strong><?php endif; ?>
                            <small><?= View::h($start->format('H:i')) ?>–<?= View::h($end->format('H:i')) ?></small>
                            <?php if ($entry['continuesBeforeDay']): ?><small>Commence avant ce jour</small><?php endif; ?>
                            <?php if ($entry['continuesAfterDay']): ?><small>Continue le jour suivant</small><?php endif; ?>
                            <?php if ($isTask && $item['overdue']): ?><small class="overdue">Créneau dépassé</small><?php endif; ?>
                            <?php if ($item['conflict']): ?><small class="overdue">Conflit avec <?= $isTask ? 'une réunion' : 'une tâche' ?></small><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="agenda-timeline" style="--lanes: <?= (int) $day['laneCount'] ?>; grid-column: var(--day-column); grid-row: 3">
                <?php if ($day['currentMinute'] !== null): ?>
                    <span class="agenda-now" style="--minute: <?= (int) $day['currentMinute'] ?>" role="img" aria-label="Heure actuelle"></span>
                <?php endif; ?>
                <?php foreach ($day['items'] as $entry): ?>
                    <?php $item = $entry['item']; $isTask = $item['kind'] === 'task'; ?>
                    <article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>"
                        style="grid-row: <?= (int) $entry['gridStart'] ?> / <?= (int) $entry['gridEnd'] ?>; grid-column: <?= (int) $entry['lane'] + 1 ?>">
                        <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= View::indicator('cat cat-' . strtolower($item['category']), strtolower($item['category']), $item['category']) ?></span>
                        <?php if ($isTask): ?><a href="/tasks/<?= (int) $item['id'] ?>"><?= View::h($item['title']) ?></a><?php else: ?><strong><?= View::h($item['title']) ?></strong><?php endif; ?>
                        <small><?= View::h($entry['start']->format('H:i')) ?>–<?= View::h($entry['end']->format('H:i')) ?></small>
                        <?php if ($entry['continuesBeforeDay']): ?><small>Commence avant ce jour</small><?php endif; ?>
                        <?php if ($entry['continuesAfterDay']): ?><small>Continue le jour suivant</small><?php endif; ?>
                        <?php if ($entry['continuesBeforeHours']): ?><small>Commence avant 07:00</small><?php endif; ?>
                        <?php if ($entry['continuesAfterHours']): ?><small>Continue après 21:00</small><?php endif; ?>
                        <?php if ($isTask && $item['overdue']): ?><small class="overdue">Créneau dépassé</small><?php endif; ?>
                        <?php if ($item['conflict']): ?><small class="overdue">Conflit avec <?= $isTask ? 'une réunion' : 'une tâche' ?></small><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($day['afterItems'] !== []): ?>
                <div class="agenda-off-hours after" style="grid-column: var(--day-column); grid-row: 4">
                    <strong>Après 21:00</strong>
                    <?php foreach ($day['afterItems'] as $entry): ?>
                        <?php $item = $entry['item']; $isTask = $item['kind'] === 'task'; ?>
                        <?php $start = $entry['start']; $end = $entry['end']; ?>
                        <article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>">
                            <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= View::indicator('cat cat-' . strtolower($item['category']), strtolower($item['category']), $item['category']) ?></span>
                            <?php if ($isTask): ?><a href="/tasks/<?= (int) $item['id'] ?>"><?= View::h($item['title']) ?></a><?php else: ?><strong><?= View::h($item['title']) ?></strong><?php endif; ?>
                            <small><?= View::h($start->format('H:i')) ?>–<?= View::h($end->format('H:i')) ?></small>
                            <?php if ($entry['continuesBeforeDay']): ?><small>Commence avant ce jour</small><?php endif; ?>
                            <?php if ($entry['continuesAfterDay']): ?><small>Continue le jour suivant</small><?php endif; ?>
                            <?php if ($isTask && $item['overdue']): ?><small class="overdue">Créneau dépassé</small><?php endif; ?>
                            <?php if ($item['conflict']): ?><small class="overdue">Conflit avec <?= $isTask ? 'une réunion' : 'une tâche' ?></small><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
