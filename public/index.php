<?php
declare(strict_types=1);
// The built-in server serves only explicitly allowed static files.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if (PHP_SAPI === 'cli-server' && in_array($path, ['/assets/style.css', '/assets/bts-logo.png', '/assets/copy.js'], true)) return false;
require dirname(__DIR__) . '/app.php';
// Restrict permissions on newly created database and session-related files.
umask(0077);
header('Cache-Control: no-store, max-age=0'); header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer'); header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
ini_set('display_errors', '0'); ini_set('log_errors', '1');
// Only loopback HTTP is acceptable for this demo. Do not trust proxy headers.
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (!$https && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit('HTTPS is required.'); }
if ($https) header('Strict-Transport-Security: max-age=31536000');
session_name('bts_portal');
ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1');
session_set_cookie_params(['httponly' => true, 'secure' => $https, 'samesite' => 'Strict', 'path' => '/']); session_start();
$configPath = ROOT . '/storage/config.php';
if (!is_file($configPath)) { http_response_code(503); exit('Setup required. Run php bin/setup.php from the project directory.'); }
$config = require $configPath;
$key = base64_decode($config['key'] ?? '', true);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || empty($config['password_hash'])) { http_response_code(503); exit('Invalid configuration.'); }
try { $db = database(); } catch (Throwable $e) { http_response_code(503); exit('Service unavailable.'); }
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') csrf();
if (!in_array($method, ['GET', 'POST'], true)) { http_response_code(405); header('Allow: GET, POST'); exit; }
$error = '';
if ($path === '/' && $method === 'POST') {
    // Values are validated on the server; never repopulate a submitted credential.
    $secret = $_POST['secret'] ?? null; $label = $_POST['label'] ?? null; $note = $_POST['note'] ?? null;
    if (!is_string($secret) || !is_string($label) || !is_string($note) || trim($secret) === '' || strlen($secret) > 8192 || strlen($label) > 120 || strlen($note) > 500 || !mb_check_encoding($secret . $label . $note, 'UTF-8')) { $error = 'Enter a credential of up to 8,192 bytes. Labels and notes must be within their limits.'; }
    else { store_submission($db, trim($label) ?: 'Unlabeled submission', trim($note), $secret, $key); sodium_memzero($secret); $_SESSION['submitted'] = true; redirect('/submitted'); }
}
if ($path === '/login' && $method === 'POST') {
    $password = $_POST['password'] ?? ''; if (!is_string($password) || strlen($password) > 1024) $password = '';
    // Global rate limit is intentionally shared across sessions and IPs; it can be abused to lock out staff.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('DELETE FROM attempts WHERE attempted_at < ?')->execute([time() - 900]);
        $count = (int)$db->query('SELECT COUNT(*) FROM attempts')->fetchColumn();
        if ($count >= 5) { $db->exec('COMMIT'); $error = 'Too many attempts. Please try again in 15 minutes.'; }
        else {
            $valid = password_verify($password, $config['password_hash']);
            if (!$valid) $db->prepare('INSERT INTO attempts (attempted_at) VALUES (?)')->execute([time()]);
            $db->exec('COMMIT');
            if ($valid) { session_regenerate_id(true); $_SESSION = ['authenticated' => true, 'login_time' => time(), 'last_activity' => time()]; redirect('/dashboard'); }
            $error = 'Unable to sign in with that password.';
        }
    } catch (Throwable $e) { $db->exec('ROLLBACK'); http_response_code(503); exit('Service unavailable.'); }
}
if ($path === '/logout' && $method === 'POST') { auth(); $_SESSION = []; session_destroy(); redirect('/login'); }
if ($path === '/reveal' && $method === 'POST') {
    auth(); $id = $_POST['id'] ?? '';
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) { http_response_code(400); exit('Invalid request.'); }
    try { $item = consume_submission($db, $id, $key); } catch (Throwable $e) { http_response_code(503); exit('Unable to retrieve this submission.'); }
    page_start('Credential', true); ?>
    <div class="narrow"><div class="eyebrow">EMPLOYEE PORTAL / ONE-TIME VIEW</div><?php if (!$item): ?><section class="card"><h1>Credential unavailable</h1><p>It may have already been viewed or expired.</p><a class="button secondary" href="/dashboard">Return to inbox</a></section><?php else: ?><section class="card"><div class="icon">✓</div><h1>Credential revealed</h1><p>This credential has been removed from the inbox and cannot be viewed again. Store it in your approved secure location before leaving this page.</p><label>Submission label</label><p class="value"><?= h($item['label']) ?></p><?php if ($item['note'] !== ''): ?><label>Customer note</label><p class="value preserve"><?= h($item['note']) ?></p><?php endif ?><label for="revealed">Credential</label><textarea id="revealed" rows="5" readonly spellcheck="false"><?= h($item['secret']) ?></textarea><button id="copy-credential" class="button secondary" type="button" hidden>Copy credential</button><span id="copy-status" class="hint copy-status" role="status" aria-live="polite"></span><script src="/assets/copy.js" defer></script><p class="hint">Keep this screen private. Copied credentials may remain on your clipboard until replaced.</p><a class="button secondary" href="/dashboard">Done · Return to inbox</a></section><?php endif ?></div><?php page_end(); exit;
}
if ($path === '/dashboard' && $method === 'GET') {
    auth(); $items = $db->query('SELECT id, label, created_at, expires_at, status FROM submissions ORDER BY created_at DESC LIMIT 200')->fetchAll();
    page_start('Inbox', true); ?><div class="page-heading"><div><div class="eyebrow">EMPLOYEE PORTAL</div><h1>Credential inbox</h1><p>Review incoming submissions and retrieve credentials securely.</p></div><span class="badge">● &nbsp; SECURE INBOX</span></div><div class="notice"><strong>One-time access.</strong> Revealing a credential permanently removes it from the inbox. Make sure you’re ready to save it securely.</div><section class="card table-card"><div class="table-header"><div><h2>Submissions</h2><p>Newest submissions first · Times shown in UTC</p></div></div><?php if (!$items): ?><div class="empty"><div class="icon">◇</div><h3>No submissions yet</h3><p>When a customer sends a credential, it will appear here.</p></div><?php else: ?><div class="table-scroll"><table><thead><tr><th>LABEL</th><th>RECEIVED</th><th>EXPIRES</th><th>STATUS</th><th><span class="sr-only">Action</span></th></tr></thead><tbody><?php foreach ($items as $item): ?><tr><td class="label-cell"><?= h($item['label']) ?></td><td><?= gmdate('M j, Y H:i', (int)$item['created_at']) ?></td><td><?= gmdate('M j, Y H:i', (int)$item['expires_at']) ?></td><td><span class="status <?= h($item['status']) ?>"><?= h(ucfirst($item['status'])) ?></span></td><td><?php if ($item['status'] === 'pending'): ?><form action="/confirm" method="post"><?php hidden_csrf(); ?><input type="hidden" name="id" value="<?= h($item['id']) ?>"><button class="small-button">Review →</button></form><?php endif ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section><?php page_end(); exit;
}
if ($path === '/confirm' && $method === 'POST') {
    auth(); $id = $_POST['id'] ?? ''; if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) { http_response_code(400); exit('Invalid request.'); }
    $q = $db->prepare("SELECT label FROM submissions WHERE id=? AND status='pending' AND expires_at>?"); $q->execute([$id, time()]); $row = $q->fetch();
    page_start('Confirm reveal', true); ?><div class="narrow"><div class="eyebrow">EMPLOYEE PORTAL / REVIEW</div><section class="card"><div class="icon">!</div><?php if (!$row): ?><h1>Credential unavailable</h1><p>It may have already been viewed or expired.</p><a class="button secondary" href="/dashboard">Return to inbox</a><?php else: ?><h1>Ready to reveal?</h1><p>You’re about to reveal the credential for <strong><?= h($row['label']) ?></strong>. It can only be viewed once, even if this page is closed or the connection fails.</p><form action="/reveal" method="post"><?php hidden_csrf(); ?><input type="hidden" name="id" value="<?= h($id) ?>"><button class="button">Reveal credential once <span>→</span></button></form><a class="text-link" href="/dashboard">Cancel and return to inbox</a><?php endif ?></section></div><?php page_end(); exit;
}
if ($path === '/submitted' && $method === 'GET') { if (empty($_SESSION['submitted'])) redirect('/'); unset($_SESSION['submitted']); page_start('Submission received'); ?><div class="narrow"><section class="card success"><div class="icon">✓</div><div class="eyebrow">SUBMISSION COMPLETE</div><h1>Safely sent.</h1><p>Your credential has been submitted to the By-The-Sea team. It will expire after 24 hours and can be viewed only once.</p><div class="notice">Please let your BTS contact know you’ve sent it. Do not send the credential in your message.</div><a class="button secondary" href="/">Send another credential</a></section></div><?php page_end(); exit; }
if ($path === '/login' && $method === 'GET' || $path === '/login' && $method === 'POST') { page_start('Employee sign in'); ?><div class="narrow"><div class="eyebrow">BY-THE-SEA TEAM</div><section class="card"><div class="icon">⌑</div><h1>Employee sign in</h1><p>Access the secure credential inbox.</p><?php if ($error): ?><div class="error" role="alert"><?= h($error) ?></div><?php endif ?><form method="post" action="/login"><?php hidden_csrf(); ?><label for="password">Team password</label><input id="password" name="password" type="password" autocomplete="current-password" required maxlength="1024"><button class="button">Sign in <span>→</span></button></form><p class="hint">This area is for authorized By-The-Sea team members.</p></section><a class="text-link" href="/">← Return to customer submission</a></div><?php page_end(); exit; }
if ($path === '/' && ($method === 'GET' || $method === 'POST')) { page_start('Send a credential'); ?><div class="intro"><div><div class="eyebrow"><span class="eyebrow-dot">●</span> &nbsp; A SAFER WAY TO SHARE</div><h1>Send credentials<br><em>with confidence.</em></h1><p>Share an API key or credential with the By-The-Sea team through our secure transfer portal.</p></div><div class="intro-note"><div class="line-icon">◇</div><strong>Private by design</strong><p>Your credential is encrypted, expires after 24 hours, and can be viewed only once.</p></div></div><div class="content-grid"><section class="card form-card"><div class="section-kicker">SECURE SUBMISSION</div><h2>Send a credential</h2><p>Complete the fields below and we’ll take it from here.</p><?php if ($error): ?><div class="error" role="alert"><?= h($error) ?></div><?php endif ?><form method="post" action="/" autocomplete="off"><?php hidden_csrf(); ?><label for="label">Label <span>OPTIONAL</span></label><input id="label" name="label" maxlength="120" placeholder="e.g. Website API key"><p class="hint">A short name to help our team identify this submission.</p><label for="secret">Credential <span class="required">REQUIRED</span></label><textarea id="secret" name="secret" rows="5" required maxlength="8192" spellcheck="false" placeholder="Paste your API key or credential here"></textarea><p class="hint">Only include the credential in this field.</p><label for="note">Note <span>OPTIONAL</span></label><textarea id="note" name="note" rows="3" maxlength="500" placeholder="Anything else our team should know?"></textarea><p class="hint">Please don’t include credentials or sensitive information in the label or note.</p><button class="button">Send securely <span>→</span></button></form></section><aside class="aside"><div class="aside-top">HOW IT WORKS</div><div class="step"><span>01</span><div><strong>Submit securely</strong><p>Enter your credential and send it to our team.</p></div></div><div class="step"><span>02</span><div><strong>Let us know</strong><p>Tell your BTS contact you’ve sent it, without including the credential.</p></div></div><div class="step"><span>03</span><div><strong>One-time retrieval</strong><p>Our team can reveal it once before it expires.</p></div></div><div class="aside-footer">Questions? Contact your By-The-Sea representative.</div></aside></div><?php page_end(); exit; }
http_response_code(404); page_start('Not found'); ?><div class="narrow"><section class="card"><h1>Page not found</h1><a href="/">Return home</a></section></div><?php page_end();
