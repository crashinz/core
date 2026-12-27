<?php
declare(strict_types=1);

/** All entry points, including SQLite activation before base.php, share this policy. */
final class CorePrivateStorageException extends RuntimeException {}

function core_storage_unavailable(Throwable $error): never
{
    if (PHP_SAPI === 'cli') throw $error;
    $reason = $error instanceof CorePrivateStorageException ? $error->getMessage() : 'Storage migration did not finish.';
    error_log('CoreChat private storage: ' . $reason);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Private storage unavailable. ' . $reason . ' See Private storage in INSTALL.md.');
}

function core_storage_path(string $path): string
{
    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    $path = rtrim($path, DIRECTORY_SEPARATOR);
    $absolute = DIRECTORY_SEPARATOR === '\\' ? preg_match('~^[A-Za-z]:/~', str_replace('\\', '/', $path)) : str_starts_with($path, '/');
    if (!$absolute || str_contains($path, "\0") || preg_match('~/(?:\.{1,2})?(?:/|$)~', str_replace('\\', '/', $path))) {
        throw new CorePrivateStorageException('Use a local absolute directory without traversal.');
    }
    return $path;
}

function core_storage_key(string $path): string
{
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
}

function core_storage_within(string $path, string $root): bool
{
    return str_starts_with(core_storage_key($path) . DIRECTORY_SEPARATOR, core_storage_key($root) . DIRECTORY_SEPARATOR);
}

/** Resolve both the server document root and any wider hosting tree, e.g. an addon domain. */
function core_storage_boundaries(string $app, string $document): array
{
    $roots = [$app];
    if ($document !== '') {
        $web = @realpath($document);
        if (!$web || !is_dir($web)) throw new CorePrivateStorageException('Cannot verify the server document root.');
        $roots[] = core_storage_path($web);
    } elseif (PHP_SAPI !== 'cli') {
        throw new CorePrivateStorageException('The server document root is missing.');
    }
    $outer = $app;
    foreach ($roots as $root) {
        if (core_storage_within($outer, $root)) $outer = $root;
        for ($dir = $root; dirname($dir) !== $dir; $dir = dirname($dir)) {
            $name = strtolower(basename($dir));
            // /var/www is often the parent of several independent sites.
            if ($dir === '/var/www/html' || ($dir !== '/var/www'
                && in_array($name, ['public_html', 'httpdocs', 'htdocs', 'www', 'wwwroot'], true))) {
                $roots[] = $dir;
                if (core_storage_within($outer, $dir)) $outer = $dir;
            }
        }
    }
    return [$outer, array_unique($roots)];
}

/** Verify even a missing destination through its existing ancestors before mkdir. */
function core_storage_check_path(string $path, array $roots): void
{
    foreach ($roots as $root) {
        if (core_storage_within($path, $root) || core_storage_within($root, $path)) {
            throw new CorePrivateStorageException('Private storage must be separate from every public web root.');
        }
    }
    $dir = $path;
    while (!@file_exists($dir) && dirname($dir) !== $dir) {
        if (@is_link($dir)) throw new CorePrivateStorageException('Private storage cannot use a link.');
        $dir = dirname($dir);
    }
    if (!@is_dir($dir) || @is_link($dir) || core_storage_key((string)@realpath($dir)) !== core_storage_key($dir)) {
        throw new CorePrivateStorageException('Check directory permissions and remove storage aliases.');
    }
}

function core_storage_lock(string $file): mixed
{
    $handle = !@is_link($file) ? @fopen($file, 'c+b') : false;
    if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
        throw new CorePrivateStorageException('Storage is busy or locked. Check permissions and retry.');
    }
    return $handle;
}

