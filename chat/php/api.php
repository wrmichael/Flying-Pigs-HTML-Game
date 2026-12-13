<?php
// ============================================================
// Flying Pigs Chat - JSON API
// Actions (POST): login, register_javelina, session, logout,
// heartbeat, send, poll, bots
// The frontend polls; there are no websockets.
// ============================================================
require_once __DIR__ . '/bots.php';

fpchat_session_start();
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
    // Real members only: bot rows are never idle-booted or
    // staleness-pruned here - bots.php owns their lifecycle.
    $stmt = $pdo->prepare("DELETE FROM presence WHERE is_bot = 0 AND (last_active < :boot OR last_seen < :stale)");
    $stmt->execute(array(
        ':boot'  => $now - FPCHAT_IDLE_BOOT_SECONDS,
        ':stale' => $now - FPCHAT_HEARTBEAT_STALE_SECONDS,
    ));
    // Bots whose owner has left the room go with them.
    fpchat_bots_cleanup_orphans($pdo);
    if (FPCHAT_MESSAGE_RETENTION_DAYS > 0) {
        $stmt = $pdo->prepare("DELETE FROM messages WHERE created_at < :cutoff");
        $stmt->execute(array(':cutoff' => $now - FPCHAT_MESSAGE_RETENTION_DAYS * 86400));
    }
    return $booted;
}

