<?php
// ============================================================
// Flying Pigs Chat - solo bots
// If you are the only real member in the sty, you can add bots
// to listen to. A bot is a real roster member (never a Silent
// Key, never you) played by the server: it appears in the
// online list flagged as a bot, and its messages are stored in
// the normal messages table, so they arrive through the usual
// poll and key out in Morse one at a time, hidden behind
// stars, exactly like a real member's messages.
//
// No cron job or daemon: bot messages are generated
// opportunistically while the owner's browser polls or sends
// heartbeats. Bots leave when the owner turns them off, when
// the owner leaves / is booted, or when a second real member
// joins the room.
// ============================================================
require_once __DIR__ . '/db.php';

// Bot personas: callsigns on the club roster (all verified
// living members in members.csv). Leaders first, then a few
// regulars from the demo room's starter crowd.
function fpchat_bot_pool() {
    return array('N8IE', 'KB9BVN', 'W0EB', 'K3TEA', 'NY4G',
                 'K7QB', 'N4SO', 'W0PWE', 'KB8LFA');
}

// General sty chatter (same lines as the demo room).
function fpchat_bot_chatter() {
    return array(
        'GE ALL - JUST GOT THE COFFEE ON IN THE STY',
        'HW CPI HR? RUNNING THE QMX PLUS AT 5W',
        'ANT HR IS AN EFHW UP ABT 30 FT - WORKS FB',
        'WX HR IS CLEAR ES 58F - GREAT NITE FER 40M',
        'ANYONE ELSE COPY THE BAND OPENING UP?',
        'CQ FP CQ FP - LOOKING FER MORE PIGGIES',
        'OINK OINK - THAT LAST ONE WAS A PILEUP',
        'RIG TONITE IS THE OLD FAITHFUL - STILL PERKING',
        'JUST LOGGED MY 200TH FP QSO THIS YEAR',
        'BAND SOUNDS QUIET - GOOD NITE TO RAGCHEW',
        'MY DOG KEEPS STEPPING ON THE PADDLE HI HI',
        'TU FER THE CHAT - STY IS WARM TONITE',
        'QRP ES LOVING IT - 5W ES A WIRE',
        'WHO IS COPYING ME BEST OUT THERE?',
        'DINNER WAS CORN AGAIN - LIVING THE PIG LIFE',
        '73 ES OINK TO ALL IN THE STY',
    );
}

// Short answers used when the owner has just sent a message.
function fpchat_bot_replies() {
    return array(
        'R R - SOLID CPI HR OM',
        'TU FER THE CALL - UR 599 HR',
        'FB CPI - WELCOME TO THE STY',
        'RRR - GOT IT ALL, NICE FIST',
        'OINK! GOOD TO HEAR U IN THE ROOM',
    );
}

// How many REAL members are in the room (bots do not count).
function fpchat_real_count(PDO $pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM presence WHERE is_bot = 0"
    )->fetchColumn();
}

function fpchat_bot_room(PDO $pdo, $ownerCall) {
    $stmt = $pdo->prepare("SELECT * FROM bot_rooms WHERE owner_callsign = :c");
    $stmt->execute(array(':c' => $ownerCall));
    $row = $stmt->fetch();
    return $row ? $row : null;
}

function fpchat_bot_calls($room) {
    if (!$room || trim((string)$room['bot_calls']) === '') return array();
    return array_values(array_filter(array_map('trim',
        explode(',', $room['bot_calls']))));
}

// Remove one owner's bots: their presence rows and bot state.
function fpchat_bots_remove(PDO $pdo, $ownerCall) {
    $room = fpchat_bot_room($pdo, $ownerCall);
    if ($room) {
        $del = $pdo->prepare(
            "DELETE FROM presence WHERE is_bot = 1 AND callsign = :c");
        foreach (fpchat_bot_calls($room) as $bc) {
            $del->execute(array(':c' => $bc));
        }
    }
    $stmt = $pdo->prepare("DELETE FROM bot_rooms WHERE owner_callsign = :c");
    $stmt->execute(array(':c' => $ownerCall));
}

