<?php
/**
 * The action row of a dialog or window form (ADR-049, revision 2026-10-10): ONE fixed row,
 * directly under the header — never at the bottom, never in the middle. Renders
 * `.z77-form-actions` with the primary submit FIRST in document order (Enter presses it,
 * ADR-049 §5), then whatever the caller adds (`extra`), then the cancel, then the «n Fehler»
 * link.
 *
 * Place it right after `.be-modal__header`, before `.be-modal__body`. The host CSS pins it
 * there (the popup content is a flex column, the row has `order: -1`) and gives it the
 * header's padding. With `end` the host CSS moves the row to the BOTTOM (`order: 1`), so its
 * place in the template does not matter — write it after the header anyway, one shape.
 *
 *   <?= $this->partial('partials/modalActions', ['submit' => 'Speichern'], 'Z77\\Shared') ?>
 *
 * @var string      $submit       label of the primary submit button; '' renders none
 * @var string      $kind         'primary' (default) | 'danger' | 'confirm' (green: it writes into the
 *                                books, «Jetzt buchen» — backend-screen.md §2) — the submit's look
 * @var array       $submitAttrs  further attributes of the submit (e.g. ['name' => 'op', 'value' => 'save', 'form' => 'id'])
 * @var string      $cancel       label of the cancel button; '' renders none. Default: «Abbrechen»
 *                                beside a submit in a short confirm (`end` — its «no» answer) or
 *                                with $cancelHref (back without saving); «Zurück» for a
 *                                $cancelHref without a submit; else none. Since the ADR-049 addendum
 *                                2026-12-08 a dialog and a window are closed by the × top right (and
 *                                Esc) ONLY — a button whose sole effect is to close («Schliessen»)
 *                                is not written. Pass a label only for a button that does something
 *                                else: a link that leads somewhere ($cancelHref — «Zurück», «Zur
 *                                Liste», «Abbrechen» back to a read view) or a short confirm's
 *                                answer («Nein», «Abbrechen»; without $cancelHref it closes the
 *                                popup, `data-popup-close`).
 * @var string      $cancelHref   optional: cancel as a link (window read view); gets data-window-link
 * @var string      $cancelKind   'quiet' (default, owner 2026-10-22: the cancel stands RIGHT-aligned
 *                                behind a thin rule — a spacer is added unless `extra` brings its
 *                                own) | 'ghost' — the outlined button right after the controls
 * @var string      $extra        raw HTML of further controls (already escaped by the caller)
 * @var array       $errors       ['count' => int, 'target' => first invalid field id] → partials/formErrorsLink
 * @var bool        $end          true → `--end`: the bar at the bottom. ADR-049 allows this for
 *                                exactly one shape — a confirm without any input field.
 * @var string      $class        further classes on the row
 */
$submit      = (string) ($submit ?? 'Speichern');
$kind        = in_array($kind ?? 'primary', ['danger', 'confirm'], true) ? $kind : 'primary';
$submitAttrs = (array) ($submitAttrs ?? []);
$end         = (bool) ($end ?? false);
$cancelHref  = (string) ($cancelHref ?? '');
// The default cancel (ADR-049 addendum 2026-12-08): «Abbrechen» beside a submit when it answers
// «no» (the short confirm) or leads back without saving ($cancelHref); «Zurück» for a link without
// a submit; otherwise none — closing is the ×'s job.
$cancel      = (string) ($cancel ?? ($submit !== '' && ($end || $cancelHref !== '') ? 'Abbrechen' : ($cancelHref !== '' ? 'Zurück' : '')));
$cancelQuiet = ($cancelKind ?? 'quiet') === 'quiet';
$cancelClass = $cancelQuiet ? 'be-btn be-btn--quiet' : 'be-btn be-btn--ghost';
$extra       = (string) ($extra ?? '');
$errors      = (array) ($errors ?? []);
$class       = trim('z77-form-actions' . ($end ? ' z77-form-actions--end' : '') . ' ' . (string) ($class ?? ''));

$attrs = '';
foreach ($submitAttrs as $name => $value) {
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9:_-]*$/', (string) $name)) {
        continue;
    }
    $attrs .= ' ' . $name . '="' . e((string) $value) . '"';
}
// Nothing to offer (a refused confirm, a picker without tools): no row at all — the × closes.
$empty = $submit === '' && trim($extra) === '' && $cancel === '' && ($errors['count'] ?? 0) <= 0;
?>
<?php if (!$empty): ?>
<div class="<?= e($class) ?>">
    <?php if ($submit !== ''): ?>
    <button type="submit" class="be-btn be-btn--<?= $kind ?>"<?= $attrs ?>><?= e($submit) ?></button>
    <?php endif; ?>
    <?= $extra ?>
    <?php if ($cancel !== '' && $cancelQuiet): ?>
    <?php if (!str_contains($extra, 'z77-form-actions__spacer')): ?><span class="z77-form-actions__spacer"></span><?php endif; ?>
    <span class="z77-form-actions__sep" aria-hidden="true"></span>
    <?php endif; ?>
    <?php if ($cancel !== '' && $cancelHref !== ''): ?>
    <a class="<?= $cancelClass ?>" href="<?= e($cancelHref) ?>" data-window-link><?= e($cancel) ?></a>
    <?php elseif ($cancel !== ''): ?>
    <button type="button" class="<?= $cancelClass ?>" data-popup-close><?= e($cancel) ?></button>
    <?php endif; ?>
    <?php if (($errors['count'] ?? 0) > 0): ?>
    <?= $this->partial('partials/formErrorsLink', ['count' => (int) $errors['count'], 'target' => (string) ($errors['target'] ?? '')], 'Z77\\Shared') ?>
    <?php endif; ?>
</div>
<?php endif; ?>
