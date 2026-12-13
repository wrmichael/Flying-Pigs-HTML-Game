<?php
// ============================================================
// Flying Pigs Chat - one-time installer
// Creates the chat tables in the database and, in standalone
// mode only, seeds the members table from members.csv.
// DELETE THIS FILE (or rename it) after running it once, so
// nobody can re-seed the roster.
// ============================================================
require_once __DIR__ . '/db.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = fpchat_db();
} catch (Exception $e) {
    http_response_code(500);
    echo "Database error: " . $e->getMessage() . "\n";
    echo "Check that the database path in config.php points to\n";
    echo "a directory the web server can write to.\n";
    exit;
}

echo "Flying Pigs Chat - install complete\n";
echo "-----------------------------------\n";
echo "Database:        " . fpchat_db_path() . "\n";
echo "Journal mode:    " . $pdo->query("PRAGMA journal_mode")->fetchColumn() . "\n";
echo "Mode:            " . (fpchat_is_shared() ? 'shared (awards database)' : 'standalone (own database)') . "\n";

if (fpchat_is_shared()) {
    // Shared mode: the roster is the awards database's
    // members table, and FP member accounts are the awards
    // page's users table. Nothing is seeded here - the
    // awards install owns both. The chat tables (messages,
    // presence, bot_rooms, chat_users) were created by
    // fpchat_db() above.
    $total = $pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();
    $sk    = $pdo->query("SELECT COUNT(*) FROM members WHERE is_sk = 1")->fetchColumn();
    $accts = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    echo "Members in DB:   $total (of which Silent Keys: $sk)\n";
    echo "Awards accounts: $accts (FP members log in with\n";
    echo "                 their awards-page password)\n";
    echo "Javelina table:  chat_users is ready - non-FP\n";
    echo "                 members register in the chat itself.\n";
    echo "\nShared mode: the roster and FP accounts come from\n";
    echo "the awards database, so this installer did NOT seed\n";
    echo "or touch the members table.\n";
    echo "\nIMPORTANT: delete or rename install.php now.\n";
    exit;
}

// Standalone mode: seed the chat's own members table from
// members.csv, as before.
if (!is_readable(FPCHAT_MEMBERS_CSV)) {
    http_response_code(500);
    echo "Cannot read members CSV at: " . FPCHAT_MEMBERS_CSV . "\n";
    exit;
}

$fh = fopen(FPCHAT_MEMBERS_CSV, 'r');
$header = fgetcsv($fh); // fpn,callsign,firstname,state,is_sk,is_admin

$insert = $pdo->prepare(
    "INSERT INTO members (fpn, callsign, firstname, state, is_sk, is_admin)
     VALUES (:fpn, :call, :name, :state, :sk, :admin)"
);

$count = 0;
$pdo->beginTransaction();
$pdo->exec("DELETE FROM members"); // clean re-seed if run twice
while (($row = fgetcsv($fh)) !== false) {
    if (count($row) < 6 || !is_numeric($row[0])) {
        continue;
    }
    $insert->execute(array(
        ':fpn'   => -abs((int)$row[0]), // CSV is positive; stored negative
        ':call'  => fpchat_normalise_callsign($row[1]),
        ':name'  => strtoupper(trim($row[2])),
        ':state' => strtoupper(trim($row[3])),
        ':sk'    => (int)$row[4],
        ':admin' => (int)$row[5],
    ));
    $count++;
}
$pdo->commit();
fclose($fh);

$total = $pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();
$sk    = $pdo->query("SELECT COUNT(*) FROM members WHERE is_sk = 1")->fetchColumn();

echo "Rows read:       $count\n";
echo "Members in DB:   $total (of which Silent Keys: $sk)\n";
echo "Standalone mode: FP members log in with callsign + FP\n";
echo "number (the old check). Javelina register in the chat.\n";
echo "To share the awards database instead, set\n";
echo "FPCHAT_WAS_DB_PATH in config.php to the awards\n";
echo "database file and run install.php again.\n";
echo "\nIMPORTANT: delete or rename install.php now.\n";
