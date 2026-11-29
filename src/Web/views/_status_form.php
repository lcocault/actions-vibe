<?php
use App\Web\View;
/** Boutons de transition de statut. Variables : $task, $csrf, $back */
$transitions = match ($task['status']) {
    'a_faire' => [['en_cours', 'Démarrer', 'start'], ['terminee', 'Terminer', 'finish']],
    'scheduled' => [['en_cours', 'Démarrer', 'start'], ['terminee', 'Terminer', 'finish'], ['a_faire', 'Déplanifier', 'unschedule']],
    'en_cours' => [['terminee', 'Terminer', 'finish'], ['a_faire', 'Abandonner', 'abandon']],
    'terminee' => [['a_faire', 'Rouvrir', 'reopen']],
    default => [],
};
?>
<?php foreach ($transitions as [$target, $label, $icon]): ?>
    <form method="post" action="/tasks/<?= (int) $task['id'] ?>/status" class="inline">
        <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
        <input type="hidden" name="status" value="<?= View::h($target) ?>">
        <input type="hidden" name="back" value="<?= View::h($back) ?>">
        <button type="submit" class="btn-small icon-action has-tooltip" aria-label="<?= View::h($label) ?>"><?= View::iconContent($icon, $label) ?></button>
    </form>
<?php endforeach; ?>
