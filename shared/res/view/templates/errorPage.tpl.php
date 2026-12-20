<?php
/**
 * The plain error page (routing.md «error pages»): 400, 500, every error in the backend, and a 404
 * when the website's own 404 page is missing or fails. A project replaces the whole file at
 * `override/z77/shared/res/view/templates/errorPage.tpl.php`.
 *
 * ⚠️ It is shown when anything may have failed — the database, the config, the session. So it calls
 * NO framework function (`e()` included, `t()`, `$this->partial()`, DI), reads no file and asks no
 * database; if a project's copy throws, the kernel's is shown. The values below are ESCAPED ALREADY
 * by Z77\Core\Exception\ErrorPage: print them as they are. No inline style or script (a CSP may
 * forbid both): the look is a stylesheet, without it the page still reads.
 *
 * @var int    $status     400 | 404 | 500
 * @var string $language   language of the texts: de | en | fr
 * @var string $label      «Fehler 404»
 * @var string $title
 * @var string $text
 * @var string $linkUrl    the home page, or the start of the closed area (the backend)
 * @var string $linkLabel
 */
?>
<!DOCTYPE html>
<html lang="<?= $language ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?= $title ?></title>
    <link rel="stylesheet" href="/assets/shared/css/error-page.css">
</head>
<body class="error-page">
    <main class="error-page__main">
        <p class="error-page__label"><?= $label ?></p>
        <h1 class="error-page__title"><?= $title ?></h1>
        <p class="error-page__text"><?= $text ?></p>
        <p><a class="error-page__link" href="<?= $linkUrl ?>"><?= $linkLabel ?></a></p>
    </main>
</body>
</html>
