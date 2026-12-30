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
    const mode = get('mode');
    const supplier = get('supplier');
    const supplierSettings = get('supplier-settings');
    const supplierDefaults = {markup: '0', step: '0.0001', rounding: 'nearest', sku_map: '', category_map: ''};
    const keyField = get('key');
    const options = [...get('select').content.firstElementChild.options];
    const titles = new Map(options.map(option => [option.value, option.text]));
    const details = options.filter(option => option.hasAttribute('data-product-detail')).map(option => option.value);
    const allowed = {
        prices: ['product_id', 'sku', 'model', 'price', 'quantity', 'export_id'],
        products: ['product_id', 'sku', 'model', 'name', 'price', 'quantity', 'status', 'export_id', ...details],
        supplier: ['supplier_sku', 'price', 'quantity'],
        categories: ['category_id', 'category_path', 'name', 'parent_id', 'parent_path', 'status']
    };
    if (ui.categoryAccess === '1') {
        allowed.products.push('category');
        allowed.supplier.push('category');
    }
    let profile;
    let headers;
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

    function scope() {
        return {...(supplierActive() ? {supplier: '1'} : {}), mode: mode.value, language_id: get('language').value, store_id: get('store').value};
    }

    function format() {
        return get('file').files[0]?.name.match(/\.(csv|xml|yml)$/i)?.[1].toLowerCase() ?? 'xlsx';
    }

    function supplierActive() {
        return mode.value === 'products' && supplier.checked;
    }

    function setSupplier(config = {}) {
        supplier.checked = config.supplier === '1';
        for (const [key, initial] of Object.entries(supplierDefaults)) {
            if (get(key)) get(key).value = config[key] ?? initial;
        }
    }

    function supplierParams() {
        if (!supplierActive()) return {};
        const result = {supplier: '1'};
        for (const key of Object.keys(supplierDefaults)) result[key] = get(key)?.value ?? '';
        for (const key of ['markup', 'step']) result[key] = result[key].trim().replace(',', '.');
        return result;
    }

    function updateMode() {
        const categories = mode.value === 'categories';
        const active = supplierActive();
        get('supplier-group').hidden = mode.value !== 'products';
        supplierSettings.disabled = !active;
        form.querySelectorAll('[data-catalog]').forEach(node => node.hidden = mode.value === 'prices' || (active && node.hasAttribute('data-standard')));
        form.querySelectorAll('[data-mode]').forEach(node => node.hidden = (active ? 'supplier' : mode.value) !== node.dataset.mode);
        form.querySelectorAll('[data-not-categories]').forEach(node => node.hidden = categories);
        for (const option of keyField.options) {
            option.disabled = option.hidden = (option.value === 'category_id') !== categories || (option.value === 'supplier_sku') !== active;
        }
        keyField.disabled = categories || active;
        keyField.value = categories ? 'category_id' : active ? 'supplier_sku' : 'product_id';
        if (apply) apply.hidden = categories && apply.dataset.categories !== '1';
    }

    function profileNote(text) {
        get('profile-warning').textContent = text;
        get('profile-warning').hidden = !text;
    }

    function resetFile() {
        clearResults();
        job = revision = null;
        error.hidden = get('mapping').hidden = get('preview').hidden = get('sheet-group').hidden = true;
        const header = get('header');
        header.readOnly = ['xml', 'yml'].includes(format());
        if (header.readOnly) header.value = '1';
        const csv = format() === 'csv';
        form.querySelectorAll('[data-csv]').forEach(group => group.hidden = !csv);
        get('decimal').disabled = !csv;
        if (!csv) get('decimal').value = '.';
        else if (profile?.format === 'csv') get('decimal').value = profile.decimal;
    }

    function mapping() {
        return Array.from(fields.querySelectorAll('select'), select => select.value);
    }

    function validateMapping() {
        clearResults();
        const values = mapping();
        const has = field => values.includes(field);
        const stock = has('options') || has('variants');
        get('stock-note').hidden = mode.value !== 'products' || !stock || (has('options') && has('variants') && has('export_id'));
        get('translation-note').hidden = mode.value !== 'products' || !has('translations') ||
            !['name', 'meta_title', 'meta_description', 'meta_keyword'].some(has);
        let valid = has(keyField.value) && (has('price') || has('quantity'));
        if (mode.value === 'products') valid = has(keyField.value) && ['name','price','quantity','category','status', ...details].some(has);
        if (mode.value === 'categories') valid = has('category_id') || has('category_path') || has('name');
        get('only-existing').hidden = mode.value !== 'products' || keyField.value !== 'product_id';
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
        headers = data.columns;
        let values = data.mapping;
        let selectedKey = null;
        profileNote('');
        if (profile) {
            const sameFile = profile.format === format() && Number(profile.sheet) === Number(data.sheet) && profile.mode === mode.value;
            const sameHeaders = headers.length === profile.columns.length && headers.every((title, i) => title === profile.columns[i]);
            if (sameFile && sameHeaders) {
                values = profile.mapping;
                selectedKey = profile.key;
            } else {
                values = headers.map(() => '');
                if (!supplierActive()) form.dataset.profileId = '0';
                profileNote(sameFile ? ui.headers : ui.mismatch);
            }
        }

        const sample = get('sample');
        sample.tHead.replaceChildren();
        sample.tBodies[0].replaceChildren();
        const head = sample.tHead.insertRow();
        cell(head, ui.row, 'th');
        fields.replaceChildren();
        const active = supplierActive();
        const choices = allowed[active ? 'supplier' : mode.value];
        data.columns.forEach((title, index) => {
            const label = (index + 1) + '. ' + title;
            cell(head, label, 'th');
            const row = fields.insertRow();
            cell(row, label, 'th');
            const select = get('select').content.firstElementChild.cloneNode(true);
            select.setAttribute('aria-label', label);
            for (const option of [...select.options]) {
                if (option.value && !choices.includes(option.value)) option.remove();
                if (active && option.value === 'price') option.text = ui.supplierPrice;
                if (active && option.value === 'category') option.text = ui.supplierCategory;
            }
            select.value = choices.includes(values[index]) ? values[index] : '';
            select.dataset.unknown = String(!select.value);
            cell(row, '').append(select, document.createElement('div'));
        });
        for (const item of data.rows.slice(0, 20)) {
            const row = sample.tBodies[0].insertRow();
            cell(row, item.number, 'th');
            for (const value of item.cells) {
                const td = cell(row, value);
                td.style.whiteSpace = 'pre-wrap';
                td.style.overflowWrap = 'anywhere';
                td.style.minWidth = '7rem';
            }
        }
        if (active) {
            keyField.value = 'supplier_sku';
        } else if (mode.value !== 'categories') {
            keyField.value = selectedKey || ['product_id', 'sku', 'model'].find(key => values.includes(key)) || 'product_id';
        }
        get('mapping').hidden = get('preview').hidden = false;
        validateMapping();
    }

    function preview() {
        clearResults();
        get('mapping').hidden = true;
        if (!job || !get('header').reportValidity()) return;
        run(ui.reading, async () => {
            showPreview(await post('preview', {...scope(), job, sheet: get('sheet').value || '0', header: get('header').value}));
        });
    }

    const jsonColumns = new Set(['options','variants','discounts','specials','translations']);

    function displayValue(key, value) {
        if (value === '' || value == null) return '—';
        if (!jsonColumns.has(key)) return String(value);
        // One record per line keeps matching option IDs and language codes easy to compare.
        // Preserve the original text for invalid JSON and empty collections.
        try {
            const records = JSON.parse(value);
            const lines = Object.entries(records).map(([id, record]) =>
                (Array.isArray(records) ? '' : JSON.stringify(id) + ': ') + JSON.stringify(record));
            if (lines.length) {
                const [start, end] = Array.isArray(records) ? '[]' : '{}';
                return start + '\n' + lines.join(',\n') + '\n' + end;
            }
        } catch {}
        return String(value);
    }

    function comparison(row, item) {
        const keys = new Set([...Object.keys(item.before || {}), ...Object.keys(item.after || {})]);
        for (const phase of ['before', 'after']) {
            const td = cell(row, keys.size ? '' : '—');
            td.style.minWidth = '12rem';
            td.style.verticalAlign = 'top';
            for (const key of keys) {
                const line = document.createElement('div');
                const value = item[phase]?.[key];
                const label = document.createElement('span');
                label.className = 'text-muted fw-normal';
                label.textContent = (titles.get(key) || key) + ' · ';
                line.append(label, displayValue(key, value));
                line.style.whiteSpace = 'pre-wrap';
                line.style.overflowWrap = 'anywhere';
                if (phase === 'after' && value !== item.before?.[key]) line.className = 'fw-semibold';
                td.append(line);
            }
        }
    }

    form.addEventListener('catalog-comparison', event => comparison(event.detail.row, event.detail.item));

    function renderRow(item) {
        const row = get('rows').insertRow();
        cell(row, item.number, 'th');
        cell(row, item.key_value);
        cell(row, item.status === 'new' ? ui.create : item.product_id || '—');
        if (mode.value === 'prices') {
            for (const key of ['price', 'quantity']) {
                const before = item.before?.[key];
                const after = item.after?.[key];
                cell(row, before);
                const proposed = cell(row, after);
                if (item.status === 'changed' && before !== after) proposed.classList.add('table-success', 'fw-semibold');
            }
        } else {
            comparison(row, item);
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

    async function loadPage(target, review = false) {
        const data = await post('results', {job, revision, status: status.value, page: target, review: review ? '1' : '0'});
        if (review) {
            const snapshot = data.review;
            if (!snapshot) throw new Error(ui.failure);
            for (const [id, key] of Object.entries({store: 'store_id', language: 'language_id', encoding: 'encoding', delimiter: 'delimiter'})) {
                get(id).value = String(snapshot[key]);
                if (get(id).value !== String(snapshot[key])) throw new Error(ui.failure);
            }
            get('header').value = snapshot.header;
            setSupplier({...snapshot, supplier: '1'});
            profileNote(snapshot.profile + ' · ' + snapshot.format.toUpperCase());
        }
        const report = new URL(data.report.replaceAll('&amp;', '&'), document.baseURI);
        if (report.origin !== location.origin) throw new Error(ui.failure);
        get('report').href = report.href;
        if (mode.value === 'products' && !supplierActive()) get('report').setAttribute('aria-describedby', 'import-missing-details');
        else get('report').removeAttribute('aria-describedby');
        for (const counter of results.querySelectorAll('[data-summary]')) {
            counter.textContent = data.summary[counter.dataset.summary] ?? 0;
        }
        get('warning').hidden = !Number(data.external);
        get('external').textContent = data.external;
        get('rows').replaceChildren();
        data.rows.forEach(renderRow);
        if (!data.rows.length) cell(get('rows').insertRow(), ui.empty).colSpan = mode.value === 'prices' ? 9 : 7;
        page = Number(data.page);
        lastStatus = status.value;
        get('page').textContent = page + ' / ' + Math.max(1, data.pages);
        get('prev').disabled = page <= 1;
        get('next').disabled = page >= data.pages;
        if (apply) {
            apply.dataset.job = job;
            apply.dataset.revision = revision;
            apply.disabled = !(Number(data.summary.changed) || Number(data.summary.new)) || apply.dataset.confirmed === revision;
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
                ...scope(), file: get('file').files[0], encoding: get('encoding').value,
                ...(profile?.format === format() ? {sheet: profile.sheet} : {}),
                delimiter: get('delimiter').value, header: get('header').value
            }));
        });
    });

    get('check').addEventListener('click', () => run(ui.checking, async () => {
        clearResults();
        let state = await post('start', {
            ...scope(), ...supplierParams(), job, revision, key: keyField.value, decimal: get('decimal').value, mapping: mapping(),
            profile_id: form.dataset.profileId || '0'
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
    for (const id of ['fields', 'key', 'decimal', 'store', 'language']) get(id).addEventListener('change', validateMapping);
    supplierSettings.addEventListener('input', clearResults);
    supplierSettings.addEventListener('change', clearResults);
    for (const control of [mode, supplier]) control.addEventListener('change', () => {
        if (profile) form.dispatchEvent(new Event('profile-detach'));
        if (!supplierActive()) setSupplier();
        const switchRoot = control === mode && ['xml', 'yml'].includes(format())
            && (mode.value === 'categories') !== (keyField.value === 'category_id');
        updateMode();
        if (switchRoot) {
            get('file').value = '';
            resetFile();
        } else {
            preview();
        }
    });

    form.addEventListener('profile-read', event => {
        if (get('mapping').hidden || get('check').disabled) return;
        event.detail.config = {
            ...scope(), ...supplierParams(), format: format(), columns: headers, mapping: mapping(), key: keyField.value,
            encoding: get('encoding').value, delimiter: get('delimiter').value, decimal: get('decimal').value,
            sheet: get('sheet').value || '0', header: get('header').value
        };
    });
    form.addEventListener('profile-load', event => {
        const config = event.detail.config;
        const params = {mode: config.mode, store: config.store_id, language: config.language_id,
            encoding: config.encoding, delimiter: config.delimiter, decimal: config.decimal};
        for (const [id, value] of Object.entries(params)) {
            if (![...get(id).options].some(option => option.value === value)) return;
        }
        const active = config.supplier === '1';
        if (active && (config.mode !== 'products' || (config.category_map && ui.categoryAccess !== '1'))) return;
        const choices = allowed[active ? 'supplier' : config.mode];
        if (!config.mapping.every(field => !field || choices.includes(field))) return;
        for (const [id, value] of Object.entries(params)) get(id).value = value;
        setSupplier(active ? config : {});
        get('header').value = config.header;
        get('file').value = '';
        updateMode();
        resetFile();
        profileNote(event.detail.name + ' · ' + config.format.toUpperCase() + ' · ' + ui.file);
        event.detail.loaded = true;
    });
    form.addEventListener('profile-selected', event => {
        profile = event.detail;
        if (!get('mapping').hidden || !profile) profileNote('');
        clearResults();
    });
    document.addEventListener('ocn-exchange-review', event => {
        if (controls.disabled) return;
        document.getElementById('tab-import').click();
        if (profile) form.dispatchEvent(new Event('profile-detach'));
        const flow = event.detail.flow;
        mode.value = flow ? flow.mode : 'products';
        setSupplier({supplier: flow ? '0' : '1'});
        if (flow) {
            get('store').value = String(flow.store_id);
            get('language').value = String(flow.language_id);
        }
        get('file').value = '';
        updateMode();
        resetFile();
        job = event.detail.job;
        revision = event.detail.revision;
        status.value = '';
        run(ui.checking, async () => {
            await loadPage(1, !flow);
            results.scrollIntoView({block: 'start'});
        });
    });
    get('preview').addEventListener('click', preview);
    status.addEventListener('change', () => changePage(1));
    get('prev').addEventListener('click', () => changePage(page - 1));
    get('next').addEventListener('click', () => changePage(page + 1));
    controls.disabled = false;
    updateMode();
    resetFile();
})();
