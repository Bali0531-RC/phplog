<?php

declare(strict_types=1);

/** @var \App\App $app */
/** @var string $redirect */

$config = $app->config;
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$requireConsent = $config->bool('privacy.require_consent', false);
$noticeText = $config->string('privacy.notice_text');
$noticeUrl = $config->string('privacy.notice_url');
$assetVersion = static function (string $asset): string {
    $path = __DIR__ . '/../../' . $asset;
    return is_file($path) ? (string) filemtime($path) : '1';
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $requireConsent ? 'Before you continue' : 'Please wait…' ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= $e($assetVersion('assets/style.css')) ?>">
</head>
<body>
<main
    class="wait"
    id="wait"
    data-log-endpoint="log_user_info.php"
    data-redirect="<?= $e($redirect) ?>"
    data-require-consent="<?= $requireConsent ? '1' : '0' ?>"
    data-collect-device="<?= $config->bool('privacy.collect_device', true) ? '1' : '0' ?>"
>
    <section class="card" aria-live="polite">
        <div class="spinner" aria-hidden="true"></div>
        <h1><?= $requireConsent ? 'Before we continue' : 'Please wait a moment…' ?></h1>

        <?php if ($noticeText !== ''): ?>
            <p class="notice<?= $requireConsent ? '' : ' small' ?>"><?= $e($noticeText) ?></p>
        <?php endif; ?>
        <?php if ($noticeUrl !== ''): ?>
            <p class="notice<?= $requireConsent ? '' : ' small' ?>">
                <a href="<?= $e($noticeUrl) ?>" target="_blank" rel="noopener noreferrer">Read the privacy notice</a>
            </p>
        <?php endif; ?>

        <?php if ($requireConsent): ?>
            <button type="button" class="button" id="consent-button">Continue</button>
            <p class="hint" id="status" role="status">Nothing is stored until you continue.</p>
        <?php else: ?>
            <p class="hint" id="status" role="status">Collecting details…</p>
        <?php endif; ?>
    </section>

    <noscript>
        <p class="nojs">JavaScript is disabled. <a href="<?= $e($redirect) ?>">Continue to the site</a>.</p>
    </noscript>
</main>
<script src="assets/app.js?v=<?= $e($assetVersion('assets/app.js')) ?>" defer></script>
</body>
</html>
