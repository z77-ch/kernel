<?php
/**
 * Body of the mail «Adressen ohne Ziel» (metadata.md «the area SEO»), sent by the daily job
 * `seo-refresh` when addresses newly need a decision. Rendered inside emails/layout, which writes the
 * line «maschinell erstellt»; referenced from
 * emailConfig as ['emails/seoCheck', 'Z77\\Shared']. An imported address came from a file: `e()`.
 *
 * @var string $siteName       host of canonicalBaseUrl
 * @var list<string> $missing  addresses whose page is gone
 * @var list<string> $target   redirected addresses whose target is gone
 * @var int    $limit          how many of each are named
 * @var string $url            the check screen
 */
$parts = [
    [$missing, 'Diese Adresse gibt es auf der Webseite nicht mehr:', 'Diese %d Adressen gibt es auf der Webseite nicht mehr:'],
    [$target, 'Bei dieser Adresse gibt es das Ziel der Weiterleitung nicht mehr:', 'Bei diesen %d Adressen gibt es das Ziel der Weiterleitung nicht mehr:'],
];
?>
<p style="margin:0 0 4px;font-size:18px;font-weight:bold;">Adressen ohne Ziel</p>
<p style="margin:0 0 20px;color:#666666;"><?= e($siteName) ?></p>

<?php foreach ($parts as [$addresses, $one, $many]): ?>
<?php if ($addresses === []) { continue; } ?>
<p style="margin:0 0 8px;"><?= e(count($addresses) === 1 ? $one : sprintf($many, count($addresses))) ?></p>
<p style="margin:0 0 20px;font-weight:bold;"><?= implode('<br>', array_map(e(...), array_slice($addresses, 0, $limit))) ?><?= count($addresses) > $limit ? '<br>und ' . (count($addresses) - $limit) . ' weitere' : '' ?></p>
<?php endforeach; ?>

<p style="margin:0 0 8px;">Ziel wählen oder 404 entscheiden:</p>
<p style="margin:0 0 24px;"><a href="<?= e($url) ?>" style="color:#1a5fb4;font-weight:bold;">SEO › Check öffnen</a></p>
