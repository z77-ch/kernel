<?php
/**
 * Body of the sign-in alarm ({@see \Z77\Shared\Alert\AccessAlarm}, docs/topics/access-log.md).
 * Rendered inside the shared emails/layout; plain text derived per HtmlToText. No address, no
 * name, no link: where to look is said in words.
 *
 * @var string $installation  what this installation calls itself, may be ''
 * @var string $door          «Backend», «Mitglieder», «z77 App»
 * @var bool   $reused        true: a replaced device token was presented again
 * @var int    $count         the threshold that was reached (only when not $reused)
 */
?>
<?php if ($installation !== ''): ?>
<p style="color:#666666;"><?= e($installation) ?></p>
<?php endif; ?>

<?php if ($reused): ?>
<p>
    Ein gemerktes Gerät hat sich mit einer alten Kennung gemeldet. Möglicherweise hat jemand eine
    Kopie davon. Alle Anmeldungen und alle gemerkten Geräte dieses Benutzers wurden beendet, er
    meldet sich neu mit dem Passwort an.
</p>
<?php else: ?>
<p>
    Mindestens <?= e((string) $count) ?> Anmeldungen wurden innerhalb einer Stunde abgewiesen.
    Möglicherweise versucht jemand, Passwörter oder Codes zu erraten.
</p>
<?php endif; ?>

<p>Bereich: <strong><?= e($door) ?></strong></p>

<p>Details im Backend unter Stammdaten › System › Anmeldeprotokoll, Filter «Abgewiesen».</p>

<?php if (!$reused): ?>
<p style="color:#666666;">Zu diesem Bereich kommt in den nächsten Stunden keine weitere Meldung, auch wenn es weitergeht.</p>
<?php endif; ?>
