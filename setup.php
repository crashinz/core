<?php
require_once __DIR__ . '/includes/database_backups.php';
require_once __DIR__ . '/includes/private_storage.php';
try {
    $setupRestoreActivation = backup_sqlite_prebootstrap_activate(
        isset($_COOKIE['corechat_restore_activation'])
            ? (string)$_COOKIE['corechat_restore_activation']
            : null
    );
} catch (Throwable $error) {
    core_storage_unavailable($error);
}
if (is_array($setupRestoreActivation) && ($_GET['complete_restore'] ?? '') === '1') {
    setcookie('corechat_restore_activation', '', [
        'expires' => time() - 3600,
        'path' => rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/setup.php')), '/') . '/setup.php',
        'secure' => !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '/setup.php');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        ...$setupRestoreActivation,
        'redirect' => $script . '?done=1&restored=1',
    ], JSON_UNESCAPED_SLASHES);
    exit;
}
require_once __DIR__ . '/includes/base.php';

$error = '';
$success = '';

const CHATSPACE_SETUP_ATTEMPT_SCHEMA = 'chatspace-sqlite-setup-attempt-v1';
const CHATSPACE_SETUP_ATTEMPT_FILE = 'sqlite-setup-attempt.json';
const CHATSPACE_SETUP_ATTEMPT_MAX_BYTES = 4096;

function setup_direct_pdo(): PDO {
    if (db_driver() === 'mysql') {
        $host = defined('CHATSPACE_DB_HOST') ? CHATSPACE_DB_HOST : '127.0.0.1';
        $port = (int)(defined('CHATSPACE_DB_PORT') ? CHATSPACE_DB_PORT : 3306);
        $name = defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'chatspace_ce';
        $user = defined('CHATSPACE_DB_USER') ? CHATSPACE_DB_USER : 'root';
        $pass = defined('CHATSPACE_DB_PASS') ? CHATSPACE_DB_PASS : '';
        return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }
    $pdo = new PDO('sqlite:' . sqlite_path(), null, null, core_sqlite_open_options());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

function setup_admin_exists(bool $sharedConnection = true): bool {
    if (!chatspace_configured()) return false;
    try {
        $pdo = $sharedConnection ? db() : setup_direct_pdo();
        $exists = (bool)$pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
        if (!$sharedConnection) $pdo = null;
        return $exists;
    } catch (Throwable) {
        return false;
    }
}

function setup_requirements(): array {
    return [
        'php' => ['label' => 'PHP 8.2+', 'ok' => version_compare(PHP_VERSION, '8.2.0', '>='), 'required' => true],
        'pdo' => ['label' => 'PDO', 'ok' => extension_loaded('pdo'), 'required' => true],
        'pdo_sqlite' => ['label' => 'PDO SQLite', 'ok' => extension_loaded('pdo_sqlite'), 'required' => true],
        'pdo_mysql' => ['label' => 'PDO MySQL', 'ok' => extension_loaded('pdo_mysql'), 'required' => false],
        'fileinfo' => ['label' => 'Fileinfo uploads', 'ok' => extension_loaded('fileinfo'), 'required' => true],
        'gd' => ['label' => 'GD image handling', 'ok' => extension_loaded('gd'), 'required' => true],
        'mbstring' => ['label' => 'mbstring text handling', 'ok' => extension_loaded('mbstring'), 'required' => true],
        'openssl' => ['label' => 'OpenSSL password/session safety', 'ok' => extension_loaded('openssl'), 'required' => true],
        'curl' => ['label' => 'cURL secure remote imports', 'ok' => extension_loaded('curl'), 'required' => true],
        'zip' => ['label' => 'Zip backups/packages', 'ok' => extension_loaded('zip'), 'required' => false],
        'uploads' => ['label' => 'Writable uploads directory', 'ok' => is_writable(__DIR__ . '/assets/uploads') || is_writable(__DIR__ . '/assets'), 'required' => true],
        'includes' => ['label' => 'Writable includes directory', 'ok' => is_writable(__DIR__ . '/includes'), 'required' => true],
        'dbdir' => ['label' => 'Writable private database directory', 'ok' => is_writable(security_private_storage_directory('database')), 'required' => true],
    ];
}

function setup_protected_diagnostic(Throwable $error): string {
    try {
        $reference = bin2hex(random_bytes(8));
    } catch (Throwable) {
        $reference = substr(hash('sha256', uniqid('corechat-setup-', true)), 0, 16);
    }
    $record = [
        'event' => 'setup_failure',
        'reference' => $reference,
        'exception_class' => get_class($error),
        'exception_code' => (string)$error->getCode(),
        'message' => $error->getMessage(),
    ];
    $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    @error_log(is_string($encoded) ? $encoded : '{"event":"setup_failure","encoding":"failed"}');
    return $reference;
}

function setup_error_message(Throwable $error): string {
    if ($error instanceof CoreMigrationException) {
        return $error->getMessage() . ' [' . $error->errorCode . ']';
    }
    if ($error instanceof PDOException || preg_match('/(?:SQLSTATE\[[A-Z0-9]+\]|PDOException)/i', $error->getMessage()) === 1) {
        $reference = setup_protected_diagnostic($error);
        return 'CoreChat could not complete the database setup operation. Verify the database settings and try again. Diagnostic reference: ' . $reference . '.';
    }
    return $error->getMessage();
}

function setup_sqlite_source_path(): string {
    return __DIR__ . '/db/chatspace.sqlite';
}

function setup_attempt_storage_root(): string {
    return security_private_storage_directory('setup');
}

function setup_attempt_record_path(): string {
    return setup_attempt_storage_root() . DIRECTORY_SEPARATOR . CHATSPACE_SETUP_ATTEMPT_FILE;
}

function setup_attempt_lock_path(): string {
    return setup_attempt_storage_root() . DIRECTORY_SEPARATOR . 'sqlite-setup.lock';
}

function setup_with_attempt_lock(callable $callback): mixed {
    $lockPath = setup_attempt_lock_path();
    $handle = fopen($lockPath, 'c+b');
    if (!is_resource($handle)) {
        throw new CoreMigrationException(
            'SQLite Setup could not acquire its installation-private lock.',
            'SETUP_SQLITE_LOCK_UNAVAILABLE',
            503
        );
    }
    try {
        @chmod($lockPath, 0600);
        if (!flock($handle, LOCK_EX)) {
            throw new CoreMigrationException(
                'SQLite Setup could not acquire its installation-private lock.',
                'SETUP_SQLITE_LOCK_UNAVAILABLE',
                503
            );
        }
        return $callback();
    } finally {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function setup_atomic_create(string $path, string $content, string $errorCode): void {
    if (file_exists($path) || is_link($path)) {
        throw new CoreMigrationException(
            'SQLite Setup refused to replace existing installation state.',
            $errorCode,
            409
        );
    }
    $suffix = bin2hex(random_bytes(8));
    $temporary = str_ends_with(strtolower($path), '.php')
        ? dirname($path) . DIRECTORY_SEPARATOR . '.config.partial-' . $suffix . '.php'
        : $path . '.partial-' . $suffix;
    $handle = fopen($temporary, 'xb');
    if (!is_resource($handle)) {
        throw new CoreMigrationException(
            'SQLite Setup could not stage installation state.',
            $errorCode,
            503
        );
    }
    $writeFailure = null;
    try {
        $length = strlen($content);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new CoreMigrationException(
                    'SQLite Setup could not write installation state.',
                    $errorCode,
                    503
                );
            }
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new CoreMigrationException(
                'SQLite Setup could not synchronize installation state.',
                $errorCode,
                503
            );
        }
    } catch (Throwable $error) {
        $writeFailure = $error;
    } finally {
        fclose($handle);
    }
    if ($writeFailure instanceof Throwable) {
        @unlink($temporary);
        throw $writeFailure;
    }
    if (file_exists($path) || is_link($path) || !rename($temporary, $path)) {
        @unlink($temporary);
        throw new CoreMigrationException(
            'SQLite Setup could not atomically commit installation state.',
            $errorCode,
            503
        );
    }
    @chmod($path, 0600);
}

function setup_attempt_cleanup_partial_metadata(): void {
    $root = setup_attempt_storage_root();
    $prefix = CHATSPACE_SETUP_ATTEMPT_FILE . '.partial-';
    foreach (scandir($root) ?: [] as $name) {
        if (!str_starts_with($name, $prefix)
            || preg_match('/^sqlite-setup-attempt\.json\.partial-[a-f0-9]{16}$/', $name) !== 1) {
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || (file_exists($path) && !is_file($path)) || !@unlink($path)) {
            throw new CoreMigrationException(
                'SQLite Setup found unsafe interrupted metadata.',
                'SETUP_SQLITE_ATTEMPT_METADATA_UNSAFE',
                409
            );
        }
    }
}

function setup_config_cleanup_partial_files(): void {
    $directory = dirname(CHATSPACE_CONFIG);
    foreach (scandir($directory) ?: [] as $name) {
        if (preg_match('/^\.config\.partial-[a-f0-9]{16}\.php$/', $name) !== 1) {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || (file_exists($path) && !is_file($path)) || !@unlink($path)) {
            throw new CoreMigrationException(
                'Setup found unsafe interrupted configuration staging.',
                'SETUP_CONFIG_PARTIAL_UNSAFE',
                409
            );
        }
    }
}

function setup_attempt_database_path(string $basename): string {
    if (!core_sqlite_managed_name($basename)) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata contains an invalid database identity.',
            'SETUP_SQLITE_ATTEMPT_PATH_INVALID',
            409
        );
    }
    $directory = security_private_storage_directory('database');
    if (!is_writable($directory) || file_exists(__DIR__ . '/db/' . $basename) || is_link(__DIR__ . '/db/' . $basename)) {
        throw new CoreMigrationException(
            'SQLite Setup requires a writable private directory and no conflicting legacy file.',
            'SETUP_SQLITE_DB_DIRECTORY_UNSAFE',
            503
        );
    }
    $path = $directory . DIRECTORY_SEPARATOR . $basename;
    if (hash_equals(
        strtolower((string)realpath(setup_sqlite_source_path())),
        strtolower((string)realpath($path))
    )) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata may not target the bundled seed.',
            'SETUP_SQLITE_ATTEMPT_TARGETS_SOURCE',
            409
        );
    }
    return $path;
}

