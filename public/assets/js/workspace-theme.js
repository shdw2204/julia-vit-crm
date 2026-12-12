'use strict';

(() => {
    const key = 'julia-vit-ui-theme';
    let dark = false;
    try { dark = localStorage.getItem(key) === 'dark'; } catch { /* The theme is available for this page. */ }
    const root = document.documentElement;
    if (dark) root.dataset.theme = 'dark';
    document.addEventListener('DOMContentLoaded', () => {
        const toggle = document.querySelector('[data-theme-toggle]');
        if (!toggle) return;
        toggle.hidden = false;
        toggle.setAttribute('aria-pressed', String(dark));
        toggle.addEventListener('click', () => {
            dark = !dark;
            if (dark) root.dataset.theme = 'dark';
            else delete root.dataset.theme;
            toggle.setAttribute('aria-pressed', String(dark));
            try { localStorage.setItem(key, dark ? 'dark' : 'light'); } catch { /* Storage is optional. */ }
        });
    });
})();
