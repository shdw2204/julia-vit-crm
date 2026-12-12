'use strict';

const sidebar = document.querySelector('#sidebar');
const menu = document.querySelector('#navigation');
const finder = document.querySelector('#finder');
const search = finder.querySelector('input');
const results = finder.querySelector('.results');
const entries = [...sidebar.querySelectorAll('nav a')];

function openDialog(dialog, trigger) {
    dialog.addEventListener('close', () => trigger.focus(), {once: true});
    dialog.showModal();
}

function dismissDialog(event) {
    const dialog = event.currentTarget;
    if (event.target.closest('.close')) {
        dialog.close();
    } else if (event.target === dialog) {
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right ||
            event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    }
}

for (const dialog of [menu, finder]) dialog.addEventListener('click', dismissDialog);
document.querySelector('.menu-open').addEventListener('click', event => {
    menu.append(sidebar);
    openDialog(menu, event.currentTarget);
});
menu.addEventListener('close', () => document.querySelector('.app-shell').prepend(sidebar));
matchMedia('(min-width: 881px)').addEventListener('change', event => {
    if (event.matches && menu.open) menu.close();
});

function filterLinks() {
    const term = search.value.toLocaleLowerCase('ru').trim();
    const matches = entries.filter(link => link.textContent.toLocaleLowerCase('ru').includes(term));
    results.replaceChildren(...matches.map(link => link.cloneNode(true)));
    finder.querySelector('p').hidden = matches.length > 0;
}
search.addEventListener('input', filterLinks);
search.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !event.isComposing) {
        event.preventDefault();
        finder.close();
        return;
    }
    if (event.key === 'Enter' && !event.isComposing) results.querySelector('a')?.click();
    if (event.key === 'ArrowDown') results.querySelector('a')?.focus();
});
document.querySelector('.search-open').addEventListener('click', event => {
    search.value = '';
    filterLinks();
    openDialog(finder, event.currentTarget);
});
document.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.code === 'KeyK' && !document.querySelector('dialog[open]')) {
        event.preventDefault();
        document.querySelector('.search-open').click();
    }
});
document.documentElement.classList.add('enhanced');

for (const anchor of document.querySelectorAll('.workspace nav a')) {
    if (anchor.pathname === location.pathname && !anchor.hash &&
        anchor.search === location.search && !anchor.hasAttribute('rel')) anchor.setAttribute('aria-current', 'page');
}
for (const table of document.querySelectorAll('.table-card table')) {
    const labels = [...table.querySelectorAll('thead th')].map(cell => cell.textContent.trim());
    for (const row of table.querySelectorAll('tbody tr')) {
        if (labels.length !== row.cells.length) continue;
        [...row.cells].forEach((cell, index) => {
            if (labels[index] && index > 0) cell.dataset.label = labels[index];
        });
    }
}
const options = document.querySelector('.view-options');
if (options) {
    const calendar = document.querySelector('.calendar-week');
    options.hidden = false;
    options.addEventListener('click', event => {
        if (!event.target.dataset.mode) return;
        calendar.classList.toggle('agenda-mode', event.target.dataset.mode === 'agenda');
        for (const button of options.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', String(event.target === button));
        }
    });
}

for (const editor of document.querySelectorAll('[data-editor]')) {
    const form = editor.querySelector('form');
    if (!form) continue;
    const dialog = document.createElement('dialog');
    dialog.className = 'drawer';
    dialog.setAttribute('aria-label', editor.dataset.editor);
    const heading = document.createElement('div');
    heading.className = 'page-head';
    const title = document.createElement('h2');
    title.textContent = editor.dataset.editor;
    const close = document.createElement('button');
    close.className = 'close icon-btn';
    close.type = 'button';
    close.setAttribute('aria-label', 'Закрыть');
    close.textContent = '×';
    heading.append(title, close);
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'button primary';
    trigger.textContent = '+ ' + editor.dataset.editor;
    editor.replaceWith(trigger);
    dialog.append(heading, form);
    document.querySelector('.workspace').append(dialog);
    dialog.addEventListener('click', dismissDialog);
    trigger.addEventListener('click', () => openDialog(dialog, trigger));
    const submit = form.querySelector('button[type="submit"]');
    if (submit) {
        const footer = document.createElement('div');
        footer.className = 'form-actions';
        footer.append(submit);
        form.append(footer);
    }
}
