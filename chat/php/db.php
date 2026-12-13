<?php
// ============================================================
// Flying Pigs Chat - database access (PDO + SQLite, WAL mode)
// ============================================================
require_once __DIR__ . '/config.php';

// --- Shared session (single sign-on with the awards page) ---
// Both apps use the SAME session name and a cookie path of
// '/', so the browser sends the same session cookie to the
// chat folder and the awards folder, and both apps read the
// same $_SESSION. The shared login lives in
// $_SESSION['fp_user'] (see fpchat_set_session()): the
// awards page writes it on login and the chat reads it
// here, and vice versa. Each app keeps its own keys
// (fpchat_* / fpwas_*) alongside it, so neither clobbers
// the other's data.
define('FPCHAT_SESSION_NAME', 'FPSESSION');

function fpchat_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(FPCHAT_SESSION_NAME);
    // Cookie for the whole site (path '/'), so the awards
    // folder gets it too. Lifetime 0 = browser session.
    // Positional form: works on PHP 7.4 and newer.
    session_set_cookie_params(0, '/', '', false, true);
    session_start();
}

// Is the chat running in shared mode (the awards database)?
// True when FPCHAT_WAS_DB_PATH is set and the file is
// readable. Otherwise the chat uses its own database
// (FPCHAT_DB_PATH) - the standalone mode.
function fpchat_is_shared() {
    $p = defined('FPCHAT_WAS_DB_PATH') ? trim((string)FPCHAT_WAS_DB_PATH) : '';
    return $p !== '' && is_readable($p);
}

// Path of the database file actually in use.
function fpchat_db_path() {
    return fpchat_is_shared() ? FPCHAT_WAS_DB_PATH : FPCHAT_DB_PATH;
}

// FP numbers are stored and displayed NEGATIVE (Wayne:
// FP#-4286); a Javelina is 0 and stays 0. Roster sources
// may hold either sign (live roster negative, members.csv
// positive), so normalise with -abs() - never a bare minus,
// which would double-negate an already-negative value.
function fpchat_neg_fp($fp) {
    $n = abs((int)$fp);
    return $n === 0 ? 0 : -$n;
}

function fpchat_db() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $path = fpchat_db_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        // 0770: web server user needs read/write on dir + file.
        if (!mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create database directory: ' . $dir);
        }
    }
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // WAL mode: several members polling/writing at once do not
    // block each other. busy_timeout smooths over brief locks.
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    fpchat_create_schema($pdo);
    return $pdo;
}

