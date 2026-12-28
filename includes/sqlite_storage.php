<?php
declare(strict_types=1);

/** Setup owns this filename pattern. Never discover live databases by scanning db/. */
function core_sqlite_managed_name(string $name): bool
{
    return preg_match('/^chatspace-[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\.sqlite$/iD', $name) === 1;
}

/** Only redirect the exact database selected by a legacy Setup configuration.
 * Restore activation can run before base.php, including between its two renames.
 */
function core_sqlite_location(): array
{
    if (defined('CHATSPACE_SQLITE_FILENAME')) {
        $name = (string)CHATSPACE_SQLITE_FILENAME;
        if (defined('CHATSPACE_SQLITE_PATH') || !core_sqlite_managed_name($name)) {
            throw new CorePrivateStorageException('Verify the private SQLite filename in the configuration.');
        }
        return [security_private_storage_directory('database') . DIRECTORY_SEPARATOR . $name, null];
    }
    $raw = defined('CHATSPACE_SQLITE_PATH') ? (string)CHATSPACE_SQLITE_PATH : '';
    if ($raw === '') {
        throw new CorePrivateStorageException('The SQLite configuration is missing its database path.');
    }
    $public = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db';
    $dir = realpath(dirname($raw));
    $name = basename($raw);
    $parent = core_storage_key(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, dirname($raw)));
    $setupParent = core_storage_key(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'db');
    if ($dir === false || core_storage_key($dir) !== core_storage_key($public)) {
        if ($parent === $setupParent || $parent === core_storage_key($public)
            || (is_link($public) && $dir === realpath($public))) {
            throw new CorePrivateStorageException('Check that the application db directory is present and has no links.');
        }
        return [$raw, null]; // Independently configured storage.
    }
    if (!core_sqlite_managed_name($name)) {
        throw new CorePrivateStorageException('Use the configured installation database. The starter and custom files cannot be moved automatically.');
    }
    return [security_private_storage_directory('database') . DIRECTORY_SEPARATOR . $name, $raw];
}

function core_sqlite_activation_path(): string
{
    [$target, $legacy] = core_sqlite_location();
    if ($legacy === null) return $target;
    if (is_link($target . '.moved') || file_exists($target . '.moving') || is_link($target . '.moving')) {
        throw new CorePrivateStorageException('Complete SQLite relocation before restoring.');
    }
    if (is_file($target . '.moved')) {
        if (file_exists($legacy) || is_link($legacy)) {
            throw new CorePrivateStorageException('Resolve the duplicate SQLite files before restoring.');
        }
        return $target;
    }
    return $legacy;
}

function core_sqlite_check_file(string $path): void
{
    $info = @stat($path);
    if (!$info || !is_file($path) || is_link($path) || $info['nlink'] !== 1
        || $info['size'] < 100 || !is_readable($path) || !is_writable($path)) {
        throw new CorePrivateStorageException('Check the configured SQLite file, links and permissions. A replacement will not be created.');
    }
}

function core_sqlite_check_sidecars(string $path, bool $allowActive = false): void
{
    foreach (['-journal', '-wal', '-shm'] as $suffix) {
        $file = $path . $suffix;
        if (is_link($file) || (file_exists($file) && (!$allowActive || !is_file($file)
            || (@stat($file)['nlink'] ?? 0) !== 1))) {
            throw new CorePrivateStorageException('SQLite has unfinished or unsafe journal files. Close all connections and retry. Keep all files together.');
        }
    }
}

