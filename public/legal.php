<?php
/** Pflichtangaben zum FiveM-Server: Kontakt und Hinweis zu Rockstar Games. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
$mail = legal_email();
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e(t('Rechtliches')) ?> · <?= e(legal_server_name() ?: PRODUCT_NAME) ?></title>
<link rel="icon" href="assets/img/logo.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/css/app.css?v=<?= SAMS_VERSION ?>">
</head>
<body class="no-nav verify-page">
<main class="main">
    <div class="verify card">
        <div class="verify-head">
            <img src="assets/img/logo.svg" alt="">
            <div><h1><?= e(t('Rechtliches')) ?></h1><p class="muted"><?= e(legal_server_name() ?: PRODUCT_NAME) ?></p></div>
        </div>
        <p class="legal-big"><?= e(legal_notice()) ?></p>
        <p>Dieses Portal gehört zu einem privat betriebenen Rollenspiel-Server. Es wird von Rockstar Games weder genehmigt noch gesponsert oder unterstützt.
            Alle Behörden, Personen, Akten und Dokumente sind frei erfunden und haben außerhalb des Spiels keine Gültigkeit.</p>
        <h2><?= e(t('Kontakt')) ?></h2>
        <?php if ($mail !== ''): ?><p><a href="mailto:<?= e($mail) ?>"><?= e($mail) ?></a></p>
        <?php else: ?><p class="muted">Der Betreiber hat noch keine Kontakt-E-Mail hinterlegt.</p><?php endif; ?>
        <p><a class="btn" href="index.php"><?= e(t('Zur Anmeldung')) ?></a></p>
    </div>
</main>
</body>
</html>