// Remove every bot whose owner is no longer in the room.
function fpchat_bots_cleanup_orphans(PDO $pdo) {
    $rooms = $pdo->query("SELECT * FROM bot_rooms")->fetchAll();
    $chk = $pdo->prepare(
        "SELECT COUNT(*) FROM presence WHERE callsign = :c AND is_bot = 0");
    foreach ($rooms as $room) {
        $chk->execute(array(':c' => $room['owner_callsign']));
        if ((int)$chk->fetchColumn() === 0) {
            fpchat_bots_remove($pdo, $room['owner_callsign']);
        }
    }
}

// Turn bots on for $ownerCall. The caller (api.php) has already
// checked the owner is the only real member present. Returns
// the list of bot callsigns, or null if none could be picked.
function fpchat_bots_enable(PDO $pdo, $ownerCall, $count) {
    $now = time();
    $count = max(1, min(FPCHAT_BOTS_MAX_COUNT, (int)$count));
    // Candidates: pool members who are on the roster, alive,
    // not the owner, and not already in the room for real.
    $pool = fpchat_bot_pool();
    shuffle($pool);
    $picked = array();
    $memberStmt = $pdo->prepare(
        "SELECT * FROM members WHERE callsign = :c AND is_sk = 0");
    $presStmt = $pdo->prepare(
        "SELECT is_bot FROM presence WHERE callsign = :c");
    foreach ($pool as $call) {
        if (count($picked) >= $count) break;
        if ($call === $ownerCall) continue;
        $memberStmt->execute(array(':c' => $call));
        $member = $memberStmt->fetch();
        if (!$member) continue;
        $presStmt->execute(array(':c' => $call));
        $pres = $presStmt->fetch();
        if ($pres && (int)$pres['is_bot'] === 0) continue; // here for real
        $picked[] = $member;
    }
    if (!$picked) return null;
    fpchat_bots_remove($pdo, $ownerCall); // clear any old set
    $ins = $pdo->prepare(
        "INSERT INTO presence (callsign, fpn, session_id, joined_at, last_seen, last_active, is_bot)
         VALUES (:c, :f, :s, :t, :t, :t, 1)
         ON CONFLICT(callsign) DO UPDATE SET
           fpn = excluded.fpn, session_id = excluded.session_id,
           joined_at = excluded.joined_at, last_seen = excluded.last_seen,
           last_active = excluded.last_active, is_bot = 1");
    $calls = array();
    foreach ($picked as $member) {
        $ins->execute(array(
            ':c' => $member['callsign'],
            ':f' => fpchat_neg_fp($member['fpn']),
            ':s' => 'bot:' . $ownerCall,
            ':t' => $now,
        ));
        $calls[] = $member['callsign'];
    }
    $stmt = $pdo->prepare(
        "INSERT INTO bot_rooms (owner_callsign, bot_calls, next_msg_at, next_is_reply, last_line, created_at)
         VALUES (:c, :b, :n, 0, -1, :t)
         ON CONFLICT(owner_callsign) DO UPDATE SET
           bot_calls = excluded.bot_calls, next_msg_at = excluded.next_msg_at,
           next_is_reply = 0, last_line = -1, created_at = excluded.created_at");
    $stmt->execute(array(
        ':c' => $ownerCall,
        ':b' => implode(',', $calls),
        ':n' => $now + FPCHAT_BOTS_FIRST_DELAY_SECONDS,
        ':t' => $now,
    ));
    return $calls;
}

// Post one due bot message for this owner, if one is due.
// Keeps the speaking bot's presence fresh so it never looks
// idle, and schedules the next message at a random gap.
function fpchat_bots_maybe_post(PDO $pdo, $ownerCall) {
    $room = fpchat_bot_room($pdo, $ownerCall);
    if (!$room) return;
    $now = time();
    if ($now < (int)$room['next_msg_at']) return;
    $calls = fpchat_bot_calls($room);
    if (!$calls) { fpchat_bots_remove($pdo, $ownerCall); return; }
    $call = $calls[array_rand($calls)];
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c");
    $stmt->execute(array(':c' => $call));
    $member = $stmt->fetch();
    if (!$member) { fpchat_bots_remove($pdo, $ownerCall); return; }
    $isReply = (int)$room['next_is_reply'] === 1;
    $lines = $isReply ? fpchat_bot_replies() : fpchat_bot_chatter();
    // Avoid sending the same line twice in a row.
    $idx = (int)$room['last_line'];
    if (count($lines) > 1) {
        do { $pick = array_rand($lines); } while ($pick === $idx);
        $idx = $pick;
    } else {
        $idx = 0;
    }
    $ins = $pdo->prepare(
        "INSERT INTO messages (fpn, callsign, body, created_at)
         VALUES (:f, :c, :b, :t)");
    $ins->execute(array(
        ':f' => fpchat_neg_fp($member['fpn']),
        ':c' => $call,
        ':b' => $lines[$idx],
        ':t' => $now,
    ));
    $upd = $pdo->prepare(
        "UPDATE presence SET last_seen = :t, last_active = :t
         WHERE callsign = :c AND is_bot = 1");
    $upd->execute(array(':t' => $now, ':c' => $call));
    $gap = rand(FPCHAT_BOTS_GAP_MIN_SECONDS, FPCHAT_BOTS_GAP_MAX_SECONDS);
    $stmt = $pdo->prepare(
        "UPDATE bot_rooms SET next_msg_at = :n, next_is_reply = 0, last_line = :l
         WHERE owner_callsign = :c");
    $stmt->execute(array(':n' => $now + $gap, ':l' => $idx, ':c' => $ownerCall));
}

// The owner just sent a message: bring a bot reply forward.
function fpchat_bots_schedule_reply(PDO $pdo, $ownerCall) {
    $room = fpchat_bot_room($pdo, $ownerCall);
    if (!$room) return;
    $when = time() + rand(FPCHAT_BOTS_REPLY_MIN_SECONDS,
                          FPCHAT_BOTS_REPLY_MAX_SECONDS);
    if ((int)$room['next_msg_at'] > $when) {
        $stmt = $pdo->prepare(
            "UPDATE bot_rooms SET next_msg_at = :n, next_is_reply = 1
             WHERE owner_callsign = :c");
        $stmt->execute(array(':n' => $when, ':c' => $ownerCall));
    }
}

// Keep an owner's bots in step with the room, called on poll
// and heartbeat: bots only stay while their owner is the ONLY
// real member present. A second real member joining removes
// them (and their state), so they never crowd a real chat.
function fpchat_bots_sync(PDO $pdo, $ownerCall) {
    fpchat_bots_cleanup_orphans($pdo);
    $room = fpchat_bot_room($pdo, $ownerCall);
    if (!$room) return;
    if (fpchat_real_count($pdo) !== 1) {
        fpchat_bots_remove($pdo, $ownerCall);
        return;
    }
    fpchat_bots_maybe_post($pdo, $ownerCall);
}

// Bot status for the API responses the browser renders from.
function fpchat_bots_status(PDO $pdo, $ownerCall) {
    $room = $ownerCall ? fpchat_bot_room($pdo, $ownerCall) : null;
    $calls = $room ? fpchat_bot_calls($room) : array();
    $real = fpchat_real_count($pdo);
    return array(
        'alone'      => $real === 1,
        'real_count' => $real,
        'enabled'    => $room !== null && count($calls) > 0,
        'bots'       => $calls,
        'max'        => FPCHAT_BOTS_MAX_COUNT,
        'default'    => FPCHAT_BOTS_DEFAULT_COUNT,
    );
}