function core_sqlite_validate_for_move(string $source): void
{
    // Let SQLite recover journals and flush WAL itself. Never unlink a sidecar.
    $pdo = new PDO('sqlite:' . $source, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 1000');
    // Open the existing WAL shared-memory index before taking an exclusive lock.
    $mode = $pdo->query('PRAGMA journal_mode')->fetchColumn();
    if ($mode === 'wal') $pdo->query('SELECT count(*) FROM sqlite_master')->fetchColumn();
    $pdo->exec('PRAGMA locking_mode = EXCLUSIVE');
    $pdo->exec('BEGIN EXCLUSIVE');
    try {
        $status = database_migration_status($pdo);
        if (!in_array($status['kind'], ['current', 'older'], true)
            || in_array($status['variant']['id'], ['empty', 'bundled-seed'], true)
            || $pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok'
            || $pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new CorePrivateStorageException('SQLite verification failed. Check database health, update history and release files before retrying.');
        }
    } finally {
        $pdo->exec('ROLLBACK');
    }
    if ($mode === 'wal'
        && (int)$pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn() !== 0) {
        throw new CorePrivateStorageException('SQLite is still busy. Close all connections and retry.');
    }
    // All database handles must be closed before hashing or renaming the file.
}

function core_sqlite_check_release(): void
{
    $inventory = database_recovery_release_manifest(false)['inventory'];
    foreach (['includes/base.php', 'includes/sqlite_storage.php', 'includes/private_storage.php',
              'includes/database_migrations.php', 'includes/database_backups.php', 'includes/database_recovery.php',
              'setup.php', 'db/chatspace.sqlite'] as $relative) {
        $file = dirname(__DIR__) . '/' . $relative;
        if (!isset($inventory[$relative]) || is_link($file) || !is_file($file)
            || !hash_equals($inventory[$relative]['sha256'], strtoupper((string)hash_file('sha256', $file)))) {
            throw new CorePrivateStorageException('Finish uploading the matching SQLite files and release manifest before retrying.');
        }
    }
}

function core_sqlite_move(string $source, string $target): void
{
    $locks = [];
    foreach (['site-backup/installation.lock', 'migration-state/core-migration.lock',
              'database-recovery/recovery.lock', 'setup/sqlite-setup.lock'] as $name) {
        $locks[] = core_storage_lock(security_private_storage_directory(dirname($name)) . '/' . basename($name));
    }
    clearstatcache(true);
    core_storage_check_pending(security_private_storage_root());
    if (database_recovery_state()['maintenance']) {
        throw new CorePrivateStorageException('Complete database recovery before moving SQLite.');
    }
    core_sqlite_check_release();
    $pending = $target . '.moving';
    $complete = $target . '.moved';
    if (is_link($pending) || is_link($complete) || file_exists($complete)
        || is_link($source) || is_link($target) || (file_exists($source) && file_exists($target))) {
        throw new CorePrivateStorageException('Conflicting SQLite files or move records. Preserve both locations and check the configuration.');
    }
    core_sqlite_check_sidecars($target);
    if (file_exists($source)) {
        core_sqlite_check_file($source);
        core_sqlite_check_sidecars($source, true);
        if (!is_writable(dirname($source)) || !is_writable(dirname($target))
            || stat($source)['dev'] !== stat(dirname($target))['dev']) {
            throw new CorePrivateStorageException('SQLite requires writable directories on the same filesystem for automatic relocation.');
        }
        core_sqlite_validate_for_move($source);
        clearstatcache(true);
        core_sqlite_check_sidecars($source);
        $sha = hash_file('sha256', $source);
        $backup = security_private_storage_directory('database-backups') . '/before-move-' . $sha . '.sqlite';
        if (!file_exists($backup) && !is_link($backup)) {
            database_recovery_stream_copy($source, $backup, filesize($source), $sha);
        }
        if (is_link($backup) || !is_file($backup) || stat($backup)['nlink'] !== 1 || !hash_equals($sha, (string)hash_file('sha256', $backup))) {
            throw new CorePrivateStorageException('The private SQLite safety copy could not be verified.');
        }
        database_recovery_atomic_write($pending, $sha);
        clearstatcache(true);
        core_sqlite_check_sidecars($source);
        core_sqlite_check_sidecars($target);
        if (file_exists($target) || is_link($target) || is_link($source)
            || !hash_equals($sha, (string)hash_file('sha256', $source)) || !@rename($source, $target)) {
            throw new CorePrivateStorageException('SQLite move could not finish. Check permissions and retry.');
        }
    }
    // A crash between the two renames can only resume with the verified bytes.
    clearstatcache(true);
    core_sqlite_check_sidecars($source);
    core_sqlite_check_file($target);
    $expected = is_file($pending) && filesize($pending) === 64 ? file_get_contents($pending) : false;
    if (!$expected || !hash_equals($expected, (string)hash_file('sha256', $target))
        || (DIRECTORY_SEPARATOR === '/' && !@chmod($target, 0600)) || !@rename($pending, $complete)) {
        throw new CorePrivateStorageException('Cannot verify the relocated SQLite database. Preserve the private move records and backup.');
    }
}

function core_sqlite_open_options(): array
{
    return defined('CHATSPACE_SQLITE_FILENAME') || core_sqlite_location()[1] !== null
        ? [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE] : [];
}

function core_sqlite_prepare(): void
{
    if (!chatspace_configured() || db_driver() !== 'sqlite') return;
    [$target, $legacy] = core_sqlite_location();
    if ($legacy !== null) {
        if (!file_exists($target . '.moved')) {
            core_sqlite_move($legacy, $target);
        }
        if (!is_file($target . '.moved') || is_link($target . '.moved') || filesize($target . '.moved') !== 64
            || file_exists($target . '.moving') || is_link($target . '.moving') || is_link($legacy) || file_exists($legacy)) {
            throw new CorePrivateStorageException('Verify the private SQLite move record and remove any duplicate only after confirming ownership.');
        }
        core_sqlite_check_sidecars($legacy);
    }
    if ($legacy !== null || defined('CHATSPACE_SQLITE_FILENAME')) core_sqlite_check_file($target);
}
