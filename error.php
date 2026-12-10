<?php
$code = (int) ($_GET['code'] ?? http_response_code() ?: 404);
if (!in_array($code, [403, 404, 500], true)) {
    $code = 404;
}
http_response_code($code);

$doc_root = rtrim(str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
$app_dir  = str_replace('\\', '/', (string) realpath(__DIR__));
$base     = ($doc_root !== '' && stripos($app_dir, $doc_root) === 0) ? substr($app_dir, strlen($doc_root)) : '';

$meta = [
    403 => [
        'badge' => 'Access Restricted',
        'title' => 'You do not have permission to open this page.',
        'desc'  => 'This resource is protected or restricted to authorized ScholarLink accounts.',
        'color' => 'amber',
    ],
    404 => [
        'badge' => 'Page Not Found',
        'title' => 'We could not find the page you were looking for.',
        'desc'  => 'The link may have moved, expired, or been typed incorrectly.',
        'color' => 'emerald',
    ],
    500 => [
        'badge' => 'System Error',
        'title' => 'Something went wrong on our end.',
        'desc'  => 'Please try refreshing in a moment. If the issue persists, contact the TAU OSSD.',
        'color' => 'red',
    ],
][$code];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $code ?> · <?= htmlspecialchars($meta['badge']) ?> | ScholarLink TAU</title>
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($base) ?>/assets/img/tau_logo.png">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: linear-gradient(135deg, #f0fdf4 0%, #f8fafc 60%, #eff6ff 100%);
            color: #0f172a;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 28px;
            max-width: 520px;
            width: 100%;
            padding: 44px 36px;
            text-align: center;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.08);
        }
        .logo { width: 68px; height: 68px; object-fit: contain; margin: 0 auto 18px; display: block; }
        .code { font-size: 64px; font-weight: 900; letter-spacing: -0.04em; line-height: 1; color: #16a34a; margin-bottom: 10px; }
        .code.amber { color: #d97706; }
        .code.red { color: #dc2626; }
        .badge {
            display: inline-block;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            padding: 6px 14px;
            border-radius: 999px;
            background: #f0fdf4;
            color: #15803d;
            border: 1px solid #bbf7d0;
            margin-bottom: 18px;
        }
        .badge.amber { background: #fffbeb; color: #b45309; border-color: #fde68a; }
        .badge.red { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
        h1 { font-size: 22px; font-weight: 800; color: #0f172a; margin-bottom: 10px; line-height: 1.3; }
        p { font-size: 14px; color: #64748b; line-height: 1.6; margin-bottom: 28px; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; justify-content: center; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 13px 22px;
            border-radius: 14px;
            font-size: 13px;
            font-weight: 800;
            text-decoration: none;
            transition: transform 0.15s ease, background-color 0.15s ease;
        }
        .btn-primary { background: #0f172a; color: #ffffff; }
        .btn-primary:hover { background: #16a34a; transform: translateY(-1px); }
        .btn-secondary { background: #f8fafc; color: #334155; border: 1px solid #cbd5e1; }
        .btn-secondary:hover { background: #e2e8f0; }
        .foot { margin-top: 28px; font-size: 11px; font-weight: 700; color: #94a3b8; letter-spacing: 0.06em; text-transform: uppercase; }
    </style>
</head>
<body>
    <div class="card">
        <img class="logo" src="<?= htmlspecialchars($base) ?>/assets/img/tau_logo.png" alt="TAU Logo">
        <div class="code <?= $meta['color'] ?>"><?= $code ?></div>
        <div class="badge <?= $meta['color'] ?>"><?= htmlspecialchars($meta['badge']) ?></div>
        <h1><?= htmlspecialchars($meta['title']) ?></h1>
        <p><?= htmlspecialchars($meta['desc']) ?></p>
        <div class="actions">
            <a class="btn btn-primary" href="<?= htmlspecialchars($base) ?>/index.php">Go to ScholarLink Home</a>
            <a class="btn btn-secondary" href="javascript:history.back()">Go Back</a>
        </div>
        <div class="foot">Tarlac Agricultural University · Office of Student Services &amp; Development</div>
    </div>
</body>
</html>
