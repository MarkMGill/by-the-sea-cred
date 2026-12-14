<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';
$db = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout=5000');
echo consume_submission($db, $argv[2], base64_decode($argv[3], true)) === null ? '0' : '1';
