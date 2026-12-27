<?php
require_once __DIR__ . '/../includes/base.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST required'], 405);

$body = input_json();
$pdo = db();
$sessionId = resolve_session_id($pdo, $body['session_id'] ?? '');
$roomIdStatement = $pdo->prepare('SELECT room_id FROM room_sessions WHERE id=? LIMIT 1');
$roomIdStatement->execute([$sessionId]);
$roomId = (int)($roomIdStatement->fetchColumn() ?: 0);
$joinToken = (string)($body['join_token'] ?? '');
$p = auth_participant($pdo, $sessionId, $joinToken);

$room = room_access_for_session($pdo, $sessionId);
unset($_SESSION['room_visits'][room_access_grant_key($room, ['id'=>$p['user_id']])]);
json_out(room_access_depart($pdo, $p, $sessionId, $roomId));
