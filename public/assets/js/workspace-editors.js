'use strict';

(() => {
    const workspace = document.querySelector('#workspace');
    const sessionUser = document.body.dataset.crmUser;
    const notice = document.createElement('div');
    notice.className = 'workspace-feedback';
    notice.hidden = true;
    workspace.before(notice);

    function feedback(message, failure = false, link = null) {
        const text = document.createElement('span');
        text.textContent = message;
        notice.replaceChildren(text);
        notice.className = 'workspace-feedback notice ' + (failure ? 'error' : 'success');
        notice.setAttribute('role', failure ? 'alert' : 'status');
        if (link) {
            const action = document.createElement('a');
            action.href = link;
            action.textContent = failure ? 'Открыть форму'
                : /\/student\/finance\/checkout\/\d+$/.test(new URL(link).pathname)
                    ? 'Продолжить к тестовой оплате' : 'Открыть результат';
            notice.append(action);
        }
        const dismiss = document.createElement('button');
        dismiss.type = 'button';
        dismiss.className = 'icon-btn';
        dismiss.textContent = '×';
        dismiss.setAttribute('aria-label', 'Закрыть сообщение');
        dismiss.addEventListener('click', () => { notice.hidden = true; });
        notice.append(dismiss);
        notice.hidden = false;
    }

    function sameOrigin(url, base = location.href) {
        const resolved = new URL(url, base);
        return resolved.origin === location.origin && /^https?:$/.test(resolved.protocol) ? resolved : null;
    }

    async function readPage(url, init = {}) {
        const response = await fetch(url, {
            mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            signal: AbortSignal.timeout(init.method === 'POST' ? 180_000 : 25_000), ...init,
        });
        const html = response.headers.get('content-type')?.includes('text/html');
        const page = html ? new DOMParser().parseFromString(await response.text(), 'text/html') : null;
        const main = page?.body.dataset.crmUser === sessionUser ? page.querySelector('#workspace') : null;
        return {response, page, main};
    }

    function updateCsrf({page, main}) {
        if (!main) return;
        const token = page.querySelector('meta[name=crm-csrf]');
        const current = document.querySelector('meta[name=crm-csrf]');
        if (!token?.content || token.dataset.field !== current?.dataset.field) return;
        current.content = token.content;
        for (const form of document.forms) {
            const input = form.elements.namedItem(current.dataset.field);
            if (input instanceof HTMLInputElement && input.type === 'hidden') input.value = token.content;
        }
    }

    function moveEditor(result, editor) {
        const {page, response} = result;
        const installed = new Set([...document.querySelectorAll('link[rel=stylesheet]')].map(link => link.href));
        const styles = [];
        for (const link of page.querySelectorAll('link[rel=stylesheet]')) {
            const url = sameOrigin(link.getAttribute('href'), response.url);
            if (!url || installed.has(url.href)) continue;
            // The page theme belongs to the host, never to an editor loaded from another module.
            if (url.pathname.endsWith('/assets/css/modules.css')) continue;
            const style = document.createElement('link');
            style.rel = 'stylesheet';
            style.href = url.href;
            document.querySelector('#workspace-style').before(style);
            styles.push(style);
        }
        normalizeForms(editor, response.url);
        for (const script of editor.querySelectorAll('script')) script.remove();
        document.adoptNode(editor);
        return () => styles.forEach(style => style.remove());
    }

    function normalizeForms(root, source) {
        for (const form of root.querySelectorAll('form')) {
            const url = sameOrigin(form.getAttribute('action') || source, source);
            if (url) form.setAttribute('action', url.href);
        }
        for (const control of root.querySelectorAll('[formaction]')) {
            const url = sameOrigin(control.getAttribute('formaction'), source);
            if (url) control.setAttribute('formaction', url.href);
        }
    }

    function editorKey(trigger) {
        return trigger?.dataset.editorKey || trigger?.getAttribute('href');
    }

    function workspaceDetails() {
        return [...workspace.querySelectorAll('details:not(dialog details)')];
    }

    function detailKey(section) {
        return section.querySelector(':scope > summary')?.textContent.trim() || '';
    }

    const sheetFilters = '[data-lesson-search], [data-lesson-filter], [data-lesson-sort], [data-sheet-column]';
    const scrollAreas = '.table-card, .settings-nav, .calendar-scroll, .calendar-week, .month-viewport, .plan-table-scroll, .reference-directory-nav, .roster ul';

    function rememberPage() {
        const forms = [...workspace.querySelectorAll('form[method=get]:not(dialog form)')];
        return {
            x: scrollX, y: scrollY,
            agenda: workspace.querySelector('.calendar-week')?.classList.contains('agenda-mode'),
            sections: workspaceDetails().reduce((state, section) => {
                const key = detailKey(section);
                if (!state.has(key)) state.set(key, []);
                state.get(key).push(section.open);
                return state;
            }, new Map()),
            filters: forms.map(form => [...new FormData(form)]),
            sheet: [...workspace.querySelectorAll(sheetFilters)].map(field => field.value),
            scroll: [...workspace.querySelectorAll(scrollAreas)]
                .map(element => [element.scrollLeft, element.scrollTop]),
        };
    }

    async function refreshWorkspace(origin, state, key, beforeReplace) {
        const result = await readPage(origin);
        if (!result.response.ok || !result.main || new URL(result.response.url).pathname !== new URL(origin).pathname) {
            throw new Error('Workspace unavailable');
        }
        updateCsrf(result);
        normalizeForms(result.main, result.response.url);
        result.main.querySelectorAll('script').forEach(script => script.remove());

        const nextForms = [...result.main.querySelectorAll('form[method=get]')];
        nextForms.forEach((form, index) => {
            const values = state.filters[index];
            if (!values) return;
            for (const field of form.elements) {
                if (!field.name || !field.matches('select,textarea,input:not([type=hidden],[type=submit],[type=file])')) continue;
                const own = values.filter(([name]) => name === field.name).map(([, value]) => value);
                if (field.matches('[type=checkbox],[type=radio]')) field.checked = own.includes(field.value);
                else if (field.multiple) [...field.options].forEach(option => { option.selected = own.includes(option.value); });
                else if (own.length && (field.tagName !== 'SELECT' || [...field.options].some(option => option.value === own[0]))) field.value = own[0];
            }
        });
        [...result.main.querySelectorAll(sheetFilters)].forEach((field, index) => {
            if (state.sheet[index] === undefined) return;
            if (field.hasAttribute('data-sheet-column')) field.dataset.restore = state.sheet[index];
            else field.value = state.sheet[index];
        });
        beforeReplace();
        workspace.replaceChildren(...result.main.childNodes);
        for (const selector of ['.profile-link', '.bell', '.brand', '.sidebar-footer']) {
            const current = document.querySelector(selector);
            const next = result.page.querySelector(selector);
            if (current && next) current.replaceWith(next);
        }
        workspace.dispatchEvent(new Event('crm:workspace-updated'));
        enhanceEditors();
        for (const section of workspaceDetails()) {
            const open = state.sections.get(detailKey(section))?.shift();
            if (open !== undefined) section.open = open;
        }
        if (state.agenda) workspace.querySelector('[data-mode=agenda]')?.click();
        [...workspace.querySelectorAll(scrollAreas)].forEach((element, index) => {
            if (state.scroll[index]) element.scrollTo(...state.scroll[index]);
        });
        const focus = [...workspace.querySelectorAll('.drawer-trigger, [data-drawer-link]')]
            .find(trigger => key && editorKey(trigger) === key);
        (focus || workspace).focus({preventScroll: true});
        window.scrollTo(state.x, state.y);
    }

    function initContacts(root) {
        const list = root.querySelector('[data-contact-list]');
        const template = root.querySelector('template[data-contact-row]');
        if (!list || !template) return;
        function reindex() {
            [...list.querySelectorAll('.contact-editor')].forEach((row, i) => {
                row.querySelector('.contact-number').textContent = i + 1;
                row.querySelectorAll('[name]').forEach(field => {
                    field.name = field.name.replace(/contacts\[\d+\]/, `contacts[${i}]`);
                });
            });
        }
        root.querySelector('[data-add-contact]').addEventListener('click', () => {
            list.append(template.content.cloneNode(true));
            reindex();
            list.lastElementChild.querySelector('input').focus();
        });
        list.addEventListener('click', event => {
            if (!event.target.closest('.remove-contact')) return;
            event.target.closest('.contact-editor').remove();
            reindex();
            root.querySelector('[data-add-contact]').focus();
        });
        list.addEventListener('change', event => {
            if (!event.target.matches('input[type=checkbox][name$="[is_primary]"]') || !event.target.checked) return;
            for (const other of list.querySelectorAll('input[type=checkbox][name$="[is_primary]"]')) {
                if (other !== event.target) other.checked = false;
            }
        });
    }

    async function loadPicker(url, editor) {
        const result = await readPage(url);
        updateCsrf(result);
        const picker = result.main?.querySelector('[data-drawer-picker]');
        const source = result.main?.querySelector('select[name=student_id]');
        const select = editor.querySelector('select[name=student_id]');
        if (!result.response.ok || !picker || !source || !select) throw new Error('Picker unavailable');
        const selected = select.selectedOptions[0];
        const existing = selected?.value && ![...source.options].some(option => option.value === selected.value);
        if (existing) source.append(selected.cloneNode(true));
        const value = select.value;
        select.replaceChildren(...source.childNodes);
        select.value = value;
        normalizeForms(picker, result.response.url);
        editor.querySelector('[data-drawer-picker]').replaceWith(picker);
    }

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

    function createDrawer(content, title, trigger, options = {}) {
        const {back, remote, cleanup, source = location.href, onSaved} = options;
        const origin = location.href;
        initContacts(content);
        if (remote || back) {
            const exit = content.dataset.back;
            for (const link of content.querySelectorAll('a[href]')) {
                if (sameOrigin(link.getAttribute('href'), source)?.href === exit) link.hidden = true;
            }
        }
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
        const error = document.createElement('p');
        error.className = 'notice error drawer-server-error';
        error.setAttribute('role', 'alert');
        error.tabIndex = -1;
        error.hidden = true;
        body.prepend(error);
        const progress = document.createElement('p');
        progress.className = 'drawer-progress';
        progress.setAttribute('role', 'status');
        progress.hidden = true;
        const footer = document.createElement('footer');
        footer.className = 'drawer-footer';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'button secondary';
        cancel.textContent = 'Закрыть';
        footer.append(progress, cancel);
        const forms = [...body.querySelectorAll('form[method="post" i]')];
        const primaryForm = forms.length === 1 ? forms[0] : forms.find(form=>form.hasAttribute('data-drawer-primary-form'));
        if (primaryForm) {
            const form = primaryForm;
            const formId = form.getAttribute('id') || id + '-form';
            form.setAttribute('id', formId);
            for (const control of form.querySelectorAll('button:not([type]), button[type=submit], input[type=submit]')) {
                if (control.form !== form) continue;
                const actions = control.closest('.form-actions');
                control.setAttribute('form', formId);
                if (control.dataset.drawerPrimaryLabel) control.textContent=control.dataset.drawerPrimaryLabel;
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
        function busy(isBusy, message = 'Сохраняем изменения…') {
            submitting = isBusy;
            if (isBusy) dialog.setAttribute('aria-busy', 'true');
            else dialog.removeAttribute('aria-busy');
            body.inert = isBusy;
            progress.textContent = isBusy ? message : '';
            progress.hidden = !isBusy;
        }
        function showError(text) {
            error.textContent = text;
            error.hidden = false;
            body.scrollTop = 0;
            error.focus();
        }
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
            if (!back && !remote && dirty()) {
                restore();
                content.querySelector('[data-receipt-rates]')?.dispatchEvent(new Event('change'));
            }
            leave();
        });

        // Keep references to original nodes so dynamically added rows can be discarded
        // without replacing the form or losing listeners installed by its page.
        // Inline editors only have fixed controls. Editors with dynamic rows use their own route.
        let controls = [];
        function open() {
            validation.hidden = true;
            error.hidden = true;
            for (const field of body.querySelectorAll('[aria-invalid=true]')) field.removeAttribute('aria-invalid');
            initial = forms.map(formValues);
            controls = forms.flatMap(form => [...form.elements].filter(control =>
                control.matches('input:not([type=hidden]), textarea, select')));
            controls = controls.map(control => ({
                control, value: control.value, checked: control.checked,
                selected: control.options && [...control.options].map(option => option.selected),
            }));
            busy(false);
            dialog.showModal();
            window.addEventListener('beforeunload', guard);
            name.focus({preventScroll: true});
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
        async function complete(message, resultUrl) {
            busy(true);
            window.removeEventListener('beforeunload', guard);
            if (onSaved) {
                dialog.close();
                await onSaved(message, resultUrl);
                return;
            }
            if (back || content.hasAttribute('data-open-created-plan')) {
                location.assign(resultUrl);
                return;
            }
            const state = rememberPage();
            const key = editorKey(trigger);
            let destination = origin;
            const receipt = content.querySelector('[data-receipt-rates]');
            if (receipt && workspace.querySelector('form[data-overview]')) {
                const current = new URL(workspace.querySelector('form[data-overview]').action);
                current.search = location.search;
                const prep = receipt.closest('form').elements.preparation_id.value;
                if (prep !== workspace.querySelector('select[name=overview]')?.value || current.pathname !== location.pathname) {
                    current.searchParams.set('overview', prep);
                    destination = current.href;
                    state.filters = [];
                }
            }
            if (content.hasAttribute('data-open-report')) {
                const reportId = new URL(resultUrl).searchParams.get('report');
                const current = new URL(origin);
                if (reportId && current.pathname.endsWith('/teacher/feedback')) {
                    current.searchParams.set('report', reportId);
                    destination = current.href;
                }
            }
            const link = resultUrl === destination ? null : resultUrl;
            try {
                await refreshWorkspace(destination, state, key, () => dialog.close());
                if (destination !== origin) history.replaceState(history.state,'',destination);
                feedback(message, false, link);
            } catch {
                if (dialog.open) dialog.close();
                feedback(message + ' Список не обновился. Обновите страницу для проверки.', false, link);
            }
        }

        for (const form of forms) {
            form.addEventListener('submit', async event => {
                if (event.defaultPrevented) return;
                const submitter = event.submitter;
                // Named fields such as action, id and target can shadow properties on a form.
                const action = sameOrigin(submitter?.getAttribute('formaction') || form.getAttribute('action') || source, source);
                const target = submitter?.getAttribute('formtarget') || form.getAttribute('target') || '_self';
                if (!action || target !== '_self') return;
                event.preventDefault();
                if (submitting) return;
                const data = submitter ? new FormData(form, submitter) : new FormData(form);
                const enctype = submitter?.getAttribute('formenctype') || form.getAttribute('enctype');
                error.hidden = true;
                busy(true);
                let result;
                try {
                    const referrer = sameOrigin(source);
                    result = await readPage(action, {
                        method: 'POST', referrer: referrer?.href,
                        body: enctype === 'multipart/form-data' ? data : new URLSearchParams(data),
                    });
                    updateCsrf(result);
                } catch {
                    // A request can reach the server even when the response is lost.
                    try { updateCsrf(await readPage(origin)); } catch { /* The next attempt can refresh the token. */ }
                    busy(false);
                    showError('Не удалось получить ответ сервера. Ввод сохранён в панели. Перед повтором проверьте, сохранилась ли запись.');
                    return;
                }
                busy(false);
                const {response, page, main} = result;
                if (!response.ok || !main) {
                    const message = response.status === 403
                        ? 'Запрос отклонён. Проверьте права или повторите после обновления защиты формы.'
                        : response.status === 413 ? 'Файл превышает допустимый размер.'
                        : response.status === 503 ? 'Сохранение временно недоступно. Попробуйте позже.'
                        : !main && response.ok ? 'Сеанс завершён или доступ изменился. Откройте CRM в соседней вкладке для проверки.'
                        : 'Сервер не подтвердил сохранение. Введённые данные остались в панели.';
                    showError(message);
                    if (response.status === 403) {
                        try { updateCsrf(await readPage(origin)); } catch { /* Keep the form and report the original error. */ }
                    }
                    return;
                }
                const continuation = main.querySelector('[data-drawer-confirmation]');
                if (continuation) {
                    const dispose = moveEditor(result, continuation);
                    createDrawer(continuation, continuation.dataset.drawerPage, null, {
                        remote: true, source: response.url, cleanup: () => { dispose(); if (dialog.open) name.focus({preventScroll: true}); },
                        onSaved: complete,
                    });
                    return;
                }
                const serverError = page.querySelector('meta[name=crm-error]')?.content
                    || [...main.querySelectorAll('[data-drawer-page] .notice.error')].map(e => e.textContent.trim()).join(' ');
                if (serverError) {
                    showError(serverError);
                    return;
                }
                const success = page.querySelector('meta[name=crm-success]')?.content;
                if (!success || !response.redirected) {
                    showError('Сервер не подтвердил сохранение. Проверьте результат перед повторной отправкой.');
                    return;
                }
                await complete(success, response.url);
            });
        }

        async function findStudent(url) {
            if (submitting) return;
            busy(true, 'Ищем учеников…');
            error.hidden = true;
            try {
                await loadPicker(url, content);
                busy(false);
                content.querySelector('[data-drawer-picker] input[type=search]')?.focus();
            } catch {
                busy(false);
                showError('Не удалось обновить список учеников. Введённые данные сохранены.');
            } finally {
                busy(false);
            }
        }
        content.addEventListener('submit', event => {
            if (!event.target.closest('[data-drawer-picker]') || event.target.getAttribute('method')?.toLowerCase() !== 'get') return;
            event.preventDefault();
            const url = new URL(event.target.getAttribute('action') || source, source);
            url.search = new URLSearchParams(new FormData(event.target, event.submitter));
            findStudent(url);
        });
        content.addEventListener('click', event => {
            const link = event.target.closest('[data-drawer-picker] a[href]');
            if (!link || !plainClick(event)) return;
            const url = sameOrigin(link.href);
            if (!url) return;
            event.preventDefault();
            findStudent(url);
        });

        close.addEventListener('click', requestClose);
        cancel.addEventListener('click', requestClose);
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            requestClose();
        });
        dialog.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || event.isComposing || confirmation.open) return;
            event.preventDefault();
            requestClose();
        }, true);
        dialog.addEventListener('click', event => {
            if (event.target !== dialog) return;
            const rect = dialog.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right ||
                event.clientY < rect.top || event.clientY > rect.bottom) requestClose();
        });
        dialog.addEventListener('close', () => {
            window.removeEventListener('beforeunload', guard);
            if (remote) {
                dialog.remove();
                cleanup?.();
            }
            trigger?.focus({preventScroll: true});
        });
        dialog.append(heading, body, footer, confirmation);
        workspace.append(dialog);
        trigger?.setAttribute('aria-controls', id);
        if (!remote) trigger?.addEventListener('click', open);
        if (back || remote) open();
    }

    function drawerTrigger(label, primary = false) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'button drawer-trigger ' + (primary ? 'primary' : 'secondary');
        button.setAttribute('aria-haspopup', 'dialog');
        button.textContent = label;
        return button;
    }


    function plainClick(event) {
        return !event.defaultPrevented && event.button === 0 && !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
    }

    function setupReceipt(grid) {
        const form = grid.closest('form');
        const fields = form.elements;
        const rates = JSON.parse(grid.dataset.receiptRates);
        const money = cents => (cents / 100).toLocaleString('ru-RU', {minimumFractionDigits:2}) + ' ₽';
        function preview(event) {
            if (event && event.target !== grid && !['quantity','preparation_id'].includes(event.target.name)) return;
            const option = fields.preparation_id.selectedOptions[0]?.dataset || {};
            const quantity = fields.quantity.valueAsNumber;
            const gross = quantity === Number(option.count) && option.package !== ''
                ? Number(option.package) : quantity * Number(option.unit);
            const valid = fields.quantity.validity.valid && gross > 0;
            const credit = Math.min(gross, Number(option.credit));
            const matches = rates.filter(([, count, price]) => count === quantity && price === gross);
            const rate = matches.length === 1 ? matches[0] : null;
            fields.gross.value = valid ? gross : '';
            fields.net.value = valid ? gross - credit : '';
            fields.matched.value = rate?.[0] ?? '';
            const days = fields.validity_days;
            days.disabled = days.parentElement.hidden = !valid || !!rate || gross === credit;
            days.required = !days.disabled;
            grid.querySelector('output').textContent = !valid
                ? 'Выберите подготовку и количество занятий с установленной ценой.'
                : 'За занятие ' + money(gross / quantity) + ' · Пакет ' + money(gross)
                    + (credit ? ' · Зачёт ' + money(credit) : '')
                    + (gross === credit ? ' · Создайте пакет без нового платежа.' : ' · К оплате ' + money(gross-credit))
                    + (rate ? ' · Срок ' + rate[3] + ' дн.' : '');
        }
        grid.addEventListener('input', preview);
        grid.addEventListener('change', preview);
        form.addEventListener('reset', () => queueMicrotask(preview));
        preview();
    }

    function enhanceEditors() {
        workspace.querySelectorAll('[data-receipt-rates]').forEach(setupReceipt);
        for (const editor of workspace.querySelectorAll('[data-editor]:not(dialog *)')) {
            if (!editor.querySelector('form')) continue;
            const title = editor.dataset.editor;
            const trigger = drawerTrigger('+ ' + title, true);
            trigger.dataset.editorKey = 'editor:' + title;
            editor.replaceWith(trigger);
            editor.querySelector('summary')?.remove();
            createDrawer(editor, title, trigger);
        }
        for (const form of workspace.querySelectorAll('[data-drawer-form]:not(dialog *)')) {
            const title = form.dataset.drawerForm;
            const wrapper = form.parentElement;
            const trigger = drawerTrigger(form.dataset.drawerTrigger || title, /^(Добавить|Создать|Зарегистрировать)/.test(title));
            const id = form.elements.namedItem('id')?.value || form.elements.namedItem('preparation_id')?.value || '';
            trigger.dataset.editorKey = (form.getAttribute('action') || location.href) + '|' + id + '|' + trigger.textContent;
            if (wrapper.matches('details') && [...wrapper.children].every(child => child === form || child.matches('summary'))) {
                wrapper.replaceWith(trigger);
            } else {
                form.replaceWith(trigger);
            }
            const content = document.createElement('div');
            content.append(form);
            createDrawer(content, title, trigger);
        }
        for (const editor of workspace.querySelectorAll('[data-drawer-page]:not(dialog *)')) {
            const {drawerPage, back} = editor.dataset;
            const exit = document.createElement('a');
            exit.className = 'button secondary';
            exit.href = back;
            exit.textContent = 'Вернуться в раздел';
            editor.replaceWith(exit);
            normalizeForms(editor, location.href);
            createDrawer(editor, drawerPage, null, {back});
        }
        for (const link of workspace.querySelectorAll('[data-drawer-link]')) link.setAttribute('aria-haspopup', 'dialog');
    }

    function openSlot(anchor) {
        const kind = anchor.dataset.slot;
        const panel = document.createElement('div');
        panel.popover = 'auto';
        panel.className = 'panel plan-slot-editor';
        panel.setAttribute('role','group');
        const row = anchor.closest('[data-lesson-row]');
        if (kind === 'status') {
            for (const [action, label] of [['complete','Проведено'],['cancel','Отменено'],['show','Карточка занятия']]) {
                if (action === 'complete' && anchor.dataset.conduct !== '1') continue;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button secondary';
                button.textContent = label;
                button.onclick = () => {
                    panel.hidePopover();
                    anchor.dataset.transition = action;
                    anchor.click();
                };
                panel.append(button);
            }
        } else {
            const form = document.createElement('form');
            form.dataset.planInline = '';
            form.action = anchor.href + '/move';
            form.method = 'post';
            const token = document.getElementById('plan-lesson-remove').elements.namedItem(document.querySelector('meta[name=crm-csrf]').dataset.field);
            form.append(token.cloneNode(true));
            const picker = document.createElement('input');
            picker.type = kind;
            picker.required = true;
            picker.setAttribute('aria-label', kind === 'date' ? 'Новая дата' : 'Новое время');
            const parts = anchor.dataset.local.split('T');
            const index = kind === 'date' ? 0 : 1;
            picker.value = parts[index];
            const save = document.createElement('button');
            save.type = 'submit';
            save.className = 'button primary';
            save.textContent = 'Перенести';
            const error = document.createElement('div');
            error.setAttribute('role','alert');
            error.hidden = true;
            form.append(picker, save, error);
            form.addEventListener('formdata', event => {
                parts[index] = picker.value;
                event.formData.set('plan_start', parts.join('T'));
                event.formData.set('original_start', row.dataset.date);
                event.formData.set('reason', 'Изменение расписания из учебного плана');
            });
            panel.append(form);
        }
        workspace.append(panel);
        panel.addEventListener('toggle', () => {
            if (!panel.matches(':popover-open')) panel.remove();
        });
        panel.showPopover();
        const rect = anchor.getBoundingClientRect();
        panel.style.left = Math.max(4, Math.min(rect.left, innerWidth-panel.offsetWidth-8)) + 'px';
        panel.style.top = Math.max(4, Math.min(rect.bottom, innerHeight-panel.offsetHeight-8)) + 'px';
        const picker = panel.querySelector('input:not([type=hidden])');
        picker?.focus();
        try { picker?.showPicker(); } catch { /* Native input stays editable. */ }
    }

    workspace.addEventListener('submit', async event => {
        const form = event.target;
        if (form.matches('form[data-overview]')) {
            event.preventDefault();
            if (form.dataset.pending) return;
            const url = sameOrigin(form.action);
            url.search = new URLSearchParams(new FormData(form));
            const state = rememberPage();
            form.dataset.pending = 'true';
            form.querySelector('button[type=submit]').disabled = true;
            try {
                await refreshWorkspace(url.href, state, null, () => {});
                history.replaceState(history.state, '', url);
            } catch {
                feedback('Не удалось обновить подготовку. Повторите попытку.', true);
            } finally {
                delete form.dataset.pending;
                form.querySelector('button[type=submit]').disabled = false;
            }
            return;
        }
        if (!form.matches('form[data-plan-inline]') || event.defaultPrevented) return;
        event.preventDefault();
        if (form.dataset.pending) return;
        const origin = location.href;
        const action = sameOrigin(form.getAttribute('action'));
        if (!action) return;
        const state = rememberPage();
        const error = form.querySelector('[role=alert]');
        const submit = event.submitter || form.querySelector('button[type=submit]');
        const body = new URLSearchParams(new FormData(form));
        form.dataset.pending = 'true';
        submit.disabled = true;
        error.hidden = true;
        try {
            const result = await readPage(action, {method:'POST', body});
            updateCsrf(result);
            const confirmation = result.main?.querySelector('[data-drawer-confirmation]');
            if (confirmation) {
                const cleanup = moveEditor(result, confirmation);
                createDrawer(confirmation, confirmation.dataset.drawerPage, null,
                    {remote:true, source:result.response.url, cleanup});
                return;
            }
            const serverError = result.page?.querySelector('meta[name=crm-error]')?.content;
            const success = result.page?.querySelector('meta[name=crm-success]')?.content;
            if (serverError || !result.main || !result.response.redirected || !success) {
                if (result.response.status === 403) updateCsrf(await readPage(origin));
                throw new Error(serverError || 'Сервер отклонил изменение. Проверьте права и актуальность плана.');
            }
            try {
                await refreshWorkspace(origin, state, null, () => {});
                feedback(success);
            } catch {
                feedback(success + ' Обновите страницу для проверки.', false);
            }
        } catch (failure) {
            error.textContent = failure instanceof TypeError
                ? 'Не удалось получить ответ сервера. Введённый комментарий сохранён в поле.'
                : failure.message;
            error.hidden = false;
        } finally {
            delete form.dataset.pending;
            submit.disabled = false;
        }
    });

    let opening = false;
    workspace.addEventListener('click', async event => {
        const anchor = event.target.closest('a[data-drawer-link]');
        if (anchor?.dataset.slot && !anchor.dataset.transition) {
            event.preventDefault();
            openSlot(anchor);
            return;
        }
        if (!anchor || !plainClick(event) || (anchor.target && anchor.target !== '_self') || anchor.hasAttribute('download')) return;
        const url = sameOrigin(anchor.href);
        if (!url) return;
        if (workspace.querySelector('dialog.workspace-editor[open]')) return;
        event.preventDefault();
        if (opening) return;
        opening = true;
        anchor.setAttribute('aria-busy', 'true');
        const status = document.createElement('span');
        status.className = 'drawer-loading';
        status.setAttribute('role', 'status');
        status.textContent = 'Открываем форму…';
        anchor.after(status);
        notice.hidden = true;
        try {
            const result = await readPage(url);
            updateCsrf(result);
            const editor = result.main?.querySelector('[data-drawer-page], [data-drawer-preview]');
            if (!result.response.ok || !editor) throw new Error('Editor unavailable');
            if (anchor.dataset.transition === 'cancel') {
                const cancel = editor.querySelector('form[action$="/cancel"]');
                if (!cancel) throw new Error('Transition unavailable');
                editor.replaceChildren(cancel);
                editor.dataset.drawerPreview = 'Отменить занятие';
            }
            const cleanup = moveEditor(result, editor);
            createDrawer(editor, editor.dataset.drawerPage || editor.dataset.drawerPreview, anchor, {remote: true, cleanup, source: result.response.url});
        } catch {
            feedback('Не удалось открыть форму. Проверьте соединение и права доступа или откройте форму по прямой ссылке.', true, url.href);
        } finally {
            delete anchor.dataset.transition;
            opening = false;
            anchor.removeAttribute('aria-busy');
            status.remove();
        }
    });
    enhanceEditors();
})();