function setup_attempt_read(): ?array {
    $path = setup_attempt_record_path();
    if (!file_exists($path) && !is_link($path)) return null;
    if (is_link($path) || !is_file($path)) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata is unsafe.',
            'SETUP_SQLITE_ATTEMPT_METADATA_UNSAFE',
            409
        );
    }
    $bytes = filesize($path);
    if ($bytes === false || $bytes < 2 || $bytes > CHATSPACE_SETUP_ATTEMPT_MAX_BYTES) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata is incomplete.',
            'SETUP_SQLITE_ATTEMPT_METADATA_INVALID',
            409
        );
    }
    try {
        $record = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata is unreadable.',
            'SETUP_SQLITE_ATTEMPT_METADATA_INVALID',
            409,
            $error
        );
    }
    $expectedKeys = [
        'attempt_public_id',
        'created_at',
        'database_basename',
        'schema',
        'source_sha256',
    ];
    if (!is_array($record)) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata is invalid.',
            'SETUP_SQLITE_ATTEMPT_METADATA_INVALID',
            409
        );
    }
    $actualKeys = array_keys($record);
    sort($actualKeys, SORT_STRING);
    sort($expectedKeys, SORT_STRING);
    $authority = database_migration_bundled_seed_authority();
    if ($actualKeys !== $expectedKeys
        || ($record['schema'] ?? null) !== CHATSPACE_SETUP_ATTEMPT_SCHEMA
        || preg_match('/^[a-f0-9-]{36}$/i', (string)($record['attempt_public_id'] ?? '')) !== 1
        || !hash_equals($authority['sha256'], (string)($record['source_sha256'] ?? ''))
        || !is_string($record['created_at'] ?? null)
        || strtotime((string)$record['created_at']) === false) {
        throw new CoreMigrationException(
            'SQLite Setup attempt metadata is invalid.',
            'SETUP_SQLITE_ATTEMPT_METADATA_INVALID',
            409
        );
    }
    $record['database_path'] = setup_attempt_database_path(
        (string)$record['database_basename']
    );
    return $record;
}

