<?php
declare(strict_types=1);

/**
 * Build 000048 Part 1 authoritative database migration owner.
 *
 * Runtime may inspect compatibility through this owner. Only the protected
 * Setup/database-update POST adapters may execute the ordered core manifest.
 */

const CORE_MIGRATION_STATE_KEY = 'core_migration_state';
const CORE_MIGRATION_REQUIRED_ID = '2026-09-20-002-two-factor-email-recovery';
const CORE_MIGRATION_MAX_STATE_BYTES = 32768;
const CORE_MIGRATION_BACKUP_MAX_STDERR_BYTES = 32768;
const CORE_MIGRATION_MARIADB_BACKUP_FORMAT = 'corechat-mariadb-logical-backup';
const CORE_MIGRATION_MARIADB_BACKUP_FORMAT_VERSION = 1;
const CORE_MIGRATION_MARIADB_BACKUP_MAX_RECORD_BYTES = 67108864;

final class CoreMigrationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'MIGRATION_FAILED',
        public readonly int $httpStatus = 409,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * Begin a database transaction and return the only token permitted to finish it.
 *
 * PDO does not consistently report or finalize a SQLite transaction opened
 * with raw BEGIN IMMEDIATE across supported PHP versions. Keep the begin and
 * finalizer families matched: raw SQLite transactions use raw COMMIT/ROLLBACK,
 * while PDO transactions use PDO finalizers. A caller that joins an existing
 * transaction never owns its finalization.
 */
function database_transaction_begin(PDO $pdo, bool $sqliteImmediate = false): array
{
    $trackedImmediate = function_exists('db_immediate_transaction_active')
        && db_immediate_transaction_active($pdo);
    if ($pdo->inTransaction() || $trackedImmediate) {
        return [
            'owned' => false,
            'active' => true,
            'mode' => $trackedImmediate ? 'joined-sqlite-sql' : 'joined',
        ];
    }

    if ($sqliteImmediate && db_driver($pdo) === 'sqlite') {
        try {
            $pdo->exec('BEGIN IMMEDIATE TRANSACTION');
        } catch (PDOException $error) {
            // PHP 8.2 PDO_SQLITE can return false from inTransaction() for a
            // transaction opened with raw BEGIN IMMEDIATE. Treat only SQLite's
            // exact nested-BEGIN rejection as an existing transaction owned by
            // the caller; every other database error remains fail-closed.
            if (!str_contains(strtolower($error->getMessage()), 'cannot start a transaction within a transaction')) {
                throw $error;
            }
            return [
                'owned' => false,
                'active' => true,
                'mode' => 'joined-sqlite-sql',
            ];
        }
        return [
            'owned' => true,
            'active' => true,
            'mode' => 'sqlite-sql',
        ];
    }

    try {
        $pdo->beginTransaction();
    } catch (PDOException $error) {
        if (db_driver($pdo) !== 'sqlite'
            || !str_contains(strtolower($error->getMessage()), 'cannot start a transaction within a transaction')) {
            throw $error;
        }
        return [
            'owned' => false,
            'active' => true,
            'mode' => 'joined-sqlite-sql',
        ];
    }
    return [
        'owned' => true,
        'active' => true,
        'mode' => 'pdo',
    ];
}

function database_transaction_commit(PDO $pdo, array &$transaction): void
{
    if (empty($transaction['active'])) return;
    if (empty($transaction['owned'])) {
        $transaction['active'] = false;
        return;
    }

    if (($transaction['mode'] ?? '') === 'sqlite-sql') {
        $pdo->exec('COMMIT');
    } elseif (($transaction['mode'] ?? '') === 'pdo') {
        $pdo->commit();
    } else {
        throw new CoreMigrationException(
            'The database transaction owner is invalid.',
            'DATABASE_TRANSACTION_OWNER_INVALID',
            500
        );
    }
    $transaction['active'] = false;
    if (function_exists('game_recording_flush') && !empty($GLOBALS['game_recording_pending'][spl_object_id($pdo)])) {
        unset($GLOBALS['game_recording_pending'][spl_object_id($pdo)]);
        game_recording_flush($pdo);
    }
}

function database_transaction_rollback(PDO $pdo, array &$transaction): void
{
    if (empty($transaction['active'])) return;
    try {
        if (empty($transaction['owned'])) return;
        if (($transaction['mode'] ?? '') === 'sqlite-sql') {
            $pdo->exec('ROLLBACK');
        } elseif (($transaction['mode'] ?? '') === 'pdo') {
            if ($pdo->inTransaction()) $pdo->rollBack();
        } else {
            throw new CoreMigrationException(
                'The database transaction owner is invalid.',
                'DATABASE_TRANSACTION_OWNER_INVALID',
                500
            );
        }
    } finally {
        $transaction['active'] = false;
    }
}

function database_migrations_canonicalize(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    if (array_is_list($value)) return array_map('database_migrations_canonicalize', $value);
    ksort($value, SORT_STRING);
    foreach ($value as $key => $item) $value[$key] = database_migrations_canonicalize($item);
    return $value;
}

function database_migrations_canonical_json(array $value): string
{
    $json = json_encode(
        database_migrations_canonicalize($value),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($json)) throw new CoreMigrationException('Migration metadata could not be encoded.', 'MIGRATION_METADATA_ENCODING_FAILED', 500);
    return $json;
}

function database_migrations_metadata_source_cache(?string $file = null): array
{
    if (PHP_SAPI !== 'cli' || !defined('CHATSPACE_CANONICAL_METADATA_ONLY') || CHATSPACE_CANONICAL_METADATA_ONLY !== true) {
        throw new RuntimeException('Migration source cache is restricted to CLI metadata capture.');
    }
    static $snapshots = [];
    if ($file === null) {
        foreach ($snapshots as $path => $snapshot) {
            $current = hash_file('sha256', $path);
            if (!is_string($current) || !hash_equals($snapshot['sha256'], $current)) {
                throw new RuntimeException('Migration source changed during metadata capture.');
            }
        }
        return [];
    }
    if (!array_key_exists($file, $snapshots)) {
        $bytes = file_get_contents($file);
        if (!is_string($bytes)) throw new RuntimeException('Cannot read migration source snapshot.');
        $lines = preg_split('/(?<=\n)/', $bytes);
        if (!is_array($lines)) throw new RuntimeException('Cannot split migration source snapshot.');
        $snapshots[$file] = ['lines' => $lines, 'sha256' => hash('sha256', $bytes)];
    }
    return $snapshots[$file]['lines'];
}

function database_migrations_function_source_checksum(string $function): string
{
    if (!function_exists($function)) return '';
    $reflection = new ReflectionFunction($function);
    $file = $reflection->getFileName();
    if (!is_string($file) || !is_file($file)) return '';
    // One fresh file snapshot per source-only adapter process; its final guard rejects drift.
    $metadataOnly = PHP_SAPI === 'cli' && defined('CHATSPACE_CANONICAL_METADATA_ONLY') && CHATSPACE_CANONICAL_METADATA_ONLY === true;
    $lines = $metadataOnly ? database_migrations_metadata_source_cache($file) : file($file);
    if (!is_array($lines)) return '';
    $source = implode('', array_slice(
        $lines,
        max(0, $reflection->getStartLine() - 1),
        max(0, $reflection->getEndLine() - $reflection->getStartLine() + 1)
    ));
    return strtoupper(hash('sha256', str_replace("\r\n", "\n", $source)));
}

function database_migrations_manifest(): array
{
    $definitions = [
        [
            'id' => '2026-07-19-001-core-published-baseline',
            'title' => 'Core published baseline',
            'owner' => 'core',
            'atomicity' => 'engine-specific',
            'revision' => 1,
            'up' => 'database_migration_apply_published_baseline',
            'validate' => 'database_migration_validate_published_baseline',
            'source_functions' => [
                'core_schema_install_published_baseline',
                'database_migration_ensure_participant_profile_compatibility',
                'migrate_avatar_relationship_group_schema',
                'runtime_issue_install_schema',
                'gesture_catalog_install_base_schema',
                'gesture_catalog_add_columns',
                'gesture_catalog_create_tables',
                'gesture_catalog_backfill',
                'gesture_catalog_index',
            ],
            'expected_checksum' => 'B2868EDA1E0114EC9F5AC04D5207D9F83D996545E72DD61E7AC661AB4206FB75',
        ],
        [
            'id' => '2026-07-21-001-gesture-presentation-preferences',
            'title' => 'Gesture presentation preferences',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite',
            'revision' => 1,
            'up' => 'database_migration_apply_gesture_part3',
            'validate' => 'database_migration_validate_gesture_part3',
            'source_functions' => [
                'gesture_catalog_install_part3_schema',
                'gesture_catalog_add_part3_preference_columns',
            ],
            'expected_checksum' => '4DF98B1FEE0AE2D0A0117727290D7C2ACC633B1A37CE49646F517296C39CE335',
        ],
        [
            'id' => '2026-07-21-002-gesture-protected-packages',
            'title' => 'Gesture protected packages',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_gesture_part4',
            'validate' => 'database_migration_validate_gesture_part4',
            'source_functions' => [
                'gesture_package_install_schema',
                'gesture_package_add_columns',
                'gesture_package_create_tables',
                'gesture_package_backfill',
                'gesture_package_legacy_manifest',
            ],
            'expected_checksum' => 'B2B72E9BD3265B859E5BC85000BF2A539D47DCC475093C22D00AD41C35EB0567',
        ],
        [
            'id' => '2026-07-22-001-gesture-sender-visibility',
            'title' => 'Gesture sender visibility',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite',
            'revision' => 1,
            'up' => 'database_migration_apply_gesture_part5',
            'validate' => 'database_migration_validate_gesture_part5',
            'source_functions' => [
                'gesture_catalog_install_part5_schema',
                'gesture_catalog_create_sender_visibility_table',
                'gesture_catalog_add_part5_preference_columns',
                'gesture_catalog_index',
            ],
            'expected_checksum' => 'B718F92944F87F8ACBDEDD0A7DAAE5CB249537242AE31E13A2682837F3A33576',
        ],
        [
            'id' => '2026-07-23-001-versioned-migration-control-plane',
            'title' => 'Versioned migration control plane',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migrations_bootstrap_control_tables',
            'validate' => 'database_migration_validate_control_plane',
            'source_functions' => [
                'database_migrations_bootstrap_control_tables',
            ],
            'expected_checksum' => '1702070EA47601A1DDE162528F88A5AF39912681EDF03F301AAB86B70BDC13C8',
        ],
        [
            'id' => '2026-07-24-001-member-profiles',
            'title' => 'Member profiles and public identity history',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'member_profiles_install_schema',
            'validate' => 'member_profiles_validate_schema',
            'source_functions' => [
                'member_profiles_install_schema',
                'member_profiles_install_game_message_identity_snapshots',
                'member_profiles_backfill',
                'member_profiles_backfill_username',
                'member_profiles_sync_identity_names',
                'member_profiles_namespace_available',
                'member_profiles_validate_username',
                'member_profiles_validate_display_name',
                'member_profiles_effective_display_name',
                'member_profiles_has_custom_display_name',
                'member_profiles_validate_schema',
            ],
            'expected_checksum' => '2EEF04358F98EDAB566797E175B5FEBD824644F7658F3FA156D769C397EB3568',
        ],
        [
            'id' => '2026-07-26-001-build-000050-setting-defaults',
            'title' => 'Build 000050 and member-profile setting defaults',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000050_setting_defaults',
            'validate' => 'database_migration_validate_build_000050_setting_defaults',
            'source_functions' => [
                'database_migration_build_000050_setting_defaults',
                'database_migration_apply_build_000050_setting_defaults',
                'database_migration_validate_build_000050_setting_defaults',
            ],
            'expected_checksum' => 'AD2433D0A0A6654057DFAE133526305DE6FE60697A3D33BE78C7B050F81BEE40',
        ],
        [
            'id' => '2026-07-26-002-historical-runtime-schema-parity',
            'title' => 'Historical runtime schema parity',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_historical_runtime_schema_parity',
            'validate' => 'database_migration_validate_historical_runtime_schema_parity',
            'source_functions' => [
                'database_migration_historical_runtime_column_definitions',
                'database_migration_apply_historical_runtime_schema_parity',
                'database_migration_validate_historical_runtime_schema_parity',
            ],
            'expected_checksum' => 'A53527F97265CC311EB392D1064230AD6F2D81C901815EAF94690B5E62553ACA',
        ],
        [
            'id' => '2026-07-27-001-build-000051-optional-core-foundations',
            'title' => 'Build 000051 Optional-Core foundations',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_optional_core_foundations',
            'validate' => 'database_migration_validate_build_000051_optional_core_foundations',
            'source_functions' => [
                'moderation_trust_schema_statements',
                'moderation_trust_detect_new_install',
                'moderation_trust_install_foundations',
                'moderation_trust_schema_valid',
                'database_migration_apply_build_000051_optional_core_foundations',
                'database_migration_validate_build_000051_optional_core_foundations',
            ],
            'expected_checksum' => 'D8C6A16D3908D702FC5EB3DBD8D320793EDA06619623B783C6964EC6D6172620',
        ],
        [
            'id' => '2026-07-27-002-build-000051-identity-policy-trust',
            'title' => 'Build 000051 identity, policy and trust',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_identity_policy_trust',
            'validate' => 'database_migration_validate_build_000051_identity_policy_trust',
            'source_functions' => [
                'moderation_identity_schema_statements',
                'moderation_identity_upsert_catalog',
                'moderation_identity_upsert_documents',
                'moderation_identity_selected_upgrade_owner',
                'moderation_identity_install_schema',
                'moderation_identity_schema_valid',
                'database_migration_apply_build_000051_identity_policy_trust',
                'database_migration_validate_build_000051_identity_policy_trust',
            ],
            'accepted_prior_checksums' => [
                'D5328EE253A6A80C97F5B7D3F0A3A024DCAE3661B96F4D2963261C932AE5FECC',
                '36BE58D00C9B8D24C9B841025D0901A919DD82A28B7C33A25F5D14A45D3A409D',
            ],
            'expected_checksum' => '4A816F9F30D379E05E157E517AA97962A9F784E62D8D0F94074C188D70FF8175',
        ],
        [
            'id' => '2026-07-27-003-build-000051-account-workflows-confirmations',
            'title' => 'Build 000051 Account workflows and outside-content confirmations',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_account_workflows_confirmations',
            'validate' => 'database_migration_validate_build_000051_account_workflows_confirmations',
            'source_functions' => [
                'moderation_account_schema_statements',
                'moderation_account_outside_mode_default',
                'moderation_account_install_schema',
                'moderation_account_schema_valid',
                'database_migration_apply_build_000051_account_workflows_confirmations',
                'database_migration_validate_build_000051_account_workflows_confirmations',
            ],
            'expected_checksum' => '5D1BD4FA9A82F62A0E33BD3D3546FEC3E7E74A49E4C6EBF87C2DCC554A8C47DF',
        ],
        [
            'id' => '2026-07-27-004-build-000051-moderation-safety-evidence',
            'title' => 'Build 000051 moderation safety and protected evidence',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_moderation_safety_evidence',
            'validate' => 'database_migration_validate_build_000051_moderation_safety_evidence',
            'source_functions' => [
                'moderation_safety_schema_statements',
                'moderation_safety_delivery_policy_catalog',
                'moderation_safety_install_schema',
                'moderation_safety_schema_valid',
                'database_migration_apply_build_000051_moderation_safety_evidence',
                'database_migration_validate_build_000051_moderation_safety_evidence',
            ],
            'accepted_prior_checksums' => [
                '820CB798017046FA5B8674446C4A50FB80456312BB990B9A4EB13437C4D2DC98',
            ],
            'expected_checksum' => '16AE56A26B60FCC4144A752594ECD9CFB11B284C343AD8A6BB4F5F89B473837C',
        ],
        [
            'id' => '2026-07-27-005-build-000051-network-privacy',
            'title' => 'Build 000051 HTTPS, trusted proxy and network privacy',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_network_privacy',
            'validate' => 'database_migration_validate_build_000051_network_privacy',
            'source_functions' => [
                'network_privacy_schema_statements',
                'network_privacy_install_schema',
                'network_privacy_schema_valid',
                'database_migration_apply_build_000051_network_privacy',
                'database_migration_validate_build_000051_network_privacy',
            ],
            'expected_checksum' => '7DBA14B5E7D1C5B827D8A677DED9A05C6552871DC803C2B5B17707C91074CE0E',
        ],
        [
            'id' => '2026-07-27-006-build-000051-message-protection-recovery',
            'title' => 'Build 000051 message protection and private-chat recovery',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_message_protection_recovery',
            'validate' => 'database_migration_validate_build_000051_message_protection_recovery',
            'source_functions' => [
                'message_protection_schema_statements',
                'message_protection_add_message_columns',
                'message_protection_install_schema',
                'message_protection_schema_valid',
                'database_migration_apply_build_000051_message_protection_recovery',
                'database_migration_validate_build_000051_message_protection_recovery',
            ],
            'expected_checksum' => '80862AE4078CB3788154A5230E730F74C72DA0846C8CEA123B65A5940D13AB18',
        ],
        [
            'id' => '2026-07-27-007-build-000051-retention-lifecycle-foundations',
            'title' => 'Build 000051 retention and account-lifecycle foundations',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000051_retention_lifecycle_foundations',
            'validate' => 'database_migration_validate_build_000051_retention_lifecycle_foundations',
            'source_functions' => [
                'retention_lifecycle_schema_statements',
                'retention_lifecycle_install_schema',
                'retention_lifecycle_schema_valid',
                'database_migration_apply_build_000051_retention_lifecycle_foundations',
                'database_migration_validate_build_000051_retention_lifecycle_foundations',
            ],
            'expected_checksum' => '46327E5E8BF2011BECF852CA900BD41C04124318E7033D7C98ACC4B8AFFF1C7A',
        ],
        [
            'id' => '2026-07-28-001-post-build-000051-profile-identity',
            'title' => 'Post-Build 000051 profile identity and privacy',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000051_profile_identity',
            'validate' => 'database_migration_validate_post_build_000051_profile_identity',
            'source_functions' => [
                'member_profiles_public_identity_columns_present',
                'member_profiles_generate_public_profile_id',
                'member_profiles_ensure_public_profile_id',
                'member_profiles_install_public_identity_schema',
                'member_profiles_validate_public_identity_schema',
                'member_profiles_validate_discord_username',
                'member_profiles_validate_public_profile_id',
                'database_migration_apply_post_build_000051_profile_identity',
                'database_migration_validate_post_build_000051_profile_identity',
            ],
            'expected_checksum' => 'EDB589B6A27AFC6E54AC21102DD9DC636DF743C0E72AED38924B5C603DE47B8F',
        ],
        [
            'id' => '2026-07-28-002-build-000052-operational-capacity-health',
            'title' => 'Build 000052 operational capacity and diagnostic health',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000052_operational_capacity_health',
            'validate' => 'database_migration_validate_build_000052_operational_capacity_health',
            'source_functions' => [
                'operational_capacity_schema_statements',
                'operational_capacity_detect_fresh_install',
                'operational_capacity_install',
                'operational_capacity_schema_valid',
                'runtime_diagnostic_policy_schema_statements',
                'runtime_diagnostic_policy_install',
                'runtime_diagnostic_policy_schema_valid',
                'database_migration_apply_build_000052_operational_capacity_health',
                'database_migration_validate_build_000052_operational_capacity_health',
            ],
            'expected_checksum' => '3A50B36451B4F890106D0DD81C05F05C7E0CE08C939C6CE73DC04029B7006E36',
        ],
        [
            'id' => '2026-07-28-003-post-build-000052-runtime-issue-lifecycle',
            'title' => 'Post-Build 000052 runtime issue lifecycle',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000052_runtime_issue_lifecycle',
            'validate' => 'database_migration_validate_post_build_000052_runtime_issue_lifecycle',
            'source_functions' => [
                'runtime_issue_lifecycle_column_definitions',
                'runtime_issue_lifecycle_schema_statements',
                'runtime_issue_install_lifecycle_schema',
                'runtime_issue_lifecycle_schema_valid',
                'moderation_safety_project_default_staff_grants',
                'database_migration_apply_post_build_000052_runtime_issue_lifecycle',
                'database_migration_validate_post_build_000052_runtime_issue_lifecycle',
            ],
            'expected_checksum' => 'BD80E6FAF827C5D8AA4D479BE7180F8201F1B01F490DD18182F9753702439465',
        ],
        [
            'id' => '2026-07-30-001-post-build-000052-opaque-network-moderation',
            'title' => 'Post-Build 000052 opaque-network moderation',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000052_opaque_network_moderation',
            'validate' => 'database_migration_validate_post_build_000052_opaque_network_moderation',
            'source_functions' => [
                'network_moderation_schema_statements',
                'network_moderation_columns',
                'network_moderation_retire_reversible_schema',
                'network_moderation_install_schema',
                'network_moderation_backfill_contexts',
                'network_moderation_schema_valid',
                'database_migration_apply_post_build_000052_opaque_network_moderation',
                'database_migration_validate_post_build_000052_opaque_network_moderation',
            ],
            'expected_checksum' => '5E45D2345679165F840CF2B62B41090135072A7C3DDFDD17D9B79694CE42E131',
        ],
        [
            'id' => '2026-07-31-001-post-build-000052-settings-terminology',
            'title' => 'Post-Build 000052 Settings terminology and fresh community default',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000052_settings_terminology',
            'validate' => 'database_migration_validate_post_build_000052_settings_terminology',
            'source_functions' => [
                'moderation_identity_detect_fresh_default_context',
                'moderation_identity_apply_open_community_fresh_default',
                'moderation_identity_open_community_default_valid',
                'database_migration_apply_post_build_000052_settings_terminology',
                'database_migration_validate_post_build_000052_settings_terminology',
            ],
            'expected_checksum' => '86DBA4C25A7B0B9C2F460E96ABDACF937E5AF8840A82F69BD7590BBE93FF86AF',
        ],
        [
            'id' => '2026-07-31-002-post-build-000052-optional-core-voice-webcam',
            'title' => 'Voice and webcam settings',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000052_optional_core_voice_webcam',
            'validate' => 'database_migration_validate_post_build_000052_optional_core_voice_webcam',
            'source_functions' => [
                'optional_core_voice_webcam_setting_defaults',
                'optional_core_voice_webcam_schema_statements',
                'optional_core_voice_webcam_install_schema',
                'optional_core_voice_webcam_schema_valid',
                'database_migration_apply_post_build_000052_optional_core_voice_webcam',
                'database_migration_validate_post_build_000052_optional_core_voice_webcam',
            ],
            'expected_checksum' => '3C300EF74BAF10054EA169163F49541A8E196FC00594C0DE02917E1314F6AB19',
        ],
        [
            'id' => '2026-07-31-003-build-000053-delete-account',
            'title' => 'Account deletion and privacy-safe identity lifecycle',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000053_delete_account',
            'validate' => 'database_migration_validate_build_000053_delete_account',
            'source_functions' => [
                'account_deletion_schema_statements',
                'account_deletion_install_schema',
                'account_deletion_schema_valid',
                'account_deletion_apply_bundled_seed_compatibility',
                'database_migration_apply_build_000053_delete_account',
                'database_migration_validate_build_000053_delete_account',
            ],
            'expected_checksum' => 'A64618E2F61B10F4993702BD2814FE01BB2368F24EE831F90518D8714F3C3BC5',
        ],
        [
            'id' => '2026-08-02-001-post-build-000055-direct-p2p-file-sharing',
            'title' => 'Direct file sharing and authenticated server media',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb-with-hash-verified-private-file-copy',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000055_direct_file_sharing',
            'validate' => 'database_migration_validate_post_build_000055_direct_file_sharing',
            'source_functions' => [
                'server_media_setting_defaults',
                'server_media_schema_statements',
                'server_media_install_schema',
                'server_media_schema_valid',
                'server_media_register_owned_asset',
                'server_media_register_avatar',
                'server_media_register_gesture_generation',
                'server_media_inventory_owned_uploads',
                'server_media_migrate_legacy_messages',
                'server_media_migrate_legacy_unreferenced_files',
                'p2p_transfer_setting_defaults',
                'p2p_transfer_schema_statements',
                'p2p_transfer_install_schema',
                'p2p_transfer_schema_valid',
                'database_migration_apply_post_build_000055_direct_file_sharing',
                'database_migration_validate_post_build_000055_direct_file_sharing',
            ],
            'expected_checksum' => '1F32DD4EE24078040CF00B5883CEA6B3B35C03DAB65DE11231EF26AD7D9AB6D8',
        ],
        [
            'id' => '2026-08-03-001-build-000056-multiplayer-game-framework',
            'title' => 'Reusable multiplayer game framework',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000056_multiplayer_game_framework',
            'validate' => 'database_migration_validate_build_000056_multiplayer_game_framework',
            'source_functions' => [
                'multiplayer_game_build_000056_schema_valid',
            ],
            'accepted_prior_checksums' => [
                '2D793B37EF64F483C96082DE4ABAEF090650B60DA1402B6DFA70D9B983ACF0EB',
                '32A88FA6282D17DFD732F62FC59EE589630396165CC4CFC907398B25B47962DD',
                '207EEDBE8A633D955B9D9D79085EE1686521E33B73F24F941D43D67299B89F3C',
                '5478FAC7374B983FE3091646347CF2C1ED44BF81061C0DEA1C12A8CA17A959C5',
                'C321C1E57ADC8D21351E13CB5ABB4B614B460463534550E87D1C330A9F00D6FC',
            ],
            'expected_checksum' => 'EB8D90DB46BE625271643D35258B2C534DD6E9C8E94A9E903E9BD3FEAACF5C7E',
        ],
        [
            'id' => '2026-08-03-002-build-000059-five-dice-extension',
            'title' => 'Five Dice first-party extension settings',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000059_five_dice_extension',
            'validate' => 'database_migration_validate_build_000059_five_dice_extension',
            'source_functions' => [
                'five_dice_setting_defaults',
                'five_dice_install_settings',
                'five_dice_settings_valid',
                'database_migration_apply_build_000059_five_dice_extension',
                'database_migration_validate_build_000059_five_dice_extension',
            ],
            'accepted_prior_checksums' => [
                '8F2682603F80BE953FEBA1CAC41B41B307483AEB2173261796F9715AFB93ECC5',
            ],
            'expected_checksum' => 'D6A242EFF7CD351071E0511605DD899013B1666D35A61AF6413ED4E0C3ADC52F',
        ],
        [
            'id' => '2026-08-04-001-build-000060-later-ocx-game-conversions',
            'title' => 'Later OCX first-party game extension settings and compatibility identities',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000060_ocx_game_extensions',
            'validate' => 'database_migration_validate_build_000060_ocx_game_extensions',
            'source_functions' => [
                'ocx_game_extension_setting_defaults',
                'ocx_game_extension_install_settings',
                'ocx_game_extension_settings_valid',
                'database_migration_apply_build_000060_ocx_game_extensions',
                'database_migration_validate_build_000060_ocx_game_extensions',
            ],
            'accepted_prior_checksums' => [
                'F97498A300E6526CC09A973C572823AC72F06C08A041EEE69DE0AC1357DAD8C1',
            ],
            'expected_checksum' => 'B2C1A94DFA3D2356CA0C75ABAE89414A63EB5E7F623A57E7CF7D0F94DF08B951',
        ],
        [
            'id' => '2026-08-05-001-build-000061-backgammon',
            'title' => 'Backgammon first-party extension settings and compatibility identity',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000061_backgammon',
            'validate' => 'database_migration_validate_build_000061_backgammon',
            'source_functions' => [
                'backgammon_extension_setting_defaults',
                'backgammon_extension_install_settings',
                'backgammon_extension_settings_valid',
                'database_migration_apply_build_000061_backgammon',
                'database_migration_validate_build_000061_backgammon',
            ],
            'expected_checksum' => '1D9D5245966042B226570BF59C22C392387E341D95D20ED614A8BD89226EB166',
        ],
        [
            'id' => '2026-08-24-001-build-000063-live-website-rooms',
            'title' => 'Temporary Live Website Rooms',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000063_live_website_rooms',
            'validate' => 'database_migration_validate_build_000063_live_website_rooms',
            'source_functions' => [
                'live_website_rooms_setting_defaults',
                'live_website_rooms_schema_statements',
                'live_website_rooms_install_schema',
                'live_website_rooms_schema_valid',
                'live_website_rooms_install_settings',
                'live_website_rooms_settings_valid',
                'live_website_rooms_frame_policy',
                'database_migration_apply_build_000063_live_website_rooms',
                'database_migration_validate_build_000063_live_website_rooms',
            ],
            'accepted_prior_checksums' => [
                '62EB77BF41181444FC9266354EE761E839012AFCBD43D09EC16142AC020DDA04',
            ],
            'expected_checksum' => '474AB385020547BD2902F64441B778B5B12638F686F00C40A81CB039E650C941',
        ],
        [
            'id' => '2026-08-24-002-build-000063-multiplayer-game-schema-completion',
            'title' => 'Build 000063 multiplayer game schema completion',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000063_multiplayer_game_schema_completion',
            'validate' => 'database_migration_validate_build_000063_multiplayer_game_schema_completion',
            'source_functions' => [
                'multiplayer_game_schema_statements',
                'multiplayer_game_install_schema',
                'multiplayer_game_install_game_chat_package_columns',
                'multiplayer_game_schema_valid',
            ],
            'expected_checksum' => 'A007960D5A3EEBDC7FD458C09EA2CDEFC0C30D2EDDA12423BFAEC354DE74297D',
        ],
        [
            'id' => '2026-08-24-003-build-000063-live-website-capability-catalog',
            'title' => 'Build 000063 Live Website Room capability catalog completion',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_build_000063_live_website_capability_catalog',
            'validate' => 'database_migration_validate_build_000063_live_website_capability_catalog',
            'source_functions' => [
                'moderation_trust_capability_catalog',
                'moderation_identity_upsert_catalog',
                'moderation_identity_owner',
                'live_website_rooms_install_capability_catalog',
                'live_website_rooms_capability_catalog_valid',
                'database_migration_apply_build_000063_live_website_capability_catalog',
                'database_migration_validate_build_000063_live_website_capability_catalog',
            ],
            'accepted_prior_checksums' => [
                '1C47D79D177C838B1F5DF2E3E1915FD3671F45B0077149BED82581C6EF54C0EF',
            ],
            'expected_checksum' => '8A0A2FD7AA68E967048DF6D53429E3A17339FB5E10EBBFF162E2C432D337F0B5',
        ],
        [
            'id' => '2026-08-25-001-post-build-000063-first-party-canvas',
            'title' => 'Post-Build 000063 First-Party Canvas',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_post_build_000063_first_party_canvas',
            'validate' => 'database_migration_validate_post_build_000063_first_party_canvas',
            'source_functions' => [
                'canvas_schema_statements',
                'canvas_install_schema',
                'canvas_schema_valid',
                'database_migration_apply_post_build_000063_first_party_canvas',
                'database_migration_validate_post_build_000063_first_party_canvas',
            ],
            'expected_checksum' => '8A7B9DB52F751787370F0DB09DF101E6B35EA17BC4BA215E1AA57796C863CD63',
        ],
        [
            'id' => '2026-08-30-001-owner-identity-nameplates',
            'title' => 'Owner-requested independent identity nameplates',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_owner_identity_nameplates',
            'validate' => 'database_migration_validate_owner_identity_nameplates',
            'source_functions' => [
                'database_migration_identity_nameplate_columns',
                'database_migration_apply_owner_identity_nameplates',
                'database_migration_validate_owner_identity_nameplates',
            ],
            'expected_checksum' => 'F13FF363CCB1547C1F8799342A78B589ED92A5A92AD0E7348F9C513A567DF4A9',
        ],
        [
            'id' => '2026-09-01-001-runtime-audit-runs',
            'title' => 'Runtime diagnostic audit runs and privacy-safe exports',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_runtime_audit_runs',
            'validate' => 'database_migration_validate_runtime_audit_runs',
            'source_functions' => ['runtime_audit_schema_statements','runtime_audit_install_schema','runtime_audit_schema_valid','database_migration_apply_runtime_audit_runs','database_migration_validate_runtime_audit_runs'],
            'expected_checksum' => '08DE964BB1B31F713A55A6BA7C6DB5B9DE7A8512F0DC396ADE2CC950A8B1C2A6',
        ],
        [
            'id' => '2026-09-02-001-limit-events-and-enforcement-controls',
            'title' => 'Privacy-safe Limit Events and independently enforceable limits',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_limit_events_and_enforcement_controls',
            'validate' => 'database_migration_validate_limit_events_and_enforcement_controls',
            'source_functions' => [
                'limit_event_schema_statements',
                'limit_event_install_schema',
                'limit_event_schema_valid',
                'settings_registry_entry',
                'settings_registry_is_limit_definition',
                'settings_registry_limit_section',
                'settings_registry_limit_risk_warning',
                'settings_registry_definitions',
                'settings_registry_limit_definition_map',
                'database_migration_apply_limit_events_and_enforcement_controls',
                'database_migration_validate_limit_events_and_enforcement_controls',
            ],
            'accepted_prior_checksums' => [
                '2BFEA00B9B257A1B589D7C62E05EF123DCDD7E68B6E69DC61270D6EB3E85D851',
                '3A8211F5FAC4A489320BFFEEDB956B4707C2D6C28EE7651753BC8BAA57D72E18',
                'F0BC0647FFEC5D3DC54F223376FA920E0CBCB622FE2CE6ABA82AE29CE196F003',
                '7EC9F4DB466C04BEAF6BE4BDAD2F1A913433D7AC1D681BB2C7048CC0EF5ABA75',
                '7EED7EF16BE5143D728B77388248F8D3F782D44FFB9346A628BDC9A57846C43A',
            ],
            'expected_checksum' => 'D3D7FACF1FA4F1D5C0DE79F3819EF44C04B13B85AD9662AAE5779DAD3185112B',
        ],
        [
            'id' => '2026-09-12-001-live-website-official-successors',
            'title' => 'Permanent Live Website Room successors',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_live_website_official_successors',
            'validate' => 'database_migration_validate_live_website_official_successors',
            'source_functions' => [
                'database_migration_live_website_official_column_definition',
                'live_website_rooms_promote_successor',
                'database_migration_apply_live_website_official_successors',
                'database_migration_validate_live_website_official_successors',
            ],
            'expected_checksum' => '34394499F58E3AE1D9561C3C074D8428DCA2B12A9E86A6D988E47CE58821FAD9',
        ],
        [
            'id' => '2026-09-13-001-avatar-exact-display-size',
            'title' => 'Exact avatar display width and height',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_avatar_exact_display_size',
            'validate' => 'database_migration_validate_avatar_exact_display_size',
            'source_functions' => [
                'database_migration_apply_avatar_exact_display_size',
                'database_migration_validate_avatar_exact_display_size',
            ],
            'expected_checksum' => '9EF9C04BCE2CD227E6FD4C126AC8001F8A893BF818A8C27DF9D23A25279375C6',
        ],
        [
            'id' => '2026-09-14-001-shared-game-recording',
            'title' => 'Shared protected game recordings',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_game_recordings',
            'validate' => 'database_migration_validate_game_recordings',
            'source_functions' => ['database_migration_apply_game_recordings', 'database_migration_validate_game_recordings'],
            'expected_checksum' => 'F70AA46D1640F5733F06FDB08AA77CCBF2F4D5B649C41D9FD1D4B9E1C2F6A9AC',
        ],
        [
            'id' => '2026-09-14-002-room-passwords',
            'title' => 'Optional private room passwords',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_room_passwords',
            'validate' => 'database_migration_validate_room_passwords',
            'source_functions' => ['database_migration_apply_room_passwords', 'database_migration_validate_room_passwords'],
            'expected_checksum' => '09A0DD6869EFC0E828ED9A3EB6E4A0626C1C8F57C21B18663C39FF14B1543ACE',
        ],
        [
            'id' => '2026-09-19-001-profile-relationship',
            'title' => 'Optional member relationship profile field',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_profile_relationship',
            'validate' => 'database_migration_validate_profile_relationship',
            'source_functions' => ['database_migration_apply_profile_relationship', 'database_migration_validate_profile_relationship'],
            'expected_checksum' => 'C0589E9235D8AD8093431F804D105C1E3516A73A4A62A86772BADEE11CA76134',
        ],
        [
            'id' => '2026-09-19-002-profile-relationship-consent',
            'title' => 'Mutually approved profile relationships',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_profile_relationship_consent',
            'validate' => 'database_migration_validate_profile_relationship_consent',
            'source_functions' => ['database_migration_apply_profile_relationship_consent', 'database_migration_validate_profile_relationship_consent'],
            'expected_checksum' => '42258F69A303B1CE76B968988C7A4AC66737136DE7286F85AA7FF8F66E877AFE',
        ],
        [
            'id' => '2026-09-20-001-optional-two-factor',
            'title' => 'Optional account two-factor authentication',
            'owner' => 'core',
            'atomicity' => 'transactional-sqlite-forward-mariadb',
            'revision' => 1,
            'up' => 'database_migration_apply_two_factor',
            'validate' => 'database_migration_validate_two_factor',
            'source_functions' => ['database_migration_apply_two_factor', 'database_migration_validate_two_factor'],
            'expected_checksum' => 'B942DEBD490FF4508B6257606718716987896E3B3339DF590A847138B41E746A',
        ],
        [
            'id' => CORE_MIGRATION_REQUIRED_ID,
            'title' => 'Optional delayed email recovery for future 2FA enrollments',
            'owner' => 'core', 'atomicity' => 'transactional-sqlite-forward-mariadb', 'revision' => 1,
            'up' => 'database_migration_apply_two_factor_email',
            'validate' => 'database_migration_validate_two_factor_email',
            'source_functions' => ['database_migration_apply_two_factor_email','database_migration_validate_two_factor_email'],
            'expected_checksum' => 'A92FC7BAFF2C3D8888B8ADD13B568DFA86D2524D6FC81BDEB12072412959E9CB',
        ],
    ];
    foreach ($definitions as &$definition) {
        $material = $definition;
        unset($material['expected_checksum']);
        $material['source_functions'] = array_values(array_unique(array_merge(
            [$material['up'], $material['validate']],
            $material['source_functions']
        )));
        $material['source_sha256'] = [];
        foreach ($material['source_functions'] as $function) {
            $material['source_sha256'][$function] = database_migrations_function_source_checksum($function);
        }
        $definition['checksum'] = strtoupper(hash('sha256', database_migrations_canonical_json($material)));
    }
    unset($definition);
    return $definitions;
}

