<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';
function check(bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } echo "PASS: $message\n"; }
// Isolated temporary SQLite file; workers use separate connections and processes.
$file = tempnam(sys_get_temp_dir(), 'bts-test-');
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE submissions (id TEXT PRIMARY KEY, label TEXT NOT NULL, note TEXT NOT NULL, ciphertext BLOB, nonce BLOB, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, status TEXT NOT NULL)');
$key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$id = store_submission($db, '<label>', 'note', 'test-secret-123', $key, 1000);
$row = $db->query('SELECT * FROM submissions')->fetch();
check(!str_contains((string)$row['ciphertext'], 'test-secret-123'), 'credential is encrypted at rest');
try { consume_submission($db, $id, random_bytes(32), 1001); check(false, 'wrong key rejected'); } catch (RuntimeException $e) { check(true, 'wrong key rejected without consuming'); }
$item = consume_submission($db, $id, $key, 1001);
check($item !== null && $item['secret'] === 'test-secret-123', 'decrypts original credential');
check(consume_submission($db, $id, $key, 1001) === null, 'second reveal denied');
$row = $db->query('SELECT * FROM submissions')->fetch();
check($row['ciphertext'] === null && $row['nonce'] === null && $row['status'] === 'viewed', 'consumed ciphertext removed');
$expired = store_submission($db, 'expired', '', 'not retrievable', $key, 1);
check(consume_submission($db, $expired, $key, 1 + TTL) === null, 'expiration is enforced at boundary');
$id = store_submission($db, 'race', '', 'race-secret', $key);
$workers = [];
for ($i=0; $i<8; $i++) {
    $cmd = [PHP_BINARY, __DIR__ . '/worker.php', $file, $id, base64_encode($key)];
    $workers[] = proc_open($cmd, [1=>['pipe','w'], 2=>['pipe','w']], $pipes[]);
}
$wins = 0;
foreach ($workers as $i => $process) { $out = stream_get_contents($pipes[$i][1]); $err = stream_get_contents($pipes[$i][2]); fclose($pipes[$i][1]); fclose($pipes[$i][2]); $code = proc_close($process); check($code === 0, 'race worker completed ' . ($i+1) . ($err ? ': '.$err : '')); $wins += (int)$out; }
check($wins === 1, 'exactly one of eight concurrent workers retrieves the secret');
unlink($file);