function setup_attempt_create(string $basename): array {
    $record = [
        'attempt_public_id' => uuid_v4(),
        'created_at' => gmdate('c'),
        'database_basename' => $basename,
        'schema' => CHATSPACE_SETUP_ATTEMPT_SCHEMA,
        'source_sha256' => database_migration_bundled_seed_authority()['sha256'],
    ];
    setup_atomic_create(
        setup_attempt_record_path(),
        database_migrations_canonical_json($record) . "\n",
        'SETUP_SQLITE_ATTEMPT_RECORD_COMMIT_FAILED'
    );
    $record['database_path'] = setup_attempt_database_path($basename);
    return $record;
}

function setup_attempt_clear(): void {
    $path = setup_attempt_record_path();
    if ((file_exists($path) || is_link($path))
        && (is_link($path) || !is_file($path) || !@unlink($path))) {
        throw new CoreMigrationException(
            'SQLite Setup could not clear completed attempt metadata.',
            'SETUP_SQLITE_ATTEMPT_CLEAR_FAILED',
            503
        );
    }
}

function setup_attempt_remove_database(string $path): void {
    $expected = setup_attempt_database_path(basename($path));
    if (!hash_equals($expected, $path)) {
        throw new CoreMigrationException(
            'SQLite Setup refused an unowned cleanup target.',
            'SETUP_SQLITE_CLEANUP_TARGET_UNOWNED',
            409
        );
    }
    foreach ([$path, $path . '-wal', $path . '-shm'] as $candidate) {
        clearstatcache(true, $candidate);
        if (!file_exists($candidate) && !is_link($candidate)) continue;
        if (is_link($candidate) || !is_file($candidate) || !@unlink($candidate)) {
            throw new CoreMigrationException(
                'SQLite Setup could not safely clean its exact failed attempt.',
                'SETUP_SQLITE_ATTEMPT_CLEANUP_FAILED',
                503
            );
        }
    }
}

