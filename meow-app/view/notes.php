<?php $this->layout('layout'); ?>
<h1 id="notes-heading">Notes</h1>
<?php if (($error ?? '') !== ''): ?>
<p class="error" id="notes-error" role="alert"><?= $this->e($error) ?></p>
<?php endif; ?>
<ul>
<?php foreach ($notes as $note): ?>
    <li><?= $this->e($note['title'] ?? '') ?></li>
<?php endforeach; ?>
</ul>
<form method="post" action="/notes" aria-labelledby="notes-heading">
    <?= $csrf ?>
    <label for="title">New note</label>
    <input id="title" name="title" type="text" enterkeyhint="done" required<?= ($error ?? '') !== '' ? ' aria-invalid="true" aria-describedby="notes-error"' : '' ?>>
    <button type="submit">Add note</button>
</form>
