<?php use App\Web\View; ?>
<?= View::indicator('badge st-' . $task['status'], match ($task['status']) {
    'a_faire' => 'todo', 'scheduled' => 'scheduled', 'en_cours' => 'progress', 'terminee' => 'done',
}, View::STATUS_LABELS[$task['status']]) ?><?php if (View::isBlocked($task)): ?> <?= View::indicator('badge st-bloquee', 'blocked', 'Bloquée — Des prérequis ne sont pas terminés') ?><?php endif; ?>