function core_storage_check_legacy(string $old): void
{
    if (!defined('CHATSPACE_DB_DRIVER') || !is_dir($old) || is_link($old)
        || core_storage_within(dirname(__DIR__), $old) || core_storage_within($old, dirname(__DIR__))
        || core_storage_key((string)realpath($old)) !== core_storage_key($old)
        || (!is_file($old . '/network-privacy/policy-v1.json') && !is_file($old . '/site-backup/installation.lock')
            && !is_file($old . '/two-factor/key-v1.bin'))) {
        throw new CorePrivateStorageException('Cannot confirm the old storage folder belongs to this installation.');
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || (!$item->isDir() && !$item->isFile())
            || core_storage_key((string)$item->getRealPath()) !== core_storage_key($item->getPathname())) {
            throw new CorePrivateStorageException('Review links or special files in the old storage folder.');
        }
    }
}

function core_storage_check_pending(string $old): void
{
    $state = $old . '/database-recovery/recovery-state.json';
    $recovery = is_file($state) ? json_decode((string)@file_get_contents($state), true) : ['maintenance' => false];
    if (file_exists($old . '/site-backup/pending.json') || file_exists($old . '/database-restore-activation/pending.json')
        || glob($old . '/account-deletion-staging/*.json') !== []
        || !is_bool($recovery['maintenance'] ?? null)
        || ($recovery['maintenance'] && ($recovery['phase'] ?? '') !== 'prepared')) {
        throw new CorePrivateStorageException('Complete pending recovery or deletion before moving storage.');
    }
}

function core_storage_initialize(string $old, string $target, string $owner): void
{
    // Serialize even first setup so a second request cannot create an empty replacement during the move.
    $lock = core_storage_lock(dirname($target) . '/.corechat-storage.lock');
    clearstatcache(true);
    $moving = $old !== $target && (file_exists($old) || is_link($old));
    if (file_exists($target) || is_link($target)) {
        if ($moving) throw new CorePrivateStorageException('Both storage folders exist. Resolve the conflict without overwriting either folder.');
        return;
    }
    if (!$moving) {
        if (!@mkdir($target, 0700) || @file_put_contents($target . '/.corechat-owner', $owner) !== strlen($owner)) {
            throw new CorePrivateStorageException('Cannot create the private folder outside the website.');
        }
        return;
    }

    core_storage_check_legacy($old);
    $locks = [];
    foreach (['site-backup/installation.lock', 'migration-state/core-migration.lock', 'database-recovery/recovery.lock'] as $name) {
        if (is_file($old . '/' . $name)) $locks[] = core_storage_lock($old . '/' . $name);
    }
    core_storage_check_pending($old);
    $source = @stat($old);
    $parent = @stat(dirname($target));
    if (!$source || !$parent || $source['dev'] !== $parent['dev'] || !is_writable($old)) {
        throw new CorePrivateStorageException('A writable location on the same filesystem is required.');
    }
    if (DIRECTORY_SEPARATOR === '/' && ($source['mode'] & 0077) && !@chmod($old, 0700)) {
        throw new CorePrivateStorageException('Restrict the old folder to the hosting account and retry.');
    }
    foreach (['.corechat-owner', '.corechat-relocate'] as $name) {
        $file = $old . '/' . $name;
        if (file_exists($file) ? @file_get_contents($file) !== $owner : @file_put_contents($file, $owner) !== strlen($owner)) {
            throw new CorePrivateStorageException('Cannot verify storage ownership for relocation.');
        }
    }
    // Windows cannot rename a tree containing open files.
    if (DIRECTORY_SEPARATOR === '\\') $locks = [];
    clearstatcache(true);
    if (file_exists($target) || is_link($target) || !@rename($old, $target)) {
        throw new CorePrivateStorageException('Cannot move the private folder. Check permissions and retry.');
    }
}

