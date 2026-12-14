// The credential stays in this page; clipboard access requires a user gesture.
const copyButton = document.getElementById('copy-credential');
const credential = document.getElementById('revealed');
const copyStatus = document.getElementById('copy-status');

if (copyButton && credential && copyStatus && navigator.clipboard && window.isSecureContext) {
    copyButton.hidden = false;
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(credential.value);
            copyStatus.textContent = 'Copied. Clear your clipboard when finished.';
        } catch {
            // Clipboard permission can be denied; allow the user to copy manually.
            credential.focus();
            credential.select();
            copyStatus.textContent = 'Copy was blocked. The credential is selected for manual copying.';
        }
    });
}
