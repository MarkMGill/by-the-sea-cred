# By-The-Sea Secure Key Transfer Portal

A small, plain PHP 8.4+ / SQLite **sample exercise**. Customers submit a credential; authorized BTS staff sign in to an inbox and explicitly reveal it once. No Node, framework, database server, or third-party runtime dependencies are required.

**Local demonstration only: use synthetic credentials.** The built-in PHP server is not a production server, and the shared team password is not production authentication. This project has not had an independent security audit. Never expose the development server publicly.

## Run locally

Requirements: PHP 8.4 or newer with `pdo_sqlite`, `sodium`, and `mbstring`. Python 3 is needed only for two test scripts. Check with `php -v` and `php -m`.

```sh
php bin/setup.php
php -S 127.0.0.1:8000 -t public public/index.php
```

Open <http://127.0.0.1:8000/>. Setup asks for a shared demo password of at least 16 characters, creates a random encryption key and stores a password hash in `storage/config.php`. **The password input is visible in the terminal.** Use a unique demo password, not a real BTS password. Keep the generated file private; the `storage` directory is ignored by Git and is outside the web root. Setup refuses to overwrite existing configuration. SQLite initializes automatically on the first request. On the customer page submit a fake credential; click **Employee sign in** and use the setup password. In the dashboard choose **Review**, then **Reveal credential once**.

Stop the server with Ctrl-C. For a fresh demonstration, stop it and remove the generated files in `storage` (including the database, its possible journal files and config), then rerun setup. This deletes the encryption key and all submissions. The logo is the image displayed in the header of [By-The-Sea.com](https://by-the-sea.com/images/logo-inverted.png); the primary `#1B2A3B` and accent `#667C90` are from its published stylesheet. Branding is included for this exercise; confirm rights before any broader use.

## Tests and checks

```sh
php tests/test.php
python3 tests/web_flow.py
python3 tests/security_scan.py
php -l app.php
php -l public/index.php
php -l bin/setup.php
```

The first test checks authenticated encryption, expiry, one-time consumption, and eight separate competing processes against SQLite. The web test starts a temporary server on loopback with a disposable copy and tests CSRF, validation, authentication, escaping, the reveal flow and logout. It needs permission to bind a local socket. The local hygiene scanner searches application PHP for a few dangerous execution patterns and common key markers; **it is a limited custom check, not a full SAST or secrets scanner**. There are no Composer or other runtime packages to audit. Run dedicated scanners such as Semgrep and Gitleaks in CI and review their findings before production; neither was available for this sample. Tests and scans cannot prove security.

## Security decisions and limitations

- Server validates types, size limits, nonempty secret, and UTF-8. Prepared statements handle database input, and dynamic HTML is escaped. Labels and notes are **stored as plaintext metadata**; the form asks customers not to put credentials there. The dashboard lists labels, timestamps, and statuses only. Notes appear only on the reveal page.
- PHP sodium `secretbox` encrypts and authenticates the credential with a random nonce. The random 256-bit key is in a separate, owner-readable configuration file. This helps if only the database is exposed; it does not protect against compromise of both the key and database, the application process, or an authenticated user's device. Key loss makes pending entries unreadable.
- Submissions expire after 24 hours. Expiry is checked at reveal and ciphertext is cleared when the app next handles a request; a quiet deployment does not run cleanup until a request arrives. Viewed and expired metadata remains in the database. SQLite `secure_delete` is enabled, but SQLite journals, storage media, snapshots and backups may retain old ciphertext or metadata; it is not a guarantee of secure erasure.
- Reveal is an authenticated CSRF-protected POST after an explicit confirmation. SQLite `BEGIN IMMEDIATE` locks out competing writers before the row is read; a successful claim clears ciphertext and commits **before** returning plaintext. At most one caller can get the value. If the response is lost or the browser closes after the commit, the credential is lost and the customer must resubmit. A database error fails closed.
- Shared-password verification uses PHP's password hash API; sessions use strict mode, an HTTP-only, SameSite=Strict cookie, ID regeneration on login, a 15-minute idle timeout and an 8-hour maximum lifetime. Five failed attempts globally per rolling 15 minutes block further logins, including correct ones. This simple throttle can itself be used for denial of service, doesn't distinguish employees, and is not a substitute for production controls.
- Requests use session-bound CSRF tokens. The app sets no-store, CSP, frame, MIME-sniffing, referrer and permissions headers; it uses no external scripts, tracking, analytics or fonts. The secret is not intentionally placed in URLs, application logs, the dashboard, or browser storage. A reveal is still visible to the user, browser, extensions, screen captures, and endpoint tools; no web app can prevent those exposures. Do not log HTTP bodies, crash dumps, or session data.
- Locally HTTP is allowed only for loopback clients; direct non-loopback HTTP is rejected. Cookies are marked Secure under HTTPS. This check is not a deployment architecture or a defense against an incorrectly configured reverse proxy. Set up and verify HTTPS at the public edge; don't rely on forwarded headers from untrusted clients. The local web server and the PHP CLI may log request paths but the application never puts credential data in them.
- No email or notification integration is provided: the confirmation asks the customer to notify their BTS contact without including the credential. The portal is not a long-term secrets vault. The inbox shows the most recent 200 entries; pagination and retention management are production follow-ups.

## Before production / next steps

Integrate BTS identity and role-based authorization with individual accounts, MFA, revocation and attributable, secret-free audit events. Use a managed secret vault/KMS and carefully scoped service identities; establish key rotation, backup, recovery and retention procedures. Use a hardened TLS reverse proxy and production web server, restrict ingress and file permissions, add secure proxy configuration, enforce request-body and submission-rate limits, and arrange durable scheduled expiry and metadata cleanup. Improve per-account and network rate limiting without an easy global lockout, monitoring, alerting, accessibility and usability; add CSRF token lifecycle controls as appropriate. Add operational handling for lost reveals, notifications, pagination and abuse. Run dedicated dependency, secret, SAST and dynamic scanners, security review and penetration testing against the actual deployment. Consider direct credential delegation or a managed vault sharing workflow to avoid collecting reusable keys where the provider supports it.

## Transcript

See [CONVERSATION.md](CONVERSATION.md) for the user-visible conversation available to the agent during this task, including its limitations. Export the full transcript from Codex if your submission requires a verbatim record of tool calls, approvals, or messages after that file was written.
