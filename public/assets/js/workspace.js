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

const workspace = document.querySelector('#workspace');
let drawerCount = 0;

function formValues(form) {
    return JSON.stringify([...form.elements].flatMap(control => {
        if (!control.name || !control.matches('input, textarea, select')) return [];
        if (control.matches('[type=hidden], [type=submit], [type=button]')) return [];
        if (control.type === 'file') {
            return [[control.name, [...control.files].map(file => [file.name, file.size, file.lastModified])]];
        }
        if (control.matches('[type=checkbox], [type=radio]') && !control.checked) return [];
        if (control.multiple) return [[control.name, [...control.selectedOptions].map(option => option.value)]];
        return [[control.name, control.value]];
    }));
}

function createDrawer(content, title, trigger, back) {
    const dialog = document.createElement('dialog');
    const id = 'workspace-editor-' + ++drawerCount;
    dialog.id = id;
    dialog.className = 'drawer workspace-editor';
    dialog.setAttribute('aria-labelledby', id + '-title');

    const heading = document.createElement('header');
    heading.className = 'drawer-heading';
    const name = document.createElement('h2');
    name.id = id + '-title';
    name.tabIndex = -1;
    name.textContent = title;
    const close = document.createElement('button');
    close.className = 'icon-btn';
    close.type = 'button';
    close.setAttribute('aria-label', 'Закрыть панель');
    close.textContent = '×';
    heading.append(name, close);

    const body = document.createElement('div');
    body.className = 'drawer-content';
    const validation = document.createElement('p');
    validation.className = 'notice error drawer-validation';
    validation.setAttribute('role', 'alert');
    validation.textContent = 'Проверьте выделенные поля.';
    validation.hidden = true;
    body.append(validation, content);
    const footer = document.createElement('footer');
    footer.className = 'drawer-footer';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'button secondary';
    cancel.textContent = 'Закрыть';
    footer.append(cancel);
    const forms = [...body.querySelectorAll('form[method="post" i]')];
    if (forms.length === 1) {
        const [form] = forms;
        form.id ||= id + '-form';
        for (const control of form.querySelectorAll('button:not([type]), button[type=submit], input[type=submit]')) {
            if (control.form !== form) continue;
            const actions = control.closest('.form-actions');
            control.setAttribute('form', form.id);
            footer.append(control);
            if (actions && !actions.querySelector('button, input')) actions.remove();
        }
    }

    const confirmation = document.createElement('dialog');
    confirmation.className = 'discard-dialog';
    confirmation.setAttribute('aria-labelledby', id + '-discard');
    const question = document.createElement('h2');
    question.id = id + '-discard';
    question.textContent = 'Закрыть без сохранения?';
    const explanation = document.createElement('p');
    explanation.textContent = 'Изменения в этой форме будут потеряны.';
    const choices = document.createElement('div');
    choices.className = 'form-actions';
    const keep = document.createElement('button');
    keep.type = 'button';
    keep.className = 'button primary';
    keep.textContent = 'Продолжить редактирование';
    const discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'button secondary';
    discard.textContent = 'Закрыть без сохранения';
    choices.append(keep, discard);
    confirmation.append(question, explanation, choices);

    let initial = [];
    let submitting = false;
    const dirty = () => forms.some((form, index) => formValues(form) !== initial[index]);
    const guard = event => {
        if (!submitting && dirty()) {
            event.preventDefault();
            event.returnValue = true;
        }
    };
    function leave() {
        window.removeEventListener('beforeunload', guard);
        if (back) location.assign(back);
        else dialog.close();
    }
    function requestClose() {
        if (submitting) return;
        if (dirty()) {
            confirmation.showModal();
            keep.focus();
        } else {
            leave();
        }
    }
    keep.addEventListener('click', () => confirmation.close());
    discard.addEventListener('click', () => {
        confirmation.close();
        // Dedicated routes discard edits by navigating back to the section.
        if (!back && dirty()) restore();
        leave();
    });

    // Keep references to original nodes so dynamically added rows can be discarded
    // without replacing the form or losing listeners installed by its page.
    // Inline editors only have fixed controls. Editors with dynamic rows use their own route.
    let controls = [];
    function open() {
        validation.hidden = true;
        for (const field of body.querySelectorAll('[aria-invalid=true]')) field.removeAttribute('aria-invalid');
        initial = forms.map(formValues);
        controls = forms.flatMap(form => [...form.elements].filter(control =>
            control.matches('input:not([type=hidden]), textarea, select')));
        controls = controls.map(control => ({
            control, value: control.value, checked: control.checked,
            selected: control.options && [...control.options].map(option => option.selected),
        }));
        submitting = false;
        dialog.removeAttribute('aria-busy');
        dialog.showModal();
        window.addEventListener('beforeunload', guard);
        name.focus();
    }
    function restore() {
        for (const {control, value, checked, selected} of controls) {
            if (selected) [...control.options].forEach((option, i) => { option.selected = selected[i]; });
            else if (control.type === 'file') control.value = '';
            else if (control.matches('[type=checkbox], [type=radio]')) control.checked = checked;
            else control.value = value;
        }
    }
    body.addEventListener('invalid', event => {
        event.target.setAttribute('aria-invalid', 'true');
        validation.hidden = false;
    }, true);
    body.addEventListener('input', event => {
        if (event.target.validity?.valid) event.target.removeAttribute('aria-invalid');
        validation.hidden = !body.querySelector('[aria-invalid=true]');
    });
    for (const form of forms) {
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (submitting) {
                event.preventDefault();
                return;
            }
            submitting = true;
            dialog.setAttribute('aria-busy', 'true');
            // Disabling a submitter here would remove its name/value from the POST.
            queueMicrotask(() => {
                if (event.defaultPrevented) {
                    submitting = false;
                    dialog.removeAttribute('aria-busy');
                }
            });
        });
    }
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            submitting = false;
            dialog.removeAttribute('aria-busy');
        }
    });
    close.addEventListener('click', requestClose);
    cancel.addEventListener('click', requestClose);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        requestClose();
    });
    dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right ||
            event.clientY < rect.top || event.clientY > rect.bottom) requestClose();
    });
    dialog.addEventListener('close', () => {
        window.removeEventListener('beforeunload', guard);
        trigger?.focus();
    });
    dialog.append(heading, body, footer, confirmation);
    workspace.append(dialog);
    trigger?.setAttribute('aria-controls', id);
    trigger?.addEventListener('click', open);
    if (back) open();
}

