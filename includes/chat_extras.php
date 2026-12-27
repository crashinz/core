<?php
declare(strict_types=1);

// Internal keys use stable public identities so that replacing an account cannot inherit its data.
function chat_profile_key(PDO $pdo, int $userId): string {
    $q = $pdo->prepare('SELECT public_profile_id FROM member_profiles WHERE user_id=?');
    $q->execute([$userId]);
    $key = $q->fetchColumn();
    if (!$key) {
        member_profiles_initialize_user($pdo,$userId);
        $q->execute([$userId]);
        $key=$q->fetchColumn();
        if (!$key) throw new RuntimeException('Member profile required');
    }
    return (string)$key;
}

function chat_favorites(PDO $pdo, int $userId): array {
    $prefix = 'core_chat.fav.' . chat_profile_key($pdo, $userId) . '.';
    $q = $pdo->prepare('SELECT setting_key FROM app_settings WHERE setting_key LIKE ?');
    $q->execute([$prefix . '%']);
    return array_map(fn($key) => substr($key, strlen($prefix)), $q->fetchAll(PDO::FETCH_COLUMN));
}

function chat_statuses(PDO $pdo, int $viewer, ?int $session, int $target = 0): array {
    $key = db_concat($pdo, ["'core_chat.status.'", 'mp.public_profile_id']);
    $filter = $session === null ? 'mp.user_id=?' : 'mp.user_id IN (SELECT user_id FROM participants WHERE session_id=?)';
    $q = $pdo->prepare("SELECT mp.user_id,s.value FROM member_profiles mp JOIN app_settings s ON s.setting_key=$key
        WHERE $filter AND NOT EXISTS(SELECT 1 FROM user_blocks b WHERE
        (b.blocker_user_id=? AND b.blocked_user_id=mp.user_id) OR (b.blocker_user_id=mp.user_id AND b.blocked_user_id=?))");
    $q->execute([$session ?? $target, $viewer, $viewer]);
    $result = [];
    foreach ($q as $row) {
        $data = json_decode($row['value'], true);
        if (is_array($data) && (empty($data['until']) || $data['until'] > time())) $result[(int)$row['user_id']] = $data;
    }
    return $result;
}

function chat_status_label(?array $status): string {
    if (!$status) return '';
    $label = ['available'=>'Available','away'=>'Away','dnd'=>'Do not disturb'][$status['mode']] ?? '';
    return $label . ($status['text'] !== '' ? ' · ' . $status['text'] : '');
}

function chat_pin_key(PDO $pdo, int $sid): string {
    $q = $pdo->prepare('SELECT public_id FROM room_sessions WHERE id=?');
    $q->execute([$sid]);
    return 'core_chat.pin.' . $q->fetchColumn();
}

function chat_pin(PDO $pdo, int $sid, int $viewer, int $id): ?array {
    if (!$id) return null;
    $q = $pdo->prepare("SELECT m.* FROM messages m WHERE m.session_id=? AND m.id=? AND COALESCE(m.is_deleted,0)=0
        AND m.message_type='text' AND NOT EXISTS(SELECT 1 FROM user_blocks b WHERE
        (b.blocker_user_id=? AND b.blocked_user_id=m.user_id) OR (b.blocker_user_id=m.user_id AND b.blocked_user_id=?))");
    $q->execute([$sid, $id, $viewer, $viewer]);
    $row = $q->fetch();
    if (!$row || ($row['protection_mode'] ?? '') === 'e2ee-private') return null;
    return ['id'=>$id, 'user_id'=>(int)$row['user_id'], 'content'=>$row['content']];
}

function chat_extras_snapshot(PDO $pdo, int $sid, int $viewer): array {
    $id = (int)app_setting($pdo, chat_pin_key($pdo, $sid));
    return ['statuses'=>chat_statuses($pdo, $viewer, $sid), 'pin'=>chat_pin($pdo, $sid, $viewer, $id), 'now'=>time()];
}

function chat_storage_health(): bool {
    try {
        $root = security_private_storage_root();
        $legacy = dirname(__DIR__, 2) . '/chatspace-private';
        if (file_exists($root . '/.corechat-relocate') || is_link($root . '/.corechat-relocate')
            || (core_storage_key($legacy) !== core_storage_key($root) && (file_exists($legacy) || is_link($legacy)))) return false;
        $probe = $root . '/.health-' . bin2hex(random_bytes(12));
        $file = @fopen($probe, 'xb');
        if (!$file) return false;
        $ok = fwrite($file, 'ok') === 2;
        fclose($file);
        return @unlink($probe) && $ok;
    } catch (Throwable $error) {
        return false;
    }
}

function chat_reaction_allowed(PDO $pdo, string $emoji): bool {
    if (in_array($emoji, ['❤️','👍','👎','😂','😌','😏','✅','⭐'], true)) return true;
    if (!str_starts_with($emoji, 'custom:')) return false;
    require_once __DIR__ . '/custom_emoji.php';
    return custom_emoji_record($pdo, substr($emoji, 7)) !== null;
}
