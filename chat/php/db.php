<?php
// ============================================================
// Flying Pigs Chat - database access (PDO + SQLite, WAL mode)
// ============================================================
require_once __DIR__ . '/config.php';

function fpchat_db() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dir = dirname(FPCHAT_DB_PATH);
    if (!is_dir($dir)) {
        // 0770: web server user needs read/write on dir + file.
        if (!mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create database directory: ' . $dir);
        }
    }
    $pdo = new PDO('sqlite:' . FPCHAT_DB_PATH);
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
    // NOTE: neither fpn nor callsign can be a unique key. The
    // roster itself assigns FP-2421 and FP-3908 to two members
    // each, and reissued calls (e.g. K1TXU) are held by two
    // members with different FP numbers. Login matches
    // callsign AND fpn together, so duplicates are safe.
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS presence (
        callsign    TEXT PRIMARY KEY,
        fpn         INTEGER NOT NULL,
        session_id  TEXT NOT NULL,
        joined_at   INTEGER NOT NULL,
        last_seen   INTEGER NOT NULL,
        last_active INTEGER NOT NULL,
        is_bot      INTEGER NOT NULL DEFAULT 0
    )");
    // Migration for databases created before solo bots existed:
    // add is_bot to an existing presence table that lacks it.
    $cols = $pdo->query("PRAGMA table_info(presence)")->fetchAll();
    $hasBot = false;
    foreach ($cols as $c) {
        if ($c['name'] === 'is_bot') { $hasBot = true; break; }
    }
    if (!$hasBot) {
        $pdo->exec("ALTER TABLE presence ADD COLUMN is_bot INTEGER NOT NULL DEFAULT 0");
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