function setup_sqlite_open_direct(string $path): PDO {
    $pdo = new PDO(
        'sqlite:' . $path,
        null,
        null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = ' . CHATSPACE_SQLITE_BUSY_TIMEOUT_MS);
    return $pdo;
}

function setup_sqlite_validate_current(PDO $pdo): array {
    $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
    $quick = (string)$pdo->query('PRAGMA quick_check')->fetchColumn();
    $foreignKeyFinding = $pdo->query('PRAGMA foreign_key_check')->fetch();
    $status = database_migration_status($pdo);
    $manifest = database_migrations_manifest();
    $ledger = database_migration_ledger_rows($pdo);
    $ledgerComplete = count($manifest) === count($ledger);
    if ($ledgerComplete) {
        foreach ($manifest as $index => $migration) {
            $row = $ledger[$index] ?? [];
            if (($row['migration_id'] ?? null) !== $migration['id']
                || !hash_equals((string)$migration['checksum'], (string)($row['checksum'] ?? ''))
                || !in_array((string)($row['result'] ?? ''), ['applied', 'adopted'], true)) {
                $ledgerComplete = false;
                break;
            }
        }
    }
    $users = database_migration_table_exists($pdo, 'users')
        ? (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()
        : -1;
    $admins = database_migration_table_exists($pdo, 'users')
        ? (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()
        : -1;
    if ($integrity !== 'ok'
        || $quick !== 'ok'
        || $foreignKeyFinding !== false
        || !$status['current']
        || !$status['release_complete']
        || $status['pending_count'] !== 0
        || $status['defects'] !== []
        || !$ledgerComplete
        || $users !== 0
        || $admins !== 0) {
        throw new CoreMigrationException(
            'SQLite setup did not produce the complete current clean-install schema.',
            'SETUP_SQLITE_FINAL_VALIDATION_FAILED',
            500
        );
    }
    return [
        'status' => $status,
        'integrity_check' => $integrity,
        'quick_check' => $quick,
        'foreign_key_check' => 'ok',
        'ledger_count' => count($ledger),
        'users' => $users,
        'admins' => $admins,
    ];
}

function setup_attempt_reconcile_locked(): array {
    setup_attempt_cleanup_partial_metadata();
    setup_config_cleanup_partial_files();
    $record = setup_attempt_read();
    if ($record === null) return ['status' => 'none'];
    $path = (string)$record['database_path'];
    if (chatspace_configured()) {
        $configuredPath = db_driver() === 'sqlite' ? realpath(sqlite_path()) : false;
        $attemptPath = realpath($path);
        if (db_driver() !== 'sqlite'
            || $configuredPath === false
            || $attemptPath === false
            || !hash_equals($attemptPath, $configuredPath)) {
            throw new CoreMigrationException(
                'SQLite Setup found attempt metadata that does not own the configured database.',
                'SETUP_SQLITE_ATTEMPT_CONFIGURATION_MISMATCH',
                409
            );
        }
        $pdo = setup_sqlite_open_direct($path);
        try {
            setup_sqlite_validate_current($pdo);
        } finally {
            $pdo = null;
        }
        setup_attempt_clear();
        return ['status' => 'configured-current-preserved'];
    }
    if (is_file(CHATSPACE_CONFIG) || is_link(CHATSPACE_CONFIG)) {
        throw new CoreMigrationException(
            'SQLite Setup found durable configuration that could not be reconciled safely.',
            'SETUP_SQLITE_CONFIG_RECONCILIATION_REQUIRED',
            409
        );
    }
    setup_attempt_remove_database($path);
    setup_attempt_clear();
    return ['status' => 'unconfigured-attempt-cleaned'];
}

function setup_attempt_reconcile(): array {
    return setup_with_attempt_lock(
        static fn(): array => setup_attempt_reconcile_locked()
    );
}

function setup_sqlite_copy_exact(
    string $source,
    string $destination,
    ?callable $reservationObserver = null
): void {
    $input = fopen($source, 'rb');
    $output = fopen($destination, 'xb');
    if (!is_resource($input) || !is_resource($output)) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        throw new CoreMigrationException(
            'SQLite Setup could not reserve its randomized database.',
            'SETUP_SQLITE_DESTINATION_RESERVATION_FAILED',
            503
        );
    }
    if ($reservationObserver !== null) $reservationObserver();
    try {
        $copied = stream_copy_to_stream($input, $output);
        if ($copied !== database_migration_bundled_seed_authority()['bytes']) {
            throw new CoreMigrationException(
                'The bundled SQLite release seed changed during transfer.',
                'SETUP_SQLITE_SOURCE_CHANGED_DURING_TRANSFER',
                503
            );
        }
        if (!fflush($output)
            || (function_exists('fsync') && !fsync($output))) {
            throw new CoreMigrationException(
                'SQLite Setup could not transfer the bundled release seed exactly.',
                'SETUP_SQLITE_DESTINATION_TRANSFER_FAILED',
                503
            );
        }
    } finally {
        fclose($input);
        fclose($output);
    }
}

function setup_config_content(array $cfg): string {
    $lines = ["<?php", "// Auto-generated by ChatSpace CE setup. Edit carefully.", "const CHATSPACE_DB_DRIVER = " . var_export($cfg['driver'], true) . ";"];
    if ($cfg['driver'] === 'mysql') {
        $lines[] = "const CHATSPACE_DB_HOST = " . var_export($cfg['host'], true) . ";";
        $lines[] = "const CHATSPACE_DB_PORT = " . (int)$cfg['port'] . ";";
        $lines[] = "const CHATSPACE_DB_NAME = " . var_export($cfg['name'], true) . ";";
        $lines[] = "const CHATSPACE_DB_USER = " . var_export($cfg['user'], true) . ";";
        $lines[] = "const CHATSPACE_DB_PASS = " . var_export($cfg['pass'], true) . ";";
    } else {
        $sqlitePath = realpath($cfg['sqlite_path'] ?? '') ?: (string)($cfg['sqlite_path'] ?? '');
        $expected = setup_attempt_database_path(basename($sqlitePath));
        if ($sqlitePath !== $expected) {
            throw new RuntimeException('SQLite must stay in the private database directory.');
        }
        $lines[] = "const CHATSPACE_SQLITE_FILENAME = '" . basename($sqlitePath) . "';";
    }
    return implode("\n", $lines) . "\n";
}

function write_setup_config(array $cfg): void {
    $content = setup_config_content($cfg);
    setup_atomic_create(CHATSPACE_CONFIG, $content, 'SETUP_CONFIG_ATOMIC_COMMIT_FAILED');
    $actual = file_get_contents(CHATSPACE_CONFIG);
    if (!is_string($actual) || !hash_equals($content, $actual)) {
        throw new CoreMigrationException(
            'Setup configuration could not be verified after atomic commit.',
            'SETUP_CONFIG_POST_COMMIT_VERIFICATION_FAILED',
            503
        );
    }
}

function setup_sqlite_install(?callable $phaseObserver = null): array {
    return setup_with_attempt_lock(function () use ($phaseObserver): array {
        setup_attempt_reconcile_locked();
        if (chatspace_configured() || is_file(CHATSPACE_CONFIG) || is_link(CHATSPACE_CONFIG)) {
            throw new CoreMigrationException(
                'SQLite Setup refused to replace existing durable configuration.',
                'SETUP_CONFIG_ALREADY_PRESENT',
                409
            );
        }
        $source = setup_sqlite_source_path();
        database_migration_validate_bundled_seed_file($source);
        if ($phaseObserver !== null) $phaseObserver('source-validated', null);

        $attempt = null;
        for ($index = 0; $index < 8; $index++) {
            $basename = 'chatspace-' . uuid_v4() . '.sqlite';
            $destination = setup_attempt_database_path($basename);
            if (file_exists($destination) || is_link($destination)) continue;
            $attempt = setup_attempt_create($basename);
            break;
        }
        if (!is_array($attempt)) {
            throw new CoreMigrationException(
                'SQLite Setup could not reserve a unique randomized database.',
                'SETUP_SQLITE_DESTINATION_IDENTITY_EXHAUSTED',
                503
            );
        }

        $destination = (string)$attempt['database_path'];
        $configCommitted = false;
        $destinationOwned = false;
        try {
            if ($phaseObserver !== null) $phaseObserver('attempt-owned', $destination);
            setup_sqlite_copy_exact(
                $source,
                $destination,
                static function () use (&$destinationOwned): void {
                    $destinationOwned = true;
                }
            );
            database_migration_validate_bundled_seed_file($source);
            database_migration_validate_bundled_seed_copy($destination);
            if ($phaseObserver !== null) $phaseObserver('copy-validated', $destination);

            $pdo = setup_sqlite_open_direct($destination);
            try {
                database_migrations_install_clean($pdo);
                setup_sqlite_validate_current($pdo);
            } finally {
                $pdo = null;
            }
            if ($phaseObserver !== null) $phaseObserver('migration-validated', $destination);

            write_setup_config(['driver' => 'sqlite', 'sqlite_path' => $destination]);
            $configCommitted = true;
            if ($phaseObserver !== null) $phaseObserver('config-committed', $destination);
            setup_attempt_clear();
            return [
                'status' => 'installed',
                'database_basename' => basename($destination),
                'attempt_public_id' => $attempt['attempt_public_id'],
            ];
        } catch (Throwable $error) {
            if (!$configCommitted && !is_file(CHATSPACE_CONFIG) && !is_link(CHATSPACE_CONFIG)) {
                $failureMessage = $error->getMessage();
                $failureCode = $error instanceof CoreMigrationException
                    ? $error->errorCode
                    : 'SETUP_SQLITE_ATTEMPT_FAILED';
                $failureStatus = $error instanceof CoreMigrationException
                    ? $error->httpStatus
                    : 500;
                unset($error);
                if (function_exists('gc_collect_cycles')) gc_collect_cycles();
                try {
                    if ($destinationOwned) setup_attempt_remove_database($destination);
                    setup_attempt_clear();
                } catch (Throwable $cleanupError) {
                    throw new CoreMigrationException(
                        'SQLite Setup failed and its exact attempt could not be cleaned safely.',
                        'SETUP_SQLITE_FAILURE_CLEANUP_REQUIRED',
                        503,
                        $cleanupError
                    );
                }
                throw new CoreMigrationException(
                    $failureMessage,
                    $failureCode,
                    $failureStatus
                );
            }
            throw $error;
        }
    });
}

function setup_avatar_upload(): string {
    security_authorize_outside_content_or_json(chatspace_configured() ? db() : null, null, 'setup_avatar', ['setup_allowed' => !setup_admin_exists(), 'source' => 'setup']);
    if (empty($_FILES['avatar']['tmp_name']) || !is_uploaded_file($_FILES['avatar']['tmp_name'])) {
        throw new RuntimeException('Admin avatar is required.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES['avatar']['tmp_name']) ?: '';
    $allowed = ['image/gif' => 'gif', 'image/webp' => 'webp'];
    $dims = @getimagesize($_FILES['avatar']['tmp_name']);
    if (!isset($allowed[$mime]) || !security_valid_image_file((string)$_FILES['avatar']['tmp_name'], $mime) || (int)$_FILES['avatar']['size'] > 5 * 1024 * 1024 || !$dims || $dims[0] < 42 || $dims[1] < 42 || $dims[0] > 250 || $dims[1] > 250) {
        throw new RuntimeException('Use an optimized GIF or WEBP avatar under 5 MB and between 42x42 and 250x250.');
    }
    $dir = __DIR__ . '/assets/uploads/avatars';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $file = bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    $dest = $dir . '/' . $file;
    if (!move_uploaded_file($_FILES['avatar']['tmp_name'], $dest)) {
        throw new RuntimeException('Could not save admin avatar.');
    }
    $public = '/assets/uploads/avatars/' . $file;
    security_assert_storage_destination('setup_avatar', $public);
    return $public;
}

function setup_brand_logo_upload(): string {
    if (empty($_FILES['community_logo']['tmp_name']) || !is_uploaded_file($_FILES['community_logo']['tmp_name'])) {
        return '';
    }
    security_authorize_outside_content_or_json(chatspace_configured() ? db() : null, null, 'setup_branding', ['setup_allowed' => !setup_admin_exists(), 'source' => 'setup']);
    return private_site_branding_store_logo_upload(
        (array)$_FILES['community_logo'],
        'setup_branding'
    );
}

function setup_response(array $payload, int $status = 200): never {
    json_out($payload, $status);
}

function setup_restore_backup_upload(): array {
    if (!chatspace_configured()) throw new RuntimeException('Database setup is not complete.');
    if (setup_admin_exists(false)) throw new RuntimeException('Setup restore is only available before the first admin account exists.');
    if (empty($_FILES['database']['tmp_name']) || !is_uploaded_file($_FILES['database']['tmp_name'])) {
        throw new RuntimeException('Choose a backup file to import.');
    }
    security_authorize_outside_content_or_json(db(), null, 'setup_database_import', ['setup_allowed' => !setup_admin_exists(false), 'source' => 'setup_restore']);
    $tmp = $_FILES['database']['tmp_name'];
    $actualBytes = filesize((string)$tmp);
    if ($actualBytes === false || $actualBytes < 1 || $actualBytes > app_setting_bytes(db(), 'database_import_max_size_mb', 512)) {
        throw new RuntimeException('Import file exceeds the configured backup size limit.');
    }
    $decoded = json_decode((string)file_get_contents($tmp), true);
    if (is_array($decoded) && ($decoded['format'] ?? '') === 'chatspace-ce-portable-bundle') {
        $result = backup_import_core_bundle(db(), $decoded, 0);
    } else {
        $result = backup_restore_sqlite_upload($tmp, true, 0);
    }
    if (!empty($result['pending_activation'])) return $result;
    if (!setup_admin_exists()) {
        throw new RuntimeException('Backup restored, but it did not include an admin account. Import a backup with an admin user or create a new admin user.');
    }
    unset($_SESSION['user_id'], $_SESSION['session_locked']);
    return $result;
}

$setupReconciliationBlocked = false;
try {
    setup_attempt_reconcile();
} catch (Throwable $setupReconciliationError) {
    $setupReconciliationBlocked = true;
    $error = setup_error_message($setupReconciliationError);
}
$step = chatspace_configured() ? 'admin' : 'database';

$isSetupRestorePost = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'restore';
if (!$setupReconciliationBlocked && !$isSetupRestorePost && setup_admin_exists() && ($_GET['done'] ?? '') !== '1') {
    redirect_to('/login.php');
}

if (!$setupReconciliationBlocked && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'database') {
    $driver = (string)($_POST['db_driver'] ?? 'sqlite');
    if (!in_array($driver, ['sqlite', 'mysql'], true)) {
        $error = 'Choose SQLite or MySQL/MariaDB.';
    } else {
        try {
            if ($driver === 'sqlite') {
                if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('PDO SQLite is required for SQLite installs.');
                if (!is_writable(__DIR__ . '/includes') || !is_writable(security_private_storage_directory('database'))) throw new RuntimeException('The configuration and private database directories must be writable.');
                setup_sqlite_install();
                redirect_to('/setup.php');
            }

            if (!extension_loaded('pdo_mysql')) throw new RuntimeException('PDO MySQL is required for MySQL/MariaDB installs.');
            $host = trim((string)($_POST['db_host'] ?? '127.0.0.1'));
            $port = (int)($_POST['db_port'] ?? 3306);
            $name = preg_replace('/[^A-Za-z0-9_]/', '', trim((string)($_POST['db_name'] ?? 'chatspace_ce')));
            $dbUser = trim((string)($_POST['db_user'] ?? ''));
            $dbPass = (string)($_POST['db_pass'] ?? '');
            if ($host === '' || $name === '' || $dbUser === '') throw new RuntimeException('Database host, name, and user are required.');

            $server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $server->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $test = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            migrate($test);
            write_setup_config(['driver' => 'mysql', 'host' => $host, 'port' => $port, 'name' => $name, 'user' => $dbUser, 'pass' => $dbPass]);
            redirect_to('/setup.php');
        } catch (Throwable $e) {
            $error = setup_error_message($e);
            $step = 'database';
        }
    }
}

if (!$setupReconciliationBlocked && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'admin') {
    $username = trim((string)($_POST['username'] ?? ''));
    $name = trim((string)($_POST['display_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    try {
        if (!chatspace_configured()) throw new RuntimeException('Database setup is not complete.');
        if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Username and a valid private login email are required.');
        }
        if (strlen($password) < 8 || $password !== $confirm) throw new RuntimeException('Use matching passwords of at least 8 characters.');
        if (empty($_POST['accept_terms']) || empty($_POST['accept_rules'])) {
            throw new RuntimeException('Review and accept the complete current Terms and Community Rules.');
        }
        $registryValues = json_decode((string)($_POST['settings_registry_values'] ?? ''), true);
        if (!is_array($registryValues)) {
            $registryValues = [];
            foreach (settings_registry_snapshot(db(), 'setup')['visibleEntries'] as $entry) {
                if (!in_array($entry['type'], ['asset', 'fixed', 'profile-review', 'secret'], true)) $registryValues[$entry['id']] = $entry['currentValue'];
            }
        }
        $communityName = trim((string)($registryValues['community_name'] ?? ''));
        if ((function_exists('mb_strlen') ? mb_strlen($communityName, 'UTF-8') : strlen($communityName)) > 80) {
            throw new RuntimeException('Community name must be 80 characters or less.');
        }
        $communityLogo = setup_brand_logo_upload();
        $avatar = setup_avatar_upload();
        $pdo = db();
        $transaction = database_transaction_begin($pdo, !db_uses_mysql_syntax($pdo));
        $databaseCompatibilityTransaction = null;
        try {
            $submittedDisplayLimit = (int)($registryValues['profile_limit_display_name']
                ?? MEMBER_PROFILE_DISPLAY_NAME_MAX);
            if ($name !== '' && member_profiles_text_length($name) > $submittedDisplayLimit) {
                throw new RuntimeException(
                    'Display name must be ' . $submittedDisplayLimit . ' characters or less.'
                );
            }
            $identity = member_profiles_validate_identity($pdo, $username, $name);
            $stmt = $pdo->prepare('INSERT INTO users (email, username, password_hash, display_name, role, avatar_path) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$email, $identity['username'], password_hash($password, PASSWORD_DEFAULT), $identity['display_name'], 'admin', $avatar]);
            $adminUserId = (int)$pdo->lastInsertId();
            member_profiles_initialize_user($pdo, $adminUserId);
            moderation_identity_initialize_user($pdo, $adminUserId, 'setup', true);
            moderation_identity_record_acceptance($pdo, $adminUserId, 'setup-owner-creation');
            $registryValues['community_name'] = $communityName;
            if ($communityLogo !== '') $registryValues['community_logo_path'] = $communityLogo;
            $registryResult = settings_registry_update(
                $pdo,
                [
                    'operation' => 'set_many',
                    'values' => $registryValues,
                    'confirmed' => true,
                    'authentication_protection_disable_confirmed' => !empty($_POST['authentication_protection_disable_confirmed']),
                    'request_id' => uuid_v4(),
                ],
                $_POST['settings_registry_revision'] ?? null,
                $adminUserId,
                'setup',
                [
                    'validated_asset_upload' => $communityLogo !== '',
                    'external_transaction_finalizer' => true,
                ]
            );
            if (empty($registryResult['ok'])) throw new RuntimeException((string)($registryResult['error'] ?? 'Setup settings could not be saved.'));
            $databaseCompatibilityTransaction = $registryResult['_databaseCompatibilityTransaction'] ?? null;
            database_transaction_commit($pdo, $transaction);
            if (is_array($databaseCompatibilityTransaction)) {
                database_compatibility_policy_commit_update($databaseCompatibilityTransaction);
                $databaseCompatibilityTransaction = null;
            }
        } catch (Throwable $transactionError) {
            database_transaction_rollback($pdo, $transaction);
            if (is_array($databaseCompatibilityTransaction)) {
                database_compatibility_policy_rollback_update($databaseCompatibilityTransaction);
            }
            throw $transactionError;
        }
        authenticate_user($adminUserId);
        ocx_media_inbox_schedule($pdo, true);
        redirect_to('/setup.php?done=1');
    } catch (Throwable $e) {
        $error = setup_error_message($e);
        $step = 'admin';
    }
}

if (!$setupReconciliationBlocked && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'restore') {
    try {
        $restoreResult = setup_restore_backup_upload();
        if (!empty($restoreResult['pending_activation'])) {
            $cookiePath = rtrim(app_base_path(), '/') . '/setup.php';
            setcookie('corechat_restore_activation', (string)$restoreResult['activation_token'], [
                'expires' => time() + 300,
                'path' => $cookiePath,
                'secure' => !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off',
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            header('Location: ' . app_url('/setup.php?complete_restore=1'), true, 303);
            exit;
        }
        setup_response(['ok' => true, 'redirect' => app_url('/setup.php?done=1&restored=1')]);
    } catch (Throwable $e) {
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $publicError = setup_error_message($e);
        if (str_contains($accept, 'application/json') || (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
            setup_response(['error' => $publicError], 400);
        }
        $error = $publicError;
        $step = 'admin';
    }
}

if (($_GET['done'] ?? '') === '1') $step = 'done';
$restoredSetup = ($_GET['restored'] ?? '') === '1';
$requirements = setup_requirements();
$requiredMissing = array_filter($requirements, fn($r) => $r['required'] && !$r['ok']);
$setupSettingsRegistry = $step === 'admin' && chatspace_configured() ? settings_registry_snapshot(db(), 'setup') : null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Setup - ChatSpace CE</title>
  <link rel="stylesheet" href="<?= e(app_url('/assets/css/styles.css?v=20260824-settings-cards-r1')) ?>">
<link rel="stylesheet" href="<?= e(app_url('/assets/css/popup-behavior.css?v=20260916-r1')) ?>">
</head>
<body data-app-base="<?= e(app_base_path()) ?>" data-csrf="<?= e(csrf_token()) ?>">
<main class="setup-shell">
  <section class="setup-card">
    <div class="app-title setup-brand setup-brand-full">
      <img src="<?= e(app_url('/assets/images/logos/chatspace-ce-full-logo.png')) ?>" alt="ChatSpace Community Edition">
    </div>
    <div class="setup-steps">
      <span class="setup-step <?= $step === 'database' ? 'active' : 'done' ?>">Database</span>
      <span class="setup-step-sep">→</span>
      <span class="setup-step <?= $step === 'admin' ? 'active' : (in_array($step, ['done'], true) ? 'done' : '') ?>">Admin User</span>
      <span class="setup-step-sep">→</span>
      <span class="setup-step <?= $step === 'done' ? 'active' : '' ?>">Finalize</span>
    </div>

    <?php if ($error): ?><div class="setup-alert setup-alert-error" role="alert" aria-live="assertive"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="setup-alert setup-alert-ok" role="status" aria-live="polite"><?= e($success) ?></div><?php endif; ?>

    <?php if ($step === 'database'): ?>
      <h1>Database Setup</h1>
      <p class="subtitle">Choose the database engine for this ChatSpace installation.</p>
      <div class="setup-preflight">
        <?php foreach ($requirements as $req): ?>
          <div class="setup-check <?= $req['ok'] ? 'ok' : ($req['required'] ? 'bad' : 'warn') ?>">
            <span><?= $req['ok'] ? '✓' : '!' ?></span>
            <strong><?= e($req['label']) ?></strong>
            <em><?= $req['required'] ? 'Required' : 'Optional' ?></em>
          </div>
        <?php endforeach; ?>
      </div>
      <form method="post" class="setup-form" novalidate>
        <?= csrf_input() ?>
        <input type="hidden" name="step" value="database">
        <div class="setup-choice-grid">
          <label class="setup-choice">
            <input class="setup-db-radio" type="radio" name="db_driver" value="sqlite" checked>
            <span class="setup-choice-card">
              <strong>SQLite</strong>
              <span>Single-file database, easiest to move, backup, and test locally.</span>
              <em>Recommended for Community Edition</em>
            </span>
          </label>
          <label class="setup-choice">
            <input class="setup-db-radio" type="radio" name="db_driver" value="mysql">
            <span class="setup-choice-card">
              <strong>MySQL / MariaDB</strong>
              <span>Use an existing database server or a fakeSQL compatibility host.</span>
              <em>For hosted database environments</em>
            </span>
          </label>
        </div>
        <div class="mysql-fields" id="setup-mysql-fields" hidden>
          <div class="form-row">
            <label>Database host<input name="db_host" value="<?= e($_POST['db_host'] ?? '127.0.0.1') ?>"></label>
            <label>Port<input name="db_port" type="number" value="<?= e($_POST['db_port'] ?? '3306') ?>"></label>
          </div>
          <label>Database name<input name="db_name" value="<?= e($_POST['db_name'] ?? 'chatspace_ce') ?>"></label>
          <div class="form-row">
            <label>Username<input name="db_user" value="<?= e($_POST['db_user'] ?? 'root') ?>" autocomplete="username"></label>
            <label>Password<input name="db_pass" type="password" autocomplete="current-password"></label>
          </div>
        </div>
        <button class="btn btn-primary setup-submit" type="submit" <?= $requiredMissing ? 'disabled' : '' ?>>Continue</button>
      </form>
    <?php elseif ($step === 'admin'): ?>
      <h1>Admin Account</h1>
      <p class="subtitle">Create the first admin user, or import an existing ChatSpace backup to restore users, rooms, settings, and files now.</p>
      <div class="setup-admin-mode">
        <button class="setup-mode-tab active" type="button" data-setup-mode="create">Create Admin User</button>
        <span>or</span>
        <button class="setup-mode-tab" type="button" data-setup-mode="restore">Import Backup</button>
      </div>
      <section class="setup-mode-panel active" id="setup-mode-create">
        <form method="post" class="setup-form" enctype="multipart/form-data" novalidate>
          <?= csrf_input() ?>
          <input type="hidden" name="step" value="admin">
          <label>Username<input name="username" required minlength="3" maxlength="32" pattern="[a-z0-9][a-z0-9_.\x2d]{2,31}" autocomplete="username"></label>
          <label>Display name <span class="minor">(optional; Username is shown when blank)</span><input name="display_name" autocomplete="nickname"></label>
          <label>Avatar image
            <span class="file-picker">
              <input id="setup-avatar" type="file" name="avatar" accept="image/jpeg,image/png,image/gif,image/webp" required>
              <span class="file-picker-btn">Choose Avatar</span>
              <span class="file-picker-name" id="setup-avatar-name">No file selected</span>
            </span>
          </label>
          <label>Email<input name="email" type="email" required autocomplete="email"></label>
          <div class="form-row">
            <label>Password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label>
            <label>Confirm password<input name="confirm_password" type="password" minlength="8" required autocomplete="new-password"></label>
          </div>
          <div class="policy-acceptance-summary">
            <h2>First Administrator Account Agreement</h2>
            <p><strong>This acceptance applies to the administrator account you are creating. It is not a software-license agreement or a server settings choice.</strong></p>
            <p>Review the complete <a href="<?= e(app_url('/policy.php')) ?>" target="_blank" rel="noopener">Terms of Use v<?= e(MODERATION_IDENTITY_TERMS_VERSION) ?> and Community Rules v<?= e(MODERATION_IDENTITY_RULES_VERSION) ?></a>.</p>
            <label class="check-label"><input type="checkbox" name="accept_terms" value="1" required> I accept the complete current Terms of Use.</label>
            <label class="check-label"><input type="checkbox" name="accept_rules" value="1" required> I accept the complete current Community Rules.</label>
          </div>
          <input id="setup-settings-registry-values" type="hidden" name="settings_registry_values" value="">
          <input id="setup-authentication-protection-disable-confirmed" type="hidden" name="authentication_protection_disable_confirmed" value="0">
          <input type="hidden" name="settings_registry_revision" value="<?= e((string)($setupSettingsRegistry['revision'] ?? 1)) ?>">
          <script id="setup-settings-registry-data" type="application/json"><?= json_encode($setupSettingsRegistry, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
          <div class="setup-branding-fields settings-registry-setup" data-settings-scroll-owner tabindex="0" role="region" aria-label="Complete Setup installation settings">
            <div class="settings-registry-heading">
              <div><h2>Installation Settings</h2><p class="minor">Setup and Admin use the same settings, categories, defaults, and validation.</p></div>
              <div class="settings-registry-state" id="setup-settings-compatibility-state" aria-live="polite">Recommended default</div>
            </div>
            <div id="setup-settings-unlock"></div>
            <section class="branding-license-authority" aria-labelledby="setup-branding-license-title">
              <div class="branding-license-actions">
                <a class="btn btn-primary branding-license-link" href="<?= e(app_url('/license.php')) ?>" id="setup-branding-license-title">View original License</a>
                <a class="btn branding-license-link" href="<?= e(app_url('/changelog.php')) ?>">View exe's Changelog</a>
              </div>
              <div class="branding-license-reminder-card">
                <h3>Branding and License Reminder</h3>
                <p data-branding-reminder-authority><?= e(PRIVATE_SITE_BRANDING_REMINDER_DEFAULT) ?></p>
                <button class="btn" type="button" data-edit-branding-reminder>Edit reminder wording</button>
              </div>
            </section>
            <div class="settings-registry-toolbar" role="search">
              <label>Search settings<input id="setup-settings-search" type="search" autocomplete="off" placeholder="Label, help, category, alias, or setting ID"></label>
              <label>Filter<select id="setup-settings-filter"><option value="all">All</option><option value="enabled">Enabled</option><option value="disabled">Disabled</option><option value="changed">Changed from default</option><option value="original">Original-author compatibility relevant</option></select></label>
            </div>
            <div class="shared-form-actions">
              <button class="btn" id="setup-settings-original" type="button">Use Original-compatible Values</button>
              <button class="btn" id="setup-settings-framework" type="button">Use Recommended Defaults</button>
              <button class="btn btn-danger" id="setup-settings-reset-optional" type="button">Reset All Optional Settings</button>
            </div>
            <div id="setup-settings-registry" class="settings-registry"></div>
          </div>
          <button class="btn btn-primary setup-submit" type="submit">Create Admin User</button>
        </form>
      </section>
      <section class="setup-mode-panel" id="setup-mode-restore">
        <form method="post" class="setup-form setup-restore-form" id="setup-restore-form" enctype="multipart/form-data" novalidate>
          <?= csrf_input() ?>
          <input type="hidden" name="step" value="restore">
          <div class="setup-import-note">
            Import a full SQLite backup or a portable JSON bundle. Portable imports apply whatever sections are present and include bundled files such as avatars, room media, gestures, and link icons.
          </div>
          <label>Backup file
            <span class="file-picker">
              <input id="setup-backup-file" name="database" type="file" accept=".sqlite,.db,.json,application/json,application/vnd.sqlite3,application/octet-stream" required>
              <span class="file-picker-btn">Choose Backup</span>
              <span class="file-picker-name" id="setup-backup-name">No file selected</span>
            </span>
          </label>
          <span class="upload-progress" id="setup-backup-progress" aria-live="polite">
            <span class="upload-progress-track"><span class="upload-progress-bar"></span></span>
            <span class="upload-progress-meta"><span class="upload-progress-msg">Waiting...</span><span class="upload-progress-pct">0%</span></span>
          </span>
          <button class="btn btn-danger setup-submit" type="submit">Import Backup</button>
        </form>
      </section>
    <?php else: ?>
      <h1>Setup Complete</h1>
      <p class="subtitle"><?= $restoredSetup ? 'Backup restored. Sign in with one of the restored accounts to continue.' : 'ChatSpace Community Edition is ready.' ?></p>
      <a class="btn btn-primary setup-submit" href="<?= e(app_url($restoredSetup ? '/login.php' : '/lobby.php')) ?>"><?= $restoredSetup ? 'Go to Login' : 'Enter Lobby' ?></a>
    <?php endif; ?>
  </section>
</main>
<script src="<?= e(app_url('/assets/js/avatar-processing.js')) ?>"></script>
<script src="<?= e(app_url('/assets/js/core/popup-behavior.js?v=20260920-settings-drafts')) ?>"></script>
<script src="<?= e(app_url('/assets/js/settings-registry.js?v=20260924-original-resources')) ?>"></script>
<script src="<?= e(app_url('/assets/js/setup.js')) ?>"></script>
</body>
</html>