function database_migrations_release_preflight(): array
{
    $manifest = database_migrations_manifest();
    $ids = [];
    $defects = [];
    foreach ($manifest as $migration) {
        $id = (string)$migration['id'];
        if (isset($ids[$id])) $defects[] = "Duplicate migration ID: {$id}.";
        $ids[$id] = true;
        if (($migration['owner'] ?? '') !== 'core') $defects[] = "Unsupported migration owner for {$id}.";
        if (!is_callable($migration['up'] ?? null)) $defects[] = "Missing migration operation for {$id}.";
        if (!is_callable($migration['validate'] ?? null)) $defects[] = "Missing migration validator for {$id}.";
        $priorChecksums = (array)($migration['accepted_prior_checksums'] ?? []);
        if (count($priorChecksums) !== count(array_unique($priorChecksums))) {
            $defects[] = "Duplicate accepted prior migration checksum for {$id}.";
        }
        foreach ($priorChecksums as $priorChecksum) {
            if (!is_string($priorChecksum) || preg_match('/^[A-F0-9]{64}$/', $priorChecksum) !== 1) {
                $defects[] = "Invalid accepted prior migration checksum for {$id}.";
            }
        }
        if (!hash_equals((string)$migration['expected_checksum'], (string)$migration['checksum'])) {
            $defects[] = "Migration definition checksum mismatch for {$id}.";
        }
    }
    $requiredFiles = [
        __FILE__,
        __DIR__ . '/base.php',
        __DIR__ . '/gesture_catalog_service.php',
        __DIR__ . '/gesture_package_service.php',
        dirname(__DIR__) . '/database-update.php',
        dirname(__DIR__) . '/setup.php',
    ];
    foreach ($requiredFiles as $path) {
        if (!is_file($path) || !is_readable($path)) $defects[] = 'Required migration release file is missing: ' . basename($path) . '.';
    }
    if (PHP_SAPI === 'cli-server'
        && defined('CHATSPACE_RUNTIME_VERIFICATION_CONTROLS_ENABLED')
        && CHATSPACE_RUNTIME_VERIFICATION_CONTROLS_ENABLED === true
        && defined('CHATSPACE_MIGRATION_VERIFICATION_FORCE_INCOMPLETE_RELEASE')
        && CHATSPACE_MIGRATION_VERIFICATION_FORCE_INCOMPLETE_RELEASE === true) {
        $defects[] = 'Verification fixture forced an incomplete migration release.';
    }
    return [
        'ok' => $defects === [],
        'defects' => $defects,
        'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
        'required_migration_id' => CORE_MIGRATION_REQUIRED_ID,
        'migration_count' => count($manifest),
        'ids' => array_keys($ids),
    ];
}

function database_migration_table_exists(PDO $pdo, string $table): bool
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $table)) return false;
    if (db_driver($pdo) === 'mysql') {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? AND table_type = ? LIMIT 1');
        $stmt->execute([$table, 'BASE TABLE']);
        return (bool)$stmt->fetchColumn();
    }
    $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1");
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

function database_migration_index_exists(PDO $pdo, string $table, string $index): bool
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $table)
        || !preg_match('/^[a-z][a-z0-9_]*$/', $index)) return false;
    if (db_driver($pdo) === 'mysql') {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1');
        $stmt->execute([$table, $index]);
        return (bool)$stmt->fetchColumn();
    }
    $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='index' AND tbl_name = ? AND name = ? LIMIT 1");
    $stmt->execute([$table, $index]);
    return (bool)$stmt->fetchColumn();
}

