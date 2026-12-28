<?php
require_once __DIR__ . '/../includes/base.php';
$user = require_user();
$pdo = db();
$roomKey = trim((string)($_GET['id'] ?? ''));

$stmt = $pdo->prepare('SELECT * FROM rooms WHERE public_id = ? LIMIT 1');
$stmt->execute([$roomKey]);
$room = $stmt->fetch();
if (!$room && ctype_digit($roomKey)) {
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$roomKey]);
    $room = $stmt->fetch();
}
if (!$room) json_out(['error' => 'Room not found'], 404);

$session = active_session_for_room($pdo, (int)$room['id']);
$participant = participant_for_user($pdo, (int)$session['id'], $user);
$windowId = room_window_enter($pdo, $participant, (string)($_SERVER['HTTP_X_CORECHAT_PREVIOUS'] ?? ''));
room_access_remember_visit($room, $user, $participant);
$authorContext = author_context_for_participant($pdo, (int)$session['id'], $participant);
touch_participant_presence($pdo, $participant, 1);
runtime_maintenance_for_session($pdo, (int)$session['id']);
// Maintenance may validate large installed media packs. Refresh the requesting
// viewer again so a long local or production maintenance pass cannot age the
// active room page out of the participant projection it is about to receive.
touch_participant_presence($pdo, $participant, 1);
live_website_rooms_cleanup($pdo);
$canModerateMessages = can_use_host_tools($user, $room);
$historyLimit = corechat_limit_value($pdo, 'room_chat_history_limit', 100);
$roomLimitSql = $historyLimit === null ? '' : 'LIMIT ' . max(1, min(1000, (int)$historyLimit));

function community_reactions_for(PDO $pdo, array $messageIds): array {
    if (!$messageIds) return [];
    $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
    $reactionStmt = $pdo->prepare(
        "SELECT cmr.message_id, cmr.participant_id, cmr.user_id, cmr.emoji, p.display_name, p.avatar_path, p.webcam_path
           FROM community_message_reactions cmr
           LEFT JOIN participants p ON p.id = cmr.participant_id
          WHERE cmr.message_id IN ($placeholders)
          ORDER BY cmr.created_at ASC"
    );
    $reactionStmt->execute($messageIds);
    $map = [];
    foreach ($reactionStmt->fetchAll() as $r) {
        $map[(int)$r['message_id']][] = [
            'participant_id' => (int)$r['participant_id'],
            'user_id' => (int)$r['user_id'],
            'emoji' => $r['emoji'],
            'display_name' => $r['display_name'] ?: 'Someone',
            'avatar_url' => $r['webcam_path'] ?: resolve_avatar($r['avatar_path'] ?? 'preset:Default'),
        ];
    }
    return $map;
}

function room_installation_owner_user_id(PDO $pdo): int {
    static $resolved = false;
    static $ownerUserId = 0;
    if (!$resolved) {
        $owner = moderation_identity_owner($pdo);
        $ownerUserId = (int)($owner['userId'] ?? 0);
        $resolved = true;
    }
    return $ownerUserId;
}

