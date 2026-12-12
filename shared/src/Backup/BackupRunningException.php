<?php

namespace Z77\Shared\Backup;

/**
 * A backup of the same type is already running in another process
 * (BACKUP-LOCK-001) — the CLI, the backend, a scheduled job and the restore's
 * safety backup all go through {@see BackupService::run()} and take one lock per
 * type in the backup root. The caller reports it and tries again later.
 */
final class BackupRunningException extends \RuntimeException
{
}
