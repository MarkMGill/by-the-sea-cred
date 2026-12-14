#!/usr/bin/env python3
"""Small local hygiene scanner, not a replacement for SAST or secret scanning."""
from pathlib import Path
import re
import sys
root = Path(__file__).resolve().parents[1]
# Restrict checks to executable application PHP so test fixtures and docs don't trigger them.
files = [root / 'app.php', root / 'public/index.php', root / 'bin/setup.php']
rules = {
    'dynamic code execution': re.compile(r'\b(?:eval|assert)\s*\(', re.I),
    'shell execution': re.compile(r'\b(?:exec|shell_exec|system|passthru|popen)\s*\(', re.I),
    'private key material': re.compile(r'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----'),
    'AWS access key': re.compile(r'\bAKIA[0-9A-Z]{16}\b'),
}
findings = []
for file in files:
    for number, line in enumerate(file.read_text().splitlines(), 1):
        for name, pattern in rules.items():
            # Ignore PHP's PDO ->exec(), which runs SQL rather than a shell command.
            if pattern.search(line) and not (name == 'shell execution' and '->exec(' in line):
                findings.append(f'{file.relative_to(root)}:{number}: {name}')
if findings:
    print('\n'.join(findings))
    sys.exit(1)
print('PASS: local PHP hygiene scan (limited pattern checks; not a full security audit)')
