<?php

// Two writer processes hammer one SQLite file with read-modify-write transactions, as polls and settlement do.
// Usage: php ea6-concurrency.php <db> <mode DEFERRED|IMMEDIATE> <journal wal|delete> <worker-id>
[$_, $db, $mode, $journal, $id] = $argv;
$pdo = new PDO("sqlite:$db");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA busy_timeout = 10000');
$pdo->exec("PRAGMA journal_mode = $journal");
$ok = 0;
$fail = 0;
for ($i = 0; $i < 300; $i++) {
    try {
        $pdo->exec("BEGIN $mode");
        $v = (int) $pdo->query('SELECT n FROM c WHERE id = 1')->fetchColumn();
        usleep(500);
        $pdo->exec('UPDATE c SET n = '.($v + 1).' WHERE id = 1');
        $pdo->exec('COMMIT');
        $ok++;
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
        } $fail++;
    }
}
echo "$id ok=$ok fail=$fail\n";