function database_migration_columns(PDO $pdo, string $table): array
{
    if (!database_migration_table_exists($pdo, $table)) return [];
    if (db_driver($pdo) === 'mysql') {
        $stmt = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
        $stmt->execute([$table]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_map(
        static fn(array $column): string => (string)$column['name'],
        $pdo->query("PRAGMA table_info({$table})")->fetchAll()
    );
}

function database_migration_has_columns(PDO $pdo, string $table, array $required): bool
{
    $columns = array_fill_keys(database_migration_columns($pdo, $table), true);
    foreach ($required as $column) {
        if (!isset($columns[$column])) return false;
    }
    return true;
}

function database_migration_read_setting(PDO $pdo, string $key): ?string
{
    if (!database_migration_table_exists($pdo, 'app_settings')) return null;
    try {
        $stmt = $pdo->prepare('SELECT value FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string)$value;
    } catch (Throwable) {
        return null;
    }
}

function database_migration_write_setting(PDO $pdo, string $key, string $value): void
{
    if (strlen($value) > CORE_MIGRATION_MAX_STATE_BYTES) {
        throw new CoreMigrationException('Migration state exceeded its bounded size.', 'MIGRATION_STATE_TOO_LARGE', 500);
    }
    if (db_driver($pdo) === 'mysql') {
        $pdo->prepare(
            'INSERT INTO app_settings (setting_key, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
        )->execute([$key, $value]);
        return;
    }
    $pdo->prepare(
        'INSERT INTO app_settings (setting_key, value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET value = excluded.value'
    )->execute([$key, $value]);
}

function database_migration_build_000050_setting_defaults(): array
{
    return [
        'first_party_extension.private-site-branding.enabled' => '1',
        'first_party_extension.private-site-branding.lifecycle_revision' => '1',
        'first_party_extension.private-site-branding.storage_schema' => '1',
        'first_party_extension.private-site-branding.last_failure' => '',
        'community_name' => '',
        'community_logo_path' => '',
        'extension.private-site-branding.license_reminder' => PRIVATE_SITE_BRANDING_REMINDER_DEFAULT,
        'extension.private-site-branding.login_name_override' => '',
        'extension.private-site-branding.registration_name_override' => '',
        'extension.private-site-branding.recovery_name_override' => '',
        'extension.private-site-branding.lobby_name_override' => '',
        'extension.private-site-branding.room_name_override' => '',
        'extension.private-site-branding.other_name_override' => '',
        'extension.private-site-branding.room_version_attribution' => PRIVATE_SITE_BRANDING_ROOM_ATTRIBUTION_DEFAULT,
        'extension.private-site-branding.show_changelog_login' => '1',
        'profile_limit_display_name' => '80',
        'profile_limit_name' => '160',
        'profile_limit_location' => '160',
        'profile_limit_about_me' => '2000',
        'profile_limit_public_contact_email' => '254',
        'profile_limit_website' => '500',
        'profile_limit_interests' => '1000',
    ];
}

function database_migration_apply_build_000050_setting_defaults(PDO $pdo): void
{
    $statement = $pdo->prepare(db_driver($pdo) === 'mysql'
        ? 'INSERT IGNORE INTO app_settings (setting_key, value) VALUES (?, ?)'
        : 'INSERT OR IGNORE INTO app_settings (setting_key, value) VALUES (?, ?)');
    foreach (database_migration_build_000050_setting_defaults() as $key => $value) {
        $statement->execute([$key, $value]);
    }
}

function database_migration_validate_build_000050_setting_defaults(PDO $pdo): bool
{
    if (!database_migration_has_columns($pdo, 'app_settings', ['setting_key', 'value'])) return false;
    $statement = $pdo->prepare('SELECT value FROM app_settings WHERE setting_key = ? LIMIT 1');
    foreach (database_migration_build_000050_setting_defaults() as $key => $_default) {
        $statement->execute([$key]);
        if ($statement->fetchColumn() === false) return false;
    }
    return true;
}

function database_migration_historical_runtime_column_definitions(PDO $pdo): array
{
    return db_driver($pdo) === 'mysql'
        ? [
            'message_type' => "VARCHAR(32) NOT NULL DEFAULT 'text'",
            'file_size' => 'INTEGER DEFAULT NULL',
            'mime_type' => 'TEXT DEFAULT NULL',
            'original_name' => 'TEXT DEFAULT NULL',
        ]
        : [
            'message_type' => "TEXT NOT NULL DEFAULT 'text'",
            'file_size' => 'INTEGER DEFAULT NULL',
            'mime_type' => 'TEXT DEFAULT NULL',
            'original_name' => 'TEXT DEFAULT NULL',
        ];
}

function database_migration_apply_historical_runtime_schema_parity(PDO $pdo): void
{
    $columns = database_migration_columns($pdo, 'community_messages');
    foreach (database_migration_historical_runtime_column_definitions($pdo) as $column => $definition) {
        if (!in_array($column, $columns, true)) {
            $pdo->exec("ALTER TABLE community_messages ADD COLUMN {$column} {$definition}");
        }
    }
}

function database_migration_validate_historical_runtime_schema_parity(PDO $pdo): bool
{
    return database_migration_has_columns(
        $pdo,
        'community_messages',
        array_keys(database_migration_historical_runtime_column_definitions($pdo))
    );
}

function database_migration_state(PDO $pdo): array
{
    $raw = database_migration_read_setting($pdo, CORE_MIGRATION_STATE_KEY);
    if ($raw === null || $raw === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ['status' => 'invalid', 'phase' => 'state-decode-failed'];
}

function database_migration_write_state(PDO $pdo, array $state): void
{
    $state['updated_at'] = gmdate('c');
    database_migration_write_setting($pdo, CORE_MIGRATION_STATE_KEY, database_migrations_canonical_json($state));
}

function database_migration_baseline_tables(): array
{
    return [
        'app_settings', 'auth_attempts', 'avatar_hidden_preferences', 'avatar_relationship_members',
        'avatar_relationship_membership_history', 'avatar_relationship_requests', 'avatar_relationships',
        'community_ejections', 'community_events', 'community_message_reactions', 'community_messages',
        'events', 'game_chat_messages', 'game_lobbies', 'game_moves', 'game_sessions', 'game_state',
        'gesture_custom_order', 'gesture_downloads', 'gesture_hidden', 'gesture_operation_requests',
        'gesture_preferences', 'gestures', 'link_icon_catalog', 'link_icons', 'media_signal_clients',
        'media_signals', 'message_reactions', 'messages', 'participants', 'private_message_clears',
        'room_deletion_notices', 'room_effects', 'room_ejections', 'room_sessions', 'rooms',
        'runtime_issue_occurrences', 'runtime_issue_screenshots', 'runtime_issue_status_history',
        'runtime_issues', 'runtime_maintenance_leases', 'tool_logs', 'user_blocks', 'users', 'voice_sessions',
    ];
}

function database_migration_table_names(PDO $pdo): array
{
    if (db_driver($pdo) === 'mysql') {
        return array_map(
            'strval',
            $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN)
        );
    }
    return array_map(
        'strval',
        $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)
    );
}

function database_migration_bundled_seed_tables(): array
{
    return [
        'app_settings', 'auth_attempts', 'community_ejections', 'community_events',
        'community_message_reactions', 'community_messages', 'events', 'game_chat_messages',
        'game_lobbies', 'game_moves', 'game_sessions', 'game_state', 'gestures',
        'link_icon_catalog', 'link_icons', 'media_signals', 'message_reactions', 'messages',
        'participants', 'private_message_clears', 'room_deletion_notices', 'room_effects',
        'room_ejections', 'room_sessions', 'rooms', 'tool_logs', 'user_blocks', 'users',
        'voice_sessions',
    ];
}

function database_migration_bundled_seed_authority(): array
{
    return [
        'path' => 'db/chatspace.sqlite',
        'bytes' => 221184,
        'sha256' => '3D45AE12D2B016B0329467763B8E422EE2D59B778CBEB5B261CC7F476163811C',
        'inventory_sha256' => '4E6CD0C0FBD78894A68FFB68FF7AFC87DA45B6FE4C4F5E8D8FC2CF34F1055C6B',
        'variant' => 'bundled-seed',
        'stored_schema_version' => null,
        'users' => 0,
    ];
}

function database_migration_sqlite_file_is_structurally_readable(string $path): bool
{
    try {
        $pdo = new PDO(
            'sqlite:' . $path,
            null,
            null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec('PRAGMA query_only = ON');
        $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
        $quick = (string)$pdo->query('PRAGMA quick_check')->fetchColumn();
        $pdo = null;
        return $integrity === 'ok' && $quick === 'ok';
    } catch (Throwable) {
        return false;
    }
}

function database_migration_validate_bundled_seed_database(string $path, bool $source): array
{
    $authority = database_migration_bundled_seed_authority();
    $expectedPath = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $authority['path']);
    $expectedParent = $source ? realpath(dirname($expectedPath)) : security_private_storage_directory('database');
    $actualParent = realpath(dirname($path));
    $actualPath = realpath($path);
    $expectedSourcePath = realpath($expectedPath);
    $basename = basename($path);
    $validBasename = $source
        ? $basename === basename($expectedPath)
        : preg_match(
            '/^chatspace-[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\.sqlite$/i',
            $basename
        ) === 1;
    $pathIsValid = $expectedParent !== false
        && $actualParent !== false
        && $actualPath !== false
        && hash_equals($expectedParent, $actualParent)
        && hash_equals(
            $actualParent . DIRECTORY_SEPARATOR . $basename,
            $actualPath
        )
        && $validBasename
        && !is_link($path)
        && is_file($path);
    if ($source) {
        $pathIsValid = $pathIsValid
            && $expectedSourcePath !== false
            && hash_equals($expectedSourcePath, $actualPath);
    } else {
        $pathIsValid = $pathIsValid
            && ($expectedSourcePath === false || !hash_equals($expectedSourcePath, $actualPath));
    }
    if (!$pathIsValid) {
        throw new CoreMigrationException(
            $source
                ? 'The bundled SQLite release seed is missing or its path is unsafe.'
                : 'The installation-private SQLite copy is missing or its path is unsafe.',
            $source
                ? 'SETUP_SQLITE_SEED_MISSING_OR_UNSAFE'
                : 'SETUP_SQLITE_COPY_MISSING_OR_UNSAFE',
            503
        );
    }
    $validatedPath = $actualPath;
    $actualBytes = filesize($validatedPath);
    $actualSha256 = strtoupper((string)hash_file('sha256', $validatedPath));
    if ($actualBytes !== $authority['bytes']
        || !hash_equals($authority['sha256'], $actualSha256)) {
        $sourceIsCorrupt = $source
            && !database_migration_sqlite_file_is_structurally_readable($validatedPath);
        throw new CoreMigrationException(
            $sourceIsCorrupt
                ? 'The bundled SQLite release seed is corrupt or is not a SQLite database.'
                : ($source
                ? 'The bundled SQLite release seed does not match this release.'
                : 'The installation-private SQLite copy was not transferred exactly.'),
            $sourceIsCorrupt
                ? 'SETUP_SQLITE_SEED_CORRUPT'
                : ($source
                ? 'SETUP_SQLITE_SEED_RELEASE_MISMATCH'
                : 'SETUP_SQLITE_COPY_TRANSFER_MISMATCH'),
            503
        );
    }
    if (is_file($validatedPath . '-wal') || is_file($validatedPath . '-shm')) {
        throw new CoreMigrationException(
            $source
                ? 'The bundled SQLite release seed has unexpected runtime sidecars.'
                : 'The installation-private SQLite copy has unexpected runtime sidecars.',
            $source
                ? 'SETUP_SQLITE_SEED_SIDECAR_PRESENT'
                : 'SETUP_SQLITE_COPY_SIDECAR_PRESENT',
            503
        );
    }
    try {
        $pdo = new PDO(
            'sqlite:' . $validatedPath,
            null,
            null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec('PRAGMA query_only = ON');
        $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
        $quick = (string)$pdo->query('PRAGMA quick_check')->fetchColumn();
        $foreignKeyFinding = $pdo->query('PRAGMA foreign_key_check')->fetch();
        $variant = database_migration_variant($pdo);
        $inventory = database_migration_inventory_fingerprint($pdo);
        $storedSchemaVersion = database_migration_read_setting($pdo, 'schema_version');
        $users = database_migration_table_exists($pdo, 'users')
            ? (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()
            : -1;
        if ($integrity !== 'ok'
            || $quick !== 'ok'
            || $foreignKeyFinding !== false
            || $variant !== ['id' => 'bundled-seed', 'rank' => -1, 'recognized' => true]
            || !hash_equals($authority['inventory_sha256'], $inventory)
            || $storedSchemaVersion !== null
            || $users !== 0) {
            throw new CoreMigrationException(
                $source
                    ? 'The bundled SQLite release seed schema is not the approved clean-install baseline.'
                    : 'The installation-private SQLite copy is not the approved clean-install baseline.',
                $source
                    ? 'SETUP_SQLITE_SEED_SCHEMA_MISMATCH'
                    : 'SETUP_SQLITE_COPY_SCHEMA_MISMATCH',
                503
            );
        }
        $pdo = null;
    } catch (CoreMigrationException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new CoreMigrationException(
            $source
                ? 'The bundled SQLite release seed could not be validated.'
                : 'The installation-private SQLite copy could not be validated.',
            $source
                ? 'SETUP_SQLITE_SEED_CORRUPT'
                : 'SETUP_SQLITE_COPY_CORRUPT',
            503,
            $error
        );
    }
    if (!hash_equals($authority['sha256'], strtoupper((string)hash_file('sha256', $validatedPath)))
        || is_file($validatedPath . '-wal')
        || is_file($validatedPath . '-shm')) {
        throw new CoreMigrationException(
            $source
                ? 'The bundled SQLite release seed changed during validation.'
                : 'The installation-private SQLite copy changed during validation.',
            $source
                ? 'SETUP_SQLITE_SEED_CHANGED_DURING_VALIDATION'
                : 'SETUP_SQLITE_COPY_CHANGED_DURING_VALIDATION',
            503
        );
    }
    return [
        'path' => $validatedPath,
        'bytes' => $actualBytes,
        'sha256' => $actualSha256,
        'inventory_sha256' => $inventory,
        'variant' => $variant,
        'stored_schema_version' => $storedSchemaVersion,
        'users' => $users,
        'integrity_check' => $integrity,
        'quick_check' => $quick,
        'foreign_key_check' => 'ok',
    ];
}

function database_migration_validate_bundled_seed_file(string $path): array
{
    return database_migration_validate_bundled_seed_database($path, true);
}

function database_migration_validate_bundled_seed_copy(string $path): array
{
    return database_migration_validate_bundled_seed_database($path, false);
}

/**
 * Source-backed, complete unversioned predecessor layouts.
 *
 * The inventory fingerprints are SHA-256 over the canonical map of every
 * non-engine-internal table to its ordinal column-name list. They were
 * reproduced from the named repository revisions after running that
 * revision's own migrate() owner against its bundled SQLite database.
 * SQLite and MariaDB use the same logical table/column order.
 */
function database_migration_supported_predecessor_registry(): array
{
    $requiredUniqueKeys = [
        'app_settings' => [['setting_key']],
        'game_lobbies' => [['lobby_code']],
        'gestures' => [['id'], ['public_id']],
        'link_icons' => [['session_id', 'link_key']],
        'participants' => [['id'], ['join_token'], ['session_id', 'user_id']],
        'rooms' => [['id'], ['public_id']],
        'room_sessions' => [['id'], ['public_id'], ['room_id']],
        'users' => [['id'], ['email']],
    ];
    $requiredForeignKeys = [
        ['table' => 'gestures', 'columns' => ['owner_user_id'], 'referenced_table' => 'users', 'referenced_columns' => ['id']],
        ['table' => 'messages', 'columns' => ['participant_id'], 'referenced_table' => 'participants', 'referenced_columns' => ['id']],
        ['table' => 'messages', 'columns' => ['session_id'], 'referenced_table' => 'room_sessions', 'referenced_columns' => ['id']],
        ['table' => 'messages', 'columns' => ['user_id'], 'referenced_table' => 'users', 'referenced_columns' => ['id']],
        ['table' => 'participants', 'columns' => ['session_id'], 'referenced_table' => 'room_sessions', 'referenced_columns' => ['id']],
        ['table' => 'participants', 'columns' => ['user_id'], 'referenced_table' => 'users', 'referenced_columns' => ['id']],
        ['table' => 'rooms', 'columns' => ['owner_id'], 'referenced_table' => 'users', 'referenced_columns' => ['id']],
        ['table' => 'room_sessions', 'columns' => ['room_id'], 'referenced_table' => 'rooms', 'referenced_columns' => ['id']],
    ];
    $initialMariaDbUniqueKeys = $requiredUniqueKeys;
    unset($initialMariaDbUniqueKeys['gestures']);
    $initialMariaDbForeignKeys = array_values(array_filter(
        $requiredForeignKeys,
        static fn(array $key): bool => !(
            $key['table'] === 'gestures'
            || ($key['table'] === 'messages' && $key['columns'] === ['user_id'])
        )
    ));
    return [
        [
            'id' => 'chatspace-ce-initial-release',
            'rank' => -40,
            'source_commit' => '2e7b10fde25ec57faeeb18574507bccf078e26ab',
            'source_title' => 'Initial ChatSpace CE release',
            'stored_schema_version' => null,
            'inventory_sha256' => [
                'sqlite' => '69C20FA091174C9523EFB5B7DF806FBD24F234459B64478C9840E44405ED1F35',
                'mysql' => '1C25F3521F6D74C5539122444F4088EF029DD195F8DB74FF417D256ABA2835DF',
            ],
            'required_unique_keys' => [
                'sqlite' => $requiredUniqueKeys,
                'mysql' => $initialMariaDbUniqueKeys,
            ],
            'required_foreign_keys' => [
                'sqlite' => $requiredForeignKeys,
                'mysql' => $initialMariaDbForeignKeys,
            ],
        ],
        [
            'id' => 'chatspace-ce-june-2026-source-baseline',
            'rank' => -30,
            'source_commit' => '206e6087a8001157e5f4da37c370b38a1eb63fb3',
            'source_title' => 'Add lap link interaction mode',
            'stored_schema_version' => null,
            'inventory_sha256' => [
                'sqlite' => '4E6CD0C0FBD78894A68FFB68FF7AFC87DA45B6FE4C4F5E8D8FC2CF34F1055C6B',
                'mysql' => 'D375BB10276B56AD8A46CD8ADFF4661655B8E94C1CC5DA2215645FFEB9DF5471',
            ],
            'required_unique_keys' => ['sqlite' => $requiredUniqueKeys, 'mysql' => $requiredUniqueKeys],
            'required_foreign_keys' => ['sqlite' => $requiredForeignKeys, 'mysql' => $requiredForeignKeys],
        ],
        [
            'id' => 'corechat-build-000047-published-baseline',
            'rank' => -20,
            'source_commit' => 'a5451df4b91a416ce388d905fa6cd64c102b3581',
            'source_title' => 'Build 000047: Complete security hardening and certification',
            'stored_schema_version' => null,
            'inventory_sha256' => [
                'sqlite' => '1090EE71B160B01464AF913A6536F9E784926A307014A5F34D1A3188BC71A2C4',
                'mysql' => '7DB22D3790FF1D0FCA132E2D838EA762FF4CC7919E1BE71A21A35E5833110F0A',
            ],
            'required_unique_keys' => ['sqlite' => $requiredUniqueKeys, 'mysql' => $requiredUniqueKeys],
            'required_foreign_keys' => ['sqlite' => $requiredForeignKeys, 'mysql' => $requiredForeignKeys],
        ],
        [
            'id' => 'corechat-gesture-part5-published-baseline',
            'rank' => -10,
            'source_commit' => '7246dc336c5661cca57ffd68ec9a57ff5b3a232d',
            'source_title' => 'Gesture Checkpoint Part 5',
            'stored_schema_version' => CHATSPACE_LEGACY_SCHEMA_VERSION,
            'inventory_sha256' => [
                'sqlite' => '30069D697BEEFC4BFBF84FDD179B92A192A981630A4E0BFF729D52BFE95CD3AA',
                'mysql' => '7F6645B1C0F0CD0415D9F1651954404FE4E85710BEA19EA300610C514EB96EFC',
            ],
            'required_unique_keys' => ['sqlite' => $requiredUniqueKeys, 'mysql' => $requiredUniqueKeys],
            'required_foreign_keys' => ['sqlite' => $requiredForeignKeys, 'mysql' => $requiredForeignKeys],
        ],
    ];
}

function database_migration_inventory_fingerprint(PDO $pdo): string
{
    $inventory = [];
    foreach (database_migration_table_names($pdo) as $table) {
        $inventory[$table] = database_migration_columns($pdo, $table);
    }
    return strtoupper(hash('sha256', database_migrations_canonical_json($inventory)));
}

function database_migration_unique_key_sets(PDO $pdo, string $table): array
{
    if (!database_migration_table_exists($pdo, $table)) return [];
    $keys = [];
    if (db_driver($pdo) === 'mysql') {
        $statement = $pdo->prepare(
            'SELECT index_name, seq_in_index, column_name
             FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND non_unique = 0
             ORDER BY index_name, seq_in_index'
        );
        $statement->execute([$table]);
        foreach ($statement->fetchAll() as $row) {
            $keys[(string)$row['index_name']][(int)$row['seq_in_index']] = (string)$row['column_name'];
        }
    } else {
        $primary = [];
        foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll() as $column) {
            if ((int)$column['pk'] > 0) $primary[(int)$column['pk']] = (string)$column['name'];
        }
        if ($primary !== []) $keys['PRIMARY'] = $primary;
        foreach ($pdo->query("PRAGMA index_list({$table})")->fetchAll() as $index) {
            if ((int)$index['unique'] !== 1) continue;
            $name = (string)$index['name'];
            foreach ($pdo->query("PRAGMA index_info({$name})")->fetchAll() as $column) {
                $keys[$name][(int)$column['seqno'] + 1] = (string)$column['name'];
            }
        }
    }
    $result = [];
    foreach ($keys as $columns) {
        ksort($columns, SORT_NUMERIC);
        $result[] = array_values($columns);
    }
    usort($result, static fn(array $a, array $b): int => strcmp(implode("\0", $a), implode("\0", $b)));
    return $result;
}

function database_migration_has_unique_key(PDO $pdo, string $table, array $columns): bool
{
    foreach (database_migration_unique_key_sets($pdo, $table) as $candidate) {
        if ($candidate === $columns) return true;
    }
    return false;
}

function database_migration_foreign_keys(PDO $pdo, string $table): array
{
    if (!database_migration_table_exists($pdo, $table)) return [];
    $groups = [];
    if (db_driver($pdo) === 'mysql') {
        $statement = $pdo->prepare(
            'SELECT constraint_name, ordinal_position, column_name, referenced_table_name, referenced_column_name
             FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE() AND table_name = ? AND referenced_table_name IS NOT NULL
             ORDER BY constraint_name, ordinal_position'
        );
        $statement->execute([$table]);
        foreach ($statement->fetchAll() as $row) {
            $name = (string)$row['constraint_name'];
            $position = (int)$row['ordinal_position'];
            $groups[$name]['referenced_table'] = (string)$row['referenced_table_name'];
            $groups[$name]['columns'][$position] = (string)$row['column_name'];
            $groups[$name]['referenced_columns'][$position] = (string)$row['referenced_column_name'];
        }
    } else {
        foreach ($pdo->query("PRAGMA foreign_key_list({$table})")->fetchAll() as $row) {
            $name = (string)$row['id'];
            $position = (int)$row['seq'] + 1;
            $groups[$name]['referenced_table'] = (string)$row['table'];
            $groups[$name]['columns'][$position] = (string)$row['from'];
            $groups[$name]['referenced_columns'][$position] = (string)$row['to'];
        }
    }
    $result = [];
    foreach ($groups as $group) {
        ksort($group['columns'], SORT_NUMERIC);
        ksort($group['referenced_columns'], SORT_NUMERIC);
        $result[] = [
            'columns' => array_values($group['columns']),
            'referenced_table' => $group['referenced_table'],
            'referenced_columns' => array_values($group['referenced_columns']),
        ];
    }
    return $result;
}

function database_migration_has_foreign_key(PDO $pdo, array $required): bool
{
    foreach (database_migration_foreign_keys($pdo, (string)$required['table']) as $candidate) {
        if ($candidate['columns'] === $required['columns']
            && $candidate['referenced_table'] === $required['referenced_table']
            && $candidate['referenced_columns'] === $required['referenced_columns']) {
            return true;
        }
    }
    return false;
}

function database_migration_supported_predecessor(PDO $pdo): ?array
{
    if (database_migration_read_setting($pdo, CORE_MIGRATION_STATE_KEY) !== null) return null;
    $engine = db_driver($pdo) === 'mysql' ? 'mysql' : 'sqlite';
    $storedSchemaVersion = database_migration_read_setting($pdo, 'schema_version');
    $inventorySha256 = database_migration_inventory_fingerprint($pdo);
    foreach (database_migration_supported_predecessor_registry() as $candidate) {
        if ($storedSchemaVersion !== $candidate['stored_schema_version']) continue;
        $expectedInventory = $candidate['inventory_sha256'][$engine] ?? null;
        if (!is_string($expectedInventory) || !hash_equals($expectedInventory, $inventorySha256)) continue;
        foreach ($candidate['required_unique_keys'][$engine] as $table => $keys) {
            foreach ($keys as $columns) {
                if (!database_migration_has_unique_key($pdo, $table, $columns)) continue 3;
            }
        }
        foreach ($candidate['required_foreign_keys'][$engine] as $foreignKey) {
            if (!database_migration_has_foreign_key($pdo, $foreignKey)) continue 2;
        }
        if (db_driver($pdo) === 'sqlite' && $pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            return null;
        }
        return $candidate;
    }
    return null;
}

function database_migration_validate_legacy_application_baseline(PDO $pdo): bool
{
    foreach (database_migration_baseline_tables() as $table) {
        if (!database_migration_table_exists($pdo, $table)) return false;
    }
    $requiredColumns = [
        'users' => ['id', 'email', 'password_hash', 'display_name', 'role', 'avatar_visibility_version'],
        'rooms' => ['id', 'public_id', 'owner_id', 'name'],
        'room_sessions' => ['id', 'public_id', 'room_id'],
        'participants' => ['id', 'session_id', 'user_id', 'join_token'],
        'messages' => ['id', 'session_id', 'content', 'message_type', 'sent_at'],
        'gestures' => ['id', 'public_id', 'owner_user_id', 'gesture_text', 'version'],
        'gesture_preferences' => ['user_id', 'preference_version', 'server_order_version', 'personal_order_version', 'hidden_version'],
        'app_settings' => ['setting_key', 'value'],
        'tool_logs' => ['id', 'actor_user_id', 'action', 'detail'],
    ];
    foreach ($requiredColumns as $table => $columns) {
        if (!database_migration_has_columns($pdo, $table, $columns)) return false;
    }
    return true;
}

function database_migration_validate_published_baseline(PDO $pdo): bool
{
    return database_migration_validate_legacy_application_baseline($pdo)
        && database_migration_has_columns($pdo, 'participants', [
            'profile_location', 'profile_about', 'profile_visibility', 'email_changed_at', 'password_changed_at',
        ]);
}

function database_migration_validate_gesture_part3(PDO $pdo): bool
{
    if (!database_migration_has_columns($pdo, 'gesture_preferences', ['show_animations', 'show_text', 'play_sounds'])) return false;
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM gesture_preferences WHERE show_animations NOT IN (0,1) OR show_text NOT IN (0,1) OR play_sounds NOT IN (0,1)'
    )->fetchColumn() === 0;
}

function database_migration_validate_gesture_part4(PDO $pdo): bool
{
    if (!database_migration_has_columns($pdo, 'gestures', [
        'package_generation', 'package_has_poster', 'package_status', 'package_version',
        'package_sha256', 'content_sha256', 'media_access_token', 'package_updated_at',
    ]) && database_migration_has_columns($pdo, 'gesture_package_generations', [
        'id', 'gesture_id', 'generation', 'package_version', 'manifest_json',
        'media_access_token', 'validation_status', 'created_by_user_id',
    ])) return false;
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM gestures g LEFT JOIN gesture_package_generations pg ON pg.gesture_id = g.id AND pg.generation = g.package_generation '
        . 'WHERE g.package_generation < 1 OR pg.id IS NULL'
    )->fetchColumn() === 0;
}

function database_migration_gesture_part4_backfill_repairable(PDO $pdo): bool
{
    if (!database_migration_has_columns($pdo, 'gestures', [
        'id', 'public_id', 'owner_user_id', 'name', 'gesture_text', 'gif_path',
        'audio_path', 'updated_at', 'title', 'creator_credit', 'uploaded_by_user_id',
        'package_generation', 'package_has_poster', 'package_status', 'package_version',
        'package_sha256', 'content_sha256', 'media_access_token', 'package_updated_at',
    ]) || !database_migration_has_columns($pdo, 'gesture_package_generations', [
        'id', 'gesture_id', 'generation', 'package_version', 'manifest_json',
        'animation_storage_name', 'animation_mime', 'poster_storage_name', 'poster_mime',
        'audio_storage_name', 'audio_mime', 'media_access_token', 'compatibility',
        'validation_status', 'created_by_user_id',
    ]) || !database_migration_has_columns($pdo, 'users', ['id'])) return false;

    try {
        $invalid = (int)$pdo->query(
            'SELECT COUNT(*) FROM gestures g '
            . 'LEFT JOIN gesture_package_generations current_pg '
            . 'ON current_pg.gesture_id = g.id AND current_pg.generation = g.package_generation '
            . 'WHERE g.package_generation < 1 OR current_pg.id IS NULL'
        )->fetchColumn();
        if ($invalid < 1) return false;

        $repairable = (int)$pdo->query(
            'SELECT COUNT(*) FROM gestures g '
            . 'JOIN users repair_owner ON repair_owner.id = '
            . 'CASE WHEN COALESCE(g.uploaded_by_user_id, 0) > 0 THEN g.uploaded_by_user_id ELSE g.owner_user_id END '
            . 'WHERE g.package_generation < 1 '
            . 'AND NOT EXISTS (SELECT 1 FROM gesture_package_generations pg WHERE pg.gesture_id = g.id)'
        )->fetchColumn();
        return $repairable === $invalid;
    } catch (Throwable) {
        return false;
    }
}

function database_migration_member_profiles_backfill_repairable(PDO $pdo): bool
{
    $required = [
        'member_identity_names' => ['canonical_name', 'user_id', 'name_kind', 'created_at'],
        'member_profiles' => [
            'user_id', 'profile_name', 'location', 'about_me', 'public_contact_email',
            'website', 'interests', 'profile_version', 'created_at', 'updated_at',
        ],
        'member_display_name_history' => [
            'id', 'user_id', 'former_display_name', 'change_request_id', 'changed_at',
        ],
        'member_profile_requests' => [
            'user_id', 'request_id', 'request_sha256', 'result_json', 'created_at',
        ],
        'member_deleted_username_uses' => [
            'id', 'username_normalized', 'deleted_identity_key', 'recorded_at',
        ],
        'game_chat_messages' => [
            'id', 'lobby_code', 'participant_id', 'user_id', 'display_name', 'content', 'sent_at',
        ],
    ];
    foreach ($required as $table => $columns) {
        if (!database_migration_has_columns($pdo, $table, $columns)) return false;
    }
    if (!database_migration_has_columns($pdo, 'users', ['id', 'username', 'display_name'])
        || (int)$pdo->query(
            'SELECT COUNT(*) FROM users WHERE username IS NULL OR username = ""'
        )->fetchColumn() !== 0) {
        return false;
    }
    $collision = $pdo->query(
        'SELECT canonical_name FROM ('
        . 'SELECT LOWER(username) AS canonical_name, id AS user_id FROM users '
        . 'UNION ALL SELECT LOWER(display_name) AS canonical_name, id AS user_id FROM users'
        . ') names GROUP BY canonical_name HAVING COUNT(DISTINCT user_id) > 1 LIMIT 1'
    )->fetchColumn();
    return $collision === false;
}

function database_migration_validate_gesture_part5(PDO $pdo): bool
{
    return database_migration_has_columns($pdo, 'gesture_preferences', ['sender_visibility_version'])
        && database_migration_has_columns($pdo, 'gesture_sender_media_hidden', ['viewer_user_id', 'target_user_id', 'hidden_at']);
}

function database_migration_control_tables(): array
{
    return ['core_migration_ledger', 'core_migration_attempts', 'core_migration_backups'];
}

function database_migration_validate_control_plane(PDO $pdo): bool
{
    foreach (database_migration_control_tables() as $table) {
        if (!database_migration_table_exists($pdo, $table)) return false;
    }
    return database_migration_has_columns($pdo, 'core_migration_ledger', ['migration_id', 'checksum', 'attempt_public_id', 'result'])
        && database_migration_has_columns($pdo, 'core_migration_attempts', ['public_id', 'status', 'phase', 'current_migration_id', 'backup_public_id'])
        && database_migration_has_columns($pdo, 'core_migration_backups', ['public_id', 'engine', 'storage_name', 'byte_size', 'sha256', 'verification_json']);
}

function database_migration_apply_published_baseline(PDO $pdo): void
{
    core_schema_install_published_baseline($pdo);
    database_migration_ensure_participant_profile_compatibility($pdo);
}

function database_migration_ensure_participant_profile_compatibility(PDO $pdo): void
{
    $columns = database_migration_columns($pdo, 'participants');
    $definitions = db_driver($pdo) === 'mysql'
        ? [
            'profile_location' => "VARCHAR(80) NOT NULL DEFAULT ''",
            'profile_about' => "VARCHAR(500) NOT NULL DEFAULT ''",
            'profile_visibility' => "VARCHAR(24) NOT NULL DEFAULT 'community'",
            'email_changed_at' => 'DATETIME DEFAULT NULL',
            'password_changed_at' => 'DATETIME DEFAULT NULL',
        ]
        : [
            'profile_location' => "TEXT NOT NULL DEFAULT ''",
            'profile_about' => "TEXT NOT NULL DEFAULT ''",
            'profile_visibility' => "TEXT NOT NULL DEFAULT 'community'",
            'email_changed_at' => 'TEXT DEFAULT NULL',
            'password_changed_at' => 'TEXT DEFAULT NULL',
        ];
    foreach ($definitions as $column => $definition) {
        if (!in_array($column, $columns, true)) {
            $pdo->exec("ALTER TABLE participants ADD COLUMN {$column} {$definition}");
        }
    }
}

function database_migration_apply_gesture_part3(PDO $pdo): void
{
    gesture_catalog_install_part3_schema($pdo);
}

function database_migration_apply_gesture_part4(PDO $pdo): void
{
    gesture_package_install_schema($pdo);
}

function database_migration_apply_gesture_part5(PDO $pdo): void
{
    gesture_catalog_install_part5_schema($pdo);
}

function database_migration_apply_build_000051_optional_core_foundations(PDO $pdo): void
{
    moderation_trust_install_foundations($pdo);
}

function database_migration_validate_build_000051_optional_core_foundations(PDO $pdo): bool
{
    return moderation_trust_schema_valid($pdo);
}

function database_migration_apply_build_000051_identity_policy_trust(PDO $pdo): void
{
    moderation_identity_install_schema($pdo);
}

function database_migration_validate_build_000051_identity_policy_trust(PDO $pdo): bool
{
    return moderation_identity_schema_valid($pdo);
}

function database_migration_apply_build_000051_account_workflows_confirmations(PDO $pdo): void
{
    moderation_account_install_schema($pdo);
}

function database_migration_validate_build_000051_account_workflows_confirmations(PDO $pdo): bool
{
    return moderation_account_schema_valid($pdo);
}

function database_migration_apply_build_000051_moderation_safety_evidence(PDO $pdo): void
{
    moderation_safety_install_schema($pdo);
}

function database_migration_validate_build_000051_moderation_safety_evidence(PDO $pdo): bool
{
    return moderation_safety_schema_valid($pdo);
}

function database_migration_apply_build_000051_network_privacy(PDO $pdo): void
{
    network_privacy_install_schema($pdo);
}

function database_migration_validate_build_000051_network_privacy(PDO $pdo): bool
{
    return network_privacy_schema_valid($pdo);
}

function database_migration_apply_build_000051_message_protection_recovery(PDO $pdo): void
{
    message_protection_install_schema($pdo);
}

function database_migration_validate_build_000051_message_protection_recovery(PDO $pdo): bool
{
    return message_protection_schema_valid($pdo);
}

function database_migration_apply_build_000051_retention_lifecycle_foundations(PDO $pdo): void
{
    retention_lifecycle_install_schema($pdo);
}

function database_migration_validate_build_000051_retention_lifecycle_foundations(PDO $pdo): bool
{
    return retention_lifecycle_schema_valid($pdo);
}

function database_migration_apply_post_build_000051_profile_identity(PDO $pdo): void
{
    member_profiles_install_public_identity_schema($pdo);
}

function database_migration_validate_post_build_000051_profile_identity(PDO $pdo): bool
{
    return member_profiles_validate_public_identity_schema($pdo);
}

function database_migration_apply_build_000052_operational_capacity_health(PDO $pdo): void
{
    operational_capacity_install($pdo, operational_capacity_detect_fresh_install($pdo));
    runtime_diagnostic_policy_install($pdo);
}

function database_migration_validate_build_000052_operational_capacity_health(PDO $pdo): bool
{
    return operational_capacity_schema_valid($pdo)
        && runtime_diagnostic_policy_schema_valid($pdo);
}

function database_migration_apply_post_build_000052_runtime_issue_lifecycle(PDO $pdo): void
{
    runtime_issue_install_lifecycle_schema($pdo);
    moderation_safety_project_default_staff_grants($pdo);
}

function database_migration_validate_post_build_000052_runtime_issue_lifecycle(PDO $pdo): bool
{
    if (!runtime_issue_lifecycle_schema_valid($pdo)) return false;
    $defaults = moderation_identity_staff_capability_defaults();
    $runtimeCapabilities = [
        'view-runtime-issues',
        'manage-runtime-issues',
        'export-runtime-issues',
        'manage-runtime-evidence',
    ];
    $statement = $pdo->query("SELECT id, role FROM users WHERE role IN ('admin','developer')");
    $grant = $pdo->prepare(
        'SELECT 1 FROM user_staff_capability_grants WHERE user_id=? AND capability_id=? LIMIT 1'
    );
    foreach ($statement->fetchAll() as $user) {
        foreach (($defaults[(string)$user['role']] ?? []) as $capabilityId) {
            if (!in_array((string)$capabilityId, $runtimeCapabilities, true)) continue;
            $grant->execute([(int)$user['id'], $capabilityId]);
            if (!$grant->fetchColumn()) return false;
        }
    }
    return true;
}

function database_migration_apply_post_build_000052_opaque_network_moderation(PDO $pdo): void
{
    network_moderation_retire_reversible_schema($pdo);
    network_moderation_install_schema($pdo);
    network_moderation_backfill_contexts($pdo);
    network_privacy_policy(true);
}

function database_migration_validate_post_build_000052_opaque_network_moderation(PDO $pdo): bool
{
    return network_moderation_schema_valid($pdo);
}

function database_migration_apply_post_build_000052_settings_terminology(PDO $pdo): void
{
    moderation_identity_apply_open_community_fresh_default($pdo);
}

function database_migration_validate_post_build_000052_settings_terminology(PDO $pdo): bool
{
    return moderation_identity_open_community_default_valid($pdo);
}

function database_migration_apply_post_build_000052_optional_core_voice_webcam(PDO $pdo): void
{
    optional_core_voice_webcam_install_schema($pdo);
    seed_app_settings($pdo);
}

function database_migration_validate_post_build_000052_optional_core_voice_webcam(PDO $pdo): bool
{
    if (!optional_core_voice_webcam_schema_valid($pdo)) return false;
    foreach (optional_core_voice_webcam_setting_defaults() as $key => $expected) {
        $statement = $pdo->prepare('SELECT value FROM app_settings WHERE setting_key=? LIMIT 1');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        if ($value === false) return false;
        if (in_array($key, [PRIVATE_VOICE_ENABLED_SETTING, VOICE_TRANSMISSION_MODES_ENABLED_SETTING, SELECTIVE_WEBCAM_AUDIENCE_ENABLED_SETTING], true)
            && !in_array((string)$value, ['0', '1'], true)) return false;
        if ($key === PRIVATE_VOICE_PARTICIPANT_LIMIT_SETTING
            && ((int)$value < 2 || (int)$value > PRIVATE_VOICE_SUPPORTED_CEILING)) return false;
    }
    return true;
}

function database_migration_apply_build_000053_delete_account(PDO $pdo): void
{
    account_deletion_install_schema($pdo);
    account_deletion_apply_bundled_seed_compatibility($pdo);
}

function database_migration_validate_build_000053_delete_account(PDO $pdo): bool
{
    return account_deletion_schema_valid($pdo);
}

function database_migration_apply_post_build_000063_first_party_canvas(PDO $pdo): void
{
    canvas_install_schema($pdo);
    $insert = $pdo->prepare(db_uses_mysql_syntax($pdo)
        ? 'INSERT IGNORE INTO app_settings (setting_key, value) VALUES (?, ?)'
        : 'INSERT OR IGNORE INTO app_settings (setting_key, value) VALUES (?, ?)');
    foreach (first_party_extension_setting_defaults() as $key => $value) {
        if (str_starts_with($key, 'first_party_extension.canvas.')) {
            $insert->execute([$key, $value]);
        }
    }
}

function database_migration_validate_post_build_000063_first_party_canvas(PDO $pdo): bool
{
    return canvas_schema_valid($pdo)
        && app_setting($pdo, 'first_party_extension.canvas.storage_schema', '') === '1';
}

function database_migration_identity_nameplate_columns(PDO $pdo): array
{
    $definition = db_driver($pdo) === 'mysql'
        ? 'VARCHAR(1024) DEFAULT NULL'
        : 'TEXT DEFAULT NULL';
    return [
        'users' => ['nameplate_path' => $definition],
        'participants' => ['nameplate_path' => $definition],
    ];
}

function database_migration_apply_owner_identity_nameplates(PDO $pdo): void
{
    foreach (database_migration_identity_nameplate_columns($pdo) as $table => $definitions) {
        $columns = database_migration_columns($pdo, $table);
        foreach ($definitions as $column => $definition) {
            if (!in_array($column, $columns, true)) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
    }
}

function database_migration_validate_owner_identity_nameplates(PDO $pdo): bool
{
    return database_migration_has_columns($pdo, 'users', ['nameplate_path'])
        && database_migration_has_columns($pdo, 'participants', ['nameplate_path']);
}

function database_migration_apply_runtime_audit_runs(PDO $pdo): void
{
    runtime_audit_install_schema($pdo);
    set_app_setting($pdo, 'runtime_audit_active_run', '');
}

function database_migration_validate_runtime_audit_runs(PDO $pdo): bool
{
    return runtime_audit_schema_valid($pdo);
}

function database_migration_apply_limit_events_and_enforcement_controls(PDO $pdo): void
{
    limit_event_install_schema($pdo);
    set_app_setting($pdo, LIMIT_EVENT_RETENTION_SETTING, app_setting($pdo, LIMIT_EVENT_RETENTION_SETTING, '90'));
    foreach (settings_registry_definitions() as $definition) {
        if (empty($definition['limitEnforcementControl'])) continue;
        $key = (string)$definition['settingKey'];
        set_app_setting($pdo, $key, app_setting($pdo, $key, '1'));
    }
}

function database_migration_validate_limit_events_and_enforcement_controls(PDO $pdo): bool
{
    if (!limit_event_schema_valid($pdo)) return false;
    $keys = [LIMIT_EVENT_RETENTION_SETTING];
    foreach (settings_registry_limit_definition_map() as $definition) {
        $keys[] = (string)$definition['enforcementSettingId'];
    }
    $keys = array_values(array_unique($keys));
    $statement = $pdo->prepare(
        'SELECT setting_key,value FROM app_settings WHERE setting_key IN ('
        . implode(',', array_fill(0, count($keys), '?')) . ')'
    );
    $statement->execute($keys);
    $values = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($keys as $key) {
        if (!array_key_exists($key, $values) || (string)$values[$key] === '') return false;
    }
    return true;
}

function database_migration_live_website_official_column_definition(PDO $pdo): string
{
    return db_uses_mysql_syntax($pdo)
        ? 'TINYINT(1) NOT NULL DEFAULT 0'
        : 'INTEGER NOT NULL DEFAULT 0';
}

function database_migration_apply_live_website_official_successors(PDO $pdo): void
{
    $columns = database_migration_columns($pdo, 'live_website_rooms');
    if (!in_array('is_official', $columns, true)) {
        $definition = database_migration_live_website_official_column_definition($pdo);
        $pdo->exec("ALTER TABLE live_website_rooms ADD COLUMN is_official {$definition}");
    }

    $sources = $pdo->query(
        'SELECT source.* FROM live_website_rooms source '
        . 'JOIN rooms successor ON successor.id=source.successor_room_id '
        . 'WHERE source.successor_room_id IS NOT NULL'
    )->fetchAll();
    foreach ($sources as $source) {
        live_website_rooms_promote_successor($pdo, $source, (int)$source['successor_room_id']);
    }
}

function database_migration_validate_live_website_official_successors(PDO $pdo): bool
{
    if (!database_migration_has_columns($pdo, 'live_website_rooms', ['is_official'])) return false;
    $statement = $pdo->query(
        'SELECT COUNT(*) FROM live_website_rooms source '
        . 'JOIN rooms successor ON successor.id=source.successor_room_id '
        . 'LEFT JOIN live_website_rooms promoted ON promoted.room_id=source.successor_room_id '
        . 'WHERE source.successor_room_id IS NOT NULL '
        . 'AND (promoted.room_id IS NULL OR promoted.is_official<>1)'
    );
    return (int)$statement->fetchColumn() === 0;
}

function database_migration_apply_avatar_exact_display_size(PDO $pdo): void
{
    foreach (['users', 'participants'] as $table) {
        $columns = database_migration_columns($pdo, $table);
        foreach (['avatar_display_width_px', 'avatar_display_height_px'] as $column) {
            if (!in_array($column, $columns, true)) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} INTEGER DEFAULT NULL");
            }
        }
    }
}

