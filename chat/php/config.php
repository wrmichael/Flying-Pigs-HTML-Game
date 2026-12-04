<?php
// ============================================================
// Flying Pigs Chat - configuration
// Edit the values in this file to suit your hosting.
// ============================================================

// --- Database location --------------------------------------
// Path to the SQLite database file. STRONGLY RECOMMENDED: keep
// this OUTSIDE the public web folder so nobody can download it.
// Default below puts it one level ABOVE this chat folder:
//   if the chat lives in  public_html/chat/
//   the database lands in public_html/fpchat-data/chat.sqlite
// Better still, point it above public_html entirely, e.g.:
//   define('FPCHAT_DB_PATH', '/home/youruser/fpchat-data/chat.sqlite');
define('FPCHAT_DB_PATH', dirname(__DIR__) . '/fpchat-data/chat.sqlite');

// CSV roster used by install.php to seed the members table.
// Columns: fpn,callsign,firstname,state,is_sk,is_admin
define('FPCHAT_MEMBERS_CSV', __DIR__ . '/members.csv');

// --- Presence / idle timeouts (seconds) ---------------------
// A member who has not interacted (typed, clicked, sent) for
// this long is shown as IDLE in the online list.
define('FPCHAT_IDLE_MARK_SECONDS', 300);   // 5 minutes

// A member idle for this long is BOOTED from the room: their
// presence row is deleted and their next poll tells the
// browser to log them out.
define('FPCHAT_IDLE_BOOT_SECONDS', 900);   // 15 minutes

// A browser that stops sending heartbeats entirely (tab
// closed, laptop asleep) is dropped from the online list
// after this long, regardless of idle state.
define('FPCHAT_HEARTBEAT_STALE_SECONDS', 120); // 2 minutes

// --- Chat behaviour ------------------------------------------
// How many recent messages a new arrival sees on joining.
define('FPCHAT_HISTORY_COUNT', 50);

// Maximum message length in characters.
define('FPCHAT_MAX_MESSAGE_CHARS', 500);

// Delete messages older than this many days (0 = keep forever).
// Pruning happens opportunistically on each poll request.
define('FPCHAT_MESSAGE_RETENTION_DAYS', 7);
