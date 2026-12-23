<?php $this->layout('layout'); ?>
<h1><?= $this->e($title) ?></h1>
<p><?= $this->e($lead) ?></p>
<ul>
    <li><a href="/notes">Notes application</a> — list and add a note. The form checks a CSRF token.</li>
    <li><a href="/login">Login page</a> — posts the login name and password.</li>
    <li><a href="/api/health">GET /api/health</a> — JSON status.</li>
    <li>POST /api/echo — JSON body in, JSON body out.</li>
</ul>