function database_migration_validate_avatar_exact_display_size(PDO $pdo): bool
{
    foreach (['users', 'participants'] as $table) {
        if (!database_migration_has_columns($pdo, $table, ['avatar_display_width_px', 'avatar_display_height_px'])) return false;
    }
    return true;
}

function database_migration_apply_game_recordings(PDO $pdo): void
{
    $tail = db_uses_mysql_syntax($pdo) ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $largeText = db_uses_mysql_syntax($pdo) ? 'MEDIUMTEXT' : 'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS multiplayer_game_recordings (
        id VARCHAR(64) PRIMARY KEY, session_public_id VARCHAR(96) NOT NULL UNIQUE,
        game VARCHAR(32) NOT NULL, status VARCHAR(32) NOT NULL, metadata_json {$largeText} NOT NULL,
        event_count INTEGER NOT NULL DEFAULT 0, archived_count INTEGER NOT NULL DEFAULT 0,
        last_version INTEGER NOT NULL DEFAULT 0, last_event_key VARCHAR(64) NOT NULL DEFAULT '',
        last_hash VARCHAR(64) NOT NULL DEFAULT '', part_number INTEGER NOT NULL DEFAULT 1,
        part_bytes INTEGER NOT NULL DEFAULT 0, gap_count INTEGER NOT NULL DEFAULT 0,
        error_code VARCHAR(64) NOT NULL DEFAULT '', deleted INTEGER NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ){$tail}");
    // No session/user FK: replay retention must survive ordinary 31-day game cleanup.
    $pdo->exec("CREATE TABLE IF NOT EXISTS multiplayer_game_recording_events (
        recording_id VARCHAR(64) NOT NULL, sequence_number INTEGER NOT NULL,
        part_number INTEGER NOT NULL, payload_json {$largeText} NOT NULL, payload_bytes INTEGER NOT NULL,
        PRIMARY KEY(recording_id,sequence_number)
    ){$tail}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS multiplayer_game_recording_control (
        id INTEGER PRIMARY KEY, queue_bytes BIGINT NOT NULL DEFAULT 0,
        capture_failures INTEGER NOT NULL DEFAULT 0, last_error VARCHAR(64) NOT NULL DEFAULT ''
    ){$tail}");
    $exists = $pdo->query('SELECT id FROM multiplayer_game_recording_control WHERE id=1')->fetchColumn();
    if ($exists === false) $pdo->exec('INSERT INTO multiplayer_game_recording_control (id) VALUES (1)');
}

function database_migration_validate_game_recordings(PDO $pdo): bool
{
    return database_migration_has_columns($pdo, 'multiplayer_game_recordings', ['id','session_public_id','game','status','metadata_json','event_count','archived_count','last_version','last_event_key','last_hash','part_number','part_bytes','gap_count','error_code','deleted','created_at'])
        && database_migration_has_columns($pdo, 'multiplayer_game_recording_events', ['recording_id','sequence_number','part_number','payload_json','payload_bytes'])
        && database_migration_has_columns($pdo, 'multiplayer_game_recording_control', ['id','queue_bytes','capture_failures','last_error']);
}

