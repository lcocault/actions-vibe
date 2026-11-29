<?php
use App\Web\View;
$scheduleValues = $scheduleValues ?? [];
$scheduleErrors = $scheduleErrors ?? [];
$startValue = $scheduleValues['scheduled_start'] ?? ($task['scheduled_start'] !== null
    ? View::localDateTime($task['scheduled_start'])
    : '');
$endValue = $scheduleValues['scheduled_end'] ?? ($task['scheduled_end'] !== null
    ? View::localDateTime($task['scheduled_end'])
    : '');
$startError = $scheduleErrors['scheduled_start'] ?? null;
$endError = $scheduleErrors['scheduled_end'] ?? null;
?>
<form method="post" action="/tasks/<?= (int) $task['id'] ?>/schedule" class="task-form schedule-form"
      data-duration-minutes="<?= (int) ($task['duration_minutes'] ?? 0) ?>">
    <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
    <label for="scheduled-start">Début de planification (Europe/Paris)
        <input id="scheduled-start" type="datetime-local" name="scheduled_start" step="900" required
            value="<?= View::h($startValue) ?>"<?= $startError !== null ? ' aria-invalid="true" aria-describedby="scheduled-start-error"' : '' ?>>
    </label>
    <?php if ($startError !== null): ?><span id="scheduled-start-error" class="error" role="alert"><?= View::h($startError) ?></span><?php endif; ?>
    <div class="schedule-shortcuts" aria-label="Raccourcis de date">
        <button type="button" class="btn-small" data-date-offset="0" hidden>Aujourd’hui</button>
        <button type="button" class="btn-small" data-date-offset="1" hidden>Demain</button>
    </div>
    <label for="scheduled-end">Fin de planification (Europe/Paris)
        <input id="scheduled-end" type="datetime-local" name="scheduled_end" step="900" required
            value="<?= View::h($endValue) ?>"<?= $endError !== null ? ' aria-invalid="true" aria-describedby="scheduled-end-error"' : '' ?>>
    </label>
    <?php if ($endError !== null): ?><span id="scheduled-end-error" class="error" role="alert"><?= View::h($endError) ?></span><?php endif; ?>
    <?php $label = $task['status'] === 'scheduled' ? 'Modifier la planification' : 'Planifier'; ?>
    <button type="submit" class="icon-action has-tooltip" aria-label="<?= View::h($label) ?>"><?= View::iconContent('schedule', $label) ?></button>
</form>
