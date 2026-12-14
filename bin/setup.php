<?php
declare(strict_types=1);
// Run interactively once. Configuration is private and never belongs in Git.
if (PHP_SAPI !== 'cli') { exit(1); }
$path = dirname(__DIR__) . '/storage/config.php';
if (file_exists($path)) { fwrite(STDERR, "Configuration already exists; remove it manually only if resetting the demo.\n"); exit(1); }
if (PHP_VERSION_ID < 80400 || !extension_loaded('sodium') || !extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { exit("PHP 8.4+, sodium, pdo_sqlite and mbstring are required.\n"); }
echo "Enter a strong shared demo password (at least 16 characters; input is visible): ";
$password = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($password) < 16 || strlen($password) > 1024) { exit("Password must be 16–1024 bytes.\n"); }
$config = ['key' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];
$contents = "<?php\n// Generated demo credentials. Keep this file outside the public document root.\nreturn " . var_export($config, true) . ";\n";
umask(0077);
if (file_put_contents($path, $contents, LOCK_EX) === false) { exit("Unable to write configuration.\n"); }
chmod($path, 0600);
echo "Setup complete. Keep storage/config.php private and back up its key if needed.\n";
