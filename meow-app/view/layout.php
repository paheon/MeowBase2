<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $this->e($title ?? 'MeowBase2') ?></title>
    <style>
        body { font-family: Georgia, serif; margin: 2rem auto; max-width: 40rem; line-height: 1.5; color: #222; }
        a { color: #0b4f6c; }
        label { display: block; margin-top: 0.75rem; }
        input[type="text"], input[type="password"] { width: 100%; padding: 0.4rem; font: inherit; font-size: max(1rem, 1em); }
        button { margin-top: 1rem; padding: 0.4rem 0.8rem; min-height: 2.5rem; }
        .error { color: #8a1c1c; }
        nav { margin-bottom: 1.5rem; }
        input:focus-visible, button:focus-visible, a:focus-visible { outline: 3px solid #0b57d0; outline-offset: 2px; }
    </style>
</head>
<body>
    <header>
        <nav aria-label="Sample">
            <a href="/">Home</a>
            · <a href="/notes">Notes</a>
            · <a href="/login">Login</a>
            · <a href="/api/health">API</a>
        </nav>
    </header>
    <main>
        <?= $content ?>
    </main>
</body>
</html>