function security_private_storage_root(): string
{
    static $root = null;
    if ($root !== null) return $root;
    $app = core_storage_path(dirname(__DIR__));
    [$outer, $roots] = core_storage_boundaries($app, (string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $old = dirname($app) . DIRECTORY_SEPARATOR . 'chatspace-private';
    $custom = defined('CHATSPACE_PRIVATE_STORAGE_PATH');
    $target = core_storage_path($custom ? (string)CHATSPACE_PRIVATE_STORAGE_PATH : dirname($outer) . DIRECTORY_SEPARATOR . 'chatspace-private');
    core_storage_check_path($target, $roots);
    $owner = hash('sha256', core_storage_key($app));
    if ($custom) {
        if (!is_dir($target) && !@mkdir($target, 0700, true) && !is_dir($target)) {
            throw new CorePrivateStorageException('Cannot create the configured private folder.');
        }
    } elseif (!is_dir($target) || ($old !== $target && (@file_exists($old) || @is_link($old)))) {
        core_storage_initialize($old, $target, $owner);
    }
    core_storage_check_path($target, $roots);
    $marker = $target . '/.corechat-owner';
    if (!is_dir($target) || !is_readable($target) || !is_writable($target) || is_link($marker)
        || ((file_exists($marker) || (!$custom && $old !== $target)) && @file_get_contents($marker) !== $owner)) {
        throw new CorePrivateStorageException('Check private folder permissions and installation ownership.');
    }
    return $root = $target;
}

function security_private_storage_directory(string $category): string
{
    $category = preg_replace('/[^a-z0-9-]/', '', strtolower($category)) ?: 'files';
    $directory = security_private_storage_root() . DIRECTORY_SEPARATOR . $category;
    if (@is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
        || core_storage_key((string)@realpath($directory)) !== core_storage_key($directory)) {
        throw new CorePrivateStorageException('Cannot open a private storage category.');
    }
    return $directory;
}

/** A journal travels with the tree. A crash before or after commit can safely replay this step. */
function core_storage_finish_move(): void
{
    $target = security_private_storage_root();
    $journal = $target . '/.corechat-relocate';
    if (!file_exists($journal) && !is_link($journal)) return;
    $lock = core_storage_lock($target . '/.corechat-relocation.lock');
    clearstatcache(true);
    if (!file_exists($journal) && !is_link($journal)) return;
    if (is_link($journal) || @file_get_contents($journal) !== hash('sha256', core_storage_key(dirname(__DIR__)))
        || !chatspace_configured() || (db_driver() === 'sqlite' && !is_file(sqlite_path()))) {
        throw new CorePrivateStorageException('Verify the original database and storage configuration.');
    }
    $pdo = db_migration_connection();
    $old = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'chatspace-private' . DIRECTORY_SEPARATOR;
    $transaction = database_transaction_begin($pdo, true);
    try {
        $columns = database_migration_columns($pdo, 'server_media_assets');
        foreach (array_intersect(['storage_path', 'preview_path'], $columns) as $column) {
            $update = $pdo->prepare("UPDATE server_media_assets SET $column = ? WHERE id = ? AND $column = ?");
            $select = $pdo->prepare("SELECT id, $column FROM server_media_assets WHERE id > ? ORDER BY id LIMIT 500");
            $last = 0;
            do {
                $select->execute([$last]);
                $rows = $select->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $last = (int)$row['id'];
                    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$row[$column]);
                    if (!str_starts_with(core_storage_key($path), core_storage_key($old))) continue;
                    $tail = substr($path, strlen($old));
                    $parts = explode(DIRECTORY_SEPARATOR, $tail);
                    if (!in_array($parts[0], ['server-media', 'server-media-quarantine', 'gestures'], true)
                        || count($parts) < 2 || array_intersect($parts, ['', '.', '..'])) {
                        throw new CorePrivateStorageException('Review an invalid stored media path.');
                    }
                    $update->execute([$target . DIRECTORY_SEPARATOR . $tail, $last, $row[$column]]);
                }
            } while (count($rows) === 500);
        }
        database_transaction_commit($pdo, $transaction);
    } catch (Throwable $error) {
        database_transaction_rollback($pdo, $transaction);
        throw $error;
    }
    if (!@unlink($journal)) throw new CorePrivateStorageException('Cannot close the storage migration journal.');
}
