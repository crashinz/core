<?php
require_once __DIR__ . '/../includes/base.php';
$user = require_user();
$pdo = db();
$q = trim((string)($_GET['q'] ?? ''));
$like = '%' . $q . '%';
$stmt = $pdo->prepare(
    'SELECT DISTINCT u.id,
            u.display_name,
            u.avatar_path,
            mp.public_profile_id,
            selected_room.id AS room_id,
            selected_room.public_id AS room_public_id,
            selected_room.name AS room_name,
            selected_room.owner_id AS room_owner_id,
            selected_room.room_password_hash,
            CASE WHEN re.id IS NULL THEN 0 ELSE 1 END AS room_ejected
       FROM users u
       JOIN member_profiles mp ON mp.user_id = u.id
       LEFT JOIN rooms selected_room ON selected_room.id = COALESCE(
            (SELECT rs.room_id
               FROM participants p JOIN room_sessions rs ON rs.id = p.session_id
              WHERE p.user_id = u.id AND p.last_seen_at >= ?
              ORDER BY p.last_seen_at DESC, p.id DESC LIMIT 1),
            (SELECT MAX(owned.id) FROM rooms owned WHERE owned.owner_id = u.id)
       )
       LEFT JOIN room_ejections re ON re.room_id = selected_room.id
            AND re.user_id = ?
            AND ' . active_ejection_sql('re') . '
      WHERE u.id != ?
        AND (? = "" OR u.display_name LIKE ?)
      ORDER BY u.display_name ASC'
);
$stmt->execute([stale_cutoff($pdo), (int)$user['id'], (int)$user['id'], $q, $like]);
$friends = array_map(fn($u) => avatar_visibility_project_payload($pdo, (int)$user['id'], [
    'id' => (int)$u['id'],
    'user_id' => (int)$u['id'],
    'public_profile_id' => member_profiles_validate_public_profile_id(
        $u['public_profile_id'] ?? ''
    ),
    'display_name' => $u['display_name'],
    'avatar_path' => $u['avatar_path'],
    'avatar_url' => resolve_avatar($u['avatar_path']),
    'room_id' => $u['room_public_id'] ?: null,
    'room_name' => $u['room_public_id'] === null ? null : room_access_display_name([
        'public_id' => $u['room_public_id'],
        'name' => $u['room_name'],
        'owner_id' => $u['room_owner_id'],
        'room_password_hash' => $u['room_password_hash'],
    ], $user),
    'room_ejected' => !empty($u['room_ejected']),
]), $stmt->fetchAll());
json_out(['friends' => $friends]);
