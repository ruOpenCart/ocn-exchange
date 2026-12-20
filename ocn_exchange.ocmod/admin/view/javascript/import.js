(() => {
    'use strict';

    const form = document.getElementById('form-exchange-import');
    if (!form) return;

    const get = id => document.getElementById('import-' + id);
    const controls = form.querySelector('fieldset');
    const ui = form.dataset;
    const progress = get('progress');
    const error = get('error');
    const message = get('message');
    const fields = get('fields');
    const results = get('results');
    const apply = get('apply');
    const status = get('status');
    const labels = new Map(Array.from(status.options, option => [option.value, option.text]));
    let job;
    let revision;
    let page;
    let lastStatus;

    async function post(action, values) {
        const body = new FormData();
        for (const [key, value] of Object.entries(values)) {
            if (Array.isArray(value)) {
                value.forEach(item => body.append(key + '[]', item));
            } else {
                body.set(key, value);
            }
        }

        let data;
        try {
            const response = await fetch(ui[action], {method: 'POST', mode: 'same-origin', body});
            data = await response.json();
            if (!response.ok && !data?.error) throw new Error();
        } catch {
            throw new Error(ui.failure);
        }
        if (data?.error) throw new Error(data.error);
        if (!data?.job && action !== 'results') throw new Error(ui.failure);
        return data;
    }

    async function run(label, work) {
        if (controls.disabled) return;
        controls.disabled = true;
        error.hidden = true;
        progress.removeAttribute('value');
        progress.hidden = false;
        message.textContent = label;
        try {
            await work();
        } catch (reason) {
            error.textContent = reason.message;
            error.hidden = false;
            error.scrollIntoView({block: 'nearest'});
        } finally {
            message.textContent = '';
            progress.hidden = true;
            controls.disabled = false;
        }
    }

    function cell(row, text, tag = 'td') {
        const element = document.createElement(tag);
        element.className = 'text-break';
        element.textContent = text ?? '—';
        row.append(element);
        return element;
    }

    function clearResults() {
        results.hidden = true;
        if (apply) {
            apply.disabled = true;
            apply.dispatchEvent(new Event('invalidate'));
        }
    }

    function resetFile() {
        clearResults();
        job = revision = null;
        error.hidden = get('mapping').hidden = get('preview').hidden = get('sheet-group').hidden = true;
        const csv = /\.csv$/i.test(get('file').files[0]?.name ?? '');
        form.querySelectorAll('[data-csv]').forEach(group => group.hidden = !csv);
        get('decimal').disabled = !csv;
        if (!csv) get('decimal').value = '.';
    }

    function mapping() {
        return Array.from(fields.querySelectorAll('select'), select => select.value);
    }

    function validateMapping() {
        clearResults();
        const values = mapping();
        let valid = values.includes(get('key').value) && (values.includes('price') || values.includes('quantity'));
        for (const select of fields.querySelectorAll('select')) {
            const duplicate = select.value !== '' && values.indexOf(select.value) !== values.lastIndexOf(select.value);
            const unknown = !select.value && select.dataset.unknown === 'true';
            select.classList.toggle('is-invalid', duplicate);
            select.nextElementSibling.textContent = duplicate ? ui.duplicate : unknown ? ui.unknown : '';
            select.nextElementSibling.className = duplicate ? 'small text-danger' : 'small text-warning';
            if (duplicate) valid = false;
        }
        get('check').disabled = !valid;
        get('hint').hidden = valid;
    }

    function showPreview(data) {
        job = data.job;
        revision = data.revision;
        get('sheet').replaceChildren(...data.sheets.map((title, index) => new Option(title, index)));
        get('sheet').value = data.sheet;
        get('sheet-group').hidden = data.sheets.length < 2;
        get('header').value = data.header;
        get('total').textContent = data.total;

        const sample = get('sample');
        sample.tHead.replaceChildren();
        sample.tBodies[0].replaceChildren();
        const head = sample.tHead.insertRow();
        cell(head, ui.row, 'th');
        fields.replaceChildren();
        data.columns.forEach((title, index) => {
            const label = (index + 1) + '. ' + title;
            cell(head, label, 'th');
            const row = fields.insertRow();
            cell(row, label, 'th');
            const select = get('select').content.firstElementChild.cloneNode(true);
            select.setAttribute('aria-label', label);
            select.value = data.mapping[index] || '';
            select.dataset.unknown = String(!select.value);
            cell(row, '').append(select, document.createElement('div'));
        });
        for (const item of data.rows.slice(0, 20)) {
            const row = sample.tBodies[0].insertRow();
            cell(row, item.number, 'th');
            for (const value of item.cells) cell(row, value);
        }
        get('key').value = ['product_id', 'sku', 'model'].find(key => data.mapping.includes(key)) || 'product_id';
        get('mapping').hidden = get('preview').hidden = false;
        validateMapping();
    }

    function preview() {
        clearResults();
        get('mapping').hidden = true;
        if (!job || !get('header').reportValidity()) return;
        run(ui.reading, async () => {
            showPreview(await post('preview', {job, sheet: get('sheet').value || '0', header: get('header').value}));
        });
    }

    function renderRow(item) {
        const row = get('rows').insertRow();
        cell(row, item.number, 'th');
        cell(row, item.key_value);
        cell(row, item.product_id || '—');
        for (const key of ['price', 'quantity']) {
            const before = item.before?.[key];
            const after = item.after?.[key];
            cell(row, before);
            const proposed = cell(row, after);
            if (item.status === 'changed' && before !== after) proposed.classList.add('table-success', 'fw-semibold');
        }
        const result = cell(row, labels.get(item.status));
        if (['conflict', 'error'].includes(item.status)) result.classList.add('text-danger');
        const reason = cell(row, item.reason || '');
        if (item.warning) {
            const warning = document.createElement('div');
            warning.className = 'text-warning';
            warning.textContent = item.warning;
            reason.append(warning);
        }
    }

    async function loadPage(target) {
        const data = await post('results', {job, revision, status: status.value, page: target});
        const report = new URL(data.report.replaceAll('&amp;', '&'), document.baseURI);
        if (report.origin !== location.origin) throw new Error(ui.failure);
        get('report').href = report.href;
        for (const counter of results.querySelectorAll('[data-summary]')) {
            counter.textContent = data.summary[counter.dataset.summary] ?? 0;
        }
        get('warning').hidden = !Number(data.external);
        get('external').textContent = data.external;
        get('rows').replaceChildren();
        data.rows.forEach(renderRow);
        if (!data.rows.length) cell(get('rows').insertRow(), ui.empty).colSpan = 9;
        page = Number(data.page);
        lastStatus = status.value;
        get('page').textContent = page + ' / ' + Math.max(1, data.pages);
        get('prev').disabled = page <= 1;
        get('next').disabled = page >= data.pages;
        if (apply) {
            apply.dataset.job = job;
            apply.dataset.revision = revision;
            apply.disabled = !Number(data.summary.changed) || apply.dataset.confirmed === revision;
            get('recheck').hidden = apply.dataset.confirmed !== revision;
        }
        results.hidden = false;
    }

    function changePage(target) {
        run(ui.reading, async () => {
            try {
                await loadPage(target);
            } finally {
                status.value = lastStatus;
            }
        });
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        run(ui.uploading, async () => {
            resetFile();
            showPreview(await post('upload', {
                file: get('file').files[0], encoding: get('encoding').value,
                delimiter: get('delimiter').value, header: get('header').value
            }));
        });
    });

    get('check').addEventListener('click', () => run(ui.checking, async () => {
        clearResults();
        let state = await post('start', {
            job, revision, key: get('key').value, decimal: get('decimal').value, mapping: mapping()
        });
        job = state.job;
        revision = state.revision;
        while (!state.done) {
            progress.max = state.total || 1;
            progress.value = state.processed;
            message.textContent = ui.checking + ' ' + state.processed + ' / ' + state.total;
            state = await post('step', {job, revision});
        }
        status.value = '';
        await loadPage(1);
        results.scrollIntoView({block: 'start'});
    }));

    for (const id of ['file', 'encoding', 'delimiter']) get(id).addEventListener('change', resetFile);
    for (const id of ['header', 'sheet']) get(id).addEventListener('change', preview);
    for (const id of ['fields', 'key', 'decimal']) get(id).addEventListener('change', validateMapping);
    get('preview').addEventListener('click', preview);
    status.addEventListener('change', () => changePage(1));
    get('prev').addEventListener('click', () => changePage(page - 1));
    get('next').addEventListener('click', () => changePage(page + 1));
    controls.disabled = false;
    resetFile();
})();
