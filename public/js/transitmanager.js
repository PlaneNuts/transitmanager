/**
 * transitmanager plugin for GLPI
 *
 * CSP-safe confirmation for buttons and links: <button data-transitmanager-confirm="Message">.
 * Inline onclick handlers are blocked by GLPI's Content Security Policy (11.0.15+), and the
 * core data-glpi-confirm attribute only exists from 11.0.15, so the plugin ships its own.
 * Served from public/js/ as /plugins/transitmanager/js/transitmanager.js.
 */
document.addEventListener('click', (event) => {
    const element = event.target.closest('[data-transitmanager-confirm]');
    if (element === null) {
        return;
    }
    if (!window.confirm(element.getAttribute('data-transitmanager-confirm'))) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);