function drawerTrigger(label, primary = false) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button drawer-trigger ' + (primary ? 'primary' : 'secondary');
    button.setAttribute('aria-haspopup', 'dialog');
    button.textContent = label;
    return button;
}

for (const editor of workspace.querySelectorAll('[data-editor]')) {
    if (!editor.querySelector('form')) continue;
    const title = editor.dataset.editor;
    const trigger = drawerTrigger('+ ' + title, true);
    editor.replaceWith(trigger);
    editor.querySelector('summary')?.remove();
    createDrawer(editor, title, trigger);
}
for (const form of workspace.querySelectorAll('[data-drawer-form]')) {
    const title = form.dataset.drawerForm;
    const wrapper = form.parentElement;
    const trigger = drawerTrigger(form.dataset.drawerTrigger || title, /^(Добавить|Создать|Зарегистрировать)/.test(title));
    if (wrapper.matches('details') && [...wrapper.children].every(child => child === form || child.matches('summary'))) {
        wrapper.replaceWith(trigger);
    } else {
        form.replaceWith(trigger);
    }
    const content = document.createElement('div');
    content.append(form);
    createDrawer(content, title, trigger);
}
for (const editor of workspace.querySelectorAll('[data-drawer-page]')) {
    const {drawerPage, back} = editor.dataset;
    const exit = document.createElement('a');
    exit.className = 'button secondary';
    exit.href = back;
    exit.textContent = 'Вернуться в раздел';
    editor.replaceWith(exit);
    createDrawer(editor, drawerPage, null, back);
}
