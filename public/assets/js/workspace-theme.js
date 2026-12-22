'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const root = document.documentElement;
    const toggle = document.querySelector('[data-theme-toggle]');
    if (!toggle) return;
    const form = document.querySelector('[data-appearance]');
    const csrf = document.querySelector('meta[name=crm-csrf]');
    const output = form?.querySelector('output') || document.createElement('span');
    const mode = () => root.dataset.theme === 'dark' ? 'dark' : 'light';
    let saved = {palette:root.dataset.palette, mode:mode()};
    let saving = false;

    function apply(palette, value) {
        root.dataset.palette = palette;
        if (value === 'dark') root.dataset.theme = value;
        else delete root.dataset.theme;
        toggle.setAttribute('aria-pressed', String(value === 'dark'));
        if (form) {
            form.elements.palette.value = palette;
            form.elements.mode.value = value;
        }
    }

    async function save() {
        if (saving) return;
        saving = true;
        toggle.dataset.saving = 'true';
        const choice = {palette:root.dataset.palette, mode:mode()};
        const body = new URLSearchParams({...choice, version:toggle.dataset.version,
            [csrf.dataset.field]:csrf.content});
        if (form) output.textContent = 'Сохраняем…';
        try {
            const response = await fetch(toggle.dataset.save, {method:'POST', body, mode:'same-origin'});
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const token = page.querySelector('meta[name=crm-csrf]');
            if (token && page.body.dataset.crmUser === document.body.dataset.crmUser) {
                csrf.content = token.content;
                for (const f of document.forms) {
                    const field = f.elements.namedItem(csrf.dataset.field);
                    if (field) field.value = csrf.content;
                }
            }
            const next = page.querySelector('[data-appearance]');
            if (!response.ok || !next || !page.querySelector('meta[name=crm-success]') ||
                next.elements.palette.value !== choice.palette || next.elements.mode.value !== choice.mode) {
                throw new Error();
            }
            saved = choice;
            toggle.dataset.version = next.elements.version.value;
            for (const field of document.querySelectorAll('form[action$="/settings/profile"] [name=version], [data-appearance] [name=version]')) {
                field.value = toggle.dataset.version;
            }
            output.textContent = form ? 'Оформление сохранено' : '';
        } catch {
            apply(saved.palette, saved.mode);
            if (!form) toggle.after(output);
            output.textContent = 'Обновите страницу и повторите сохранение оформления.';
        } finally {
            saving = false;
            delete toggle.dataset.saving;
        }
        if (!form && mode() !== saved.mode) save();
    }

    toggle.hidden = false;
    apply(saved.palette, saved.mode);
    toggle.addEventListener('click', () => {
        apply(root.dataset.palette, mode() === 'dark' ? 'light' : 'dark');
        if (!form) save();
    });
    form?.addEventListener('change', () => {
        apply(form.elements.palette.value, form.elements.mode.value);
        output.textContent = '';
    });
    form?.addEventListener('submit', event => {
        event.preventDefault();
        save();
    });
});