function community_message_payload(
    PDO $pdo,
    int $viewerUserId,
    array $m,
    string $channel,
    array $reactionsMap,
    ?int $partnerUserId = null
): array {
    $m = message_protection_project_row($m);
    $row = [
        'id' => (int)$m['id'],
        'channel' => $channel,
        'participant_id' => (int)$m['participant_id'],
        'user_id' => (int)$m['user_id'],
        'display_name' => $m['display_name'],
        'avatar_url' => $m['avatar_url'] ?: resolve_avatar($m['avatar_path'] ?? 'preset:Default'),
        'role' => $m['author_role'] ?? 'user',
        'is_owner' => !empty($m['author_is_owner']),
        'is_installation_owner' => (int)($m['user_id'] ?? 0) === room_installation_owner_user_id($pdo),
        'content' => $m['content'],
        'url_preview' => message_url_preview($m['url_preview_json'] ?? null),
        'reply_to' => message_url_preview($m['reply_to_json'] ?? null),
        'message_type' => $m['message_type'] ?? 'text',
        'file_size' => $m['file_size'] !== null ? (int)$m['file_size'] : null,
        'mime_type' => $m['mime_type'] ?? null,
        'original_name' => $m['original_name'] ?? null,
        'edited_at' => $m['edited_at'] ?? null,
        'sent_at' => $m['sent_at'],
        'reactions' => $reactionsMap[(int)$m['id']] ?? [],
        'protection_mode' => $m['protection_mode'],
        'protection_version' => $m['protection_version'],
        'protection_key_epoch' => $m['protection_key_epoch'],
        'client_message_id' => $m['client_message_id'],
    ];
    if ($m['protection_mode'] === 'e2ee-private') {
        $row['protection_envelope'] = $m['protection_envelope'];
    }
    if (($row['message_type'] ?? 'text') === 'gesture') {
        $row['gesture'] = message_gesture((string)$m['content']);
    }
    if (isset($m['link_key'])) {
        $row[$channel === 'dm' ? 'dm_key' : 'link_key'] = $m['link_key'];
    }
    if ($partnerUserId !== null) {
        $row['partner_user_id'] = $partnerUserId;
        $row['target_user_id'] = $partnerUserId;
    }
    return gesture_capability_project_message_payload($pdo, $viewerUserId, $row);
}

$stmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM events WHERE session_id = ?');
$stmt->execute([(int)$session['id']]);
$lastEventId = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare(
    'SELECT p.*, u.role, mp.public_profile_id '
    . 'FROM participants p '
    . 'JOIN users u ON u.id = p.user_id '
    . 'LEFT JOIN member_profiles mp ON mp.user_id = p.user_id '
    . 'WHERE p.session_id = ? AND (p.last_seen_at >= ? OR p.id = ?) ORDER BY p.joined_at ASC'
);
$stmt->execute([(int)$session['id'], stale_cutoff($pdo), (int)$participant['id']]);
$roomOwnerId = (int)$room['owner_id'];
$participants = array_map(function(array $p) use ($roomOwnerId, $pdo, $session, $participant): array {
    $projected = webcam_audience_project_participant($pdo, (int)$session['id'], (int)$participant['id'], array_merge([
        'id' => (int)$p['id'],
        'user_id' => (int)$p['user_id'],
        'public_profile_id' => !empty($p['public_profile_id'])
            ? member_profiles_validate_public_profile_id($p['public_profile_id'])
            : null,
        'display_name' => $p['display_name'],
        'role' => $p['role'] ?: 'user',
        'is_owner' => (int)$p['user_id'] === $roomOwnerId,
        'is_installation_owner' => (int)$p['user_id'] === room_installation_owner_user_id($pdo),
        'avatar_path' => $p['avatar_path'],
        'avatar_url' => resolve_avatar($p['avatar_path']),
        'nameplate_path' => resolve_nameplate($p['nameplate_path'] ?? null),
        'nameplate_url' => resolve_nameplate($p['nameplate_path'] ?? null),
        'avatar_source_width_px' => max(1, (int)($p['avatar_source_width_px'] ?? 150)),
        'avatar_source_height_px' => max(1, (int)($p['avatar_source_height_px'] ?? 150)),
        'avatar_orientation' => avatar_orientation_normalize($p['avatar_orientation'] ?? null),
        'avatar_orientation_version' => max(1, (int)($p['avatar_orientation_version'] ?? 1)),
        'aura_effect' => $p['aura_effect'] ?? null,
        'position_x' => (float)$p['position_x'],
        'position_y' => (float)$p['position_y'],
        'webcam_path' => $p['webcam_path'],
        'webcam_enabled' => !empty($p['webcam_enabled']),
        'linked_to' => $p['linked_to_participant_id'] ? (int)$p['linked_to_participant_id'] : null,
        'link_mode' => in_array(($p['link_mode'] ?? 'normal'), ['normal', 'lap'], true) ? $p['link_mode'] : 'normal',
        'online' => participant_presence_is_online($p['last_seen_at']),
    ], avatar_size_participant_event_fields($pdo, $p)));
    $projected = avatar_visibility_project_payload($pdo, (int)$participant['user_id'], $projected);
    $projected = nameplate_visibility_project_payload($pdo, (int)$participant['user_id'], $projected);
    return p2p_avatar_project_participant($pdo, (int)$session['id'], $participant, $projected);
}, $stmt->fetchAll());

