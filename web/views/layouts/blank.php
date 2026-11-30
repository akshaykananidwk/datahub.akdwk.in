<?php $base = rtrim((string)App\Core\Config::get('app.base_path', ''), '/'); ?><!doctype html>
<html lang="en" data-base="<?= e($base) ?>" data-bs-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e(($title ?? '') ? $title . ' · ' : '') ?>AK DataHub — Extract. Organize. Analyze.</title>
<meta name="description" content="AK DataHub — business data extraction platform with desktop agents, mock data testing mode and exports.">
<link rel="icon" href="<?= asset('img/favicon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('vendor/bootstrap/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= asset('vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<?= $content ?>
<?php if (!empty($flashes)): ?><script type="application/json" id="flash-data"><?= json_encode(array_values($flashes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script><?php endif; ?>
<script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
</body>
</html>
