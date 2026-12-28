<?php
declare(strict_types=1);

require_once __DIR__ . '/room_windows.php';

final class RoomPasswordException extends RuntimeException {}

function room_access_hash(mixed $password): ?string {
    if (!is_string($password) || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new RoomPasswordException('Room passwords must be text of at most 72 bytes.');
    }
    return $password === '' ? null : password_hash($password, PASSWORD_DEFAULT);
}

function room_access_is_private(array $room): bool {
    return !empty($room['room_password_hash']);
}

function room_access_can_delete(array $user, array $room): bool {
    return (int)($user['id'] ?? 0) > 0 &&
        ((int)$room['owner_id'] === (int)$user['id'] || ($user['role'] ?? '') === 'admin');
}

function room_access_grant_key(array $room, array $user): string {
    return (int)$user['id'] . ':' . (string)$room['public_id'];
}

function room_access_allowed(array $room, array $user): bool {
    if (!room_access_is_private($room) || room_access_can_delete($user, $room)) return true;
    $grant = $_SESSION['room_password_grants'][room_access_grant_key($room, $user)] ?? null;
    return is_string($grant) && hash_equals(hash('sha256', $room['room_password_hash']), $grant);
}

const ROOM_ACCESS_LOCKED_NAME = 'Private room';

/** Use the same session grant for a room's name and its preview. */
function room_access_display_name(array $room, array $user): string {
    return room_access_allowed($room, $user) ? (string)$room['name'] : ROOM_ACCESS_LOCKED_NAME;
}

/** Redact preview sources before either lobby renderer can expose or request them. */
function room_access_lobby_preview(array $room, array $user): array {
    $room['preview_locked'] = !room_access_allowed($room, $user);
    $room['is_live'] = isset($room['live_website_target_host']);
    if ($room['is_live'] && $room['live_website_target_host'] === '' && !$room['preview_locked']) {
        $room['live_website_target_host'] = room_access_host((string)$room['live_website_target_url']);
    }
    unset($room['live_website_target_url']);
    if ($room['preview_locked']) {
        $room['name'] = ROOM_ACCESS_LOCKED_NAME;
        foreach (['background_path', 'background_mime', 'background_thumb_path', 'import_layout_json'] as $field) {
            $room[$field] = null;
        }
    }
    return $room;
}

function room_access_for_session(PDO $pdo, int $sessionId): array {
    $q = $pdo->prepare('SELECT r.id,r.public_id,r.owner_id,r.room_password_hash FROM rooms r JOIN room_sessions s ON s.room_id=r.id WHERE s.id=?');
    $q->execute([$sessionId]);
    $room = $q->fetch();
    if (!$room) json_out(['error'=>'Room not found'], 404);
    return $room;
}

function room_access_require(PDO $pdo, array $room, array $user): void {
    if (!room_access_allowed($room, $user)) {
        json_out(['error'=>'Enter the room password to join.', 'code'=>'ROOM_PASSWORD_REQUIRED',
            'entry_url'=>app_url('/chatroom.php?id='.rawurlencode($room['public_id']))], 403);
    }
}

/** Session grants contain a hash revision only; passwords never become URLs or stored plaintext. */
function room_access_unlock(PDO $pdo, array $room, array $user, mixed $password): bool {
    $identifier = room_access_grant_key($room, $user);
    $limit = auth_rate_limit_status($pdo, 'room-password', $identifier);
    if (empty($limit['allowed'])) throw new RoomPasswordException('Too many attempts. Please wait and try again.');
    if (!is_string($password) || strlen($password) > 72 || str_contains($password, "\0") ||
        !room_access_is_private($room) || !password_verify($password, $room['room_password_hash'])) {
        auth_rate_record_failure($pdo, 'room-password', $identifier);
        return false;
    }
    $_SESSION['room_password_grants'][$identifier] = hash('sha256', $room['room_password_hash']);
    auth_rate_clear_identifier($pdo, 'room-password', $identifier);
    return true;
}

// target_host is the publishable lobby hostname. An empty value opts out.
// The validated target_url remains the source of truth inside the room.
function room_access_host(string $url): string {
    return strtolower((string)parse_url($url, PHP_URL_HOST));
}