$stmt = $pdo->prepare(
    'SELECT *
       FROM (
        SELECT m.*,
            COALESCE(NULLIF(m.display_name, ""), p.display_name, u.display_name) AS author_display_name,
            COALESCE(p.avatar_path, m.avatar_path, u.avatar_path) AS author_avatar_path,
            COALESCE(p.webcam_path, m.avatar_url) AS author_avatar_url,
            COALESCE(m.user_id, p.user_id) AS author_user_id,
            u.role AS author_role,
            CASE WHEN COALESCE(m.user_id, p.user_id) = ? THEN 1 ELSE 0 END AS author_is_owner
     FROM messages m
     LEFT JOIN participants p ON p.id = m.participant_id
     LEFT JOIN users u ON u.id = COALESCE(p.user_id, m.user_id)
     WHERE m.session_id = ?
       AND (? = 1 OR COALESCE(m.is_deleted, 0) = 0)
     ORDER BY m.sent_at DESC, m.id DESC ' . $roomLimitSql . '
       ) room_history
      ORDER BY sent_at ASC, id ASC'
);
$stmt->execute([$roomOwnerId, (int)$session['id'], $canModerateMessages ? 1 : 0]);
$rawMessages = $stmt->fetchAll();
if ($historyLimit !== null && count($rawMessages) >= (int)$historyLimit) {
    limit_event_record_reached($pdo, 'room_chat_history_limit', 'room', 'room:' . (int)$room['id'], 'truncated', ['returnedMessages' => count($rawMessages)]);
}
$messageIds = array_map(fn(array $m): int => (int)$m['id'], $rawMessages);
$reactionsMap = [];
if ($messageIds) {
    $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
    $reactionStmt = $pdo->prepare(
        "SELECT mr.message_id, mr.participant_id, mr.user_id, mr.emoji, p.display_name, p.avatar_path, p.webcam_path
           FROM message_reactions mr
           LEFT JOIN participants p ON p.id = mr.participant_id
          WHERE mr.message_id IN ($placeholders)
          ORDER BY mr.created_at ASC"
    );
    $reactionStmt->execute($messageIds);
    foreach ($reactionStmt->fetchAll() as $r) {
        $reactionsMap[(int)$r['message_id']][] = [
            'participant_id' => (int)$r['participant_id'],
            'user_id' => (int)$r['user_id'],
            'emoji' => $r['emoji'],
            'display_name' => $r['display_name'] ?: 'Someone',
            'avatar_url' => $r['webcam_path'] ?: resolve_avatar($r['avatar_path'] ?? 'preset:Default'),
        ];
    }
}
$messages = array_map(function(array $m) use ($canModerateMessages, $reactionsMap, $pdo, $user): array {
    $m = message_protection_project_row($m);
    $row = [
        'id' => (int)$m['id'],
        'participant_id' => $m['participant_id'] ? (int)$m['participant_id'] : null,
        'user_id' => $m['author_user_id'] ? (int)$m['author_user_id'] : null,
        'display_name' => $m['author_display_name'] ?: 'Someone',
        'avatar_path' => $m['author_avatar_path'] ?? null,
        'avatar_url' => ($m['author_avatar_url'] ?: resolve_avatar($m['author_avatar_path'] ?? 'preset:Default')),
        'role' => $m['author_role'] ?: 'user',
        'is_owner' => !empty($m['author_is_owner']),
        'is_installation_owner' => (int)($m['author_user_id'] ?? 0) === room_installation_owner_user_id($pdo),
        'content' => $m['content'],
        'url_preview' => message_url_preview($m['url_preview_json'] ?? null),
        'reply_to' => message_url_preview($m['reply_to_json'] ?? null),
        'message_type' => $m['message_type'] ?? 'text',
        'file_size' => $m['file_size'] !== null ? (int)$m['file_size'] : null,
        'mime_type' => $m['mime_type'] ?? null,
        'original_name' => $m['original_name'] ?? null,
        'edited_at' => $m['edited_at'] ?? null,
        'deleted_at' => $m['deleted_at'] ?? null,
        'is_deleted' => !empty($m['is_deleted']),
        'sent_at' => $m['sent_at'],
        'reactions' => $reactionsMap[(int)$m['id']] ?? [],
        'protection_mode' => $m['protection_mode'],
        'protection_version' => $m['protection_version'],
        'protection_key_epoch' => $m['protection_key_epoch'],
        'client_message_id' => $m['client_message_id'],
    ];
    if ($m['protection_mode'] === 'e2ee-private') {
        $row['protection_envelope'] = $m['protection_envelope'];
    }
    if (($row['message_type'] ?? 'text') === 'gesture') {
        $row['gesture'] = message_gesture((string)$m['content']);
    }
    if ($canModerateMessages) {
        $row['original_content'] = $m['original_content'] ?? null;
    }
    return gesture_capability_project_message_payload($pdo, (int)$user['id'], $row);
}, $rawMessages);

