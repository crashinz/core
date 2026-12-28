<?php
require_once __DIR__ . '/includes/base.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect_to('/login.php');
}

$user = current_user();
if ($user) {
    $pdo = db();
    $otherWindows = room_window_logout($pdo, (int)$user['id']);
    if (function_exists('p2p_transfer_terminate_user')) {
        p2p_transfer_terminate_user($pdo, (int)$user['id'], 'Explicit logout');
    }
    if ($otherWindows) {
        security_destroy_session();
        redirect_to('/login.php');
    }
    if (function_exists('multiplayer_game_terminate_user')) {
        multiplayer_game_terminate_user($pdo, (int)$user['id']);
    }
    $stmt = $pdo->prepare('SELECT id, session_id FROM participants WHERE user_id = ? AND last_seen_at IS NOT NULL');
    $stmt->execute([(int)$user['id']]);
    $participants = $stmt->fetchAll();
    foreach ($participants as $participant) {
        $pdo->prepare('DELETE FROM voice_sessions WHERE participant_id = ?')->execute([(int)$participant['id']]);
        $pdo->prepare('INSERT INTO media_signals (session_id, media, from_participant_id, to_participant_id, type, data, expires_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([(int)$participant['session_id'], 'voice', (int)$participant['id'], 0, 'leave', json_encode(['participant_id' => (int)$participant['id']]), gmdate('Y-m-d H:i:s', time() + 600)]);
    }
    db()->prepare('UPDATE participants SET last_seen_at = NULL, webcam_path = NULL, webcam_enabled = 0 WHERE user_id = ?')->execute([(int)$user['id']]);
    db()->prepare('UPDATE users SET current_room_id = NULL, last_seen_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$user['id']]);
}
security_destroy_session();
redirect_to('/login.php');
