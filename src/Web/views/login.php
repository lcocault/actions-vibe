<?php use App\Web\View; ?>
<h1>Connexion</h1>
<?php if ($loginError !== null): ?>
    <p class="flash flash-error"><?= View::h($loginError) ?></p>
<?php endif; ?>
<form class="task-form" method="post" action="/login">
    <input type="hidden" name="_csrf" value="<?= View::h($csrf) ?>">
    <label>Mot de passe
        <input type="password" name="password" required autofocus>
    </label>
    <button type="submit">Se connecter</button>
</form>