$stmt = $pdo->query(
    "SELECT cm.id, cm.participant_id, cm.user_id, cm.display_name, cm.avatar_path, cm.avatar_url, cm.content, cm.url_preview_json, cm.reply_to_json,
            cm.protection_mode, cm.protection_version, cm.protection_key_epoch, cm.protection_envelope_json, cm.client_message_id,
            cm.message_type, cm.file_size, cm.mime_type, cm.original_name, cm.edited_at, cm.sent_at,
            u.role AS author_role,
            0 AS author_is_owner
     FROM community_messages cm
     LEFT JOIN users u ON u.id = cm.user_id
     WHERE cm.scope = 'community' AND COALESCE(cm.is_deleted, 0) = 0
     ORDER BY cm.sent_at ASC LIMIT 120"
);
$rawCommunityMessages = $stmt->fetchAll();
$communityReactions = community_reactions_for($pdo, array_map(fn(array $m): int => (int)$m['id'], $rawCommunityMessages));
$communityMessages = array_map(
    fn(array $m): array => community_message_payload(
        $pdo,
        (int)$user['id'],
        $m,
        'community',
        $communityReactions
    ),
    $rawCommunityMessages
);

$linkMessages = [];
$relationshipChat = null;
$initialLinkAccess = avatar_relationship_chat_access(
    $pdo,
    (int)$session['id'],
    (int)$participant['id']
);
$linkConversationId = (string)($initialLinkAccess['conversation_id'] ?? '');
$linkHistory = avatar_relationship_transaction($pdo, function() use (
    $pdo,
    $session,
    $participant,
    $linkConversationId,
    $roomOwnerId,
    $user
): array {
    $access = $linkConversationId !== ''
        ? avatar_relationship_chat_access(
            $pdo,
            (int)$session['id'],
            (int)$participant['id'],
            $linkConversationId,
            0,
            true
        )
        : null;
    if (!$access) return ['access' => null, 'messages' => []];
    $stmt = $pdo->prepare(
        "SELECT cm.id, cm.participant_id, cm.user_id, cm.display_name, cm.avatar_path, cm.avatar_url, cm.content, cm.url_preview_json, cm.reply_to_json,
                cm.protection_mode, cm.protection_version, cm.protection_key_epoch, cm.protection_envelope_json, cm.client_message_id,
                cm.message_type, cm.file_size, cm.mime_type, cm.original_name, cm.edited_at, cm.sent_at, cm.link_key,
                u.role AS author_role,
                CASE WHEN cm.user_id = ? THEN 1 ELSE 0 END AS author_is_owner
           FROM community_messages cm
           LEFT JOIN users u ON u.id = cm.user_id
          WHERE cm.scope = 'link' AND cm.session_id = ? AND cm.link_key = ?
            AND cm.id > ? AND COALESCE(cm.is_deleted, 0) = 0
            AND cm.sent_at > COALESCE((
              SELECT cleared_at FROM private_message_clears
               WHERE user_id = ? AND scope = 'link' AND session_id = ? AND link_key = ?
               LIMIT 1
            ), '0000-01-01 00:00:00')
          ORDER BY cm.sent_at ASC, cm.id ASC LIMIT 120"
    );
    $stmt->execute([
        $roomOwnerId,
        (int)$session['id'],
        $access['conversation_id'],
        $access['visible_after_message_id'],
        (int)$user['id'],
        (int)$session['id'],
        $access['conversation_id'],
    ]);
    return ['access' => $access, 'messages' => $stmt->fetchAll()];
});
if ($linkHistory['access']) {
    $access = $linkHistory['access'];
    $rawLinkMessages = $linkHistory['messages'];
    $linkReactions = community_reactions_for($pdo, array_map(fn(array $m): int => (int)$m['id'], $rawLinkMessages));
    $linkMessages = array_map(
        fn(array $m): array => community_message_payload(
            $pdo,
            (int)$user['id'],
            $m,
            'link',
            $linkReactions
        ),
        $rawLinkMessages
    );
    $relationshipChat = [
        'relationshipId' => $access['relationship_id'],
        'relationshipVersion' => $access['relationship_version'],
        'conversationId' => $access['conversation_id'],
        'visibleAfterMessageId' => $access['visible_after_message_id'],
        'active' => true,
    ];
}

