// Ivy panel on the student page: copy the draft message.
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-ivy-copy]');
    if (!btn) return;
    const box = document.getElementById(btn.dataset.ivyCopy);
    if (!box) return;
    const done = () => { const t = btn.textContent; btn.textContent = 'Copied'; setTimeout(() => { btn.textContent = t; }, 1500); };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(box.value).then(done, () => { box.select(); document.execCommand('copy'); done(); });
    } else {
        box.select();
        document.execCommand('copy');
        done();
    }
});
