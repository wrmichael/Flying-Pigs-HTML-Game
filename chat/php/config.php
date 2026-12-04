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

// --- Shared awards database (single sign-on) -------------
// Path to the Flying Pigs WAS Award database (was.sqlite).
// When this is set and the file is readable, the chat uses
// that database for EVERYTHING - the roster, the FP member
// accounts (callsign + password, the same account as the
// awards page), and the chat's own tables - so there is only
// ONE database to back up, and a member who logs in on the
// awards page is already logged in here (and vice versa).
// Default below is where the awards page puts its database
// when both apps live side by side under public_html:
//   chat in public_html/chat/, awards in public_html/was/
//   database in public_html/fpwas-data/was.sqlite
// If your awards database is somewhere else, point this at
// it. When this is '' or the file is not readable, the chat
// falls back to its own database (FPCHAT_DB_PATH above) -
// the standalone mode, with the old callsign + FP# login.
// The shared database lives outside the web folder per the
// awards README (and the awards code writes a deny-all
// .htaccess into its folder), so it is not downloadable.
define('FPCHAT_WAS_DB_PATH', dirname(__DIR__) . '/fpwas-data/was.sqlite');

// Where the awards page lives, for the "request a password"
// link shown to FP members who have no account yet. Change
// it if your awards install is at a different address.
define('FPCHAT_AWARDS_URL', '/was/index.php');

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

// --- Solo bots ------------------------------------------------
// If you are the ONLY real member in the sty, you can ask for
// bots to listen to: simulated piggies (real roster members,
// played by the server - see bots.php) join the online list
// and chat away, so their messages key out in Morse like any
// member's. Bots are only offered while exactly one real
// member is present; they leave on their own if a second real
// member joins, when you turn them off, or when you leave.
define('FPCHAT_BOTS_DEFAULT_COUNT', 3);  // bots added unless changed
define('FPCHAT_BOTS_MAX_COUNT', 5);      // most bots at once
// Seconds before the first bot speaks after being added, and
// the random gap between bot messages after that. Bot traffic
// is generated during normal poll/heartbeat requests (no cron
// job or extra server process is needed on shared hosting).
define('FPCHAT_BOTS_FIRST_DELAY_SECONDS', 10);
define('FPCHAT_BOTS_GAP_MIN_SECONDS', 25);
define('FPCHAT_BOTS_GAP_MAX_SECONDS', 60);
// After you send a message, a bot replies after roughly this
// many seconds (the reply is scheduled, then posted by the
// next poll - so allow a few extra seconds for the poll cycle).
define('FPCHAT_BOTS_REPLY_MIN_SECONDS', 6);
define('FPCHAT_BOTS_REPLY_MAX_SECONDS', 14);
