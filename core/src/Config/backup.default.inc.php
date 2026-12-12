<?php
// Default Backup Config — installation-wide backup policy (docs/topics/backup.md).
// Seed-once: written to config/client/backup.inc.php on the first install and never
// overwritten — adapt retention / excludes / dump per installation there.
return [
    // Backup root, relative to the project root. MUST stay outside the web root
    // (htmlRoot) — archives contain data/framework/auth/backendUsers.json.
    'dir'          => 'backup',

    // What each run keeps of the older archives. Two forms:
    //
    //   'data' => 10          keep the newest 10 (0 = unlimited, no cleanup)
    //   'data' => [...]       tiered: all of the last days, one per week,
    //                         one per month … so a mistake noticed LATE
    //                         still has a clean state to restore — with
    //                         «newest N» every kept archive would already
    //                         carry it. Tiers: last / daily / weekly /
    //                         monthly / yearly, count per tier, 0 = that
    //                         tier unlimited. `last` protects the manual
    //                         backup taken just before a risky change from
    //                         the same-day scheduled run.
    //
    // A 'yearly' tier on the SAME server is belt without braces — the host
    // that loses the disk loses the archive with it. Long-term states belong
    // offsite (download an archive periodically); add 'yearly' here only
    // knowing that.
    'retention'    => [
        'data' => ['last' => 2, 'daily' => 7, 'weekly' => 4, 'monthly' => 12],
        'db'   => ['last' => 2, 'daily' => 7, 'weekly' => 4, 'monthly' => 12],
        'full' => ['last' => 1, 'weekly' => 4, 'monthly' => 6],
    ],

    // After how many days without a new backup (any type) the backend dashboard
    // shows «Letztes Backup vor N Tagen» to whoever may open the backup screen
    // (ADR-052; owner 2026-10-22: daily). Seed-once: an installation whose config
    // predates 2026-10-22 has no key here and falls back to 1 in code.
    'maxAgeDays'   => 1,

    // Project-relative paths excluded from the `full` backup. vendor/ and
    // node_modules/ are regenerable from composer.lock / package-lock.json;
    // var/ is scratch space the installation rebuilds by itself (page cache,
    // APCu stamp, release switches, throttle counters) and may be deleted at any
    // time — the whole tree is named, so anything added under it later is covered
    // without an edit here; the backup dir itself is always excluded (recursion
    // guard), listing it here just documents that. `logs/` stays IN the archive —
    // it carries the form log, which is a record (ADR-035).
    // .git, .vscode and .claude are development metadata (history, the editor's
    // sftp.json with host and user, assistant settings) — not part of an
    // installation, partly credentials (backup.md BACKUP-SCOPE-001, 2026-12-12).
    // ⚠️ Seed-once: an installation created before ADR-035 still says 'lib' here
    // and must be edited by hand, otherwise its full archive carries all of var/;
    // one created before 2026-12-12 lacks the three development directories.
    'fullExcludes' => ['vendor', 'node_modules', 'backup', 'var', '.git', '.vscode', '.claude'],

    // The `db` backup type dumps the database of config/client/database.inc.php
    // — the ONE connection config (ADR-039 decision 4); host and database name
    // are never repeated here. This block holds only what belongs to the dump
    // itself: the mysqldump binary, and — as a deviation from the application
    // user — an optional read-only backup user. null = dump as the application
    // user. Whether a `db` backup runs at all is decided by database.inc.php
    // (an empty 'name' there = no database).
    'dump'         => [
        'mysqldump' => 'mysqldump',   // binary name, resolved via PATH. Put MariaDB's bin on the
                                      // machine's PATH instead of writing its path here: this file
                                      // is synced with the working copy, the binary's location is
                                      // not (backup.md BACKUP-DUMP-PATH-001). A path belongs here
                                      // only on a host that offers the binary by path alone.
        'mysql'     => 'mysql',       // client binary for `z77-restore`, same PATH rule as above.
                                      // Seed-once: an installation whose config predates 2026-10-09
                                      // has no key here and falls back to 'mysql' in code.
        'user'      => null,
        'password'  => null,
    ],
];
