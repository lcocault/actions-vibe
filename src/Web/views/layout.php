<?php
use App\Web\View;
$activeNav = match ($view) {
    'list' => ($data['filters']['status'] ?? '') === 'en_cours' ? 'progress' : 'actions',
    'show' => 'actions',
    'form' => ($data['task'] ?? null) === null ? 'new' : 'actions',
    'matrix' => 'matrix',
    'agenda' => 'agenda',
    'projects', 'project_show', 'project_form' => 'projects',
    default => '',
};
?>
<!doctype html>
<html lang="fr" data-theme="<?= View::h($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= View::h($title) ?> — Gestionnaire d'actions</title>
    <link rel="stylesheet" href="/assets/portal.css">
    <script src="/assets/schedule.js" defer></script>
</head>
<body>
<header class="top">
    <a class="brand" href="/">Gestionnaire d'actions</a>
    <nav>
        <a <?= $activeNav === 'actions' ? 'aria-current="page" ' : '' ?>href="/">Actions</a>
        <a <?= $activeNav === 'progress' ? 'aria-current="page" ' : '' ?>href="/?status=en_cours">En cours</a>
        <a <?= $activeNav === 'matrix' ? 'aria-current="page" ' : '' ?>href="/matrix">Matrice globale</a>
        <a <?= $activeNav === 'agenda' ? 'aria-current="page" ' : '' ?>href="/agenda">Agenda</a>
        <a <?= $activeNav === 'projects' ? 'aria-current="page" ' : '' ?>href="/projects">Projets</a>
        <a class="btn" <?= $activeNav === 'new' ? 'aria-current="page" ' : '' ?>href="/tasks/new">+ Nouvelle tâche</a>
        <form class="theme-form" method="post" action="/theme">
            <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
            <input type="hidden" name="back" value="<?= View::h($currentUrl) ?>">
            <label for="theme">Thème</label>
            <select id="theme" name="theme">
                <option value="auto" <?= $theme === 'auto' ? 'selected' : '' ?>>Automatique</option>
                <option value="light" <?= $theme === 'light' ? 'selected' : '' ?>>Clair</option>
                <option value="dark" <?= $theme === 'dark' ? 'selected' : '' ?>>Sombre</option>
            </select>
            <button type="submit">Appliquer</button>
        </form>
        <form class="inline" method="post" action="/logout">
            <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
            <button type="submit">Déconnexion</button>
        </form>
    </nav>
</header>
<main>
    <?php foreach ($flashes as $f): ?>
        <p class="flash <?= $f['type'] === 'error' ? 'flash-error' : 'flash-ok' ?>" role="status"><?= $f['html'] ? $f['message'] : View::h($f['message']) ?></p>
    <?php endforeach; ?>
    <?= $content ?>
</main>
</body>
</html>
