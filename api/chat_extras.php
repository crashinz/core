<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/base.php';
require_once __DIR__ . '/../includes/event_delivery.php';
require_once __DIR__ . '/../includes/chat_extras.php';
require_once __DIR__ . '/../includes/tool_log.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error'=>'POST required'],405);
$user = require_user();
$uid = (int)$user['id'];
$pdo = db();
$body = input_json();
$action = $body['action'] ?? '';
if ($action === 'exit-window') {
    room_window_leave($pdo, $uid, (string)($body['window_id'] ?? ''));
    json_out(['ok'=>true]);
}
if ($action === 'favorite') {
    $q = $pdo->prepare('SELECT public_id FROM rooms WHERE public_id=?');
    $q->execute([(string)($body['room'] ?? '')]);
    $room = $q->fetchColumn();
    if (!$room) json_out(['error'=>'Room unavailable'],404);
    $key = 'core_chat.fav.' . chat_profile_key($pdo, $uid) . '.' . $room;
    if (!empty($body['enabled'])) set_app_setting($pdo, $key, '1');
    else $pdo->prepare('DELETE FROM app_settings WHERE setting_key=?')->execute([$key]);
    json_out(['favorites'=>chat_favorites($pdo,$uid)]);
}
$sid = resolve_session_id($pdo, $body['session_id'] ?? '');
try {
    $person = event_delivery_authorized_viewer($pdo, $sid, (string)($body['join_token'] ?? ''));
} catch (EventDeliveryAuthorizationException $e) {
    json_out(['error'=>'Room unavailable'],403);
}
if ((int)$person['user_id'] !== $uid) json_out(['error'=>'Room access required'],403);
if ($action === 'message-attention') {
    $key = (string)($body['key'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) json_out(['error'=>'Invalid message reference'],400);
    json_out(room_window_alert($uid, (string)($body['window_id'] ?? ''), $key, !empty($body['read'])));
}
if ($action === 'status') {
    $mode = $body['mode'] ?? '';
    $text = trim((string)($body['text'] ?? ''));
    $duration = $body['duration'] ?? 0;
    if (!in_array($mode,['available','away','dnd'],true) || !in_array($duration,[0,900,1800,3600,14400],true)
        || !preg_match('/\A[^\p{Cc}]{0,100}\z/u',$text)) json_out(['error'=>'Choose a status and enter up to 100 characters.'],400);
    $key = 'core_chat.status.' . chat_profile_key($pdo,$uid);
    if ($mode === 'available' && $text === '') $pdo->prepare('DELETE FROM app_settings WHERE setting_key=?')->execute([$key]);
    else set_app_setting($pdo,$key,json_encode(['mode'=>$mode,'text'=>$text,'until'=>$duration ? time()+$duration : 0], JSON_THROW_ON_ERROR));
} elseif ($action === 'pin' || $action === 'unpin') {
    $auth = author_context_for_participant($pdo,$sid,$person);
    if (!$auth['is_owner'] && !$auth['is_installation_owner'] && $auth['role'] !== 'admin') json_out(['error'=>'Room owner or admin required'],403);
    $key = chat_pin_key($pdo,$sid);
    $id = (int)($body['message_id'] ?? 0);
    if ($action === 'pin') {
        if (!chat_pin($pdo,$sid,$uid,$id)) json_out(['error'=>'Choose an existing room text message.'],400);
        set_app_setting($pdo,$key,(string)$id);
    } else {
        $pdo->prepare('DELETE FROM app_settings WHERE setting_key=? AND value=?')->execute([$key,(string)$id]);
    }
    $q = $pdo->prepare('SELECT room_id FROM room_sessions WHERE id=?');
    $q->execute([$sid]);
    log_tool($pdo,$uid,'room_message_'.$action,null,(int)$q->fetchColumn(),'Message '.$id);
} else json_out(['error'=>'Unknown action'],400);
json_out(chat_extras_snapshot($pdo,$sid,$uid));
