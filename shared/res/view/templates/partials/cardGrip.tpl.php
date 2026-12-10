<?php
/**
 * The GRIP ⠿ of a row in a card list (`Z77\Shared\Listing\CardList`, owner 2026-12-10, board
 * «Inhalte-Karten» K5) — the FIRST leading cell, before «Aktiv» and ⋮, rendered only while the
 * card can be ordered (no search). core.js «rows» moves the row: drag it inside its card (released
 * outside the card or Esc: the row goes back), or Alt+↑ / Alt+↓ on it; the container's
 * `data-rows-post` saves the new place at once. Rendered `hidden` — core.js reveals it, so a page
 * without the script shows no dead control (the ⋮ «Nach oben» / «Nach unten» still work). The id
 * lets the focus come back to the grip after the card is redrawn.
 *
 *   <?= $this->partial('partials/cardGrip', ['id' => 'content-cards-grip-home', 'label' => 'Startseite'], 'Z77\\Shared') ?>
 *
 * @var string $id     the grip's DOM id
 * @var string $label  the row's name — «… verschieben»
 */
?>
<span class="be-list__cell be-cards__grip-cell"><button type="button" class="be-rows__grip be-cards__grip" id="<?= e($id) ?>" data-row-grip hidden title="Ziehen zum Verschieben (oder Alt+↑ / Alt+↓)" aria-label="<?= e('«' . $label . '» verschieben (ziehen oder Alt+Pfeil auf / ab)') ?>">⠿</button></span>
