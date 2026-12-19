<?php
/**
 * Base knowledge of the KI-Assistent (ADR-055, kibot.md «help authoring»): how every standard
 * list of the backend is operated — the kernel's list partials (`partials/listHead`,
 * `listFindPop`, `listReset`, `listColumns`, `pager`, `rowHandle`, `upload`; listing.md). Attached to no
 * screen; the help index finds it under `Backend/Guide/`. Static text only.
 */
?>
<h3>Listen bedienen: suchen, sortieren, Spalten wählen, blättern</h3>
<p>So suchst du in einer Liste nach einem Namen, Datum oder Betrag, sortierst nach einer Spalte, setzt die Suche zurück, wählst deine Spalten und blätterst. Gilt für alle Listen im Backend (Rechnungen, Aufträge, Belege, Kontakte …).</p>

<h4>In einer Spalte suchen</h4>
<p>Klicke in der Liste auf einen Wert der Spalte, in der du suchen willst. Es öffnet sich ein kleines Fenster «… suchen»: Suchbegriff eingeben, Enter oder «Suchen». Die Liste zeigt dann nur noch die passenden Zeilen; der Suchbegriff steht neben dem Spaltentitel — ein Klick darauf öffnet die Suche wieder. Esc oder ein Klick daneben schliesst das Fenster ohne Suche.</p>
<ul>
    <li>Suchst du in mehreren Spalten, gelten alle Bedingungen zusammen.</li>
    <li>Text: findet jede Zeile, die den Begriff enthält.</li>
    <li>Datum: «15.11.2026» (ein Tag), «11.2026» (ein Monat) oder «2026» (ein Jahr).</li>
    <li>Betrag: «1'250.50», «1250,5» oder «-30» — der Betrag muss genau stimmen.</li>
    <li>Nummer: nur Ziffern.</li>
    <li>Kann das System den Begriff nicht lesen (z. B. «31.02.2026»), steht er neben dem Spaltentitel rot unterstrichen und die Suche wird ignoriert — nichts wird geraten.</li>
</ul>
<p>Nicht jede Spalte lässt sich durchsuchen; dort passiert beim Klick nichts.</p>
<p>Das gilt auch in den Fenstern zum Auswählen («Kunde wählen», «Artikel wählen»): Ein Klick in die Liste sucht. Übernommen wird eine Zeile nur mit dem Häkchen <strong>Übernehmen</strong> ganz links.</p>

<h4>Sortieren</h4>
<p>Ein Klick auf einen Spaltentitel sortiert nach dieser Spalte; ein zweiter Klick dreht die Reihenfolge um. Der Pfeil ↑ oder ↓ steht bei der Spalte, nach der gerade sortiert ist. Nicht jede Spalte lässt sich sortieren.</p>

<h4>Suche und Sortierung zurücksetzen</h4>
<p>Sobald eine Suche oder eine andere Sortierung aktiv ist, erscheint vor dem Listentitel «Zurücksetzen». Es entfernt alle Spaltensuchen und stellt die normale Sortierung wieder her. Ein gewählter Reiter (z. B. «Offen») bleibt.</p>

<h4>Spalten wählen</h4>
<p>Links im Kopf der Liste steht «Spalten ▾». Ein Klick öffnet alle Spalten der Liste: Häkchen setzen oder entfernen, dann «Übernehmen». Die Liste zeigt danach genau die angehakten Spalten. Die Auswahl gilt nur für dich und nur für diese Liste; sie ist bei deinem Benutzer gespeichert und gilt auf jedem Computer.</p>
<ul>
    <li>Ausgegraute Spalten (die Nummer eines Belegs, der Name) bleiben immer sichtbar — sie bezeichnen die Zeile. Auch die Felder vorne in der Zeile (Auswahl, Aktiv, Aktionen) bleiben immer.</li>
    <li>Ohne eigene Auswahl blendet ein schmales Fenster Spalten aus, die weniger wichtigen zuerst. Mit eigener Auswahl fällt auf dem Computer nichts weg: Ist die Liste breiter als das Fenster, lässt sie sich seitlich verschieben. Nur auf dem Handy fallen weiterhin Spalten weg.</li>
    <li>Schon «Übernehmen» ohne Änderung speichert eine Auswahl: alle Spalten, nichts wird mehr ausgeblendet.</li>
    <li>Blendest du eine Spalte aus, in der du gesucht oder nach der du sortiert hast, endet diese Suche oder Sortierung — eine Suche ist nie versteckt. Zeigst du die Spalte wieder, kommt die Suche nicht zurück.</li>
    <li>Solange deine Auswahl Spalten ausblendet, zeigt der Knopf es an, z.B. «Spalten (9 von 11)».</li>
    <li>«Standard wiederherstellen» löscht deine Auswahl: wieder alle Spalten, und ein schmales Fenster blendet wieder aus.</li>
    <li>Hat eine Liste Reiter (z.B. «Offen», «Alle»), gilt die Auswahl für alle Reiter.</li>
</ul>
<p>Noch nicht jede Liste hat «Spalten»; wo der Knopf fehlt, zeigt die Liste ihre festen Spalten.</p>

<h4>Blättern</h4>
<p>Lange Listen sind in Seiten aufgeteilt. Unter der Liste: ‹ und › für die vorherige und nächste Seite, dazwischen die Seitenzahlen, daneben die Anzahl Zeilen und «Seite x von y». Eine Suche beginnt immer wieder auf Seite 1. Gedruckt wird die Seite, die du siehst.</p>

<h4>Positionen verschieben und einrücken</h4>
<p>In Positionstabellen (Auftrag, Rechnung) hat jede Zeile vorne einen Griff ⋮⋮: Zeile mit der Maus ziehen oder mit Alt+↑ / Alt+↓ verschieben. Das Häkchen ⇥ rückt eine Position unter die Position darüber ein.</p>

<h4>Dateien hochladen</h4>
<p>Wo Dateien hochgeladen werden, kannst du sie in das Feld ziehen oder auswählen und «Hochladen» klicken. Jede Datei zeigt ihren Fortschritt und ihr eigenes Ergebnis; eine abgelehnte Datei bleibt mit dem Grund stehen, die anderen werden trotzdem übernommen.</p>
<p>Lädst du über einen Knopf hoch (z.B. «PDF hochladen»), läuft der Fortschritt in einem eigenen Fenster, oben «3 von 20». Du kannst es jederzeit mit × oder Esc schliessen: Das Hochladen läuft weiter, der Knopf zeigt solange «3 / 20», und ein Klick darauf öffnet das Fenster wieder.</p>
