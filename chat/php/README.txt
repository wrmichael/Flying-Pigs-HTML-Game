FLYING PIGS CHAT - PHP + SQLite
Club station W8PIG - a Morse chat room for Flying Pigs members
=============================================================

WHAT IT IS
----------
Members log in with their callsign and FP number, checked
against the real club roster. Messages are stored server-side
and delivered by polling (no websockets). Every new message
plays as Morse in the receiver's browser (WebAudio); the text
stays hidden behind stars until the reader clicks it - copy
by ear first, peek only if you must.

Members online are listed at the side. Idle members are
marked, and idle long enough means booted.

WHAT YOU NEED
-------------
- Apache hosting with PHP 7.4+ (fpqrp.org runs PHP 7.4.33)
- The PDO SQLite extension (pdo_sqlite) - standard on PHP
  hosting; check with a phpinfo() page if unsure
- A directory the web server can write to, for the database

FILES
-----
  index.php      the chat page (login + room + controls)
  api.php        JSON API: login, logout, heartbeat, send,
                 poll, bots
  bots.php       solo bots: personas, chatter and scheduling
  config.php     settings: DB path, idle timeouts, bot timing
  db.php         PDO/SQLite setup (WAL mode) and schema
  install.php    one-time installer - DELETE after running
  members.csv    the club roster used to seed logins
  assets/        chat.css, chat.js, banner.svg (farm pig art)
  data/          fallback protected folder (see below)

INSTALL
-------
1. Upload the whole flying-pigs-chat folder to the site,
   e.g. as public_html/chat/ so it appears at
   fpqrp.org/chat/.

2. Decide where the database file lives. BEST: outside the
   public web folder entirely, so it can never be downloaded.
   Edit FPCHAT_DB_PATH in config.php. The default puts it one
   level above the chat folder:
       public_html/fpchat-data/chat.sqlite
   That folder is still inside public_html; better is a path
   above public_html, e.g. /home/<user>/fpchat-data/chat.sqlite.
   The folder is created automatically; it (and the database
   file) must be writable by the web server user - 0770 on the
   folder, 0660 on the file is a good setting.
   If the database absolutely must live inside the chat
   folder, point FPCHAT_DB_PATH at data/chat.sqlite - the
   data/.htaccess file denies web access to it under Apache,
   but outside-the-webroot is the safer choice.

3. Visit https://fpqrp.org/chat/install.php once. It creates
   the database and seeds the members table from members.csv
   (4,481 roster rows). It prints a summary - check the member
   count matches.

4. DELETE install.php (or rename it to install.php.done).
   Anyone who can reach it can re-seed the roster.

5. Visit https://fpqrp.org/chat/ and log in with your
   callsign and FP number. Oink.
HOW IT WORKS / NOTES
--------------------
- Login: callsigns are matched case-insensitively; a trailing
  /SK in the roster is stripped for matching. Silent Key
  callsigns cannot log in - the room answers with a memorial
  refusal instead.
- Roster quirks, handled: the club roster assigns FP-2421
  and FP-3908 to two members each, and some callsigns were
  reissued (K1TXU is both a Silent Key, FP-1603, and a living
  member, FP-4242). Because login checks callsign AND FP
  number together, every one of those members still gets in
  with their own pair - and the SK holder of a reissued call
  is still refused. All 4,481 roster rows are seeded.
- Presence: the browser sends a heartbeat every 20 seconds.
  The heartbeat only counts as "activity" if the member
  actually typed, clicked or moved since the last one.
- Idle marking: no activity for FPCHAT_IDLE_MARK_SECONDS
  (default 300 = 5 min) shows the member as idle in the list.
- Idle booting: no activity for FPCHAT_IDLE_BOOT_SECONDS
  (default 900 = 15 min) deletes their presence row; their
  next poll/heartbeat gets a "booted" reply, the session is
  ended server-side, and the browser drops back to the login
  screen with an explanation. Both values are constants in
  config.php - change them there.
- A browser that vanishes (tab closed) drops off the list
  after FPCHAT_HEARTBEAT_STALE_SECONDS (default 120).
- Database: SQLite in WAL mode with a 5-second busy timeout,
  so a room full of piggies polling every 3 seconds does not
  lock each other out. Back it up by copying chat.sqlite
  (plus chat.sqlite-wal if present).
- Messages older than FPCHAT_MESSAGE_RETENTION_DAYS
  (default 7) are pruned automatically during polls.
  Set it to 0 in config.php to keep everything.
- Controls (per browser, saved locally): Morse speed
  5-40 WPM, tone pitch 300-1000 Hz, sound on/off, and the
  Light / Dark / Vice Sty themes.
- Morse sending: messages play as "<call> DE <message>" so
  you know who is talking before the text starts.

- Playback queue: only ONE message plays at a time. Messages
  that arrive while one is playing stay completely hidden in
  a buffer - they are not shown, even as stars, until their
  turn starts. A counter above the message list shows how
  many are waiting. Your own messages, and arrivals while
  sound is off, are shown immediately. Turning sound off
  flushes the buffer: everything waiting is displayed at
  once, in order.
- Morse readout: a live dot/dash readout strip is available
  but OFF by default - and off again on every page load.
  Tick "Show Morse readout" in the controls to watch the
  dots and dashes scroll by in time with the tones; the
  choice lasts only until the page is reloaded and is never
  saved, so incoming messages are always masked as stars
  first. (An earlier version saved the setting, which is
  why the readout could reappear uninvited; this version
  ignores and clears that saved value.)
- Keying: each transmission is scheduled on the audio clock
  with a single oscillator, and the tone is driven fully to
  silence at the end of every element - dit 1 unit, dah
  3 units, 1 unit between elements, 3 units between
  letters, 7 units between words ("PARIS" = 50 units).
  An earlier keyer let the tone's release bleed into the
  gaps, so dahs ran together and sounded too long.
- Solo bots: if you are the ONLY real member in the sty, an
  "Alone in the sty?" panel appears under the online list.
  Pick 1-5 bots and click "Add bots to listen to": simulated
  piggies (real roster members, flagged BOT in the list)
  join and chat away - their messages are stored like any
  member's, so they key out in Morse one at a time behind
  stars. The first bot speaks about 10 seconds after being
  added, then one speaks every 25-60 seconds; send a message
  yourself and a bot answers within about 6-14 seconds.
  Bots leave on their own when a second real member checks
  in, when you click "Remove bots", or when you leave. No
  cron job is needed: bot messages are generated during your
  normal poll/heartbeat requests, so they only flow while
  your browser is in the room. Bot counts and timing are the
  FPCHAT_BOTS_* constants in config.php; the personas and
  their lines live in bots.php. Upgrading from the earlier
  version needs no reinstall step - the new presence column
  and bot table are added automatically on first use.

SECURITY NOTES
--------------
- The callsign + FP number check is a club-door check, not
  strong authentication: FP numbers are semi-public inside
  the club. Do not reuse this login scheme for anything
  sensitive.
- members.csv is the key list. The included .htaccess denies
  web access to it under Apache; keep that file in place.
- All message and login input goes through prepared
  statements; message text is inserted into the page with
  textContent, never as raw HTML.