$stmt = $pdo->prepare('SELECT link_key, icon_name FROM link_icons WHERE session_id = ?');
$stmt->execute([(int)$session['id']]);
$linkIcons = [];
foreach ($stmt->fetchAll() as $row) {
    $linkIcons[$row['link_key']] = $row['icon_name'] ?: 'plus';
}

$dmLeft = 'dm:' . (int)$user['id'] . ':%';
$dmRight = 'dm:%:' . (int)$user['id'];
$stmt = $pdo->prepare(
    "SELECT cm.id, cm.participant_id, cm.user_id, cm.display_name, cm.avatar_path, cm.avatar_url, cm.content, cm.url_preview_json, cm.reply_to_json,
            cm.protection_mode, cm.protection_version, cm.protection_key_epoch, cm.protection_envelope_json, cm.client_message_id,
            cm.message_type, cm.file_size, cm.mime_type, cm.original_name, cm.edited_at, cm.sent_at, cm.link_key,
            u.role AS author_role,
            0 AS author_is_owner
     FROM community_messages cm
     LEFT JOIN users u ON u.id = cm.user_id
     WHERE cm.scope = 'dm' AND COALESCE(cm.is_deleted, 0) = 0 AND (cm.link_key LIKE ? OR cm.link_key LIKE ?)
       AND cm.sent_at > COALESCE((
         SELECT cleared_at FROM private_message_clears
          WHERE user_id = ? AND scope = 'dm' AND session_id = 0 AND link_key = cm.link_key
          LIMIT 1
       ), '0000-01-01 00:00:00')
     ORDER BY cm.sent_at ASC LIMIT 160"
);
$stmt->execute([$dmLeft, $dmRight, (int)$user['id']]);
$rawDmMessages = $stmt->fetchAll();
$dmReactions = community_reactions_for($pdo, array_map(fn(array $m): int => (int)$m['id'], $rawDmMessages));
$dmMessages = array_map(function(array $m) use ($user, $dmReactions, $pdo): array {
    $ids = explode(':', (string)$m['link_key']);
    $a = (int)($ids[1] ?? 0);
    $b = (int)($ids[2] ?? 0);
    $partnerId = $a === (int)$user['id'] ? $b : $a;
    return community_message_payload(
        $pdo,
        (int)$user['id'],
        $m,
        'dm',
        $dmReactions,
        $partnerId
    );
}, $rawDmMessages);

