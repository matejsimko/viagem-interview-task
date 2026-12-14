// Vlastní potvrzovací dialog místo nativního confirm(). Postavený na <dialog>,
// takže fokus, Esc a modalita fungují nativně a přístupně.

import { escapeHtml as h } from './format.js';

const ICONS = {
    download: '<path d="M12 4v11m0 0l-4.5-4.5M12 15l4.5-4.5M5 19h14"/>',
    danger: '<path d="M5 7h14M10 7V5h4v2m-7 0l1 12h8l1-12M10.5 11v5M13.5 11v5"/>',
};

/**
 * @param {{ title: string, message: string, confirmLabel: string, tone?: 'download' | 'danger', detail?: string }} options
 *        message a detail jsou HTML (volající escapuje uživatelská data)
 * @returns {Promise<boolean>}
 */
export function confirmDialog({ title, message, confirmLabel, tone = 'download', detail = '' }) {
    const dialog = document.createElement('dialog');
    dialog.className = `confirm glass tone-${tone}`;
    dialog.setAttribute('aria-labelledby', 'confirm-title');
    dialog.innerHTML = `
        <div class="confirm-icon"><svg viewBox="0 0 24 24" aria-hidden="true">${ICONS[tone]}</svg></div>
        <h2 id="confirm-title">${h(title)}</h2>
        <p>${message}</p>
        ${detail ? `<div class="confirm-detail">${detail}</div>` : ''}
        <form method="dialog" class="confirm-actions">
            <button class="btn ghost" value="cancel">Zrušit</button>
            <button class="btn ${tone === 'danger' ? 'danger' : 'primary'}" value="ok">${h(confirmLabel)}</button>
        </form>`;
    document.body.append(dialog);

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            resolve(dialog.returnValue === 'ok');
            dialog.remove();
        });
        // klik na pozadí (mimo obsah dialogu) = zrušit
        dialog.addEventListener('click', (e) => {
            if (e.target === dialog) dialog.close('cancel');
        });
        dialog.showModal();
        // výchozí fokus na bezpečnou volbu u mazání, na potvrzení u stahování
        dialog.querySelector(tone === 'danger' ? '[value=cancel]' : '[value=ok]').focus();
    });
}