function fpchat_create_schema(PDO $pdo) {
    $shared = fpchat_is_shared();
    if (!$shared) {
        // Standalone mode only: the roster lives in the
        // chat's own database, seeded from members.csv by
        // install.php. In shared mode the roster is the
        // awards database's members table - it already
        // exists there, and the chat never seeds it.
        // NOTE: neither fpn nor callsign can be a unique key.
        // The roster itself assigns FP#-2421 and FP#-3908 to
        // two members each, and reissued calls (e.g. K1TXU)
        // are held by two members with different FP numbers.
        // Login matches callsign AND fpn together, so
        // duplicates are safe.
        $pdo->exec("CREATE TABLE IF NOT EXISTS members (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            fpn       INTEGER NOT NULL,
            callsign  TEXT NOT NULL,
            firstname TEXT NOT NULL DEFAULT '',
            state     TEXT NOT NULL DEFAULT '',
            is_sk     INTEGER NOT NULL DEFAULT 0,
            is_admin  INTEGER NOT NULL DEFAULT 0
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_members_callsign ON members(callsign)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_members_fpn ON members(fpn)");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        fpn        INTEGER NOT NULL,
        callsign   TEXT NOT NULL,
        body       TEXT NOT NULL,
        created_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_messages_id ON messages(id)");
    // One row per member currently in the room.
    //   last_seen   = last heartbeat (browser still open)
    //   last_active = last real interaction (key/click/send)
    //   is_javelina = 1 for a non-FP member (Javelina): they
    //   have no FP number, so fpn is 0 for their row.
    $pdo->exec("CREATE TABLE IF NOT EXISTS presence (
        callsign    TEXT PRIMARY KEY,
        fpn         INTEGER NOT NULL,
        session_id  TEXT NOT NULL,
        joined_at   INTEGER NOT NULL,
        last_seen   INTEGER NOT NULL,
        last_active INTEGER NOT NULL,
        is_bot      INTEGER NOT NULL DEFAULT 0,
        is_javelina INTEGER NOT NULL DEFAULT 0
    )");
    // Migrations for databases created before these columns
    // existed: add is_bot / is_javelina to an existing
    // presence table that lacks them.
    $cols = $pdo->query("PRAGMA table_info(presence)")->fetchAll();
    $names = array();
    foreach ($cols as $c) { $names[] = $c['name']; }
    if (!in_array('is_bot', $names, true)) {
        $pdo->exec("ALTER TABLE presence ADD COLUMN is_bot INTEGER NOT NULL DEFAULT 0");
    }
    if (!in_array('is_javelina', $names, true)) {
        $pdo->exec("ALTER TABLE presence ADD COLUMN is_javelina INTEGER NOT NULL DEFAULT 0");
    }
    // Solo-bot state, one row per member who has bots switched
    // on. bot_calls is a comma-separated list of bot callsigns;
    // next_msg_at is when the next bot message is due (posted
    // opportunistically by poll/heartbeat - no cron needed);
    // next_is_reply makes that message a reply to the owner.
    $pdo->exec("CREATE TABLE IF NOT EXISTS bot_rooms (
        owner_callsign TEXT PRIMARY KEY,
        bot_calls      TEXT NOT NULL DEFAULT '',
        next_msg_at    INTEGER NOT NULL DEFAULT 0,
        next_is_reply  INTEGER NOT NULL DEFAULT 0,
        last_line      INTEGER NOT NULL DEFAULT -1,
        created_at     INTEGER NOT NULL DEFAULT 0
    )");
    // Javelina accounts (non-FP members). They register here
    // in the chat itself: callsign + email + password, NO FP
    // number. They are kept OUT of the awards page's users
    // table (that table requires an FP number) and out of the
    // roster. A Javelina callsign must not be on the roster -
    // registration refuses any callsign the roster holds.
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_users (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        callsign      TEXT NOT NULL UNIQUE,
        email         TEXT NOT NULL,
        password_hash TEXT NOT NULL,
        created_at    INTEGER NOT NULL,
        updated_at    INTEGER NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_users_callsign ON chat_users(callsign)");
    // FP numbers stored negative: flip any legacy positive
    // rows (idempotent - only positive values match; a
    // Javelina 0 is untouched). Members is the roster copy
    // (shared mode: the awards database's table); lookups
    // and joins match either sign, so flipping is safe
    // whichever app runs first.
    try {
        $pdo->exec("UPDATE members SET fpn = -ABS(fpn) WHERE fpn > 0");
    } catch (Exception $e) { /* no members table yet */ }
    $pdo->exec("UPDATE presence SET fpn = -ABS(fpn) WHERE fpn > 0");
    $pdo->exec("UPDATE messages SET fpn = -ABS(fpn) WHERE fpn > 0");
}

// Normalise a callsign for lookup: uppercase, trimmed, and a
// trailing /SK removed (the roster stores Silent Keys that way).
function fpchat_normalise_callsign($call) {
    $call = strtoupper(trim((string)$call));
    if (substr($call, -3) === '/SK') {
        $call = substr($call, 0, -3);
    }
    return $call;
}

// Does this string look like a callsign? Same shape as the
// awards page uses.
function fpchat_valid_callsign($call) {
    return (bool)preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(\/[A-Z0-9]{1,4})?$/', $call);
}

// --- Shared-database lookups --------------------------------

// All award accounts holding one callsign (a reissued call
// can hold two - one per FP number). Only meaningful in
// shared mode; in standalone mode the users table does not
// exist, so this returns an empty list. Login tries each
// until a password matches.
function fpchat_find_users_by_call(PDO $pdo, $call) {
    if (!fpchat_is_shared()) {
        return array();
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE callsign = :c ORDER BY fp_number ASC");
        $stmt->execute(array(':c' => $call));
        return $stmt->fetchAll();
    } catch (Exception $e) {
        return array();
    }
}

// One Javelina account by callsign, or false.
function fpchat_find_chat_user(PDO $pdo, $call) {
    $stmt = $pdo->prepare("SELECT * FROM chat_users WHERE callsign = :c");
    $stmt->execute(array(':c' => $call));
    return $stmt->fetch();
}

// Is this callsign anywhere on the roster (any FP number)?
// Used to stop a Javelina registering with a member's call.
// The roster is the members table of whichever database is
// in use (shared: the awards database; standalone: the
// chat's own seeded table).
function fpchat_callsign_on_roster(PDO $pdo, $call) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM members WHERE callsign = :c");
        $stmt->execute(array(':c' => $call));
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

// Roster row for one callsign + FP number pair, or false.
// Roster sources hold either sign (live roster negative,
// members.csv positive), so match BOTH signs; the returned
// row's fpn is normalised negative.
function fpchat_lookup_member(PDO $pdo, $call, $fp) {
    $fp = abs((int)$fp);
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND (fpn = :f OR fpn = :nf)");
    $stmt->execute(array(':c' => $call, ':f' => $fp, ':nf' => -$fp));
    $row = $stmt->fetch();
    if ($row) {
        $row['fpn'] = fpchat_neg_fp($row['fpn']);
    }
    return $row;
}

// --- Shared login session (single sign-on) ------------------

// Set the chat's own session keys AND the shared key that
// the awards page reads (and vice versa). $fpn is the
// POSITIVE roster FP number for an FP member, 0 for a
// Javelina. $name/$email come from the account row. The
// shared key stores the FP number NEGATIVE, the awards
// convention (Wayne: FP numbers are always negative); the
// chat's own fpchat_fpn key keeps the positive roster
// number for presence and message rows.
function fpchat_set_session($call, $fpn, $isJavelina, $name, $email) {
    session_regenerate_id(true);
    $_SESSION['fpchat_call']      = $call;
    // Internal chat key stays the positive roster number;
    // abs() so a negative roster row cannot leak in.
    $_SESSION['fpchat_fpn']       = $isJavelina ? 0 : abs((int)$fpn);
    $_SESSION['fpchat_javelina']  = $isJavelina ? 1 : 0;
    $_SESSION['fp_user'] = array(
        'call'        => $call,
        'fpn'         => $isJavelina ? 0 : fpchat_neg_fp($fpn),
        'name'        => (string)$name,
        'email'       => (string)$email,
        'is_javelina' => $isJavelina ? 1 : 0,
    );
}

// Clear the chat session keys and the shared key. Callers
// that destroy the session as well (logout) get a clean
// slate either way.
function fpchat_clear_session() {
    unset($_SESSION['fpchat_call'], $_SESSION['fpchat_fpn'],
          $_SESSION['fpchat_javelina'], $_SESSION['fp_user']);
}

// Adopt a login made on the awards page: if the shared key
// is present and the chat has no session of its own yet,
// set the chat keys from it and put the member in the room.
// A Javelina shared key (is_javelina = 1) is adopted as a
// Javelina (fpn 0, no roster row). Returns true when a
// session is now active (adopted or already present).
// In standalone mode there is no shared login to adopt
// (the old callsign + FP# login never sets fp_user), so
// this is a no-op there.
function fpchat_sso_adopt(PDO $pdo) {
    if (!empty($_SESSION['fpchat_call'])) {
        return true; // already logged in here
    }
    if (empty($_SESSION['fp_user']) || !is_array($_SESSION['fp_user'])) {
        return false;
    }
    $u = $_SESSION['fp_user'];
    if (empty($u['call'])) {
        return false;
    }
    $call = fpchat_normalise_callsign($u['call']);
    $isJav = !empty($u['is_javelina']);
    $fpn = $isJav ? 0 : abs((int)(isset($u['fpn']) ? $u['fpn'] : 0));
    if (!$isJav && $fpn < 1) {
        return false; // FP member with no FP number: not valid
    }
    $_SESSION['fpchat_call']     = $call;
    $_SESSION['fpchat_fpn']      = $fpn;
    $_SESSION['fpchat_javelina'] = $isJav ? 1 : 0;
    // Put them in the room (same upsert as login). If they
    // already have a presence row for another session it is
    // taken over - one seat per callsign.
    $now = time();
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
        ':j' => $isJav ? 1 : 0,
    ));
    return true;
}
