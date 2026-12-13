(() => {
    function bind() {
        for (const nav of document.querySelectorAll('.roster:not([data-bound])')) {
            nav.dataset.bound = '1';
            const list = nav.querySelector('ul');
            const rows = [...list.children].map(node => ({node, pairs: JSON.parse(node.dataset.pairs)}));
            const fields = [...nav.querySelectorAll('[data-facet]')];
            fields.forEach((field, i) => {
                const values = rows.flatMap(row => row.pairs.map(pair => pair[i])).filter(Boolean);
                for (const name of new Set(values)) field.add(new Option(name,name));
            });
            nav.addEventListener('change', () => {
                for (const {node,pairs} of rows) node.hidden = fields.some(f => f.value)
                    && !pairs.some(pair => fields.every((f,i) => !f.value || f.value === pair[i]));
            });
            let desc = false;
            nav.querySelector('[data-flip]').onclick = () => {
                desc = !desc;
                rows.sort((a,b) => (desc ? -1 : 1) * a.node.innerText.localeCompare(b.node.innerText,'ru'));
                for (const row of rows) list.append(row.node);
            };
        }
    }
    bind();
    document.addEventListener('crm:workspace-updated',bind,true);
})();
document.addEventListener('input', event => {
    if (!event.target.matches('[data-find-member]')) return;
    const search = event.target.value.toLocaleLowerCase('ru').trim();
    document.querySelectorAll('.member-chips a, .member-row').forEach(row => {
        row.hidden = !(row.querySelector('h3') || row).textContent.toLocaleLowerCase('ru').includes(search);
    });
});
document.addEventListener('change', event => {
    const field = event.target;
    if (field.matches('[data-submit-select]')) {
        if (field.name === 'student') field.form.elements.preparation.value = '';
        field.form.requestSubmit();
    }
    if (field.matches('[data-order-threads]')) {
        const body = document.querySelector('[data-threads]');
        const rows = [...body.querySelectorAll('tr[data-name]')];
        rows.sort((a,b) => field.value === 'recent' ? a.dataset.index-b.dataset.index :
            (field.value === 'az' ? 1 : -1)*a.dataset.name.localeCompare(b.dataset.name,'ru'));
        body.append(...rows);
    }
});
if (new URLSearchParams(location.search).has('student') && location.pathname.endsWith('/finance/payments')) {
    document.querySelector('.receipt-action .drawer-trigger')?.click();
}
