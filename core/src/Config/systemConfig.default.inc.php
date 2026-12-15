<?php
// Default System Config (ADR-030)
//
// Settings that describe THIS installation — not the project's code, not a
// user's preference. Seeded once into config/client/systemConfig.inc.php and never
// overwritten, so a value set on the server survives `composer install`.
//
// Bootstrap publishes these as constants, which makes them readable from a web
// request and from a cron entry that boots the framework alike.
return [
    // A NEW installation is a DEMO: every PDF it creates carries the stamp «Demo», a QR-bill
    // prints a sample account instead of the entered one, and the backend's top bar says «Demo».
    // Going live is one deliberate step on the server: take this line out, or set it to false.
    // A file WITHOUT the key is a real installation (files written before the key existed).
    // No screen changes it — whoever tries a demo out is an admin there.
    // Read by Z77\Shared\Site\Installation, documented in docs/topics/bootstrap.md.
    'isDemo' => true,

    // Absolute origin of this installation, e.g. 'https://kunde.ch' — the source
    // for every URL generated to leave the request: mail links (magic login,
    // registration confirmation, activation) and the SEO canonical/hreflang set.
    //
    // There is no sensible default: any guessed host would be wrong, and wrong
    // invisibly. Empty therefore does NOT abort the boot — the backend must stay
    // reachable to fix it, and the shell shows a banner — but the first attempt
    // to build an absolute URL throws (ADR-030, point 4).
    //
    // Deriving it from the Host header instead is what SEC-005 was about: the
    // client sends that header, and the page cache keys on path only.
    'canonicalBaseUrl' => '',

    // What this installation calls itself in the backend chrome — the one place
    // that says WHICH project a backend tab belongs to when several are open
    // (parallel dev servers, a client's test and live door). Free text, e.g.
    // 'Client A' or 'Kunde AG (Test)'.
    //
    // Empty is the seed and is not an error: the shell then shows the host of
    // `canonicalBaseUrl` — `localhost:8077`, `kunde.ch` — which distinguishes
    // the installations already. Set a name only where it reads better than
    // the host. Nothing else reads this value; it is chrome, not identity
    // (that is `canonicalBaseUrl`).
    'installationName' => '',

    // ISO 4217 code of the currency this installation keeps its books in. The
    // database stores amounts without a currency (ADR-042 decision 4: the
    // ledger is base-currency only), so every DECIMAL money column is read in
    // this one. Obvious default (ADR-030, point 4): every installation books
    // in CHF; an installation whose seed-once file predates the key gets it.
    'baseCurrency'     => 'CHF',
];