function database_migrations_bootstrap_control_tables(PDO $pdo): void
{
    if (db_driver($pdo) === 'mysql') {
        $statements = [
            "CREATE TABLE IF NOT EXISTS core_migration_attempts (
                public_id VARCHAR(64) PRIMARY KEY,
                owner_token VARCHAR(96) NOT NULL,
                actor_user_id INT DEFAULT NULL,
                engine VARCHAR(16) NOT NULL,
                source_variant VARCHAR(64) NOT NULL,
                source_schema_version VARCHAR(96) DEFAULT NULL,
                target_schema_version VARCHAR(96) NOT NULL,
                status VARCHAR(32) NOT NULL,
                phase VARCHAR(64) NOT NULL,
                current_migration_id VARCHAR(96) DEFAULT NULL,
                backup_public_id VARCHAR(64) DEFAULT NULL,
                error_code VARCHAR(96) DEFAULT NULL,
                error_message VARCHAR(512) DEFAULT NULL,
                started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                completed_at DATETIME DEFAULT NULL,
                INDEX idx_core_migration_attempt_status (status, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS core_migration_backups (
                public_id VARCHAR(64) PRIMARY KEY,
                attempt_public_id VARCHAR(64) NOT NULL,
                engine VARCHAR(16) NOT NULL,
                storage_name VARCHAR(191) NOT NULL UNIQUE,
                byte_size BIGINT NOT NULL,
                sha256 VARCHAR(64) NOT NULL,
                source_schema_version VARCHAR(96) DEFAULT NULL,
                verification_json LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_core_migration_backup_attempt (attempt_public_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS core_migration_ledger (
                migration_id VARCHAR(96) PRIMARY KEY,
                title VARCHAR(191) NOT NULL,
                owner_namespace VARCHAR(64) NOT NULL DEFAULT 'core',
                checksum VARCHAR(64) NOT NULL,
                result VARCHAR(32) NOT NULL,
                attempt_public_id VARCHAR(64) NOT NULL,
                applied_by_user_id INT DEFAULT NULL,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_core_migration_ledger_attempt (attempt_public_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    } else {
        $statements = [
            "CREATE TABLE IF NOT EXISTS core_migration_attempts (
                public_id TEXT PRIMARY KEY,
                owner_token TEXT NOT NULL,
                actor_user_id INTEGER DEFAULT NULL,
                engine TEXT NOT NULL,
                source_variant TEXT NOT NULL,
                source_schema_version TEXT DEFAULT NULL,
                target_schema_version TEXT NOT NULL,
                status TEXT NOT NULL,
                phase TEXT NOT NULL,
                current_migration_id TEXT DEFAULT NULL,
                backup_public_id TEXT DEFAULT NULL,
                error_code TEXT DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                completed_at TEXT DEFAULT NULL
            )",
            "CREATE TABLE IF NOT EXISTS core_migration_backups (
                public_id TEXT PRIMARY KEY,
                attempt_public_id TEXT NOT NULL,
                engine TEXT NOT NULL,
                storage_name TEXT NOT NULL UNIQUE,
                byte_size INTEGER NOT NULL,
                sha256 TEXT NOT NULL,
                source_schema_version TEXT DEFAULT NULL,
                verification_json TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS core_migration_ledger (
                migration_id TEXT PRIMARY KEY,
                title TEXT NOT NULL,
                owner_namespace TEXT NOT NULL DEFAULT 'core',
                checksum TEXT NOT NULL,
                result TEXT NOT NULL,
                attempt_public_id TEXT NOT NULL,
                applied_by_user_id INTEGER DEFAULT NULL,
                applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
            'CREATE INDEX IF NOT EXISTS idx_core_migration_attempt_status ON core_migration_attempts(status, updated_at)',
            'CREATE INDEX IF NOT EXISTS idx_core_migration_backup_attempt ON core_migration_backups(attempt_public_id)',
            'CREATE INDEX IF NOT EXISTS idx_core_migration_ledger_attempt ON core_migration_ledger(attempt_public_id)',
        ];
    }
    foreach ($statements as $statement) $pdo->exec($statement);
}

function database_migration_variant(PDO $pdo): array
{
    if (!database_migration_table_exists($pdo, 'users') && !database_migration_table_exists($pdo, 'app_settings')) {
        return ['id' => 'empty', 'rank' => -1, 'recognized' => true];
    }
    $actualTables = database_migration_table_names($pdo);
    $seedTables = database_migration_bundled_seed_tables();
    sort($actualTables, SORT_STRING);
    sort($seedTables, SORT_STRING);
    $seedUserCount = database_migration_table_exists($pdo, 'users')
        ? (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()
        : -1;
    if ($actualTables === $seedTables
        && $seedUserCount === 0
        && database_migration_read_setting($pdo, 'schema_version') === null
        && database_migration_inventory_fingerprint($pdo)
            === database_migration_bundled_seed_authority()['inventory_sha256']) {
        return ['id' => 'bundled-seed', 'rank' => -1, 'recognized' => true];
    }
    $predecessor = database_migration_supported_predecessor($pdo);
    if ($predecessor !== null) {
        return [
            'id' => $predecessor['id'],
            'rank' => $predecessor['rank'],
            'recognized' => true,
            'source_commit' => $predecessor['source_commit'],
            'inventory_sha256' => database_migration_inventory_fingerprint($pdo),
        ];
    }
    if (!database_migration_validate_legacy_application_baseline($pdo)) {
        return ['id' => 'unknown-or-partial', 'rank' => -1, 'recognized' => false];
    }
    $part3Columns = array_map(
        static fn(string $column): bool => in_array($column, database_migration_columns($pdo, 'gesture_preferences'), true),
        ['show_animations', 'show_text', 'play_sounds']
    );
    $part3Count = count(array_filter($part3Columns));
    $part4Columns = array_map(
        static fn(string $column): bool => in_array($column, database_migration_columns($pdo, 'gestures'), true),
        ['package_generation', 'package_has_poster', 'package_status', 'package_version', 'package_sha256', 'content_sha256', 'media_access_token', 'package_updated_at']
    );
    $part4Count = count(array_filter($part4Columns));
    $part4Table = database_migration_table_exists($pdo, 'gesture_package_generations');
    $part5Column = in_array('sender_visibility_version', database_migration_columns($pdo, 'gesture_preferences'), true);
    $part5Table = database_migration_table_exists($pdo, 'gesture_sender_media_hidden');
    $partial = ($part3Count !== 0 && $part3Count !== 3)
        || ($part4Count !== 0 && $part4Count !== 8)
        || ($part4Count === 8) !== $part4Table
        || $part5Column !== $part5Table
        || (($part4Count > 0 || $part5Column) && $part3Count !== 3)
        || ($part5Column && $part4Count !== 8);
    if ($partial) return ['id' => 'unknown-or-partial', 'rank' => -1, 'recognized' => false];
    if ($part5Column) return ['id' => 'published-part5', 'rank' => 3, 'recognized' => true];
    if ($part4Count === 8) return ['id' => 'published-part4', 'rank' => 2, 'recognized' => true];
    if ($part3Count === 3) return ['id' => 'published-part3', 'rank' => 1, 'recognized' => true];
    return ['id' => 'published-avatar-baseline', 'rank' => 0, 'recognized' => true];
}

function database_migration_ledger_rows(PDO $pdo): array
{
    if (!database_migration_table_exists($pdo, 'core_migration_ledger')) return [];
    return $pdo->query('SELECT migration_id, title, owner_namespace, checksum, result, attempt_public_id, applied_at FROM core_migration_ledger ORDER BY applied_at ASC, migration_id ASC')->fetchAll();
}

function database_migration_validator_passes(PDO $pdo, array $migration): bool
{
    try {
        $validator = $migration['validate'];
        return $validator($pdo) === true;
    } catch (Throwable) {
        return false;
    }
}

function database_migration_checksum_is_accepted(array $migration, string $checksum): bool
{
    if (hash_equals((string)$migration['checksum'], $checksum)) return true;
    foreach ((array)($migration['accepted_prior_checksums'] ?? []) as $accepted) {
        if (is_string($accepted) && hash_equals($accepted, $checksum)) return true;
    }
    return false;
}

/** Missing optional limit switches can be backfilled after a verified backup. */
function database_migration_limit_controls_backfill_repairable(PDO $pdo): bool
{
    if (!limit_event_schema_valid($pdo)
        || !database_migration_has_columns($pdo, 'app_settings', ['setting_key', 'value'])) return false;
    $keys = [LIMIT_EVENT_RETENTION_SETTING];
    foreach (settings_registry_limit_definition_map() as $definition) {
        $key = (string)($definition['enforcementSettingId'] ?? '');
        if (!str_starts_with($key, 'limit_enforce__')) return false;
        $keys[] = $key;
    }
    $keys = array_values(array_unique($keys));
    $statement = $pdo->prepare('SELECT setting_key,value FROM app_settings WHERE setting_key IN ('
        . implode(',', array_fill(0, count($keys), '?')) . ')');
    $statement->execute($keys);
    $values = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    // Do not classify a broken table, missing retention policy or malformed saved
    // value as a missing-default repair. Existing explicit Off values stay Off.
    if (!array_key_exists(LIMIT_EVENT_RETENTION_SETTING, $values)) return false;
    $missing = false;
    foreach ($keys as $key) {
        if (!array_key_exists($key, $values)) $missing = true;
        elseif ($values[$key] === null || (string)$values[$key] === '') return false;
    }
    return $missing;
}

function database_migration_status(PDO $pdo): array
{
    $preflight = database_migrations_release_preflight();
    $state = database_migration_state($pdo);
    $variant = database_migration_variant($pdo);
    $manifest = database_migrations_manifest();
    $ledger = database_migration_ledger_rows($pdo);
    $byId = [];
    foreach ($ledger as $row) $byId[(string)$row['migration_id']] = $row;
    $manifestById = [];
    foreach ($manifest as $migration) $manifestById[(string)$migration['id']] = $migration;
    $releaseDefects = $preflight['defects'];
    $stateDefects = [];
    $repairableCompleted = [];
    $seenPendingMigration = false;
    $newer = false;
    foreach ($byId as $id => $row) {
        if (!isset($manifestById[$id])) {
            $newer = true;
            $stateDefects[] = "Unknown applied migration: {$id}.";
            continue;
        }
        if (!database_migration_checksum_is_accepted($manifestById[$id], (string)$row['checksum'])) {
            $stateDefects[] = "Completed migration checksum mismatch: {$id}.";
            continue;
        }
        if (!database_migration_validator_passes($pdo, $manifestById[$id])) {
            if ($id === '2026-07-21-002-gesture-protected-packages'
                && database_migration_gesture_part4_backfill_repairable($pdo)) {
                $repairableCompleted[] = [
                    'id' => $id,
                    'title' => (string)$manifestById[$id]['title'],
                    'reason' => 'post-ledger-package-backfill',
                ];
            } elseif ($id === '2026-07-24-001-member-profiles'
                && database_migration_member_profiles_backfill_repairable($pdo)) {
                $repairableCompleted[] = [
                    'id' => $id,
                    'title' => (string)$manifestById[$id]['title'],
                    'reason' => 'post-ledger-user-profile-backfill',
                ];
            } elseif ($id === '2026-09-02-001-limit-events-and-enforcement-controls'
                && database_migration_limit_controls_backfill_repairable($pdo)) {
                $repairableCompleted[] = [
                    'id' => $id,
                    'title' => 'Initialize missing limit controls without changing saved choices',
                    'reason' => 'post-ledger-limit-control-defaults',
                ];
            } elseif ($id === '2026-08-24-003-build-000063-live-website-capability-catalog') {
                $repairableCompleted[] = [
                    'id' => $id,
                    'title' => (string)$manifestById[$id]['title'],
                    'reason' => 'post-ledger-owner-capability-catalog',
                ];
            } else {
                $stateDefects[] = "Completed migration schema mismatch: {$id}.";
            }
        }
    }
    $pending = [];
    foreach ($manifest as $migration) {
        if (isset($byId[$migration['id']])) {
            if ($seenPendingMigration) {
                $stateDefects[] = 'Migration ledger contains an applied entry after a missing predecessor: '
                    . $migration['id'] . '.';
            }
        } else {
            $seenPendingMigration = true;
            $pending[] = [
                'id' => $migration['id'],
                'title' => $migration['title'],
                'checksum' => $migration['checksum'],
            ];
        }
    }
    $storedVersion = database_migration_read_setting($pdo, 'schema_version');
    $supportedVersions = array_values(array_unique(array_merge(
        [CHATSPACE_LEGACY_SCHEMA_VERSION, CHATSPACE_SCHEMA_VERSION],
        CHATSPACE_SUPPORTED_UPGRADE_SCHEMA_VERSIONS
    )));
    $stateStatus = (string)($state['status'] ?? '');
    $kind = 'older';
    if ($stateStatus === 'active') $kind = 'active';
    elseif ($stateStatus === 'failed' || $stateStatus === 'recovery-required') $kind = 'failed';
    elseif ($newer) $kind = 'newer';
    elseif (!$variant['recognized']) $kind = 'unknown';
    elseif ($storedVersion !== null && !in_array($storedVersion, $supportedVersions, true)) {
        $kind = strcmp($storedVersion, CHATSPACE_SCHEMA_VERSION) > 0 ? 'newer' : 'unknown';
    } elseif ($releaseDefects !== []) $kind = 'incomplete-release';
    elseif ($stateDefects !== []) $kind = 'inconsistent';
    elseif ($repairableCompleted !== []) $kind = 'older';
    elseif ($pending !== []) $kind = 'older';
    elseif ($pending === [] && $storedVersion === CHATSPACE_SCHEMA_VERSION && database_migration_validate_control_plane($pdo)) $kind = 'current';
    $backupReadiness = $kind === 'current'
        ? ['ok' => true, 'method' => 'not-required']
        : (in_array($kind, ['failed'], true) && is_array($state['backup'] ?? null)
            ? ['ok' => true, 'method' => 'recovery-backup-revalidation']
            : database_migration_backup_readiness($pdo));
    return [
        'kind' => $kind,
        'current' => $kind === 'current',
        'engine' => db_driver($pdo) === 'mysql' ? 'mariadb' : 'sqlite',
        'stored_schema_version' => $storedVersion,
        'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
        'variant' => $variant,
        'pending' => $pending,
        'pending_count' => count($pending),
        'repairable_completed' => $repairableCompleted,
        'repairable_completed_count' => count($repairableCompleted),
        'release_complete' => $preflight['ok'],
        'defects' => array_values(array_unique(array_merge($releaseDefects, $stateDefects))),
        'migration_state' => $state,
        'lock_status' => $stateStatus === 'active' ? 'owned' : ($stateStatus === 'failed' ? 'recovery-required' : 'available'),
        'backup_readiness' => $backupReadiness,
    ];
}

function database_migration_mariadb_quote_identifier(string $identifier): string
{
    if ($identifier === '' || str_contains($identifier, "\0")) {
        throw new CoreMigrationException('MariaDB schema contains an invalid identifier.', 'MARIADB_BACKUP_IDENTIFIER_INVALID', 503);
    }
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function database_migration_mariadb_fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $rows = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) $rows[] = $row;
    $statement->closeCursor();
    return $rows;
}

function database_migration_mariadb_inventory(PDO $pdo): array
{
    if (db_driver($pdo) !== 'mysql') {
        throw new CoreMigrationException('MariaDB inventory requires the certified MariaDB connection.', 'MARIADB_BACKUP_ENGINE_REQUIRED', 503);
    }
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') {
        throw new CoreMigrationException('The MariaDB connection has no selected database.', 'MARIADB_BACKUP_DATABASE_REQUIRED', 503);
    }
    $schemaRows = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT default_character_set_name, default_collation_name
           FROM information_schema.schemata
          WHERE schema_name = ?',
        [$database]
    );
    if (count($schemaRows) !== 1) {
        throw new CoreMigrationException('The selected MariaDB schema could not be inventoried.', 'MARIADB_BACKUP_SCHEMA_INVENTORY_FAILED', 503);
    }
    $tableRows = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT table_name, table_type, engine, row_format, table_collation, create_options, table_comment
           FROM information_schema.tables
          WHERE table_schema = ?
          ORDER BY table_type, table_name',
        [$database]
    );
    $columns = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT table_name, ordinal_position, column_name, column_type, is_nullable,
                column_default, extra, generation_expression, character_set_name, collation_name
           FROM information_schema.columns
          WHERE table_schema = ?
          ORDER BY table_name, ordinal_position',
        [$database]
    );
    $indexes = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT table_name, index_name, non_unique, seq_in_index, column_name,
                collation, sub_part, packed, nullable, index_type, index_comment, ignored
           FROM information_schema.statistics
          WHERE table_schema = ?
          ORDER BY table_name, index_name, seq_in_index',
        [$database]
    );
    $constraints = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT table_name, constraint_name, constraint_type
           FROM information_schema.table_constraints
          WHERE table_schema = ?
          ORDER BY table_name, constraint_name',
        [$database]
    );
    $keyColumns = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT table_name, constraint_name, ordinal_position, position_in_unique_constraint,
                column_name, referenced_table_schema, referenced_table_name, referenced_column_name
           FROM information_schema.key_column_usage
          WHERE table_schema = ?
          ORDER BY table_name, constraint_name, ordinal_position',
        [$database]
    );
    foreach ($keyColumns as &$keyColumn) {
        if (($keyColumn['referenced_table_schema'] ?? null) === $database) {
            $keyColumn['referenced_table_schema'] = '@database';
        }
    }
    unset($keyColumn);
    $referential = database_migration_mariadb_fetch_all(
        $pdo,
        'SELECT constraint_name, table_name, unique_constraint_name,
                referenced_table_name, match_option, update_rule, delete_rule
           FROM information_schema.referential_constraints
          WHERE constraint_schema = ?
          ORDER BY table_name, constraint_name',
        [$database]
    );
    $objectCounts = [];
    foreach ([
        'views' => 'SELECT COUNT(*) FROM information_schema.views WHERE table_schema = ?',
        'triggers' => 'SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = ?',
        'routines' => 'SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = ?',
        'events' => 'SELECT COUNT(*) FROM information_schema.events WHERE event_schema = ?',
    ] as $name => $sql) {
        $statement = $pdo->prepare($sql);
        $statement->execute([$database]);
        $objectCounts[$name] = (int)$statement->fetchColumn();
        $statement->closeCursor();
    }

    $group = static function (array $rows, string $table): array {
        $result = [];
        foreach ($rows as $row) {
            $name = (string)($row['table_name'] ?? '');
            unset($row['table_name']);
            $result[$name][] = $row;
        }
        return $result[$table] ?? [];
    };
    $tables = [];
    foreach ($tableRows as $tableRow) {
        $name = (string)$tableRow['table_name'];
        $show = $pdo->query('SHOW CREATE TABLE ' . database_migration_mariadb_quote_identifier($name));
        $create = $show->fetch(PDO::FETCH_NUM);
        $show->closeCursor();
        if (!is_array($create) || !isset($create[1]) || !is_string($create[1])) {
            throw new CoreMigrationException(
                'MariaDB table DDL could not be read: ' . $name . '.',
                'MARIADB_BACKUP_TABLE_DDL_FAILED',
                503
            );
        }
        $tableColumns = $group($columns, $name);
        $tableKeys = $group($keyColumns, $name);
        $primary = [];
        foreach ($tableKeys as $key) {
            if ((string)$key['constraint_name'] === 'PRIMARY') $primary[] = (string)$key['column_name'];
        }
        $table = [
            'name' => $name,
            'table' => $tableRow,
            'columns' => $tableColumns,
            'indexes' => $group($indexes, $name),
            'constraints' => $group($constraints, $name),
            'key_columns' => $tableKeys,
            'referential_constraints' => $group($referential, $name),
            'primary_key' => $primary,
            'create_sql_base64' => base64_encode($create[1]),
        ];
        if (database_migration_mariadb_is_retired_tombstone($table)) {
            $emptyCheck = $pdo->query(
                'SELECT 1 FROM ' . database_migration_mariadb_quote_identifier($name) . ' LIMIT 1'
            );
            $hasRows = $emptyCheck->fetchColumn() !== false;
            $emptyCheck->closeCursor();
            if ($hasRows) {
                throw new CoreMigrationException(
                    'The retired network reveal table must remain empty; backup is blocked without removing its data.',
                    'MARIADB_BACKUP_RETIRED_TABLE_NOT_EMPTY',
                    503
                );
            }
        }
        $tables[] = $table;
    }
    return [
        'database_identity_sha256' => strtoupper(hash('sha256', $database)),
        'schema' => $schemaRows[0],
        'object_counts' => $objectCounts,
        'tables' => $tables,
    ];
}

function database_migration_mariadb_inventory_fingerprint(array $inventory): string
{
    return strtoupper(hash('sha256', database_migrations_canonical_json([
        'schema' => $inventory['schema'] ?? [],
        'object_counts' => $inventory['object_counts'] ?? [],
        'tables' => $inventory['tables'] ?? [],
    ])));
}

function database_migration_mariadb_is_retired_tombstone(array $table): bool
{
    $columns = (array)($table['columns'] ?? []);
    $metadata = (array)($table['table'] ?? []);
    return ($table['name'] ?? '') === 'network_reveal_leases'
        && ($metadata['table_type'] ?? '') === 'BASE TABLE'
        && strcasecmp((string)($metadata['engine'] ?? ''), 'InnoDB') === 0
        && (array)($table['primary_key'] ?? []) === []
        && count($columns) === 1
        && ($columns[0]['column_name'] ?? '') === 'retired_at'
        && strtolower((string)($columns[0]['column_type'] ?? '')) === 'datetime'
        && ($columns[0]['is_nullable'] ?? '') === 'NO'
        && trim((string)($columns[0]['extra'] ?? '')) === ''
        && trim((string)($columns[0]['generation_expression'] ?? '')) === ''
        && (array)($table['indexes'] ?? []) === []
        && (array)($table['constraints'] ?? []) === []
        && (array)($table['key_columns'] ?? []) === []
        && (array)($table['referential_constraints'] ?? []) === [];
}

function database_migration_mariadb_assert_supported_inventory(array $inventory): void
{
    $objects = (array)($inventory['object_counts'] ?? []);
    foreach (['views', 'triggers', 'routines', 'events'] as $type) {
        if ((int)($objects[$type] ?? -1) !== 0) {
            throw new CoreMigrationException(
                'The MariaDB backup process cannot safely reproduce detected ' . $type . '; the update is blocked before mutation.',
                'MARIADB_BACKUP_UNSUPPORTED_OBJECT',
                503
            );
        }
    }
    $tables = (array)($inventory['tables'] ?? []);
    if ($tables === []) {
        throw new CoreMigrationException('MariaDB backup found no authoritative base tables.', 'MARIADB_BACKUP_SCHEMA_EMPTY', 503);
    }
    foreach ($tables as $table) {
        $name = (string)($table['name'] ?? '');
        $metadata = (array)($table['table'] ?? []);
        if ((string)($metadata['table_type'] ?? '') !== 'BASE TABLE'
            || strcasecmp((string)($metadata['engine'] ?? ''), 'InnoDB') !== 0) {
            throw new CoreMigrationException(
                'MariaDB table is not a supported transactional InnoDB base table: ' . $name . '.',
                'MARIADB_BACKUP_NONTRANSACTIONAL_TABLE',
                503
            );
        }
        if ((array)($table['primary_key'] ?? []) === []
            && !database_migration_mariadb_is_retired_tombstone($table)) {
            throw new CoreMigrationException(
                'MariaDB table has no deterministic primary-key order: ' . $name . '.',
                'MARIADB_BACKUP_PRIMARY_KEY_REQUIRED',
                503
            );
        }
        foreach ((array)($table['columns'] ?? []) as $column) {
            if (stripos((string)($column['extra'] ?? ''), 'GENERATED') !== false
                || trim((string)($column['generation_expression'] ?? '')) !== '') {
                throw new CoreMigrationException(
                    'MariaDB generated columns require a separately certified restore adapter: ' . $name . '.',
                    'MARIADB_BACKUP_GENERATED_COLUMN_UNSUPPORTED',
                    503
                );
            }
        }
    }
}

function database_migration_backup_write_record($handle, $contentHash, array $record): string
{
    $line = database_migrations_canonical_json($record) . "\n";
    $length = strlen($line);
    if ($length < 2 || $length > CORE_MIGRATION_MARIADB_BACKUP_MAX_RECORD_BYTES) {
        throw new CoreMigrationException(
            'A MariaDB backup record exceeds the certified bounded-record ceiling.',
            'MARIADB_BACKUP_RECORD_LIMIT',
            503
        );
    }
    $offset = 0;
    while ($offset < $length) {
        $written = fwrite($handle, substr($line, $offset));
        if ($written === false || $written === 0) {
            throw new CoreMigrationException('MariaDB backup stream write failed.', 'MARIADB_BACKUP_WRITE_FAILED', 500);
        }
        $offset += $written;
    }
    hash_update($contentHash, $line);
    return $line;
}

function database_migration_backup_readiness(PDO $pdo): array
{
    $mariaDb = db_driver($pdo) === 'mysql';
    try {
        $directory = security_private_storage_directory('migration-backups');
        if (!is_writable($directory)) return ['ok' => false, 'message' => 'Private migration backup storage is not writable.'];
        if (!$mariaDb) return ['ok' => true, 'method' => 'sqlite-vacuum-into'];
        $inventory = database_migration_mariadb_inventory($pdo);
        database_migration_mariadb_assert_supported_inventory($inventory);
        return [
            'ok' => true,
            'method' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT,
            'table_count' => count((array)$inventory['tables']),
            'schema_inventory_sha256' => database_migration_mariadb_inventory_fingerprint($inventory),
        ];
    } catch (Throwable $error) {
        return [
            'ok' => false,
            'message' => $error->getMessage() . ($mariaDb
                ? ' Migration is blocked before mutation; a complete verified manual MariaDB backup is required.'
                : ''),
            'manual_backup_required' => $mariaDb,
            'error_code' => $error instanceof CoreMigrationException ? $error->errorCode : 'BACKUP_PREFLIGHT_FAILED',
        ];
    }
}

