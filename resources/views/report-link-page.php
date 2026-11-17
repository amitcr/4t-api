<?php
/**
 * Page shown by ReportDownloadController when a report link can't serve the PDF
 * (expired, not valid, held, not ready) and after "Email me a new link".
 *
 * In scope: $title, $message, $actions, $loginUrl, $renewUrl, $logo, $siteName.
 */
$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $e($title) ?> | <?= $e($siteName) ?></title>
    <style>
        :root { --bg:#f4f5f7; --card:#fff; --text:#001c40; --muted:#5b6575; --primary:#007bff; --primary-dark:#0062cc; --border:#e3e6ea; }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--text); font-family: Helvetica, Arial, sans-serif; font-size:16px; line-height:1.5; }
        .wrap { max-width:520px; margin:48px auto; padding:0 16px; }
        .card { background:var(--card); border:1px solid var(--border); border-radius:8px; padding:32px 28px; text-align:center; }
        .logo { max-width:220px; width:60%; height:auto; margin-bottom:24px; }
        h1 { font-size:22px; margin:0 0 12px; }
        p { color:var(--muted); margin:0 0 24px; }
        .actions { display:flex; flex-direction:column; gap:12px; align-items:center; }
        .btn { display:inline-block; min-width:240px; padding:12px 20px; border-radius:4px; border:1px solid var(--primary); font-size:16px; font-weight:bold; text-decoration:none; cursor:pointer; text-transform:uppercase; }
        .btn-primary { background:var(--primary); color:#fff; }
        .btn-primary:hover { background:var(--primary-dark); border-color:var(--primary-dark); }
        .btn-link { background:transparent; color:var(--primary); }
        form { margin:0; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <?php if ($logo !== '') { ?><img class="logo" src="<?= $e($logo) ?>" alt="<?= $e($siteName) ?>"><?php } ?>
            <h1><?= $e($title) ?></h1>
            <p><?= $e($message) ?></p>
            <div class="actions">
                <?php if (!empty($actions['renew'])) { ?>
                    <form method="post" action="<?= $e($renewUrl) ?>">
                        <input type="hidden" name="t" value="<?= $e($actions['renew']) ?>">
                        <button type="submit" class="btn btn-primary">Email me a new link</button>
                    </form>
                <?php } ?>
                <?php if (!empty($actions['download'])) { ?>
                    <a class="btn btn-primary" href="<?= $e($actions['download']) ?>">Download report</a>
                <?php } ?>
                <?php if (!empty($actions['login'])) { ?>
                    <a class="btn btn-link" href="<?= $e($loginUrl) ?>">Log in</a>
                <?php } ?>
            </div>
        </div>
    </div>
</body>
</html>
