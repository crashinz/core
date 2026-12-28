<?php
declare(strict_types=1);

// The avatar belongs to a participant, but each open document has its own
// short-lived presence. These records never grant entry or replace room auth.
function room_window_login(): string {
    return hash('sha256', session_id());
}

function room_window_state(int $uid, callable $change, string $waking = ''): mixed {
    $dir = security_private_storage_directory('room-presence');
    $path = $dir . '/' . $uid . '.json';
    $file = !is_link($path) ? fopen($path, 'c+b') : false;
    if (!$file || !flock($file, LOCK_EX)) throw new RuntimeException('Room presence unavailable.');
    try {
        $state = json_decode(stream_get_contents($file), true) ?: [];
        $now = time();
        $state['windows'] ??= [];
        $state['alerts'] ??= [];
        $before = $state;
        // A sleeping page can renew its own still-valid visit. Expired
        // siblings must not keep an avatar in the room.
        $state['windows'] = array_filter($state['windows'], static fn($v, $k) =>
            $v['seen'] >= $now - 45 || ($k === $waking && $v['login'] === room_window_login()), ARRAY_FILTER_USE_BOTH);
        $state['alerts'] = array_filter($state['alerts'] ?? [], static fn($v) => $v['at'] >= $now - 120);
        $result = $change($state);
        if ($state !== $before) {
            $state['alerts'] = array_slice($state['alerts'], -256, null, true);
            $data = json_encode($state, JSON_THROW_ON_ERROR);
            rewind($file);
            if (fwrite($file, $data) !== strlen($data) || !ftruncate($file, strlen($data))) {
                throw new RuntimeException('Cannot store room presence.');
            }
            fflush($file);
        }
        return $result;
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}

function room_window_other(array $state, int $pid): bool {
    foreach ($state['windows'] as $w) if ($w['pid'] === $pid) return true;
    return false;
}

function room_window_release(PDO $pdo, int $uid, array &$state, array $old): void {
    if (room_window_other($state, $old['pid'])) return;
    $q = $pdo->prepare('SELECT p.*, s.room_id FROM participants p JOIN room_sessions s ON s.id=p.session_id
        WHERE p.id=? AND p.user_id=? AND p.last_seen_at IS NOT NULL');
    $q->execute([$old['pid'], $uid]);
    $person = $q->fetch();
    if (!$person || !hash_equals($old['visit'], hash('sha256', $person['join_token']))) return;
    $room = room_access_for_session($pdo, (int)$person['session_id']);
    unset($_SESSION['room_visits'][room_access_grant_key($room, ['id'=>$uid])]);
    room_access_depart($pdo, $person, (int)$person['session_id'], (int)$person['room_id']);
}

function room_window_enter(PDO $pdo, array $person, string $previous): string {
    $uid = (int)$person['user_id'];
    $login = room_window_login();
    $key = bin2hex(random_bytes(16));
    room_window_state($uid, static function (&$state) use ($pdo,$person,$uid,$login,$key,$previous) {
        $old = $state['windows'][$previous] ?? null;
        $state['windows'][$key] = ['login'=>$login, 'pid'=>(int)$person['id'], 'seen'=>time(),
            'visit'=>hash('sha256', $person['join_token'])];
        if ($old && $old['login'] === $login) {
            unset($state['windows'][$previous]);
            if ($old['pid'] === (int)$person['id']) {
                // Replacing the sole document stops its camera. A second viewer
                // of the same account must not turn off the first one's camera.
                $others = $state;
                unset($others['windows'][$key]);
                if (!room_window_other($others, $old['pid']) && (!empty($person['webcam_enabled']) || !empty($person['webcam_path']))) {
                    $pdo->prepare('UPDATE participants SET webcam_path=NULL, webcam_enabled=0 WHERE id=? AND user_id=?')
                        ->execute([$old['pid'], $uid]);
                }
            } else {
                room_window_release($pdo, $uid, $state, $old);
            }
        }
    }, $previous);
    return $key;
}

function room_window_leave(PDO $pdo, int $uid, string $key): bool {
    return room_window_state($uid, static function (&$state) use ($pdo,$uid,$key) {
        $old = $state['windows'][$key] ?? null;
        if (!$old || $old['login'] !== room_window_login()) return false;
        unset($state['windows'][$key]);
        room_window_release($pdo, $uid, $state, $old);
        return true;
    }, $key);
}

function room_window_logout(PDO $pdo, int $uid): bool {
    return room_window_state($uid, static function (&$state) use ($pdo,$uid) {
        $own = [];
        foreach ($state['windows'] as $key => $w) {
            if ($w['login'] !== room_window_login()) continue;
            unset($state['windows'][$key]);
            $own[$w['pid']] = $w;
        }
        foreach ($own as $old) room_window_release($pdo, $uid, $state, $old);
        return (bool)$state['windows'];
    });
}

// Coordinate alerts across logins without storing message text, names or channel keys.
function room_window_alert(int $uid, string $window, string $key, bool $read): array {
    return room_window_state($uid, static function (&$state) use ($window,$key,$read) {
        $w = $state['windows'][$window] ?? null;
        if (!$w || $w['login'] !== room_window_login()) return ['notify'=>false];
        $alert = $state['alerts'][$key] ?? null;
        if ($read || !$alert) {
            $state['alerts'][$key] = ['at'=>time(), 'read'=>$read];
        }
        return ['notify'=>!$read && !$alert];
    });
}

function room_window_touch(array $person, string $key): array {
    return room_window_state((int)$person['user_id'], static function (&$state) use ($person,$key) {
        $w = $state['windows'][$key] ?? null;
        if (!$w || $w['login'] !== room_window_login() || $w['pid'] !== (int)$person['id']
            || !hash_equals($w['visit'], hash('sha256', $person['join_token']))) return ['refresh'=>true];
        if ($w['seen'] <= time()-10) $state['windows'][$key]['seen'] = time();
        return ['multiple'=>count($state['windows']) > 1, 'read'=>array_keys(array_filter(
            $state['alerts'], static fn($v) => $v['read']
        ))];
    }, $key);
}