function fpchat_online_list(PDO $pdo) {
    $now = fpchat_now();
    // LEFT JOIN: a Javelina has no roster row (fpn 0), so an
    // inner join would drop them from the list. Join on
    // callsign AND fpn so a duplicated FP number (FP#-2421,
    // FP#-3908) still shows the right member for each seat.
    $rows = $pdo->query(
        "SELECT p.callsign, p.fpn, p.last_active, p.is_bot, p.is_javelina,
                m.firstname, m.state, m.is_admin
         FROM presence p LEFT JOIN members m
           ON m.callsign = p.callsign AND (m.fpn = p.fpn OR m.fpn = -p.fpn)
         ORDER BY m.is_admin DESC, p.callsign ASC"
    )->fetchAll();
    $online = array();
    foreach ($rows as $r) {
        $isBot = (int)$r['is_bot'] === 1;
        $isJav = (int)$r['is_javelina'] === 1;
        $online[] = array(
            'call'     => $r['callsign'],
            'fp'       => fpchat_neg_fp($r['fpn']),
            'name'     => $r['firstname'] === null ? '' : $r['firstname'],
            'state'    => $r['state'] === null ? '' : $r['state'],
            'admin'    => (int)$r['is_admin'] === 1,
            'bot'      => $isBot,
            'javelina' => $isJav,
            'idle'     => !$isBot && ($now - (int)$r['last_active']) > FPCHAT_IDLE_MARK_SECONDS,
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

// Put a member (or Javelina) in the room. One seat per
// callsign; logging in for real takes the seat back from a
// bot of the same callsign, and from any older session.
function fpchat_enter_room(PDO $pdo, $call, $fpn, $isJavelina) {
    $now = fpchat_now();
    fpchat_prune_presence($pdo);
    $stmt = $pdo->prepare(
        "INSERT INTO presence (callsign, fpn, session_id, joined_at, last_seen, last_active, is_bot, is_javelina)
         VALUES (:c, :f, :s, :t, :t, :t, 0, :j)
         ON CONFLICT(callsign) DO UPDATE SET
           fpn = excluded.fpn, session_id = excluded.session_id,
           joined_at = excluded.joined_at, last_seen = excluded.last_seen,
           last_active = excluded.last_active, is_bot = 0, is_javelina = excluded.is_javelina"
    );
    $stmt->execute(array(
        ':c' => $call,
        ':f' => fpchat_neg_fp($fpn), // stored negative; 0 stays 0
        ':s' => session_id(),
        ':t' => $now,
        ':j' => $isJavelina ? 1 : 0,
    ));
}

// The payload a successful login (or a session resume)
// returns: who you are, recent history, who is online,
// bot status and the timeouts. Shared by the login and
// session actions so both enter the room the same way.
function fpchat_login_payload(PDO $pdo, $call, $fpn, $isJavelina, $name, $state, $isAdmin) {
    $stmt = $pdo->prepare(
        "SELECT id, callsign, fpn, body, created_at FROM messages ORDER BY id DESC LIMIT :n"
    );
    $stmt->bindValue(':n', FPCHAT_HISTORY_COUNT, PDO::PARAM_INT);
    $stmt->execute();
    $history = array_reverse($stmt->fetchAll());
    foreach ($history as $i => $h) {
        $history[$i]['fpn'] = fpchat_neg_fp($h['fpn']);
    }
    return array(
        'ok'       => true,
        'you'      => array(
            'call'     => $call,
            'fp'       => fpchat_neg_fp($fpn),
            'name'     => $name,
            'state'    => $state,
            'admin'    => (bool)$isAdmin,
            'javelina' => (bool)$isJavelina,
        ),
        'history'  => $history,
        'last_id'  => count($history) ? (int)$history[count($history) - 1]['id'] : 0,
        'online'   => fpchat_online_list($pdo),
        'bots'     => fpchat_bots_status($pdo, $call),
        'timeouts' => array(
            'idle_mark' => FPCHAT_IDLE_MARK_SECONDS,
            'idle_boot' => FPCHAT_IDLE_BOOT_SECONDS,
        ),
        'mode'       => fpchat_is_shared() ? 'shared' : 'standalone',
        'awards_url' => FPCHAT_AWARDS_URL,
    );
}

$action = isset($_POST['action']) ? $_POST['action'] : '';
$pdo = fpchat_db();
$now = fpchat_now();

// Single sign-on: a login made on the awards page (shared
// key fp_user) is adopted here, so the member is already in
// the room. Runs before the action dispatch; a no-op when
// there is no shared login or the chat already has one.
fpchat_sso_adopt($pdo);

// ------------------------------------------------------------
// session: are we already logged in (own login, or an awards
// login adopted by single sign-on)? Used by the frontend on
// page load so a member who is already signed in goes
// straight into the room. Returns the login payload when
// logged in, otherwise not_logged_in (plus the mode, so the
// page shows the right login form).
// ------------------------------------------------------------
if ($action === 'session') {
    if (empty($_SESSION['fpchat_call'])) {
        fpchat_out(array(
            'ok'         => false,
            'error'      => 'not_logged_in',
            'mode'       => fpchat_is_shared() ? 'shared' : 'standalone',
            'awards_url' => FPCHAT_AWARDS_URL,
        ));
    }
    $call = $_SESSION['fpchat_call'];
    $isJav = !empty($_SESSION['fpchat_javelina']);
    $fpn = (int)$_SESSION['fpchat_fpn'];
    $name = '';
    $state = '';
    $isAdmin = false;
    if (!$isJav) {
        $member = fpchat_lookup_member($pdo, $call, $fpn);
        if ($member) {
            $name = $member['firstname'];
            $state = $member['state'];
            $isAdmin = (int)$member['is_admin'] === 1;
        }
    }
    fpchat_out(fpchat_login_payload($pdo, $call, $fpn, $isJav, $name, $state, $isAdmin));
}

// ------------------------------------------------------------
// login
// Shared mode (awards database): FP members sign in with
// callsign + PASSWORD, verified against the awards page
// users table - the same account and password as the awards
// page. A Javelina signs in with callsign + password against
// the chat's own chat_users table. No account at all:
// the member is told to request a password on the awards
// page (FP members) - the error carries the awards URL.
// Standalone mode (own database, no awards accounts): the
// original callsign + FP# roster check. Javelina password
// login works in both modes.
// ------------------------------------------------------------
if ($action === 'login') {
    $call = fpchat_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
    $password = isset($_POST['password']) ? (string)$_POST['password'] : '';
    $fp = isset($_POST['fp']) ? preg_replace('/\D/', '', $_POST['fp']) : '';
    if ($call === '') {
        fpchat_out(array('ok' => false, 'error' => 'Enter your callsign.'), 400);
    }

    if (fpchat_is_shared()) {
        if ($password === '') {
            fpchat_out(array('ok' => false, 'error' => 'Enter your callsign and your password.'), 400);
        }
        // FP member: try each awards account holding this
        // callsign (a reissued call can hold two) until a
        // password matches. Generic error on purpose: do not
        // say whether the callsign or the password was wrong.
        foreach (fpchat_find_users_by_call($pdo, $call) as $user) {
            if (password_verify($password, $user['password_hash'])) {
                $member = fpchat_lookup_member($pdo, $call, (int)$user['fp_number']);
                if (!$member) {
                    continue; // account exists but the roster pair is gone; try the next
                }
                if ((int)$member['is_sk'] === 1) {
                    fpchat_out(array('ok' => false, 'error' => $call . ' is a Silent Key. This shack is for the living, OM - 73 and rest easy.'), 403);
                }
                $fpn = (int)$member['fpn'];
                fpchat_set_session($member['callsign'], $fpn, false, $member['firstname'], $user['email']);
                fpchat_enter_room($pdo, $member['callsign'], $fpn, false);
                fpchat_out(fpchat_login_payload($pdo, $member['callsign'], $fpn, false,
                    $member['firstname'], $member['state'], (int)$member['is_admin'] === 1));
            }
        }
        // Javelina: same callsign + password, own table.
        $jav = fpchat_find_chat_user($pdo, $call);
        if ($jav && password_verify($password, $jav['password_hash'])) {
            fpchat_set_session($jav['callsign'], 0, true, '', $jav['email']);
            fpchat_enter_room($pdo, $jav['callsign'], 0, true);
            fpchat_out(fpchat_login_payload($pdo, $jav['callsign'], 0, true, '', '', false));
        }
        // No account of either kind. FP members need an
        // awards account first; Javelina need to register.
        fpchat_out(array(
            'ok' => false,
            'error' => 'Callsign or password not recognised. FP members: if you have no awards-page password yet, request one on the awards page. Not an FP member? Register as a Javelina below.',
            'awards_url' => FPCHAT_AWARDS_URL,
            'no_account' => true,
        ), 403);
    }

    // Standalone mode: the original callsign + FP# check.
    if ($fp !== '') {
        // Input may be typed positive or negative (the
        // digits are extracted above); roster may hold
        // either sign - match both.
        $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND (fpn = :f OR fpn = :nf)");
        $stmt->execute(array(':c' => $call, ':f' => (int)$fp, ':nf' => -(int)$fp));
        $member = $stmt->fetch();
        if (!$member) {
            fpchat_out(array('ok' => false, 'error' => 'That callsign and FP number do not match the club roster. Check your FP number and try again.'), 403);
        }
        if ((int)$member['is_sk'] === 1) {
            fpchat_out(array('ok' => false, 'error' => $call . ' is a Silent Key. This shack is for the living, OM - 73 and rest easy.'), 403);
        }
        // Standalone FP# login sets only the chat keys - it
        // never sets the shared key, so it cannot log the
        // member into the awards page (there is no shared
        // account to trust).
        session_regenerate_id(true);
        $_SESSION['fpchat_call'] = $member['callsign'];
        $_SESSION['fpchat_fpn']  = abs((int)$member['fpn']); // internal key positive
        $_SESSION['fpchat_javelina'] = 0;
        fpchat_enter_room($pdo, $member['callsign'], (int)$member['fpn'], false);
        fpchat_out(fpchat_login_payload($pdo, $member['callsign'], (int)$member['fpn'], false,
            $member['firstname'], $member['state'], (int)$member['is_admin'] === 1));
    }
    // Standalone Javelina: callsign + password.
    if ($password !== '') {
        $jav = fpchat_find_chat_user($pdo, $call);
        if ($jav && password_verify($password, $jav['password_hash'])) {
            fpchat_set_session($jav['callsign'], 0, true, '', $jav['email']);
            fpchat_enter_room($pdo, $jav['callsign'], 0, true);
            fpchat_out(fpchat_login_payload($pdo, $jav['callsign'], 0, true, '', '', false));
        }
        fpchat_out(array('ok' => false, 'error' => 'Callsign or password not recognised.'), 403);
    }
    fpchat_out(array('ok' => false, 'error' => 'Enter your callsign and FP number (FP members) or your callsign and password (Javelina).'), 400);
}

// ------------------------------------------------------------
// register_javelina: a non-FP member creates a chat account.
// Callsign + email + password, NO FP number. The account
// lives in chat_users (never in the awards users table).
// Refused when the callsign is on the club roster (FP
// members use their awards-page password instead), when
// the callsign already has a Javelina account, or when the
// details do not validate. Registers and logs straight in.
// ------------------------------------------------------------
if ($action === 'register_javelina') {
    $call = fpchat_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
    $email = trim(isset($_POST['email']) ? $_POST['email'] : '');
    $password = isset($_POST['password']) ? (string)$_POST['password'] : '';
    $password2 = isset($_POST['password2']) ? (string)$_POST['password2'] : '';
    if ($call === '' || $email === '' || $password === '') {
        fpchat_out(array('ok' => false, 'error' => 'Enter a callsign, an email address and a password.'), 400);
    }
    if (!fpchat_valid_callsign($call)) {
        fpchat_out(array('ok' => false, 'error' => 'That callsign does not look valid.'), 400);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fpchat_out(array('ok' => false, 'error' => 'That email address does not look valid.'), 400);
    }
    if (strlen($password) < 8) {
        fpchat_out(array('ok' => false, 'error' => 'Choose a password of at least 8 characters.'), 400);
    }
    if ($password !== $password2) {
        fpchat_out(array('ok' => false, 'error' => 'The two passwords do not match.'), 400);
    }
    if (fpchat_callsign_on_roster($pdo, $call)) {
        fpchat_out(array('ok' => false, 'error' => $call . ' is on the club roster. FP members sign in with their awards-page password - request one on the awards page if you have none yet.', 'awards_url' => FPCHAT_AWARDS_URL), 403);
    }
    if (fpchat_find_chat_user($pdo, $call)) {
        fpchat_out(array('ok' => false, 'error' => 'That callsign already has a Javelina account. Sign in with its password.'), 403);
    }
    $stmt = $pdo->prepare(
        "INSERT INTO chat_users (callsign, email, password_hash, created_at, updated_at)
         VALUES (:c, :e, :h, :t, :t)"
    );
    $stmt->execute(array(
        ':c' => $call,
        ':e' => $email,
        ':h' => password_hash($password, PASSWORD_DEFAULT),
        ':t' => $now,
    ));
    fpchat_set_session($call, 0, true, '', $email);
    fpchat_enter_room($pdo, $call, 0, true);
    fpchat_out(fpchat_login_payload($pdo, $call, 0, true, '', '', false));
}

// ------------------------------------------------------------
// logout: your bots leave with you, your seat is freed, and
// the shared login is cleared - logging out here logs you
// out of the awards page too (single sign-on works both
// ways). The whole session is destroyed.
// ------------------------------------------------------------
if ($action === 'logout') {
    $call = fpchat_require_login();
    fpchat_bots_remove($pdo, $call); // your bots leave with you
    $stmt = $pdo->prepare("DELETE FROM presence WHERE callsign = :c AND session_id = :s");
    $stmt->execute(array(':c' => $call, ':s' => session_id()));
    fpchat_clear_session();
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
        fpchat_clear_session();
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
    fpchat_bots_sync($pdo, $call);
    fpchat_out(array('ok' => true,
        'online' => fpchat_online_list($pdo),
        'bots'   => fpchat_bots_status($pdo, $call)));
}

// ------------------------------------------------------------
// send: store a message (sending counts as activity)
// ------------------------------------------------------------
if ($action === 'send') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        fpchat_clear_session();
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
        ':f' => fpchat_neg_fp($_SESSION['fpchat_fpn']),
        ':c' => $call,
        ':b' => $body,
        ':t' => $now,
    ));
    $stmt = $pdo->prepare("UPDATE presence SET last_seen = :t, last_active = :t WHERE callsign = :c AND session_id = :s");
    $stmt->execute(array(':t' => $now, ':c' => $call, ':s' => session_id()));
    $newId = (int)$pdo->lastInsertId();
    // If solo bots are on, one of them answers you shortly.
    fpchat_bots_schedule_reply($pdo, $call);
    fpchat_out(array('ok' => true, 'id' => $newId));
}

