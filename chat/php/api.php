<?php
// ============================================================
// Flying Pigs Chat - JSON API
// Actions (POST): login, logout, heartbeat, send, poll
// The frontend polls; there are no websockets.
// ============================================================
require_once __DIR__ . '/db.php';

session_start();
header('Content-Type: application/json; charset=utf-8');

function fpchat_out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function fpchat_now() { return time(); }

// Remove presence rows that should no longer be in the room:
//  - idle past the boot limit (booted)
//  - heartbeat gone stale (browser vanished)
// Returns true if the given callsign was booted for idleness.
function fpchat_prune_presence(PDO $pdo, $exceptCall = null) {
    $now = fpchat_now();
    $booted = false;
    if ($exceptCall !== null) {
        $stmt = $pdo->prepare("SELECT last_active FROM presence WHERE callsign = :c");
        $stmt->execute(array(':c' => $exceptCall));
        $row = $stmt->fetch();
        if ($row && ($now - (int)$row['last_active']) > FPCHAT_IDLE_BOOT_SECONDS) {
            $booted = true;
        }
    }
    $stmt = $pdo->prepare("DELETE FROM presence WHERE last_active < :boot OR last_seen < :stale");
    $stmt->execute(array(
        ':boot'  => $now - FPCHAT_IDLE_BOOT_SECONDS,
        ':stale' => $now - FPCHAT_HEARTBEAT_STALE_SECONDS,
    ));
    if (FPCHAT_MESSAGE_RETENTION_DAYS > 0) {
        $stmt = $pdo->prepare("DELETE FROM messages WHERE created_at < :cutoff");
        $stmt->execute(array(':cutoff' => $now - FPCHAT_MESSAGE_RETENTION_DAYS * 86400));
    }
    return $booted;
}

function fpchat_online_list(PDO $pdo) {
    $now = fpchat_now();
    $rows = $pdo->query(
        "SELECT p.callsign, p.fpn, p.last_active, m.firstname, m.state, m.is_admin
         FROM presence p JOIN members m ON m.fpn = p.fpn
         ORDER BY m.is_admin DESC, p.callsign ASC"
    )->fetchAll();
    $online = array();
    foreach ($rows as $r) {
        $online[] = array(
            'call'  => $r['callsign'],
            'fp'    => (int)$r['fpn'],
            'name'  => $r['firstname'],
            'state' => $r['state'],
            'admin' => (int)$r['is_admin'] === 1,
            'idle'  => ($now - (int)$r['last_active']) > FPCHAT_IDLE_MARK_SECONDS,
        );
    }
    return $online;
}

function fpchat_require_login() {
    if (empty($_SESSION['fpchat_call'])) {
        fpchat_out(array('ok' => false, 'error' => 'not_logged_in', 'booted' => true), 401);
    }
    return $_SESSION['fpchat_call'];
}

$action = isset($_POST['action']) ? $_POST['action'] : '';
$pdo = fpchat_db();
$now = fpchat_now();

// ------------------------------------------------------------
// login: verify callsign + FP number against the roster
// ------------------------------------------------------------
if ($action === 'login') {
    $call = fpchat_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
    $fp   = isset($_POST['fp']) ? preg_replace('/\D/', '', $_POST['fp']) : '';
    if ($call === '' || $fp === '') {
        fpchat_out(array('ok' => false, 'error' => 'Enter both your callsign and your FP number.'), 400);
    }
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND fpn = :f");
    $stmt->execute(array(':c' => $call, ':f' => (int)$fp));
    $member = $stmt->fetch();
    if (!$member) {
        fpchat_out(array('ok' => false, 'error' => 'That callsign and FP number do not match the club roster. Check your FP number and try again.'), 403);
    }
    if ((int)$member['is_sk'] === 1) {
        fpchat_out(array('ok' => false, 'error' => $call . ' is a Silent Key. This shack is for the living, OM - 73 and rest easy.'), 403);
    }
    session_regenerate_id(true);
    $_SESSION['fpchat_call'] = $member['callsign'];
    $_SESSION['fpchat_fpn']  = (int)$member['fpn'];

    fpchat_prune_presence($pdo);
    $stmt = $pdo->prepare(
        "INSERT INTO presence (callsign, fpn, session_id, joined_at, last_seen, last_active)
         VALUES (:c, :f, :s, :t, :t, :t)
         ON CONFLICT(callsign) DO UPDATE SET
           fpn = excluded.fpn, session_id = excluded.session_id,
           joined_at = excluded.joined_at, last_seen = excluded.last_seen,
           last_active = excluded.last_active"
    );
    $stmt->execute(array(
        ':c' => $member['callsign'],
        ':f' => (int)$member['fpn'],
        ':s' => session_id(),
        ':t' => $now,
    ));

    // Recent history so a new arrival can catch up.
    $stmt = $pdo->prepare(
        "SELECT id, callsign, fpn, body, created_at FROM messages ORDER BY id DESC LIMIT :n"
    );
    $stmt->bindValue(':n', FPCHAT_HISTORY_COUNT, PDO::PARAM_INT);
    $stmt->execute();
    $history = array_reverse($stmt->fetchAll());

    fpchat_out(array(
        'ok'       => true,
        'you'      => array(
            'call'  => $member['callsign'],
            'fp'    => (int)$member['fpn'],
            'name'  => $member['firstname'],
            'state' => $member['state'],
            'admin' => (int)$member['is_admin'] === 1,
        ),
        'history'  => $history,
        'last_id'  => count($history) ? (int)$history[count($history) - 1]['id'] : 0,
        'online'   => fpchat_online_list($pdo),
        'timeouts' => array(
            'idle_mark' => FPCHAT_IDLE_MARK_SECONDS,
            'idle_boot' => FPCHAT_IDLE_BOOT_SECONDS,
        ),
    ));
}

