<?php
use App\Web\View;
$scheduleValues = $scheduleValues ?? [];
$startValue = $scheduleValues['scheduled_start'] ?? ($task['scheduled_start'] !== null
    ? View::localDateTime($task['scheduled_start'])
    : '');
$endValue = $scheduleValues['scheduled_end'] ?? ($task['scheduled_end'] !== null
    ? View::localDateTime($task['scheduled_end'])
    : '');
?>
<form method="post" action="/tasks/<?= (int) $task['id'] ?>/schedule" class="task-form">
    <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
    <label>Début de planification (Europe/Paris)
        <input type="datetime-local" name="scheduled_start" step="1" required value="<?= View::h($startValue) ?>">
    </label>
    <label>Fin de planification (Europe/Paris)
        <input type="datetime-local" name="scheduled_end" step="1" required value="<?= View::h($endValue) ?>">
    </label>
    <?php $label = $task['status'] === 'scheduled' ? 'Modifier la planification' : 'Planifier'; ?>
    <button type="submit" class="icon-action has-tooltip" aria-label="<?= View::h($label) ?>"><?= View::iconContent('schedule', $label) ?></button>
</form>
