<?php $this->layout('layout'); ?>
<h1 id="login-heading">Login</h1>
<?php if (($error ?? '') !== ''): ?>
<p class="error" id="login-error" role="alert"><?= $this->e($error) ?></p>
<?php endif; ?>
<?php if (($loginName ?? '') !== ''): ?>
<p role="status">Signed in as <?= $this->e($loginName) ?>.</p>
<?php endif; ?>
<form method="post" action="/login" aria-labelledby="login-heading">
    <?= $csrf ?>
    <label for="loginName">Login name</label>
    <input id="loginName" name="loginName" type="text" autocomplete="username" spellcheck="false" autocapitalize="none" autocorrect="off" enterkeyhint="next" required<?= ($error ?? '') !== '' ? ' aria-invalid="true" aria-describedby="login-error"' : '' ?>>
    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" enterkeyhint="done" required<?= ($error ?? '') !== '' ? ' aria-invalid="true" aria-describedby="login-error"' : '' ?>>
    <button type="submit">Sign in</button>
</form>