// ------------------------------------------------------------
// poll: new messages since 'after', plus the online list.
// If this member has been booted for idleness, say so and
// end their session.
// ------------------------------------------------------------
if ($action === 'poll') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        fpchat_clear_session();
        $_SESSION = array();
        session_destroy();
        fpchat_out(array('ok' => false, 'error' => 'idle_boot', 'booted' => true));
    }
    // Sync bots BEFORE reading messages, so a bot message that
    // is due is delivered in this same poll response.
    fpchat_bots_sync($pdo, $call);
    $after = isset($_POST['after']) ? (int)$_POST['after'] : 0;
    $stmt = $pdo->prepare(
        "SELECT id, callsign, fpn, body, created_at FROM messages WHERE id > :a ORDER BY id ASC LIMIT 200"
    );
    $stmt->execute(array(':a' => $after));
    $msgs = $stmt->fetchAll();
    foreach ($msgs as $i => $m) {
        $msgs[$i]['fpn'] = fpchat_neg_fp($m['fpn']);
    }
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
        'bots'     => fpchat_bots_status($pdo, $call),
        'you_idle' => ($now - (int)$me['last_active']) > FPCHAT_IDLE_MARK_SECONDS,
        'idle_in'  => FPCHAT_IDLE_BOOT_SECONDS - ($now - (int)$me['last_active']),
    ));
}

