<?php
require_once __DIR__ . '/../includes/room_importer.php';

$user = current_user();
if (!$user) {
    json_out(['error' => 'login_required', 'login_url' => app_url('/login.php')], 401);
}

$pdo = db();
$communityEjection = active_community_ejection($pdo, (int)$user['id']);
if ($communityEjection) {
    json_out(['error' => 'community_ejected', 'redirect_url' => app_url('/community_ejected.php')], 403);
}

function lobby_room_rows(PDO $pdo, array $user): array {
    $onlineCutoff = stale_cutoff($pdo);
    $stmt = $pdo->prepare(
        'SELECT r.*, u.display_name AS owner_name, l.target_host AS live_website_target_host, l.target_url AS live_website_target_url,
            (
              SELECT COUNT(DISTINCT p.user_id)
                FROM participants p
                JOIN room_sessions rs ON rs.id = p.session_id
               WHERE rs.room_id = r.id
                 AND p.last_seen_at >= ?
            ) AS online_count
         FROM rooms r JOIN users u ON u.id = r.owner_id
         LEFT JOIN live_website_rooms l ON l.room_id = r.id
         WHERE NOT EXISTS (
            SELECT 1 FROM room_ejections re
             WHERE re.room_id = r.id
               AND re.user_id = ' . (int)$user['id'] . '
               AND ' . active_ejection_sql('re') . '
         )
         ORDER BY r.created_at DESC'
    );
    $stmt->execute([$onlineCutoff]);
    return array_map(fn(array $room): array => lobby_room_payload($room, $user), $stmt->fetchAll());
}

function lobby_room_payload(array $room, array $user): array {
    $room = room_access_lobby_preview($room, $user);
    $backgroundPath = (string)($room['background_path'] ?? '');
    $backgroundMime = (string)($room['background_mime'] ?? '');
    $thumbPath = (string)($room['background_thumb_path'] ?? '');
    $tileBg = room_import_tile_image_from_layout($room['import_layout_json'] ?? null);
    if ($tileBg === '' && !empty($room['live_website_target_host'])) $tileBg = $thumbPath;
    if ($tileBg === '') {
        $tileBg = str_starts_with($backgroundMime, 'video/') ? $thumbPath : $backgroundPath;
    }
    return [
        'id' => (int)$room['id'],
        'public_id' => (string)$room['public_id'],
        'name' => (string)$room['name'],
        'owner_id' => (int)$room['owner_id'],
        'owner_name' => (string)$room['owner_name'],
        'online_count' => (int)$room['online_count'],
        'background_path' => $backgroundPath,
        'background_mime' => $backgroundMime,
        'background_thumb_path' => $thumbPath,
        'tile_background' => $tileBg,
        'tile_background_url' => $tileBg !== '' ? media_url($tileBg) : '',
        'background_url' => $backgroundPath !== '' ? media_url($backgroundPath) : '',
        'thumb_url' => $thumbPath !== '' ? media_url($thumbPath) : '',
        'video_without_thumb' => $tileBg === '' && $backgroundPath !== '' && str_starts_with($backgroundMime, 'video/'),
        'live_website_target_host' => (string)($room['live_website_target_host'] ?? ''),
        'is_live' => $room['is_live'],
        'can_refresh_preview' => !$room['preview_locked'] && $room['is_live'] && ((int)$room['owner_id'] === (int)$user['id'] || live_website_rooms_is_admin($user)),
        'is_private' => room_access_is_private($room),
        'preview_locked' => $room['preview_locked'],
        'can_delete' => room_access_can_delete($user, $room),
        'can_edit' => !$room['is_live'] && ((int)$room['owner_id'] === (int)$user['id'] || in_array($user['role'] ?? 'user', ['admin', 'developer'], true)),
        'enter_url' => app_url('/chatroom.php?id=' . rawurlencode((string)$room['public_id'])),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_out(['rooms' => lobby_room_rows($pdo, $user)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    security_authorize_outside_content_or_json($pdo, $user, 'room_create', ['source' => 'lobby_api']);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') json_out(['error' => 'Room name required'], 400);

    try {
        $passwordHash = room_access_hash($_POST['room_password'] ?? '');
            $bgPath = null;
        $bgMime = null;
        $bgThumbPath = null;
        if (!empty($_FILES['background']['tmp_name']) && is_uploaded_file($_FILES['background']['tmp_name'])) {
            security_authorize_outside_content_or_json($pdo, $user, 'room_background_upload', ['source' => 'lobby_api']);
            $saved = save_room_background_upload($_FILES['background'], $_FILES['background_thumb'] ?? null);
            $bgPath = $saved['path'];
            $bgMime = $saved['mime'];
            $bgThumbPath = $saved['thumb_path'];
        }
        $publicId = uuid_v4();
        $stmt = $pdo->prepare('INSERT INTO rooms (public_id, owner_id, name, background_path, background_mime, background_thumb_path, room_password_hash) VALUES (?,?,?,?,?,?,?)');
        $stmt->execute([$publicId, (int)$user['id'], $name, $bgPath, $bgMime, $bgThumbPath, $passwordHash]);
        $roomId = (int)$pdo->lastInsertId();
        active_session_for_room($pdo, $roomId);
        $roomStmt = $pdo->prepare('SELECT r.*, u.display_name AS owner_name, 0 AS online_count FROM rooms r JOIN users u ON u.id = r.owner_id WHERE r.id = ? LIMIT 1');
        $roomStmt->execute([$roomId]);
        json_out(['ok' => true, 'room' => lobby_room_payload($roomStmt->fetch(), $user), 'rooms' => lobby_room_rows($pdo, $user)]);
    } catch (RuntimeException $e) {
        json_out(['error' => $e->getMessage()], 400);
    }
}

json_out(['error' => 'Unsupported method'], 405);