$dmPartnerIds = array_values(array_unique(array_filter(array_map(fn(array $m): int => (int)$m['partner_user_id'], $dmMessages))));
$dmUsers = [];
if ($dmPartnerIds) {
    $placeholders = implode(',', array_fill(0, count($dmPartnerIds), '?'));
    $stmt = $pdo->prepare("SELECT id, display_name, avatar_path FROM users WHERE id IN ($placeholders)");
    $stmt->execute($dmPartnerIds);
    $dmUsers = array_map(fn(array $u): array => [
        'id' => (int)$u['id'],
        'user_id' => (int)$u['id'],
        'display_name' => $u['display_name'],
        'avatar_url' => resolve_avatar($u['avatar_path']),
    ], $stmt->fetchAll());
}

$lastCommunityEventId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM community_events')->fetchColumn();
$stmt = $pdo->prepare('SELECT blocked_user_id FROM user_blocks WHERE blocker_user_id = ?');
$stmt->execute([(int)$user['id']]);
$blockedUserIds = array_map(fn(array $row): int => (int)$row['blocked_user_id'], $stmt->fetchAll());
$mutedUsers = moderation_safety_mute_projection($pdo, (int)$user['id']);
$roomEffects = array_values(room_effect_catalog());
$activeRoomEffect = active_room_effect($pdo, (int)$session['id']);
$relationships = avatar_relationship_payloads_for_session(
    $pdo,
    (int)$session['id'],
    (int)$participant['id']
);
$relationshipRepairDiagnostics = avatar_relationship_repair($pdo, ['session_id' => (int)$session['id'], 'apply' => false]);
$relationshipDivergence = $relationshipRepairDiagnostics['actions'] ?? [];

