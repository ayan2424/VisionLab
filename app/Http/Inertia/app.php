<?php

use Illuminate\Foundation\Vite;

/** @var array $page Inertia's initial page payload. Subsequent visits use JSON. */
$vite = app(Vite::class);
?>
<!doctype html>
<html lang="<?= e(str_replace('_', '-', app()->getLocale())) ?>" class="dark scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="#05080F">
    <meta name="description" content="VisionLab brings coding workspaces, coursework and feedback together for students and instructors.">
    <title inertia>VisionLab</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;family=JetBrains+Mono:wght@400;500;600&amp;family=Plus+Jakarta+Sans:wght@500;600;700;800&amp;display=swap">
    <?= $vite->reactRefresh() ?>
    <?= $vite('resources/js/app.tsx') ?>
</head>
<body class="min-h-screen bg-vl-bg text-vl-ink font-sans antialiased selection:bg-sky-500/25 selection:text-sky-200">
    <div id="app" data-page="<?= e(json_encode($page, JSON_THROW_ON_ERROR)) ?>"></div>
</body>
</html>