// ------------------------------------------------------------
// logout
// ------------------------------------------------------------
if ($action === 'logout') {
    $call = fpchat_require_login();
    $stmt = $pdo->prepare("DELETE FROM presence WHERE callsign = :c AND session_id = :s");
    $stmt->execute(array(':c' => $call, ':s' => session_id()));
    $_SESSION = array();
    session_destroy();
    fpchat_out(array('ok' => true));
}

// ------------------------------------------------------------
// heartbeat: browser says "still here". The 'active' flag is
// 1 only if the member actually interacted since the last
// heartbeat; only then does last_active move. This is what
// drives idle marking and idle booting.
// ------------------------------------------------------------
if ($action === 'heartbeat') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        $_SESSION = array();
        session_destroy();
        fpchat_out(array('ok' => false, 'error' => 'idle_boot', 'booted' => true));
    }
    $active = (isset($_POST['active']) && $_POST['active'] === '1');
    if ($active) {
        $stmt = $pdo->prepare("UPDATE presence SET last_seen = :t, last_active = :t WHERE callsign = :c AND session_id = :s");
    } else {
        $stmt = $pdo->prepare("UPDATE presence SET last_seen = :t WHERE callsign = :c AND session_id = :s");
    }
    $stmt->execute(array(':t' => $now, ':c' => $call, ':s' => session_id()));
    if ($stmt->rowCount() === 0) {
        fpchat_out(array('ok' => false, 'error' => 'presence_gone', 'booted' => true));
    }
    fpchat_out(array('ok' => true, 'online' => fpchat_online_list($pdo)));
}

// ------------------------------------------------------------
// send: store a message (sending counts as activity)
// ------------------------------------------------------------
if ($action === 'send') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        $_SESSION = array();
        session_destroy();
        fpchat_out(array('ok' => false, 'error' => 'idle_boot', 'booted' => true));
    }
    $body = trim(isset($_POST['body']) ? $_POST['body'] : '');
    if ($body === '') {
        fpchat_out(array('ok' => false, 'error' => 'empty'), 400);
    }
    // Byte-length cap: strlen/substr instead of mb_* so the
    // chat does not depend on the mbstring extension.
    if (strlen($body) > FPCHAT_MAX_MESSAGE_CHARS) {
        $body = substr($body, 0, FPCHAT_MAX_MESSAGE_CHARS);
    }
    $stmt = $pdo->prepare(
        "INSERT INTO messages (fpn, callsign, body, created_at) VALUES (:f, :c, :b, :t)"
    );
    $stmt->execute(array(
        ':f' => (int)$_SESSION['fpchat_fpn'],
        ':c' => $call,
        ':b' => $body,
        ':t' => $now,
    ));
    $stmt = $pdo->prepare("UPDATE presence SET last_seen = :t, last_active = :t WHERE callsign = :c AND session_id = :s");
    $stmt->execute(array(':t' => $now, ':c' => $call, ':s' => session_id()));
    fpchat_out(array('ok' => true, 'id' => (int)$pdo->lastInsertId()));
}

// ------------------------------------------------------------
// poll: new messages since 'after', plus the online list.
// If this member has been booted for idleness, say so and
// end their session.
// ------------------------------------------------------------
if ($action === 'poll') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        $_SESSION = array();
        session_destroy();
        fpchat_out(array('ok' => false, 'error' => 'idle_boot', 'booted' => true));
    }
    $after = isset($_POST['after']) ? (int)$_POST['after'] : 0;
    $stmt = $pdo->prepare(
        "SELECT id, callsign, fpn, body, created_at FROM messages WHERE id > :a ORDER BY id ASC LIMIT 200"
    );
    $stmt->execute(array(':a' => $after));
    $msgs = $stmt->fetchAll();
    $lastId = $after;
    foreach ($msgs as $m) { $lastId = max($lastId, (int)$m['id']); }

    $stmt = $pdo->prepare("SELECT last_active FROM presence WHERE callsign = :c AND session_id = :s");
    $stmt->execute(array(':c' => $call, ':s' => session_id()));
    $me = $stmt->fetch();
    if (!$me) {
        fpchat_out(array('ok' => false, 'error' => 'presence_gone', 'booted' => true));
    }
    fpchat_out(array(
        'ok'       => true,
        'messages' => $msgs,
        'last_id'  => $lastId,
        'online'   => fpchat_online_list($pdo),
        'you_idle' => ($now - (int)$me['last_active']) > FPCHAT_IDLE_MARK_SECONDS,
        'idle_in'  => FPCHAT_IDLE_BOOT_SECONDS - ($now - (int)$me['last_active']),
    ));
}

fpchat_out(array('ok' => false, 'error' => 'unknown_action'), 400);