function room_access_remember_visit(array $room, array $user, array $participant): void {
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $key = room_access_grant_key($room, $user);
    $_SESSION['room_visits'][$key] = hash('sha256', $participant['join_token']);
}

// A visit can continue only with this login's original, still-present participant.
// This exception never authorizes the lobby, room entry, or a new room config.
function room_access_visit_active(PDO $pdo, array $room, array $user, ?array $participant = null): bool {
    $visit = $_SESSION['room_visits'][room_access_grant_key($room, $user)] ?? null;
    if (!is_string($visit)) return false;
    if (!$participant) {
        $q = $pdo->prepare('SELECT p.user_id, p.last_seen_at, p.join_token FROM participants p
            JOIN room_sessions s ON p.session_id=s.id WHERE s.room_id=? AND p.user_id=? ORDER BY p.last_seen_at DESC LIMIT 1');
        $q->execute([(int)($room['room_id'] ?? $room['id']), (int)$user['id']]);
        $participant = $q->fetch();
    }
    return $participant && (int)$participant['user_id'] === (int)$user['id']
        && participant_presence_is_online($participant['last_seen_at'])
        && hash_equals($visit, hash('sha256', $participant['join_token']));
}

function room_access_require_visit(PDO $pdo, array $room, array $user, ?array $participant = null): void {
    if (!room_access_allowed($room, $user) && !room_access_visit_active($pdo, $room, $user, $participant)) {
        room_access_require($pdo, $room, $user);
    }
}

function room_access_settings(array $room): array {
    return [
        'protected' => room_access_is_private($room),
        'live' => $room['target_host'] !== null,
        'hide_domain' => $room['target_host'] === '',
        'revision' => hash_hmac('sha256', json_encode([
            $room['public_id'], $room['room_password_hash'], $room['target_host'], $room['owner_id']
        ], JSON_THROW_ON_ERROR), csrf_token()),
    ];
}

// Only the dedicated, CSRF-protected room access actions call this function.
function room_access_manage(PDO $pdo, array $user, array $body, bool $save): array {
    $id = $body['room_public_id'] ?? null;
    if (!is_string($id) || $id === '') throw new RoomPasswordException('Choose a room.', 400);
    $mode = $body['mode'] ?? '';
    $owns = db_begin_write_transaction($pdo);
    try {
        $q = $pdo->prepare('SELECT r.id,r.public_id,r.owner_id,r.room_password_hash,l.target_host,l.target_url
            FROM rooms r LEFT JOIN live_website_rooms l ON l.room_id=r.id WHERE r.public_id=?'
            . (db_uses_mysql_syntax($pdo) ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        $room = $q->fetch();
        if (!$room || !room_access_can_delete($user, $room)) {
            throw new RoomPasswordException('Only the room owner or an admin can change access.', 403);
        }
        $settings = room_access_settings($room);
        if ($save) {
            if (!is_string($body['revision'] ?? null) || !hash_equals($settings['revision'], $body['revision'])) {
                throw new RoomPasswordException('Room access changed. Close and reopen these settings.', 409);
            }
            if (!in_array($mode, ['keep','set','remove'], true)
                || !is_bool($body['hide_domain'] ?? null) || !is_bool($body['remove_guests'] ?? null)
                || ($mode !== 'set' && $body['remove_guests'])
                || ($mode !== 'set' && !$settings['protected'])) {
                throw new RoomPasswordException('Choose how to change room access.', 400);
            }
            $hash = $room['room_password_hash'];
            if ($mode === 'set') {
                $password = $body['password'] ?? null;
                if (!is_string($password) || $password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
                    throw new RoomPasswordException('Enter a new room password of at most 72 bytes.', 400);
                }
                if ($hash && password_verify($password, $hash)) throw new RoomPasswordException('Choose a different password.', 400);
                $hash = room_access_hash($password);
            } elseif ($mode === 'remove') {
                $hash = null;
            }
            if ($body['hide_domain'] && (!$hash || !$settings['live'])) {
                throw new RoomPasswordException('Hiding the domain requires a password-protected live website.', 400);
            }
            $pdo->prepare('UPDATE rooms SET room_password_hash=? WHERE id=?')->execute([$hash, $room['id']]);
            if ($settings['live']) {
                $host = $body['hide_domain'] ? '' : room_access_host($room['target_url']);
                $pdo->prepare('UPDATE live_website_rooms SET target_host=? WHERE room_id=?')->execute([$host, $room['id']]);
            }
            if ($body['remove_guests']) room_access_end_guest_visits($pdo, $room);
        }
        db_commit_write_transaction($pdo, $owns);
        return $save ? ['ok'=>true] : $settings;
    } catch (Throwable $e) {
        db_rollback_write_transaction($pdo, $owns);
        throw $e;
    }
}

function room_access_end_guest_visits(PDO $pdo, array $room): void {
    $q = $pdo->prepare("SELECT p.* FROM participants p JOIN users u ON u.id=p.user_id
        JOIN room_sessions s ON s.id=p.session_id WHERE s.room_id=? AND p.user_id<>? AND u.role<>'admin'
        AND p.last_seen_at IS NOT NULL");
    $q->execute([$room['id'], $room['owner_id']]);
    foreach ($q->fetchAll() as $guest) {
        $sessionId = (int)$guest['session_id'];
        $pdo->prepare('UPDATE participants SET join_token=? WHERE id=?')->execute([bin2hex(random_bytes(24)), $guest['id']]);
        if ($guest['last_seen_at'] >= stale_cutoff($pdo)) {
            room_access_depart($pdo, $guest, $sessionId, (int)$room['id']);
        } else {
            $pdo->prepare('UPDATE participants SET last_seen_at=NULL WHERE id=?')->execute([$guest['id']]);
        }
    }
}

function room_access_depart(PDO $pdo, array $p, int $sessionId, int $roomId): array {
    $gameDisconnect = multiplayer_game_disconnect_room_participant(
        $pdo,
        $sessionId,
        (int)$p['id'],
        (int)$p['user_id'],
        'room-leave'
    );
    foreach ((array)($gameDisconnect['sessions'] ?? []) as $gameSession) {
        emit_event($pdo, $sessionId, 'game_update', ['lobby_code' => (string)$gameSession['publicId']]);
    }

    $relationshipDeparture = avatar_relationship_force_participant_departure(
        $pdo,
        $sessionId,
        (int)$p['id'],
        'room-leave'
    );
    $pdo->prepare("UPDATE participants SET last_seen_at = NULL, webcam_path = NULL, webcam_enabled = 0, linked_to_participant_id = NULL, link_mode = 'normal' WHERE id = ?")
        ->execute([(int)$p['id']]);
    $pdo->prepare("UPDATE participants SET linked_to_participant_id=NULL, link_mode='normal' WHERE linked_to_participant_id=?")->execute([(int)$p['id']]);
    $pdo->prepare('DELETE FROM voice_sessions WHERE participant_id = ?')->execute([(int)$p['id']]);
    $pdo->prepare('UPDATE users SET current_room_id = NULL, last_seen_at = CURRENT_TIMESTAMP WHERE id = ? AND current_room_id=?')->execute([(int)$p['user_id'], $roomId]);
    live_website_rooms_mark_empty_if_unoccupied($pdo, $roomId);
    emit_event($pdo, $sessionId, 'voice', [
        'participant_id' => (int)$p['id'],
        'active' => false,
    ]);
    $pdo->prepare('INSERT INTO media_signals (session_id, media, from_participant_id, to_participant_id, type, data, expires_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$sessionId, 'voice', (int)$p['id'], 0, 'leave', json_encode(['participant_id' => (int)$p['id']]), gmdate('Y-m-d H:i:s', time() + 600)]);
    // An explicit departure removes the participant from other clients. A missing
    // heartbeat uses presence_leave separately to represent temporary absence.
    emit_event($pdo, $sessionId, 'participant_leave', [
        'participant_id' => (int)$p['id'],
        'display_name' => $p['display_name'],
    ]);
    return [
        'ok' => true,
        'relationship_departure' => $relationshipDeparture,
        'game_disconnect' => $gameDisconnect,
    ];
}