function database_migrations_require_runtime_compatible(PDO $pdo): void
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (str_ends_with($path, '/database-update.php')) return;
    if (function_exists('database_recovery_require_runtime_available')) {
        database_recovery_require_runtime_available();
    }
    if (!database_migration_acquire_runtime_read_lock()) {
        $status = [
            'current' => false,
            'kind' => 'active',
        ];
    } else {
        $status = database_migration_status($pdo);
    }
    if ($status['current']) return;
    if (PHP_SAPI === 'cli') {
        throw new CoreMigrationException(
            'CoreChat database update is required before runtime access.',
            'DATABASE_UPDATE_REQUIRED',
            503
        );
    }
    if (str_contains($path, '/api/') || str_contains($path, '/games/api/')) {
        json_out([
            'error' => 'CoreChat is temporarily unavailable while a database update is required.',
            'code' => 'DATABASE_UPDATE_REQUIRED',
            'state' => $status['kind'],
        ], 503);
    }
    redirect_to('/database-update.php');
}

function database_migration_acquire_runtime_read_lock(): bool
{
    static $handle = null;
    if (is_resource($handle)) return true;
    $directory = security_private_storage_directory('migration-state');
    $path = $directory . DIRECTORY_SEPARATOR . 'core-migration.lock';
    $candidate = fopen($path, 'c+b');
    if (!is_resource($candidate)) return false;
    if (!flock($candidate, LOCK_SH | LOCK_NB)) {
        fclose($candidate);
        return false;
    }
    $handle = $candidate;
    return true;
}

function database_migration_private_lock(): array
{
    $directory = security_private_storage_directory('migration-state');
    $path = $directory . DIRECTORY_SEPARATOR . 'core-migration.lock';
    $handle = fopen($path, 'c+b');
    if (!is_resource($handle) || !flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) fclose($handle);
        throw new CoreMigrationException('Another migration process owns the private migration lock.', 'MIGRATION_PROCESS_LOCKED', 409);
    }
    ftruncate($handle, 0);
    fwrite($handle, database_migrations_canonical_json(['pid' => getmypid(), 'acquired_at' => gmdate('c')]));
    fflush($handle);
    return ['handle' => $handle, 'path' => $path];
}

function database_migration_release_private_lock(array $lock): void
{
    $handle = $lock['handle'] ?? null;
    if (!is_resource($handle)) return;
    flock($handle, LOCK_UN);
    fclose($handle);
}

function database_migration_claim(PDO $pdo, string $attemptId, string $ownerToken, ?int $actorUserId): array
{
    $privateLock = database_migration_private_lock();
    $mysqlLock = false;
    $transaction = null;
    try {
        if (db_driver($pdo) === 'mysql') {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute(['corechat:migration:' . (defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'configured')]);
            $mysqlLock = (int)$stmt->fetchColumn() === 1;
            if (!$mysqlLock) throw new CoreMigrationException('Another database process owns the migration lock.', 'MIGRATION_DATABASE_LOCKED', 409);
        } else {
            $transaction = database_transaction_begin($pdo, true);
        }
        $existing = database_migration_state($pdo);
        if (($existing['status'] ?? '') === 'active') {
            throw new CoreMigrationException('A migration attempt is already active.', 'MIGRATION_ALREADY_ACTIVE', 409);
        }
        database_migration_write_state($pdo, [
            'status' => 'active',
            'phase' => 'maintenance-acquired',
            'attempt_public_id' => $attemptId,
            'owner_token_hash' => hash('sha256', $ownerToken),
            'actor_user_id' => $actorUserId,
            'started_at' => gmdate('c'),
            'heartbeat_at' => gmdate('c'),
            'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
        ]);
        if (is_array($transaction)) database_transaction_commit($pdo, $transaction);
        return ['private' => $privateLock, 'mysql' => $mysqlLock];
    } catch (Throwable $error) {
        if (is_array($transaction)) database_transaction_rollback($pdo, $transaction);
        if ($mysqlLock) {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute(['corechat:migration:' . (defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'configured')]);
        }
        database_migration_release_private_lock($privateLock);
        throw $error;
    }
}

function database_migration_release_claim(PDO $pdo, array $claim): void
{
    if (!empty($claim['mysql'])) {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute(['corechat:migration:' . (defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'configured')]);
        } catch (Throwable) {
        }
    }
    database_migration_release_private_lock((array)($claim['private'] ?? []));
}

function database_migration_prepare_interrupted_recovery(PDO $pdo, string $expectedAttemptId, int $actorUserId): array
{
    if (!preg_match('/^[a-f0-9-]{36}$/i', $expectedAttemptId)) {
        throw new CoreMigrationException('The interrupted migration identity is invalid.', 'MIGRATION_RECOVERY_ID_INVALID', 400);
    }
    $privateLock = database_migration_private_lock();
    $mysqlLock = false;
    $transaction = null;
    try {
        if (db_driver($pdo) === 'mysql') {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute(['corechat:migration:' . (defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'configured')]);
            $mysqlLock = (int)$stmt->fetchColumn() === 1;
            if (!$mysqlLock) {
                throw new CoreMigrationException('The interrupted migration still has a database owner.', 'MIGRATION_DATABASE_LOCKED', 409);
            }
        } else {
            $transaction = database_transaction_begin($pdo, true);
        }
        $state = database_migration_state($pdo);
        if (($state['status'] ?? '') !== 'active' || !hash_equals((string)($state['attempt_public_id'] ?? ''), $expectedAttemptId)) {
            throw new CoreMigrationException('The interrupted migration state changed. Refresh before recovery.', 'MIGRATION_RECOVERY_STATE_CHANGED', 409);
        }
        $state['status'] = 'recovery-required';
        $state['phase'] = 'owner-confirmed-recovery';
        $state['recovery_confirmed_by_user_id'] = $actorUserId;
        $state['recovery_confirmed_at'] = gmdate('c');
        $state['heartbeat_at'] = gmdate('c');
        database_migration_write_state($pdo, $state);
        log_tool(
            $pdo,
            $actorUserId,
            'database_migration_recovery_confirmed',
            null,
            null,
            database_migrations_canonical_json(['attempt_public_id' => $expectedAttemptId])
        );
        if (is_array($transaction)) database_transaction_commit($pdo, $transaction);
        return $state;
    } catch (Throwable $error) {
        if (is_array($transaction)) database_transaction_rollback($pdo, $transaction);
        throw $error;
    } finally {
        if ($mysqlLock) {
            try {
                $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $stmt->execute(['corechat:migration:' . (defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'configured')]);
            } catch (Throwable) {
            }
        }
        database_migration_release_private_lock($privateLock);
    }
}

function database_migration_set_phase(PDO $pdo, array $baseState, string $phase, ?string $migrationId = null): array
{
    $baseState['status'] = 'active';
    $baseState['phase'] = $phase;
    $baseState['current_migration_id'] = $migrationId;
    $baseState['heartbeat_at'] = gmdate('c');
    database_migration_write_state($pdo, $baseState);
    if (database_migration_table_exists($pdo, 'core_migration_attempts')) {
        $pdo->prepare(
            'UPDATE core_migration_attempts SET status = ?, phase = ?, current_migration_id = ?, updated_at = CURRENT_TIMESTAMP WHERE public_id = ?'
        )->execute(['active', $phase, $migrationId, $baseState['attempt_public_id']]);
    }
    return $baseState;
}

function database_migration_sqlite_backup(PDO $pdo, string $attemptId, ?string $sourceVersion): array
{
    $directory = security_private_storage_directory('migration-backups');
    $publicId = uuid_v4();
    $name = 'corechat-pre-migration-' . gmdate('Ymd-His') . '-' . substr(str_replace('-', '', $publicId), 0, 12) . '.sqlite';
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    if (file_exists($path)) throw new CoreMigrationException('Migration backup destination already exists.', 'BACKUP_DESTINATION_EXISTS', 500);
    $pdo->exec('VACUUM INTO ' . $pdo->quote($path));
    clearstatcache(true, $path);
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size < 1) throw new CoreMigrationException('SQLite migration backup was not created.', 'BACKUP_CREATION_FAILED', 500);
    $sha = hash_file('sha256', $path);
    if (!is_string($sha)) throw new CoreMigrationException('SQLite migration backup checksum failed.', 'BACKUP_CHECKSUM_FAILED', 500);
    $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $check->exec('PRAGMA query_only = ON');
    $integrity = (string)$check->query('PRAGMA integrity_check')->fetchColumn();
    $schemaInventory = $check->query(
        "SELECT type, name, tbl_name, sql
           FROM sqlite_master
          WHERE name NOT LIKE 'sqlite_%'
          ORDER BY type, name"
    )->fetchAll(PDO::FETCH_ASSOC);
    $tables = [];
    $rowCounts = [];
    foreach ($schemaInventory as $object) {
        if (($object['type'] ?? '') !== 'table') continue;
        $table = (string)$object['name'];
        $quoted = '"' . str_replace('"', '""', $table) . '"';
        $tables[] = $table;
        $rowCounts[$table] = (int)$check->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
    }
    sort($tables, SORT_STRING);
    ksort($rowCounts, SORT_STRING);
    $foreignKeyDefects = $check->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
    $check = null;
    if ($integrity !== 'ok'
        || $foreignKeyDefects !== []
        || !in_array('users', $tables, true)
        || !in_array('app_settings', $tables, true)) {
        throw new CoreMigrationException('SQLite migration backup verification failed.', 'BACKUP_VERIFICATION_FAILED', 500);
    }
    $schemaSha256 = strtoupper(hash(
        'sha256',
        database_migrations_canonical_json($schemaInventory) . "\n"
    ));
    return [
        'public_id' => $publicId,
        'attempt_public_id' => $attemptId,
        'engine' => 'sqlite',
        'storage_name' => $name,
        'byte_size' => (int)$size,
        'sha256' => strtoupper($sha),
        'source_schema_version' => $sourceVersion,
        'verification' => [
            'format' => 'sqlite-vacuum-into',
            'integrity_check' => $integrity,
            'foreign_key_check' => 'ok',
            'schema_inventory_sha256' => $schemaSha256,
            'table_count' => count($tables),
            'table_list' => $tables,
            'row_counts' => $rowCounts,
            'readable' => true,
        ],
    ];
}

function database_migration_find_dump_executable(): ?string
{
    if (defined('CHATSPACE_MARIADB_DUMP_PATH')) {
        $configured = (string)CHATSPACE_MARIADB_DUMP_PATH;
        return is_file($configured) ? $configured : null;
    }
    $names = DIRECTORY_SEPARATOR === '\\'
        ? ['mariadb-dump.exe', 'mysqldump.exe', 'mariadb-dump', 'mysqldump']
        : ['mariadb-dump', 'mysqldump'];
    $directories = array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH')));
    foreach ($directories as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate)) return $candidate;
        }
    }
    return null;
}

function database_migration_mariadb_native_backup(PDO $pdo, string $attemptId, ?string $sourceVersion): array
{
    $dump = database_migration_find_dump_executable();
    if ($dump === null || !function_exists('proc_open')) {
        throw new CoreMigrationException(
            'The optional native MariaDB backup adapter is unavailable.',
            'MARIADB_NATIVE_BACKUP_ADAPTER_UNAVAILABLE',
            503
        );
    }
    $directory = security_private_storage_directory('migration-backups');
    $publicId = uuid_v4();
    $name = 'corechat-pre-migration-' . gmdate('Ymd-His') . '-' . substr(str_replace('-', '', $publicId), 0, 12) . '.sql';
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    $defaults = $directory . DIRECTORY_SEPARATOR . '.dump-options-' . bin2hex(random_bytes(12)) . '.cnf';
    $escape = static fn(string $value): string => '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value) . '"';
    $options = "[client]\n"
        . 'host=' . $escape((string)(defined('CHATSPACE_DB_HOST') ? CHATSPACE_DB_HOST : '127.0.0.1')) . "\n"
        . 'port=' . (int)(defined('CHATSPACE_DB_PORT') ? CHATSPACE_DB_PORT : 3306) . "\n"
        . 'user=' . $escape((string)(defined('CHATSPACE_DB_USER') ? CHATSPACE_DB_USER : 'root')) . "\n"
        . 'password=' . $escape((string)(defined('CHATSPACE_DB_PASS') ? CHATSPACE_DB_PASS : '')) . "\n";
    if (file_put_contents($defaults, $options, LOCK_EX) === false) {
        throw new CoreMigrationException('Could not create private MariaDB backup credentials.', 'MARIADB_BACKUP_CONFIG_FAILED', 500);
    }
    @chmod($defaults, 0600);
    $stderr = '';
    try {
        $command = [
            $dump,
            '--defaults-extra-file=' . $defaults,
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--events',
            '--hex-blob',
            '--default-character-set=utf8mb4',
            '--result-file=' . $path,
            (string)(defined('CHATSPACE_DB_NAME') ? CHATSPACE_DB_NAME : 'chatspace_ce'),
        ];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new CoreMigrationException('MariaDB backup process could not start.', 'MARIADB_BACKUP_START_FAILED', 500);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], true);
        stream_set_blocking($pipes[2], true);
        $stdout = stream_get_contents($pipes[1], CORE_MIGRATION_BACKUP_MAX_STDERR_BYTES);
        $stderr = stream_get_contents($pipes[2], CORE_MIGRATION_BACKUP_MAX_STDERR_BYTES);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new CoreMigrationException(
                'MariaDB backup failed before migration: ' . trim((string)$stderr),
                'MARIADB_BACKUP_FAILED',
                500
            );
        }
        unset($stdout);
    } finally {
        if (is_file($defaults)) @unlink($defaults);
    }
    clearstatcache(true, $path);
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size < 1) throw new CoreMigrationException('MariaDB backup file is empty.', 'BACKUP_CREATION_FAILED', 500);
    $sha = hash_file('sha256', $path);
    $tail = file_get_contents($path, false, null, max(0, (int)$size - 8192), min(8192, (int)$size));
    if (!is_string($sha) || !is_string($tail) || stripos($tail, 'Dump completed') === false) {
        throw new CoreMigrationException('MariaDB backup completion verification failed.', 'BACKUP_VERIFICATION_FAILED', 500);
    }
    $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    return [
        'public_id' => $publicId,
        'attempt_public_id' => $attemptId,
        'engine' => 'mariadb',
        'storage_name' => $name,
        'byte_size' => (int)$size,
        'sha256' => strtoupper($sha),
        'source_schema_version' => $sourceVersion,
        'verification' => ['dump_completed' => true, 'table_count' => count($tables), 'tool' => basename($dump)],
    ];
}

function database_migration_mariadb_backup(PDO $pdo, string $attemptId, ?string $sourceVersion): array
{
    $before = database_migration_mariadb_inventory($pdo);
    database_migration_mariadb_assert_supported_inventory($before);
    $beforeFingerprint = database_migration_mariadb_inventory_fingerprint($before);
    $directory = security_private_storage_directory('migration-backups');
    $publicId = uuid_v4();
    $name = 'corechat-pre-migration-' . gmdate('Ymd-His') . '-' . substr(str_replace('-', '', $publicId), 0, 12) . '.corechat-mariadb-backup';
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    $partial = $path . '.partial-' . bin2hex(random_bytes(8));
    if (file_exists($path) || file_exists($partial)) {
        throw new CoreMigrationException('Migration backup destination already exists.', 'BACKUP_DESTINATION_EXISTS', 500);
    }
    $handle = fopen($partial, 'x+b');
    if (!is_resource($handle)) {
        throw new CoreMigrationException('Private MariaDB backup file could not be created.', 'BACKUP_CREATION_FAILED', 500);
    }
    @chmod($partial, 0600);
    $contentHash = hash_init('sha256');
    $schemaHash = hash_init('sha256');
    $rowCounts = [];
    $snapshotFingerprint = '';
    $committed = false;
    $priorBuffered = null;
    try {
        try {
            $priorBuffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        } catch (Throwable) {
        }
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        if (!$pdo->inTransaction()) {
            throw new CoreMigrationException(
                'MariaDB did not establish the required consistent snapshot.',
                'MARIADB_BACKUP_SNAPSHOT_FAILED',
                503
            );
        }
        $snapshot = database_migration_mariadb_inventory($pdo);
        database_migration_mariadb_assert_supported_inventory($snapshot);
        $snapshotFingerprint = database_migration_mariadb_inventory_fingerprint($snapshot);
        if (!hash_equals($beforeFingerprint, $snapshotFingerprint)) {
            throw new CoreMigrationException(
                'MariaDB schema changed before the consistent snapshot began.',
                'MARIADB_BACKUP_SCHEMA_CHANGED',
                409
            );
        }
        database_migration_backup_write_record($handle, $contentHash, [
            'record' => 'header',
            'format' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT,
            'format_version' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT_VERSION,
            'created_at' => gmdate('c'),
            'attempt_public_id' => $attemptId,
            'source_schema_version' => $sourceVersion,
            'database_identity_sha256' => $snapshot['database_identity_sha256'],
            'database_schema' => $snapshot['schema'],
            'object_counts' => $snapshot['object_counts'],
            'table_count' => count((array)$snapshot['tables']),
            'transaction' => [
                'engine' => 'InnoDB',
                'isolation' => 'REPEATABLE READ',
                'consistent_snapshot' => true,
                'read_only' => true,
            ],
        ]);
        foreach ((array)$snapshot['tables'] as $table) {
            $schemaLine = database_migration_backup_write_record($handle, $contentHash, [
                'record' => 'schema',
                'table' => $table['name'],
                'engine' => $table['table']['engine'],
                'create_sql_base64' => $table['create_sql_base64'],
                'columns' => array_map(
                    static fn(array $column): string => (string)$column['column_name'],
                    (array)$table['columns']
                ),
                'primary_key' => array_values((array)$table['primary_key']),
                'inventory' => [
                    'table' => $table['table'],
                    'columns' => $table['columns'],
                    'indexes' => $table['indexes'],
                    'constraints' => $table['constraints'],
                    'key_columns' => $table['key_columns'],
                    'referential_constraints' => $table['referential_constraints'],
                ],
            ]);
            hash_update($schemaHash, $schemaLine);
        }
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        foreach ((array)$snapshot['tables'] as $table) {
            $nameValue = (string)$table['name'];
            $columnNames = array_map(
                static fn(array $column): string => (string)$column['column_name'],
                (array)$table['columns']
            );
            $primary = array_values((array)$table['primary_key']);
            database_migration_backup_write_record($handle, $contentHash, [
                'record' => 'table_start',
                'table' => $nameValue,
                'column_count' => count($columnNames),
            ]);
            $select = 'SELECT '
                . implode(', ', array_map('database_migration_mariadb_quote_identifier', $columnNames))
                . ' FROM ' . database_migration_mariadb_quote_identifier($nameValue);
            $select .= $primary === []
                ? ' LIMIT 1'
                : ' ORDER BY ' . implode(', ', array_map('database_migration_mariadb_quote_identifier', $primary));
            $statement = $pdo->query($select);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                if ($primary === []) {
                    $statement->closeCursor();
                    throw new CoreMigrationException(
                        'The retired network reveal table acquired data during backup.',
                        'MARIADB_BACKUP_RETIRED_TABLE_NOT_EMPTY',
                        503
                    );
                }
                $values = [];
                foreach ($row as $value) $values[] = $value === null ? null : base64_encode((string)$value);
                database_migration_backup_write_record($handle, $contentHash, [
                    'record' => 'row',
                    'table' => $nameValue,
                    'values' => $values,
                ]);
                $count++;
            }
            $statement->closeCursor();
            $rowCounts[$nameValue] = $count;
            database_migration_backup_write_record($handle, $contentHash, [
                'record' => 'table_end',
                'table' => $nameValue,
                'row_count' => $count,
            ]);
        }
        if ($priorBuffered !== null) $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool)$priorBuffered);
        $pdo->commit();
        $committed = true;
        $after = database_migration_mariadb_inventory($pdo);
        database_migration_mariadb_assert_supported_inventory($after);
        if (!hash_equals($snapshotFingerprint, database_migration_mariadb_inventory_fingerprint($after))) {
            throw new CoreMigrationException(
                'MariaDB schema changed while the logical backup was streaming.',
                'MARIADB_BACKUP_SCHEMA_CHANGED',
                409
            );
        }
        $contentSha = strtoupper(hash_final(hash_copy($contentHash)));
        $schemaSha = strtoupper(hash_final(hash_copy($schemaHash)));
        $trailer = database_migrations_canonical_json([
            'record' => 'trailer',
            'complete' => true,
            'content_sha256' => $contentSha,
            'schema_inventory_sha256' => $snapshotFingerprint,
            'schema_records_sha256' => $schemaSha,
            'table_count' => count($rowCounts),
            'row_counts' => $rowCounts,
        ]) . "\n";
        $offset = 0;
        while ($offset < strlen($trailer)) {
            $written = fwrite($handle, substr($trailer, $offset));
            if ($written === false || $written === 0) {
                throw new CoreMigrationException('MariaDB backup trailer write failed.', 'MARIADB_BACKUP_WRITE_FAILED', 500);
            }
            $offset += $written;
        }
        if (!fflush($handle)) {
            throw new CoreMigrationException('MariaDB backup stream could not be flushed.', 'MARIADB_BACKUP_FLUSH_FAILED', 500);
        }
        if (function_exists('fsync') && !fsync($handle)) {
            throw new CoreMigrationException('MariaDB backup stream could not be synchronized.', 'MARIADB_BACKUP_FLUSH_FAILED', 500);
        }
        fclose($handle);
        $handle = null;
        if (!rename($partial, $path)) {
            throw new CoreMigrationException('MariaDB backup could not be finalized atomically.', 'MARIADB_BACKUP_FINALIZE_FAILED', 500);
        }
        @chmod($path, 0600);
        clearstatcache(true, $path);
        $size = filesize($path);
        $sha = hash_file('sha256', $path);
        if ($size === false || $size < 1 || !is_string($sha)) {
            throw new CoreMigrationException('MariaDB backup identity could not be recorded.', 'BACKUP_CHECKSUM_FAILED', 500);
        }
        $verified = database_migration_verify_mariadb_logical_backup_file($path);
        if (!hash_equals($snapshotFingerprint, (string)$verified['schema_inventory_sha256'])
            || $rowCounts != $verified['row_counts']) {
            throw new CoreMigrationException('MariaDB logical backup verification did not reproduce its inventory.', 'BACKUP_VERIFICATION_FAILED', 500);
        }
        return [
            'public_id' => $publicId,
            'attempt_public_id' => $attemptId,
            'engine' => 'mariadb',
            'storage_name' => $name,
            'byte_size' => (int)$size,
            'sha256' => strtoupper($sha),
            'source_schema_version' => $sourceVersion,
            'verification' => [
                'format' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT,
                'format_version' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT_VERSION,
                'logical_completed' => true,
                'transaction_consistent' => true,
                'schema_inventory_sha256' => $snapshotFingerprint,
                'schema_records_sha256' => $verified['schema_records_sha256'],
                'content_sha256' => $verified['content_sha256'],
                'table_count' => count($rowCounts),
                'table_list' => array_keys($rowCounts),
                'row_counts' => $rowCounts,
                'object_counts' => $snapshot['object_counts'],
            ],
        ];
    } catch (Throwable $error) {
        if (!$committed && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
            }
        }
        if ($priorBuffered !== null) {
            try {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool)$priorBuffered);
            } catch (Throwable) {
            }
        }
        if (is_resource($handle)) fclose($handle);
        if (is_file($partial)) @unlink($partial);
        if (is_file($path)) @unlink($path);
        throw $error;
    }
}

