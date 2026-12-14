<?php
declare(strict_types=1);
// The public document root is public/. Secrets and this code stay outside it.
const ROOT = __DIR__;
const TTL = 86400;
function database(): PDO {
    static $db;
    if ($db instanceof PDO) return $db;
    $db = new PDO('sqlite:' . ROOT . '/storage/portal.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=5000');
    // Overwrite deleted database content where SQLite can; backups and journals may retain it.
    $db->exec('PRAGMA secure_delete=ON');
    $db->exec('CREATE TABLE IF NOT EXISTS submissions (id TEXT PRIMARY KEY, label TEXT NOT NULL, note TEXT NOT NULL, ciphertext BLOB, nonce BLOB, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, status TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS attempts (id INTEGER PRIMARY KEY, attempted_at INTEGER NOT NULL)');
    // Purge expired ciphertext on every request; production also needs a scheduled job.
    $q = $db->prepare("UPDATE submissions SET ciphertext=NULL, nonce=NULL, status='expired' WHERE status='pending' AND expires_at <= ?");
    $q->execute([time()]);
    return $db;
}
function encrypt_secret(string $plain, string $key): array {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return [sodium_crypto_secretbox($plain, $nonce, $key), $nonce];
}
function store_submission(PDO $db, string $label, string $note, string $secret, string $key, ?int $now = null): string {
    $now ??= time(); $id = bin2hex(random_bytes(16));
    [$cipher, $nonce] = encrypt_secret($secret, $key);
    $q = $db->prepare("INSERT INTO submissions VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')");
    $q->execute([$id, $label, $note, $cipher, $nonce, $now, $now + TTL]);
    return $id;
}
function consume_submission(PDO $db, string $id, string $key, ?int $now = null): ?array {
    $now ??= time();
    // BEGIN IMMEDIATE serializes contenders before reading. Commit removal before reveal.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $q = $db->prepare("SELECT label, note, ciphertext, nonce FROM submissions WHERE id=? AND status='pending' AND expires_at>?");
        $q->execute([$id, $now]); $row = $q->fetch();
        if (!$row) { $db->exec('COMMIT'); return null; }
        // Authentication failure does not consume the row; no plaintext is returned on error.
        $plain = sodium_crypto_secretbox_open($row['ciphertext'], $row['nonce'], $key);
        if ($plain === false) throw new RuntimeException('Decryption failed');
        $q = $db->prepare("UPDATE submissions SET ciphertext=NULL, nonce=NULL, status='viewed' WHERE id=? AND status='pending'");
        $q->execute([$id]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Claim failed');
        $db->exec('COMMIT');
        return ['label' => $row['label'], 'note' => $row['note'], 'secret' => $plain];
    } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf(): void {
    if (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals(token(), $_POST['csrf'])) { http_response_code(403); exit('Request could not be verified.'); }
}
function redirect(string $path): never { header('Location: ' . $path, true, 303); exit; }
function auth(): void {
    if (empty($_SESSION['authenticated']) || time() - ($_SESSION['last_activity'] ?? 0) > 900 || time() - ($_SESSION['login_time'] ?? 0) > 28800) { $_SESSION = []; redirect('/login'); }
    $_SESSION['last_activity'] = time();
}
function page_start(string $title, bool $employee = false): void { ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= h($title) ?> | By-The-Sea</title><link rel="stylesheet" href="/assets/style.css"></head><body>
<header class="header"><div class="header-inner"><a class="brand" href="/"><img src="/assets/bts-logo.png" alt=""><span>By-The-Sea.com<small>SECURE KEY TRANSFER</small></span></a><?php if ($employee): ?><form action="/logout" method="post"><input type="hidden" name="csrf" value="<?= h(token()) ?>"><button class="nav-button">Sign out</button></form><?php else: ?><a class="nav-link" href="/login">Employee sign in <span aria-hidden="true">→</span></a><?php endif ?></div></header><main class="wrap">
<?php }
function page_end(): void { ?></main><footer><div class="footer-inner"><span>By-The-Sea.com <span class="dot">•</span> Secure key transfer</span><span>Sample application</span></div></footer></body></html><?php }
function hidden_csrf(): void { ?><input type="hidden" name="csrf" value="<?= h(token()) ?>"><?php }