// ------------------------------------------------------------
// bots: turn solo bots on or off. Only available while the
// caller is the ONLY real member in the room - bots are
// company for a lone piggy, not a crowd for a busy sty.
// POST: enabled=1|0, count=1..FPCHAT_BOTS_MAX_COUNT (on only)
// ------------------------------------------------------------
if ($action === 'bots') {
    $call = fpchat_require_login();
    if (fpchat_prune_presence($pdo, $call)) {
        fpchat_clear_session();
        $_SESSION = array();
        session_destroy();
        fpchat_out(array('ok' => false, 'error' => 'idle_boot', 'booted' => true));
    }
    $enabled = (isset($_POST['enabled']) && $_POST['enabled'] === '1');
    if ($enabled) {
        if (fpchat_real_count($pdo) !== 1) {
            fpchat_out(array('ok' => false,
                'error' => 'Bots are only available when you are the only member in the sty.',
                'bots' => fpchat_bots_status($pdo, $call)), 400);
        }
        $count = isset($_POST['count']) ? (int)$_POST['count'] : FPCHAT_BOTS_DEFAULT_COUNT;
        $calls = fpchat_bots_enable($pdo, $call, $count);
        if ($calls === null) {
            fpchat_out(array('ok' => false,
                'error' => 'No bots could be added just now.',
                'bots' => fpchat_bots_status($pdo, $call)), 500);
        }
    } else {
        fpchat_bots_remove($pdo, $call);
    }
    fpchat_out(array('ok' => true,
        'online' => fpchat_online_list($pdo),
        'bots'   => fpchat_bots_status($pdo, $call)));
}

fpchat_out(array('ok' => false, 'error' => 'unknown_action'), 400);