function database_migration_verify_mariadb_logical_backup_file(string $path): array
{
    $handle = fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new CoreMigrationException('MariaDB logical backup is not readable.', 'BACKUP_VERIFICATION_FAILED', 500);
    }
    $contentHash = hash_init('sha256');
    $schemaHash = hash_init('sha256');
    $header = null;
    $schemas = [];
    $schemaOrder = [];
    $rowCounts = [];
    $currentTable = null;
    $currentRows = 0;
    $nextTable = 0;
    $trailer = null;
    $recordNumber = 0;
    try {
        while (($line = fgets($handle, CORE_MIGRATION_MARIADB_BACKUP_MAX_RECORD_BYTES + 1)) !== false) {
            $recordNumber++;
            if ($line === '' || !str_ends_with($line, "\n")) {
                throw new CoreMigrationException(
                    'MariaDB logical backup contains an incomplete or oversized record.',
                    'BACKUP_VERIFICATION_FAILED',
                    500
                );
            }
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new CoreMigrationException(
                    'MariaDB logical backup record is not valid JSON.',
                    'BACKUP_VERIFICATION_FAILED',
                    500,
                    $error
                );
            }
            if (!is_array($record) || !is_string($record['record'] ?? null)) {
                throw new CoreMigrationException('MariaDB logical backup record identity is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
            }
            $type = (string)$record['record'];
            if ($type === 'trailer') {
                if ($trailer !== null || $currentTable !== null) {
                    throw new CoreMigrationException('MariaDB logical backup trailer is out of order.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $trailer = $record;
                continue;
            }
            if ($trailer !== null) {
                throw new CoreMigrationException('MariaDB logical backup contains data after its trailer.', 'BACKUP_VERIFICATION_FAILED', 500);
            }
            hash_update($contentHash, $line);
            if ($type === 'header') {
                if ($recordNumber !== 1 || $header !== null
                    || ($record['format'] ?? '') !== CORE_MIGRATION_MARIADB_BACKUP_FORMAT
                    || (int)($record['format_version'] ?? 0) !== CORE_MIGRATION_MARIADB_BACKUP_FORMAT_VERSION
                    || empty($record['transaction']['consistent_snapshot'])) {
                    throw new CoreMigrationException('MariaDB logical backup header is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $header = $record;
                continue;
            }
            if ($header === null) {
                throw new CoreMigrationException('MariaDB logical backup has no valid header.', 'BACKUP_VERIFICATION_FAILED', 500);
            }
            if ($type === 'schema') {
                if ($currentTable !== null || $nextTable !== 0) {
                    throw new CoreMigrationException('MariaDB logical backup schema records are out of order.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $table = (string)($record['table'] ?? '');
                $columns = $record['columns'] ?? null;
                $primary = $record['primary_key'] ?? null;
                $create = $record['create_sql_base64'] ?? null;
                $retiredTombstone = $columns === ['retired_at'] && $primary === []
                    && database_migration_mariadb_is_retired_tombstone(array_merge(
                        (array)($record['inventory'] ?? []),
                        ['name' => $table, 'primary_key' => []]
                    ));
                if ($table === '' || isset($schemas[$table]) || !is_array($columns) || $columns === []
                    || !is_array($primary) || ($primary === [] && !$retiredTombstone) || !is_string($create)
                    || base64_decode($create, true) === false) {
                    throw new CoreMigrationException('MariaDB logical backup schema record is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $schemas[$table] = [
                    'columns' => array_values(array_map('strval', $columns)),
                    'primary_key' => array_values(array_map('strval', $primary)),
                    'retired_tombstone' => $retiredTombstone,
                ];
                $schemaOrder[] = $table;
                hash_update($schemaHash, $line);
                continue;
            }
            if ($type === 'table_start') {
                $table = (string)($record['table'] ?? '');
                if ($currentTable !== null || !isset($schemaOrder[$nextTable])
                    || !hash_equals($schemaOrder[$nextTable], $table)
                    || (int)($record['column_count'] ?? -1) !== count($schemas[$table]['columns'])) {
                    throw new CoreMigrationException('MariaDB logical backup table stream is out of order.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $currentTable = $table;
                $currentRows = 0;
                continue;
            }
            if ($type === 'row') {
                $table = (string)($record['table'] ?? '');
                $values = $record['values'] ?? null;
                if (!empty($schemas[$table]['retired_tombstone'])) {
                    throw new CoreMigrationException(
                        'MariaDB logical backup contains data for a retired network reveal table.',
                        'BACKUP_VERIFICATION_FAILED',
                        500
                    );
                }
                if ($currentTable === null || !hash_equals($currentTable, $table)
                    || !is_array($values) || count($values) !== count($schemas[$table]['columns'])) {
                    throw new CoreMigrationException('MariaDB logical backup row framing is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                foreach ($values as $value) {
                    if ($value !== null && (!is_string($value) || base64_decode($value, true) === false)) {
                        throw new CoreMigrationException('MariaDB logical backup row encoding is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
                    }
                }
                $currentRows++;
                continue;
            }
            if ($type === 'table_end') {
                $table = (string)($record['table'] ?? '');
                if ($currentTable === null || !hash_equals($currentTable, $table)
                    || (int)($record['row_count'] ?? -1) !== $currentRows) {
                    throw new CoreMigrationException('MariaDB logical backup table count is invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
                }
                $rowCounts[$table] = $currentRows;
                $currentTable = null;
                $currentRows = 0;
                $nextTable++;
                continue;
            }
            throw new CoreMigrationException('MariaDB logical backup record type is unsupported.', 'BACKUP_VERIFICATION_FAILED', 500);
        }
    } finally {
        fclose($handle);
    }
    $completionDefects = [];
    if ($header === null) $completionDefects[] = 'header';
    if ($trailer === null) $completionDefects[] = 'trailer';
    if ($currentTable !== null) $completionDefects[] = 'open-table';
    if ($schemaOrder === []) $completionDefects[] = 'schema';
    if ($nextTable !== count($schemaOrder)) $completionDefects[] = 'table-stream';
    if (empty($trailer['complete'])) $completionDefects[] = 'complete-marker';
    if ((int)($header['table_count'] ?? -1) !== count($schemaOrder)) $completionDefects[] = 'header-table-count';
    if ((int)($trailer['table_count'] ?? -1) !== count($schemaOrder)) $completionDefects[] = 'trailer-table-count';
    if (!is_array($trailer['row_counts'] ?? null)) $completionDefects[] = 'row-count-map';
    elseif ($rowCounts != $trailer['row_counts']) $completionDefects[] = 'row-count-values';
    if ($completionDefects !== []) {
        throw new CoreMigrationException(
            'MariaDB logical backup is incomplete: ' . implode(', ', $completionDefects) . '.',
            'BACKUP_VERIFICATION_FAILED',
            500
        );
    }
    $contentSha = strtoupper(hash_final(hash_copy($contentHash)));
    $schemaSha = strtoupper(hash_final(hash_copy($schemaHash)));
    if (!hash_equals($contentSha, strtoupper((string)($trailer['content_sha256'] ?? '')))
        || !hash_equals($schemaSha, strtoupper((string)($trailer['schema_records_sha256'] ?? '')))
        || !preg_match('/^[A-F0-9]{64}$/', strtoupper((string)($trailer['schema_inventory_sha256'] ?? '')))) {
        throw new CoreMigrationException('MariaDB logical backup checksums are invalid.', 'BACKUP_VERIFICATION_FAILED', 500);
    }
    return [
        'format' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT,
        'format_version' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT_VERSION,
        'table_count' => count($schemaOrder),
        'table_list' => $schemaOrder,
        'row_counts' => $rowCounts,
        'content_sha256' => $contentSha,
        'schema_records_sha256' => $schemaSha,
        'schema_inventory_sha256' => strtoupper((string)$trailer['schema_inventory_sha256']),
        'object_counts' => (array)($header['object_counts'] ?? []),
        'transaction_consistent' => true,
    ];
}

function database_migration_mariadb_verify_foreign_keys(PDO $pdo, array $inventory): void
{
    foreach ((array)($inventory['tables'] ?? []) as $table) {
        $groups = [];
        foreach ((array)($table['key_columns'] ?? []) as $column) {
            if (($column['referenced_table_name'] ?? null) === null) continue;
            $groups[(string)$column['constraint_name']][] = $column;
        }
        foreach ($groups as $constraint => $columns) {
            usort(
                $columns,
                static fn(array $a, array $b): int => (int)$a['ordinal_position'] <=> (int)$b['ordinal_position']
            );
            $childTable = (string)$table['name'];
            $parentTable = (string)$columns[0]['referenced_table_name'];
            $joins = [];
            $nonNull = [];
            foreach ($columns as $column) {
                $child = database_migration_mariadb_quote_identifier((string)$column['column_name']);
                $parent = database_migration_mariadb_quote_identifier((string)$column['referenced_column_name']);
                $joins[] = 'c.' . $child . ' = p.' . $parent;
                $nonNull[] = 'c.' . $child . ' IS NOT NULL';
            }
            $firstParent = database_migration_mariadb_quote_identifier((string)$columns[0]['referenced_column_name']);
            $sql = 'SELECT COUNT(*) FROM ' . database_migration_mariadb_quote_identifier($childTable) . ' c'
                . ' LEFT JOIN ' . database_migration_mariadb_quote_identifier($parentTable) . ' p ON ' . implode(' AND ', $joins)
                . ' WHERE ' . implode(' AND ', $nonNull) . ' AND p.' . $firstParent . ' IS NULL';
            if ((int)$pdo->query($sql)->fetchColumn() !== 0) {
                throw new CoreMigrationException(
                    'Restored MariaDB foreign-key verification failed: ' . $constraint . '.',
                    'MARIADB_BACKUP_RESTORE_FOREIGN_KEY_FAILED',
                    500
                );
            }
        }
    }
}

function database_migration_restore_mariadb_logical_backup(
    PDO $pdo,
    string $path,
    string $expectedSha256,
    string $targetDatabase
): array {
    if (db_driver($pdo) !== 'mysql') {
        throw new CoreMigrationException('MariaDB restore certification requires MariaDB.', 'MARIADB_BACKUP_RESTORE_ENGINE_REQUIRED', 500);
    }
    if (!preg_match('/^(?=.{1,64}$)(?=[a-z0-9_]*(?:test|verification|ci))[a-z0-9_]+_restore_[a-f0-9]{8,24}$/', $targetDatabase)) {
        throw new CoreMigrationException(
            'MariaDB restore target is not an isolated disposable test database.',
            'MARIADB_BACKUP_RESTORE_TARGET_INVALID',
            500
        );
    }
    $actualSha = hash_file('sha256', $path);
    if (!is_string($actualSha) || !hash_equals(strtoupper($expectedSha256), strtoupper($actualSha))) {
        throw new CoreMigrationException('MariaDB restore source checksum does not match.', 'MARIADB_BACKUP_RESTORE_CHECKSUM_FAILED', 500);
    }
    $verified = database_migration_verify_mariadb_logical_backup_file($path);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $exists->execute([$targetDatabase]);
    $alreadyExists = (int)$exists->fetchColumn() !== 0;
    $exists->closeCursor();
    if ($alreadyExists) {
        throw new CoreMigrationException('MariaDB restore target already exists.', 'MARIADB_BACKUP_RESTORE_TARGET_EXISTS', 409);
    }
    $handle = fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new CoreMigrationException('MariaDB restore source is not readable.', 'MARIADB_BACKUP_RESTORE_READ_FAILED', 500);
    }
    $created = false;
    $dataTransaction = false;
    $schemas = [];
    $sourceTables = [];
    $currentTable = null;
    $insert = null;
    $restoredCounts = [];
    try {
        $headerLine = fgets($handle, CORE_MIGRATION_MARIADB_BACKUP_MAX_RECORD_BYTES + 1);
        $header = is_string($headerLine) ? json_decode($headerLine, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($header) || ($header['record'] ?? '') !== 'header') {
            throw new CoreMigrationException('MariaDB restore source header is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
        }
        $characterSet = (string)($header['database_schema']['default_character_set_name'] ?? '');
        $collation = (string)($header['database_schema']['default_collation_name'] ?? '');
        if (!preg_match('/^[a-z0-9_]+$/i', $characterSet) || !preg_match('/^[a-z0-9_]+$/i', $collation)) {
            throw new CoreMigrationException('MariaDB restore source collation is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
        }
        $pdo->exec(
            'CREATE DATABASE ' . database_migration_mariadb_quote_identifier($targetDatabase)
            . ' CHARACTER SET ' . $characterSet . ' COLLATE ' . $collation
        );
        $created = true;
        $pdo->exec('USE ' . database_migration_mariadb_quote_identifier($targetDatabase));
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        while (($line = fgets($handle, CORE_MIGRATION_MARIADB_BACKUP_MAX_RECORD_BYTES + 1)) !== false) {
            if ($line === '' || !str_ends_with($line, "\n")) {
                throw new CoreMigrationException('MariaDB restore source record is incomplete.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
            }
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($record) || !is_string($record['record'] ?? null)) {
                throw new CoreMigrationException('MariaDB restore source record is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
            }
            $type = (string)$record['record'];
            if ($type === 'schema') {
                if ($dataTransaction) {
                    throw new CoreMigrationException('MariaDB restore schema record is out of order.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
                }
                $table = (string)($record['table'] ?? '');
                $columns = array_values(array_map('strval', (array)($record['columns'] ?? [])));
                $ddl = base64_decode((string)($record['create_sql_base64'] ?? ''), true);
                $prefix = 'CREATE TABLE ' . database_migration_mariadb_quote_identifier($table);
                if ($table === '' || $columns === [] || !is_string($ddl) || !str_starts_with($ddl, $prefix)) {
                    throw new CoreMigrationException('MariaDB restore table DDL is invalid.', 'MARIADB_BACKUP_RESTORE_DDL_FAILED', 500);
                }
                $pdo->exec($ddl);
                $schemas[$table] = $columns;
                $recordInventory = (array)($record['inventory'] ?? []);
                $sourceTables[$table] = [
                    'name' => $table,
                    'table' => (array)($recordInventory['table'] ?? []),
                    'columns' => (array)($recordInventory['columns'] ?? []),
                    'indexes' => (array)($recordInventory['indexes'] ?? []),
                    'constraints' => (array)($recordInventory['constraints'] ?? []),
                    'key_columns' => (array)($recordInventory['key_columns'] ?? []),
                    'referential_constraints' => (array)($recordInventory['referential_constraints'] ?? []),
                    'primary_key' => array_values(array_map('strval', (array)($record['primary_key'] ?? []))),
                    'create_sql_base64' => (string)$record['create_sql_base64'],
                ];
                continue;
            }
            if ($type === 'table_start') {
                $table = (string)($record['table'] ?? '');
                if ($currentTable !== null || !isset($schemas[$table])) {
                    throw new CoreMigrationException('MariaDB restore table stream is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
                }
                if (!$dataTransaction) {
                    $pdo->beginTransaction();
                    $dataTransaction = true;
                }
                $columns = $schemas[$table];
                $insert = $pdo->prepare(
                    'INSERT INTO ' . database_migration_mariadb_quote_identifier($table)
                    . ' (' . implode(', ', array_map('database_migration_mariadb_quote_identifier', $columns)) . ')'
                    . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
                );
                $currentTable = $table;
                $restoredCounts[$table] = 0;
                continue;
            }
            if ($type === 'row') {
                $table = (string)($record['table'] ?? '');
                $values = (array)($record['values'] ?? []);
                if (isset($sourceTables[$table])
                    && database_migration_mariadb_is_retired_tombstone($sourceTables[$table])) {
                    throw new CoreMigrationException(
                        'MariaDB restore refuses data for a retired network reveal table.',
                        'MARIADB_BACKUP_RESTORE_RETIRED_TABLE_NOT_EMPTY',
                        500
                    );
                }
                if ($currentTable === null || !hash_equals($currentTable, $table)
                    || !$insert instanceof PDOStatement || count($values) !== count($schemas[$table])) {
                    throw new CoreMigrationException('MariaDB restore row framing is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
                }
                foreach ($values as $index => $value) {
                    if ($value === null) {
                        $insert->bindValue($index + 1, null, PDO::PARAM_NULL);
                    } else {
                        $decoded = is_string($value) ? base64_decode($value, true) : false;
                        if (!is_string($decoded)) {
                            throw new CoreMigrationException('MariaDB restore row encoding is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
                        }
                        $insert->bindValue($index + 1, $decoded, PDO::PARAM_LOB);
                    }
                }
                $insert->execute();
                $restoredCounts[$table]++;
                continue;
            }
            if ($type === 'table_end') {
                $table = (string)($record['table'] ?? '');
                if ($currentTable === null || !hash_equals($currentTable, $table)
                    || (int)($record['row_count'] ?? -1) !== $restoredCounts[$table]) {
                    throw new CoreMigrationException('MariaDB restore table count is invalid.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
                }
                $insert = null;
                $currentTable = null;
                continue;
            }
            if ($type === 'trailer') break;
            throw new CoreMigrationException('MariaDB restore record type is unsupported.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
        }
        if ($currentTable !== null || $restoredCounts != $verified['row_counts']) {
            throw new CoreMigrationException('MariaDB restore stream is incomplete.', 'MARIADB_BACKUP_RESTORE_FORMAT_FAILED', 500);
        }
        if ($dataTransaction) {
            $pdo->commit();
            $dataTransaction = false;
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        $restoredInventory = database_migration_mariadb_inventory($pdo);
        database_migration_mariadb_assert_supported_inventory($restoredInventory);
        if (!hash_equals(
            (string)$verified['schema_inventory_sha256'],
            database_migration_mariadb_inventory_fingerprint($restoredInventory)
        )) {
            $differences = [];
            if ((array)($header['database_schema'] ?? []) != (array)($restoredInventory['schema'] ?? [])) {
                $differences[] = 'database-schema';
            }
            if ((array)($header['object_counts'] ?? []) != (array)($restoredInventory['object_counts'] ?? [])) {
                $differences[] = 'database-objects';
            }
            $restoredTables = [];
            foreach ((array)$restoredInventory['tables'] as $table) $restoredTables[(string)$table['name']] = $table;
            foreach ($sourceTables as $tableName => $sourceTable) {
                if (!isset($restoredTables[$tableName])) {
                    $differences[] = $tableName . '[missing]';
                    continue;
                }
                $components = [];
                foreach ([
                    'table', 'columns', 'indexes', 'constraints', 'key_columns',
                    'referential_constraints', 'primary_key', 'create_sql_base64',
                ] as $component) {
                    if (($sourceTable[$component] ?? null) != ($restoredTables[$tableName][$component] ?? null)) {
                        $components[] = $component;
                    }
                }
                if ($components !== []) $differences[] = $tableName . '[' . implode('+', $components) . ']';
                if (count($differences) >= 12) break;
            }
            throw new CoreMigrationException(
                'MariaDB restored schema inventory differs from the backup: ' . implode(', ', $differences) . '.',
                'MARIADB_BACKUP_RESTORE_SCHEMA_FAILED',
                500
            );
        }
        foreach ($verified['row_counts'] as $table => $expectedCount) {
            $actualCount = (int)$pdo->query(
                'SELECT COUNT(*) FROM ' . database_migration_mariadb_quote_identifier((string)$table)
            )->fetchColumn();
            if ($actualCount !== (int)$expectedCount) {
                throw new CoreMigrationException(
                    'MariaDB restored row count differs for table: ' . $table . '.',
                    'MARIADB_BACKUP_RESTORE_ROW_COUNT_FAILED',
                    500
                );
            }
            $check = $pdo->query('CHECK TABLE ' . database_migration_mariadb_quote_identifier((string)$table))->fetchAll(PDO::FETCH_ASSOC);
            foreach ($check as $result) {
                if (($result['Msg_type'] ?? '') === 'error' || ($result['Msg_type'] ?? '') === 'warning') {
                    throw new CoreMigrationException(
                        'MariaDB restored table check failed: ' . $table . '.',
                        'MARIADB_BACKUP_RESTORE_TABLE_CHECK_FAILED',
                        500
                    );
                }
            }
        }
        database_migration_mariadb_verify_foreign_keys($pdo, $restoredInventory);
        return [
            'database' => $targetDatabase,
            'schema_inventory_sha256' => $verified['schema_inventory_sha256'],
            'table_count' => $verified['table_count'],
            'row_counts' => $verified['row_counts'],
            'foreign_keys_valid' => true,
            'table_checks_valid' => true,
        ];
    } catch (Throwable $error) {
        if ($dataTransaction && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
            }
        }
        if ($created) {
            try {
                $pdo->exec('USE information_schema');
                $pdo->exec('DROP DATABASE ' . database_migration_mariadb_quote_identifier($targetDatabase));
            } catch (Throwable) {
            }
        }
        throw $error;
    } finally {
        fclose($handle);
    }
}

function database_migration_create_backup(PDO $pdo, string $attemptId, ?string $sourceVersion): array
{
    return db_driver($pdo) === 'mysql'
        ? database_migration_mariadb_backup($pdo, $attemptId, $sourceVersion)
        : database_migration_sqlite_backup($pdo, $attemptId, $sourceVersion);
}

function database_migration_backup_recovery_metadata(array $backup): array
{
    if (($backup['verification']['format'] ?? '') !== CORE_MIGRATION_MARIADB_BACKUP_FORMAT) {
        return $backup;
    }
    return [
        'public_id' => $backup['public_id'],
        'attempt_public_id' => $backup['attempt_public_id'],
        'engine' => $backup['engine'],
        'storage_name' => $backup['storage_name'],
        'byte_size' => $backup['byte_size'],
        'sha256' => $backup['sha256'],
        'verification' => [
            'format' => CORE_MIGRATION_MARIADB_BACKUP_FORMAT,
            'schema_inventory_sha256' => $backup['verification']['schema_inventory_sha256'],
        ],
    ];
}

function database_migration_verify_existing_backup(PDO $pdo, array $backup): array
{
    $required = ['public_id', 'attempt_public_id', 'engine', 'storage_name', 'byte_size', 'sha256', 'verification'];
    foreach ($required as $key) {
        if (!array_key_exists($key, $backup)) {
            throw new CoreMigrationException('Interrupted migration backup metadata is incomplete.', 'RECOVERY_BACKUP_METADATA_INCOMPLETE', 409);
        }
    }
    $name = (string)$backup['storage_name'];
    if ($name === '' || basename($name) !== $name) {
        throw new CoreMigrationException('Interrupted migration backup identity is invalid.', 'RECOVERY_BACKUP_IDENTITY_INVALID', 409);
    }
    $directory = security_private_storage_directory('migration-backups');
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    clearstatcache(true, $path);
    $size = is_file($path) ? filesize($path) : false;
    $sha = $size === false ? false : hash_file('sha256', $path);
    if ($size === false
        || (int)$size !== (int)$backup['byte_size']
        || !is_string($sha)
        || !hash_equals(strtoupper((string)$backup['sha256']), strtoupper($sha))) {
        throw new CoreMigrationException('Interrupted migration backup no longer matches its verified identity.', 'RECOVERY_BACKUP_MISMATCH', 409);
    }
    if (($backup['engine'] ?? '') === 'sqlite') {
        $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $check->exec('PRAGMA query_only = ON');
        $integrity = (string)$check->query('PRAGMA integrity_check')->fetchColumn();
        $schemaInventory = $check->query(
            "SELECT type, name, tbl_name, sql
               FROM sqlite_master
              WHERE name NOT LIKE 'sqlite_%'
              ORDER BY type, name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $tables = [];
        $rowCounts = [];
        foreach ($schemaInventory as $object) {
            if (($object['type'] ?? '') !== 'table') continue;
            $table = (string)$object['name'];
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            $tables[] = $table;
            $rowCounts[$table] = (int)$check->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
        }
        sort($tables, SORT_STRING);
        ksort($rowCounts, SORT_STRING);
        $foreignKeyDefects = $check->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        $check = null;
        $schemaSha256 = strtoupper(hash(
            'sha256',
            database_migrations_canonical_json($schemaInventory) . "\n"
        ));
        $expectedVerification = (array)$backup['verification'];
        if ($integrity !== 'ok'
            || $foreignKeyDefects !== []
            || (isset($expectedVerification['schema_inventory_sha256'])
                && !hash_equals((string)$expectedVerification['schema_inventory_sha256'], $schemaSha256))
            || (isset($expectedVerification['table_list'])
                && (array)$expectedVerification['table_list'] !== $tables)
            || (isset($expectedVerification['row_counts'])
                && (array)$expectedVerification['row_counts'] != $rowCounts)) {
            throw new CoreMigrationException('Interrupted SQLite backup failed integrity verification.', 'RECOVERY_BACKUP_INTEGRITY_FAILED', 409);
        }
        $backup['verification'] = array_merge($expectedVerification, [
            'format' => 'sqlite-vacuum-into',
            'integrity_check' => $integrity,
            'foreign_key_check' => 'ok',
            'schema_inventory_sha256' => $schemaSha256,
            'table_count' => count($tables),
            'table_list' => $tables,
            'row_counts' => $rowCounts,
            'readable' => true,
        ]);
    } elseif (($backup['verification']['format'] ?? '') === CORE_MIGRATION_MARIADB_BACKUP_FORMAT) {
        $verified = database_migration_verify_mariadb_logical_backup_file($path);
        $expectedRowCounts = $backup['verification']['row_counts'] ?? null;
        if (!hash_equals(
            strtoupper((string)($backup['verification']['schema_inventory_sha256'] ?? '')),
            (string)$verified['schema_inventory_sha256']
        ) || (is_array($expectedRowCounts) && $expectedRowCounts != $verified['row_counts'])) {
            throw new CoreMigrationException(
                'Interrupted MariaDB logical backup failed inventory verification.',
                'RECOVERY_BACKUP_INTEGRITY_FAILED',
                409
            );
        }
        $backup['verification'] = array_merge($verified, [
            'logical_completed' => true,
            'transaction_consistent' => true,
        ]);
    } else {
        $tail = file_get_contents($path, false, null, max(0, (int)$size - 8192), min(8192, (int)$size));
        if (!is_string($tail) || stripos($tail, 'Dump completed') === false) {
            throw new CoreMigrationException('Interrupted MariaDB backup failed completion verification.', 'RECOVERY_BACKUP_INTEGRITY_FAILED', 409);
        }
    }
    return $backup;
}

function database_migration_record_backup(PDO $pdo, array $backup): void
{
    $stmt = $pdo->prepare('SELECT sha256, byte_size FROM core_migration_backups WHERE public_id = ? LIMIT 1');
    $stmt->execute([$backup['public_id']]);
    $existing = $stmt->fetch();
    if ($existing) {
        if (!hash_equals((string)$existing['sha256'], (string)$backup['sha256'])
            || (int)$existing['byte_size'] !== (int)$backup['byte_size']) {
            throw new CoreMigrationException('Recorded migration backup identity changed.', 'BACKUP_LEDGER_MISMATCH', 409);
        }
        return;
    }
    $pdo->prepare(
        'INSERT INTO core_migration_backups (public_id, attempt_public_id, engine, storage_name, byte_size, sha256, source_schema_version, verification_json) VALUES (?,?,?,?,?,?,?,?)'
    )->execute([
        $backup['public_id'], $backup['attempt_public_id'], $backup['engine'], $backup['storage_name'],
        $backup['byte_size'], $backup['sha256'], $backup['source_schema_version'],
        database_migrations_canonical_json($backup['verification']),
    ]);
}

function database_migration_record_ledger(PDO $pdo, array $migration, string $attemptId, ?int $actorUserId, string $result): void
{
    $stmt = $pdo->prepare('SELECT checksum FROM core_migration_ledger WHERE migration_id = ? LIMIT 1');
    $stmt->execute([$migration['id']]);
    $existing = $stmt->fetchColumn();
    if ($existing !== false) {
        if (!database_migration_checksum_is_accepted($migration, (string)$existing)) {
            throw new CoreMigrationException('Completed migration checksum changed: ' . $migration['id'] . '.', 'MIGRATION_CHECKSUM_MISMATCH', 409);
        }
        return;
    }
    $pdo->prepare(
        'INSERT INTO core_migration_ledger (migration_id, title, owner_namespace, checksum, result, attempt_public_id, applied_by_user_id) VALUES (?,?,?,?,?,?,?)'
    )->execute([
        $migration['id'], $migration['title'], $migration['owner'], $migration['checksum'],
        $result, $attemptId, $actorUserId,
    ]);
}

function database_migration_apply_one(PDO $pdo, array $migration, string $attemptId, ?int $actorUserId): string
{
    if (database_migration_validator_passes($pdo, $migration)) {
        database_migration_record_ledger($pdo, $migration, $attemptId, $actorUserId, 'adopted');
        return 'adopted';
    }
    $transaction = db_driver($pdo) === 'sqlite'
        ? database_transaction_begin($pdo, true)
        : null;
    try {
        $operation = $migration['up'];
        $operation($pdo);
        if (!database_migration_validator_passes($pdo, $migration)) {
            throw new CoreMigrationException('Migration validation failed: ' . $migration['id'] . '.', 'MIGRATION_VALIDATION_FAILED', 500);
        }
        database_migration_record_ledger($pdo, $migration, $attemptId, $actorUserId, 'applied');
        if (is_array($transaction)) database_transaction_commit($pdo, $transaction);
        return 'applied';
    } catch (Throwable $error) {
        if (is_array($transaction)) database_transaction_rollback($pdo, $transaction);
        throw $error;
    }
}

function database_migration_create_attempt_row(PDO $pdo, array $state, array $variant, ?int $actorUserId, ?array $backup): void
{
    $pdo->prepare(
        'INSERT INTO core_migration_attempts (public_id, owner_token, actor_user_id, engine, source_variant, source_schema_version, target_schema_version, status, phase, current_migration_id, backup_public_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $state['attempt_public_id'], (string)$state['owner_token_hash'], $actorUserId,
        db_driver($pdo) === 'mysql' ? 'mariadb' : 'sqlite',
        $variant['id'], database_migration_read_setting($pdo, 'schema_version'), CHATSPACE_SCHEMA_VERSION,
        'active', $state['phase'], null, $backup['public_id'] ?? null,
    ]);
}

function database_migration_finish_attempt(PDO $pdo, string $attemptId, string $status, string $phase, ?CoreMigrationException $failure = null): void
{
    if (!database_migration_table_exists($pdo, 'core_migration_attempts')) return;
    $pdo->prepare(
        'UPDATE core_migration_attempts SET status = ?, phase = ?, current_migration_id = NULL, error_code = ?, error_message = ?, updated_at = CURRENT_TIMESTAMP, completed_at = CURRENT_TIMESTAMP WHERE public_id = ?'
    )->execute([
        $status, $phase, $failure?->errorCode, $failure?->getMessage(), $attemptId,
    ]);
}

function database_migration_installation_owner_candidates(PDO $pdo): array
{
    if (!database_migration_table_exists($pdo, 'users')
        || !database_migration_has_columns($pdo, 'users', ['id', 'role'])) {
        return [];
    }
    $optional = [];
    foreach (['username', 'display_name', 'email'] as $column) {
        if (database_migration_has_columns($pdo, 'users', [$column])) $optional[] = $column;
    }
    $projection = array_merge(['id'], $optional);
    $rows = $pdo->query(
        'SELECT ' . implode(',', $projection) . " FROM users WHERE role = 'admin' ORDER BY id"
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static function (array $row) use ($optional): array {
        $candidate = ['user_id' => (int)$row['id']];
        foreach ($optional as $column) $candidate[$column] = trim((string)($row[$column] ?? ''));
        return $candidate;
    }, $rows);
}

function database_migration_validate_installation_owner_selection(PDO $pdo, int $userId): int
{
    foreach (database_migration_installation_owner_candidates($pdo) as $candidate) {
        if ((int)$candidate['user_id'] === $userId) return $userId;
    }
    throw new CoreMigrationException(
        'The selected Installation Owner must be an existing Administrator.',
        'INSTALLATION_OWNER_SELECTION_INVALID',
        409
    );
}

function database_migrations_run(
    PDO $pdo,
    ?int $actorUserId,
    bool $cleanInstall = false,
    ?string $requestPublicId = null,
    ?array $preparedBackup = null,
    array $upgradeContext = []
): array
{
    if ($requestPublicId !== null && !preg_match('/^[a-f0-9-]{36}$/i', $requestPublicId)) {
        throw new CoreMigrationException(
            'The database-update request identity is invalid.',
            'MIGRATION_REQUEST_ID_INVALID',
            400
        );
    }
    $preflight = database_migrations_release_preflight();
    if (!$preflight['ok']) {
        throw new CoreMigrationException('Migration release is incomplete: ' . implode(' ', $preflight['defects']), 'MIGRATION_RELEASE_INCOMPLETE', 503);
    }
    $variant = database_migration_variant($pdo);
    if (!$variant['recognized']) {
        throw new CoreMigrationException('The database schema is unknown or partially upgraded. No mutation was attempted.', 'MIGRATION_SCHEMA_UNRECOGNIZED', 409);
    }
    $legacyIdentityPlan = member_profiles_preflight_legacy_identity_source(
        $pdo,
        $variant
    );
    if ($cleanInstall && $variant['id'] !== 'empty') {
        $userCount = database_migration_table_exists($pdo, 'users') ? (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() : 0;
        if ($userCount > 0) throw new CoreMigrationException('Clean installation cannot replace an existing database.', 'CLEAN_INSTALL_DATABASE_NOT_EMPTY', 409);
    }
    if ($cleanInstall && in_array($variant['id'], ['empty', 'bundled-seed'], true)) {
        database_migration_apply_published_baseline($pdo);
        $variant = database_migration_variant($pdo);
        if (!$variant['recognized']) throw new CoreMigrationException('Clean baseline validation failed.', 'CLEAN_BASELINE_INVALID', 500);
    }
    $installationOwnerUserId = null;
    if (array_key_exists('installation_owner_user_id', $upgradeContext)) {
        if ($cleanInstall) {
            throw new CoreMigrationException(
                'Installation Owner upgrade selection is not valid for a clean installation.',
                'INSTALLATION_OWNER_SELECTION_CONTEXT_INVALID',
                400
            );
        }
        $installationOwnerUserId = database_migration_validate_installation_owner_selection(
            $pdo,
            (int)$upgradeContext['installation_owner_user_id']
        );
    }
    $status = database_migration_status($pdo);
    $priorState = is_array($status['migration_state'] ?? null) ? $status['migration_state'] : [];
    if ($requestPublicId !== null && database_migration_table_exists($pdo, 'core_migration_attempts')) {
        $request = $pdo->prepare(
            'SELECT public_id, status, phase, backup_public_id
             FROM core_migration_attempts
             WHERE public_id = ?
             LIMIT 1'
        );
        $request->execute([$requestPublicId]);
        $existingRequest = $request->fetch();
        if (is_array($existingRequest)) {
            if (($existingRequest['status'] ?? '') === 'completed' && $status['current']) {
                return [
                    'ok' => true,
                    'no_op' => true,
                    'idempotent_replay' => true,
                    'attempt_public_id' => (string)$existingRequest['public_id'],
                    'backup_public_id' => $existingRequest['backup_public_id'] ?: null,
                    'results' => [],
                    'status' => $status,
                ];
            }
            throw new CoreMigrationException(
                'This database-update request already has a durable attempt. Refresh the protected update page.',
                'MIGRATION_REQUEST_ALREADY_RECORDED',
                409
            );
        }
    }
    if ($status['current']) return ['ok' => true, 'no_op' => true, 'status' => $status];
    if (in_array($status['kind'], ['newer', 'unknown', 'incomplete-release', 'inconsistent'], true)) {
        throw new CoreMigrationException('The database cannot be updated from state: ' . $status['kind'] . '.', 'MIGRATION_STATE_BLOCKED', 409);
    }
    $backupReadiness = $status['backup_readiness'];
    $hasPreparedBackup = !$cleanInstall && is_array($preparedBackup);
    $hasRecoveryBackup = !$cleanInstall
        && ($hasPreparedBackup || is_array($priorState['backup'] ?? null));
    if (!$cleanInstall && !$hasRecoveryBackup && empty($backupReadiness['ok'])) {
        throw new CoreMigrationException((string)($backupReadiness['message'] ?? 'Migration backup is not ready.'), 'MIGRATION_BACKUP_NOT_READY', 503);
    }
    $attemptId = $requestPublicId ?? uuid_v4();
    $ownerToken = bin2hex(random_bytes(32));
    $claim = database_migration_claim($pdo, $attemptId, $ownerToken, $actorUserId);
    $backup = null;
    $results = [];
    try {
        $state = database_migration_state($pdo);
        if (!$cleanInstall) {
            if ($hasPreparedBackup) {
                $backup = database_migration_verify_existing_backup($pdo, (array)$preparedBackup);
                $state['prepared_recovery_set_backup'] = true;
                $state['backup'] = database_migration_backup_recovery_metadata($backup);
                $state['backup_public_id'] = $backup['public_id'];
                $state = database_migration_set_phase($pdo, $state, 'prepared-recovery-backup-verified');
            } elseif ($hasRecoveryBackup) {
                $backup = database_migration_verify_existing_backup($pdo, (array)$priorState['backup']);
                $state['recovered_from_attempt_public_id'] = $priorState['attempt_public_id'] ?? null;
                $state['backup'] = database_migration_backup_recovery_metadata($backup);
                $state['backup_public_id'] = $backup['public_id'];
                $state = database_migration_set_phase($pdo, $state, 'recovery-backup-verified');
            } else {
                if (!empty($priorState['backup_public_id'])) {
                    throw new CoreMigrationException(
                        'Interrupted migration backup metadata is unavailable. Recovery cannot continue.',
                        'RECOVERY_BACKUP_METADATA_INCOMPLETE',
                        409
                    );
                }
                $state = database_migration_set_phase($pdo, $state, 'backup-started');
                $backup = database_migration_create_backup($pdo, $attemptId, database_migration_read_setting($pdo, 'schema_version'));
                $state['backup'] = database_migration_backup_recovery_metadata($backup);
                $state['backup_public_id'] = $backup['public_id'];
                $state = database_migration_set_phase($pdo, $state, 'backup-verified');
            }
        }
        database_migrations_bootstrap_control_tables($pdo);
        if ($installationOwnerUserId !== null) {
            set_app_setting(
                $pdo,
                MODERATION_IDENTITY_OWNER_SELECTION_SETTING,
                (string)$installationOwnerUserId
            );
        }
        if (!empty($priorState['attempt_public_id'])
            && !hash_equals((string)$priorState['attempt_public_id'], $attemptId)
            && database_migration_table_exists($pdo, 'core_migration_attempts')) {
            database_migration_finish_attempt(
                $pdo,
                (string)$priorState['attempt_public_id'],
                'failed',
                'recovered-by-new-attempt',
                new CoreMigrationException('A protected recovery attempt superseded this interrupted attempt.', 'MIGRATION_ATTEMPT_RECOVERED')
            );
        }
        database_migration_create_attempt_row($pdo, $state, $variant, $actorUserId, $backup);
        unset(
            $state['owner_token_hash'],
            $state['actor_user_id'],
            $state['started_at']
        );
        if ($backup !== null) database_migration_record_backup($pdo, $backup);
        $state = database_migration_set_phase($pdo, $state, 'migration-preflight-complete');
        foreach (database_migrations_manifest() as $migration) {
            $state = database_migration_set_phase($pdo, $state, 'migration-started', $migration['id']);
            $results[$migration['id']] = database_migration_apply_one($pdo, $migration, $attemptId, $actorUserId);
            $state = database_migration_set_phase($pdo, $state, 'migration-validated', $migration['id']);
            if ($migration['id'] === '2026-07-19-001-core-published-baseline'
                && $legacyIdentityPlan !== []) {
                member_profiles_apply_legacy_identity_plan($pdo, $legacyIdentityPlan);
            }
        }
        database_migration_write_setting($pdo, 'schema_version', CHATSPACE_SCHEMA_VERSION);
        database_migration_write_state($pdo, [
            'status' => 'current',
            'phase' => 'final-verification',
            'attempt_public_id' => $attemptId,
            'backup_public_id' => $backup['public_id'] ?? null,
            'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
        ]);
        $finalStatus = database_migration_status($pdo);
        if (!$finalStatus['current']) {
            throw new CoreMigrationException('Final schema and ledger verification did not reach current state.', 'MIGRATION_FINAL_VERIFICATION_FAILED', 500);
        }
        if ($actorUserId !== null) {
            $resultCounts = array_count_values(array_values($results));
            ksort($resultCounts, SORT_STRING);
            log_tool(
                $pdo,
                $actorUserId,
                $cleanInstall ? 'database_migration_clean_install' : 'database_migration_update',
                null,
                null,
                database_migrations_canonical_json([
                    'attempt_public_id' => $attemptId,
                    'from_variant' => $variant['id'],
                    'to_schema_version' => CHATSPACE_SCHEMA_VERSION,
                    'backup_public_id' => $backup['public_id'] ?? null,
                    'migration_count' => count($results),
                    'result_counts' => $resultCounts,
                    'terminal_migration_id' => array_key_last($results),
                ])
            );
        }
        database_migration_finish_attempt($pdo, $attemptId, 'completed', 'maintenance-released');
        database_migration_write_state($pdo, [
            'status' => 'current',
            'phase' => 'maintenance-released',
            'attempt_public_id' => $attemptId,
            'completed_at' => gmdate('c'),
            'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
        ]);
        return [
            'ok' => true,
            'no_op' => false,
            'attempt_public_id' => $attemptId,
            'backup_public_id' => $backup['public_id'] ?? null,
            'results' => $results,
            'status' => database_migration_status($pdo),
        ];
    } catch (Throwable $error) {
        $failure = $error instanceof CoreMigrationException
            ? $error
            : new CoreMigrationException($error->getMessage(), 'MIGRATION_UNEXPECTED_FAILURE', 500, $error);
        try {
            database_migration_finish_attempt($pdo, $attemptId, 'failed', 'recovery-required', $failure);
            database_migration_write_state($pdo, [
                'status' => 'failed',
                'phase' => 'recovery-required',
                'attempt_public_id' => $attemptId,
                'backup_public_id' => $backup['public_id'] ?? null,
                'backup' => $backup === null ? null : database_migration_backup_recovery_metadata($backup),
                'error_code' => $failure->errorCode,
                'error_message' => $failure->getMessage(),
                'failed_at' => gmdate('c'),
                'required_schema_version' => CHATSPACE_SCHEMA_VERSION,
            ]);
        } catch (Throwable) {
        }
        throw $failure;
    } finally {
        database_migration_release_claim($pdo, $claim);
    }
}

function database_migrations_install_clean(PDO $pdo): void
{
    database_migrations_run($pdo, null, true);
}

function database_migration_apply_room_passwords(PDO $pdo): void
{
    if (!database_migration_validate_room_passwords($pdo)) {
        $type = db_uses_mysql_syntax($pdo) ? 'VARCHAR(255)' : 'TEXT';
        $pdo->exec("ALTER TABLE rooms ADD COLUMN room_password_hash {$type} DEFAULT NULL");
    }
}

function database_migration_validate_room_passwords(PDO $pdo): bool
{
    return in_array('room_password_hash', database_migration_columns($pdo, 'rooms'), true);
}

function database_migration_apply_profile_relationship(PDO $pdo): void
{
    if (!database_migration_validate_profile_relationship($pdo)) {
        $pdo->exec('ALTER TABLE member_profiles ADD COLUMN relationship_with '
            . (db_driver($pdo) === 'mysql' ? 'VARCHAR(160) DEFAULT NULL' : 'TEXT DEFAULT NULL'));
    }
}

function database_migration_validate_profile_relationship(PDO $pdo): bool
{
    return in_array('relationship_with', member_profiles_table_columns($pdo, 'member_profiles'), true);
}

function database_migration_apply_profile_relationship_consent(PDO $pdo): void
{
    $suffix = db_driver($pdo) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_relationship_requests (
        public_id VARCHAR(36) PRIMARY KEY,
        requester_user_id INTEGER NOT NULL,
        recipient_user_id INTEGER NOT NULL,
        status VARCHAR(16) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )" . $suffix);
    foreach (['requester','recipient'] as $side) {
        $index = 'idx_profile_relationship_' . $side;
        if (!database_migration_index_exists($pdo, 'profile_relationship_requests', $index)) {
            $pdo->exec('CREATE INDEX ' . $index . ' ON profile_relationship_requests (' . $side . '_user_id,status)');
        }
    }
}

function database_migration_validate_profile_relationship_consent(PDO $pdo): bool
{
    return database_migration_has_columns($pdo, 'profile_relationship_requests', ['public_id','requester_user_id','recipient_user_id','status','created_at','updated_at']);
}

function database_migration_apply_two_factor(PDO $pdo): void
{
    $suffix = db_uses_mysql_syntax($pdo) ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_two_factor (
        user_id INTEGER PRIMARY KEY, secret_ciphertext TEXT DEFAULT NULL,
        revision INTEGER NOT NULL DEFAULT 0, last_step BIGINT NOT NULL DEFAULT -1,
        enabled_at TIMESTAMP NULL DEFAULT NULL
    )' . $suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_two_factor_backup (
        user_id INTEGER NOT NULL, code_hash VARCHAR(64) NOT NULL,
        PRIMARY KEY (user_id, code_hash)
    )' . $suffix);
}

function database_migration_validate_two_factor(PDO $pdo): bool
{
    return database_migration_has_columns($pdo, 'account_two_factor', ['user_id','secret_ciphertext','revision','last_step','enabled_at'])
        && database_migration_has_columns($pdo, 'account_two_factor_backup', ['user_id','code_hash'])
        && database_migration_has_unique_key($pdo, 'account_two_factor', ['user_id'])
        && database_migration_has_unique_key($pdo, 'account_two_factor_backup', ['user_id','code_hash']);
}

function database_migration_apply_two_factor_email(PDO $pdo): void
{
    $suffix = db_uses_mysql_syntax($pdo) ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_email_state (
        user_id INTEGER PRIMARY KEY, verified_email VARCHAR(254) DEFAULT NULL,
        verified_at BIGINT DEFAULT NULL, recovery_epoch INTEGER NOT NULL DEFAULT 0
    )' . $suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_two_factor_email (
        user_id INTEGER PRIMARY KEY, mfa_revision INTEGER NOT NULL
    )' . $suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_email_challenges (
        user_id INTEGER NOT NULL, purpose VARCHAR(16) NOT NULL, email VARCHAR(254) NOT NULL,
        code_hash VARCHAR(64) NOT NULL, cancel_hash VARCHAR(64) NOT NULL, finish_hash VARCHAR(64) NOT NULL,
        requested_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
        ready_at BIGINT NOT NULL DEFAULT 0, state VARCHAR(16) NOT NULL,
        mfa_revision INTEGER NOT NULL, password_stamp VARCHAR(64) NOT NULL,
        PRIMARY KEY (user_id,purpose)
    )' . $suffix);
}

function database_migration_validate_two_factor_email(PDO $pdo): bool
{
    return database_migration_has_columns($pdo,'account_email_state',['user_id','verified_email','verified_at','recovery_epoch'])
        && database_migration_has_columns($pdo,'account_two_factor_email',['user_id','mfa_revision'])
        && database_migration_has_columns($pdo,'account_email_challenges',['user_id','purpose','email','code_hash','cancel_hash','finish_hash','requested_at','expires_at','attempts','ready_at','state','mfa_revision','password_stamp'])
        && database_migration_has_unique_key($pdo,'account_email_state',['user_id'])
        && database_migration_has_unique_key($pdo,'account_two_factor_email',['user_id'])
        && database_migration_has_unique_key($pdo,'account_email_challenges',['user_id','purpose']);
}
