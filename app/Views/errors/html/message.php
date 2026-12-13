<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= $heading ?> · Julia Vit</title>
    <style>
        body { margin: 0; background: #f9f8ff; color: #27232f; font: 16px/1.6 system-ui,sans-serif; display: grid; min-height: 100vh; place-items: center }
        main { margin: 16px; max-width: 470px; background: white; padding: clamp(24px,5vw,48px); border: 1px solid #e4e1eb; border-radius: 14px; overflow-wrap: anywhere }
        b { color: #594393; background: #f2ecfc; border-radius: 12px; padding: 6px 12px }
        h1 { font-size: 26px; line-height: 1.24; margin: 24px 0 0 }
        a { display: inline-block; padding: 10px 18px; border-radius: 11px; background: #b7f4ba; color: #184528; font-weight: 600; text-decoration: none }
        [data-theme=dark] body { background:#181620; color:#eeeaf6; color-scheme:dark }
        [data-theme=dark] main { background:#23202e; border-color:#423c52 }
        [data-theme=dark] b { color:#dbc5ff; background:#392e4e }
    </style>
    <script defer src="/assets/js/workspace-theme.js"></script>
</head>
<body>
<main>
    <b>Julia Vit · <?= $codeLabel ?></b>
    <h1><?= $heading ?></h1>
    <p><?= $hint ?></p>
    <?php if (ENVIRONMENT !== 'production' && isset($message)): ?><p><?= nl2br(esc($message)) ?></p><?php endif; ?>
    <a href="/">На главную</a>
</main>
</body>
</html>
