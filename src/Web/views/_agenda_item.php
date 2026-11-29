<?php
$item = $entry['item'];
$isTask = $item['kind'] === 'task';
$notices = [];
if ($entry['continuesBeforeDay']) {
    $notices[] = 'Commence avant ce jour';
}
if ($entry['continuesAfterDay']) {
    $notices[] = 'Continue le jour suivant';
}
if ($entry['continuesBeforeHours'] ?? false) {
    $notices[] = 'Commence avant 07:00';
}
if ($entry['continuesAfterHours'] ?? false) {
    $notices[] = 'Continue après 21:00';
}
if ($isTask && $item['overdue']) {
    $notices[] = 'Créneau dépassé';
}
if ($item['conflict']) {
    $notices[] = 'Conflit avec ' . ($isTask ? 'une réunion' : 'une tâche');
}
$accessibleLabel = implode(', ', [
    $isTask ? 'Tâche' : 'Réunion',
    $item['title'],
    $item['category'],
    $entry['start']->format('d/m H:i') . '–' . $entry['end']->format('H:i'),
    ...$notices,
]);
?>
<article class="agenda-item <?= $isTask ? 'task' : 'meeting' ?><?= $item['conflict'] ? ' conflict' : '' ?><?= $isTask && $item['overdue'] ? ' overdue' : '' ?>"
    <?= $itemPlacement ?? '' ?>
    role="group" aria-label="<?= \App\Web\View::h($accessibleLabel) ?>" title="<?= \App\Web\View::h($accessibleLabel) ?>">
    <span class="agenda-label"><?= $isTask ? 'Tâche' : 'Réunion' ?> · <?= \App\Web\View::indicator('cat cat-' . strtolower($item['category']), strtolower($item['category']), $item['category']) ?></span>
    <div class="agenda-item-heading">
        <?php if ($isTask): ?><a class="agenda-title" href="/tasks/<?= (int) $item['id'] ?>"><?= \App\Web\View::h($item['title']) ?></a><?php else: ?><strong class="agenda-title"><?= \App\Web\View::h($item['title']) ?></strong><?php endif; ?>
        <time class="agenda-time"><?= \App\Web\View::h($entry['start']->format('H:i')) ?>–<?= \App\Web\View::h($entry['end']->format('H:i')) ?></time>
    </div>
    <?php foreach ($notices as $notice): ?>
        <small<?= $notice === 'Créneau dépassé' || str_starts_with($notice, 'Conflit avec') ? ' class="overdue"' : '' ?>><?= \App\Web\View::h($notice) ?></small>
    <?php endforeach; ?>
</article>