require_once __DIR__ . '/../includes/chat_extras.php';
$roomConfig = [
    'extras' => chat_extras_snapshot($pdo,(int)$session['id'],(int)$user['id']),
    'roomId' => (int)$room['id'],
    'roomPublicId' => $room['public_id'],
    'roomName' => $room['name'],
    'backgroundThumbPath' => $room['background_thumb_path'] ?? null,
    'isRoomOwner' => (int)$room['owner_id'] === (int)$user['id'],
    'isInstallationOwner' => !empty($authorContext['is_installation_owner']),
    'importantMessagePermissions' => [
        'room' => can_send_important_message($pdo, $authorContext, 'room'),
        'community' => can_send_important_message($pdo, $authorContext, 'community'),
    ],
    'canEditRoom' => (int)$room['owner_id'] === (int)$user['id'] || in_array($user['role'] ?? 'user', ['admin', 'developer'], true),
    'canUseHostTools' => $canModerateMessages,
    'canModerateMessages' => $canModerateMessages,
    'canCommunityEject' => can_community_eject($user),
    'roomEffects' => $roomEffects,
    'activeRoomEffect' => $activeRoomEffect,
    'gifPicker' => [
        'enabled' => app_setting($pdo, 'gif_giphy_api_key') !== '' || app_setting($pdo, 'gif_klipy_api_key') !== '' || app_setting($pdo, 'gif_tenor_api_key') !== '',
        'defaultProvider' => in_array(app_setting($pdo, 'gif_default_provider', 'giphy'), ['giphy', 'klipy', 'tenor'], true) ? app_setting($pdo, 'gif_default_provider', 'giphy') : 'giphy',
        'providers' => [
            'giphy' => app_setting($pdo, 'gif_giphy_api_key') !== '',
            'klipy' => app_setting($pdo, 'gif_klipy_api_key') !== '',
            'tenor' => app_setting($pdo, 'gif_tenor_api_key') !== '',
        ],
    ],
    'myRole' => $user['role'] ?? 'user',
    'blockedUserIds' => $blockedUserIds,
    'mutedUsers' => $mutedUsers,
    'sessionId' => $session['public_id'],
    'myParticipantId' => (int)$participant['id'],
    'myUserId' => (int)$user['id'],
    'myJoinToken' => $participant['join_token'],
    'windowId' => $windowId,
    'multipleWindows' => room_window_state((int)$user['id'], static fn($s) => count($s['windows']) > 1),
    'lastEventId' => $lastEventId,
    'transport' => transport_policy_projection($pdo),
    'participants' => $participants,
    'relationships' => $relationships,
    'relationshipDiagnostics' => [
        'persistence' => [
            'relationshipCount' => count($relationships),
            'divergenceCount' => count($relationshipDivergence),
            'divergence' => $relationshipDivergence,
            'summary' => $relationshipRepairDiagnostics['summary'] ?? [],
            'repairMode' => 'dry_run',
            'repairAvailable' => true,
            'writeStrategy' => 'group-membership-authoritative-with-legacy-pair-projection',
        ],
    ],
    'gesturePart3' => [
        'features' => gesture_part3_feature_flags($pdo),
        'preferences' => gesture_catalog_preferences_payload($pdo, (int)$user['id']),
    ],
    'gesturePart4' => [
        'features' => gesture_part4_feature_flags($pdo),
        'extension' => first_party_extension_status($pdo, 'gesture-maker'),
        'packageSchema' => GESTURE_PACKAGE_SCHEMA,
        'packageVersion' => GESTURE_PACKAGE_VERSION,
    ],
    'gestureCapabilities' => gesture_capability_policy($pdo),
    'messageProtection' => [
        'protocol' => MESSAGE_PROTECTION_PROTOCOL,
        'room' => message_protection_policy($pdo, 'room', (string)(int)$session['id']),
        'community' => message_protection_policy($pdo, 'community', 'community'),
        'link' => $linkConversationId !== ''
            ? message_protection_policy($pdo, 'link', $linkConversationId)
            : null,
        'dm' => array_values(array_map(
            fn(array $dm): array => message_protection_policy(
                $pdo,
                'dm',
                dm_key_for((int)$user['id'], (int)$dm['user_id'])
            ),
            $dmUsers
        )),
        'e2eeSupportedMessageTypes' => MESSAGE_PROTECTION_E2EE_TYPES,
        'noStaffBackdoor' => true,
    ],
    'messages' => $messages,
    'communityMessages' => $communityMessages,
    'linkMessages' => $linkMessages,
    'relationshipChat' => $relationshipChat,
    'linkIcons' => $linkIcons,
    'linkIconCatalog' => link_icon_catalog($pdo),
    'dmMessages' => $dmMessages,
    'dmUsers' => $dmUsers,
    'lastCommunityEventId' => $lastCommunityEventId,
    'avatarPresets' => avatar_presets(),
    'avatarSizePolicy' => avatar_size_policy($pdo),
    'danceCapability' => avatar_dance_capability_policy($pdo),
    'webcamCapability' => webcam_capability($pdo),
    'voiceWebcamPolicy' => optional_core_voice_webcam_policy($pdo),
    'voiceWebcamPreferences' => voice_webcam_preferences($pdo, (int)$user['id']),
    'webcamViewerPreferences' => webcam_viewer_preferences($pdo, (int)$user['id']),
    'avatarVisibilityPreferences' => avatar_visibility_preferences($pdo, (int)$user['id']),
    'nameplateVisibilityPreferences' => nameplate_visibility_preferences($pdo, (int)$user['id']),
    'p2pAvatarPolicy' => p2p_avatar_policy($pdo, true),
    'p2pTransferPolicy' => p2p_transfer_account_policy($pdo, (int)$user['id']),
    'serverMediaPolicy' => server_media_policy($pdo),
    'backgroundPath' => $room['background_path'],
    'backgroundMime' => $room['background_mime'],
    'backgroundTile' => !empty($room['import_url']) && !empty($room['background_path']) && !str_starts_with((string)$room['background_mime'], 'video/'),
    'importUrl' => $room['import_url'] ?? null,
    'importLayout' => !empty($room['import_layout_json']) ? json_decode((string)$room['import_layout_json'], true) : null,
    'musicPlaylist' => !empty($room['music_playlist_json']) ? json_decode((string)$room['music_playlist_json'], true) : [],
    'liveWebsiteRoom' => live_website_room_projection($pdo, (int)$room['id'], (int)$user['id']),
];
json_out(avatar_visibility_project_payload($pdo, (int)$user['id'], $roomConfig));
