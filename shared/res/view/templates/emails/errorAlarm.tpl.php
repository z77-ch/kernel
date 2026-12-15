<?php
/**
 * Body of the error alarm ({@see \Z77\Shared\Alert\ErrorAlarm}, docs/topics/access-log.md).
 * Rendered inside the shared emails/layout; plain text derived per HtmlToText. The error's message
 * is left out on purpose: it may hold data.
 *
 * @var string $installation  what this installation calls itself, may be ''
 * @var string $class         the class of the error, or «Fatal error»
 * @var string $place         file (relative to the project) and line
 * @var string $path          the requested path without its query, may be ''
 * @var string $when          date and time
 */
?>
<?php if ($installation !== ''): ?>
<p style="color:#666666;"><?= e($installation) ?></p>
<?php endif; ?>

<p>Eine Seite konnte wegen eines Fehlers nicht angezeigt werden (Fehler 500).</p>

<p>Fehler: <strong><?= e($class) ?></strong></p>
<p>Stelle: <?= e($place) ?></p>
<?php if ($path !== ''): ?>
<p>Aufruf: <?= e($path) ?></p>
<?php endif; ?>
<p>Zeitpunkt: <?= e($when) ?></p>

<p>Details im Fehlerlog des Servers.</p>

<p style="color:#666666;">Derselbe Fehler an derselben Stelle wird frühestens in einigen Stunden wieder gemeldet.</p>
