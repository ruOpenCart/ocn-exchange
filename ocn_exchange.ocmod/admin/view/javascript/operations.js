(() => {
    'use strict';

    const dialog = document.getElementById('exchange-operation');
    if (!dialog) return;

    const ui = dialog.dataset;
    const get = id => document.getElementById('operation-' + id);
    const history = id => document.getElementById('history-' + id);
    const apply = document.getElementById('import-apply');
    const modes = {prices: ui.modePrices, products: ui.modeProducts, categories: ui.modeCategories};
    const progress = get('progress');
    const error = get('error');
    const state = get('state');
    const confirm = get('confirm');
    const names = {running: ui.textRunning, paused: ui.textPaused, done: ui.textDone, cancelled: ui.textCancelled};
    let plan;
    let source;
    let current;
    let request;
    let busy = false;
    let historyPage = 1;
    let historyRequest = 0;

    async function post(action, params) {
        const body = new FormData();
        for (const [key, value] of Object.entries(params)) body.set(key, value);
        if (action === 'cancel' || action === 'confirm') body.set('ocn_risk_ack', '1');
        let data;
        try {
            const response = await fetch(dialog.getAttribute('data-url-' + action), {method: 'POST', mode: 'same-origin', body});
            data = await response.json();
            if (!response.ok && !data?.error) throw new Error();
        } catch {
            throw new Error(ui.failure);
        }
        if (data?.error) throw new Error(data.error);
        if (action !== 'history' && !data?.operation) throw new Error(ui.failure);
        return data;
    }

    function report(link, url) {
        link.hidden = true;
        link.removeAttribute('href');
        if (!url) return;
        const target = new URL(url.replaceAll('&amp;', '&'), document.baseURI);
        if (target.origin !== location.origin) return;
        link.href = target.href;
        link.hidden = false;
    }

    function cell(row, value) {
        const td = row.insertCell();
        td.textContent = value ?? '—';
        return td;
    }

    function begin(type) {
        plan = source = current = request = null;
        get('title').textContent = type === 'rollback' ? ui.textRollback : ui.textApply;
        for (const id of ['summary', 'plan', 'confirm', 'resume', 'pause', 'stop', 'stop-help', 'report', 'progress', 'error']) {
            get(id).hidden = true;
        }
        dialog.showModal();
        dialog.scrollTop = 0;
    }

    async function run(work) {
        if (busy) return;
        busy = true;
        error.hidden = true;
        get('close').disabled = true;
        state.textContent = ui.textWait;
        progress.removeAttribute('value');
        progress.hidden = false;
        try {
            await work();
        } catch (reason) {
            state.textContent = '';
            error.textContent = reason.message + ' ' + ui.textReload;
            error.hidden = false;
            get('pause').hidden = get('stop').hidden = get('resume').hidden = true;
            dialog.scrollTop = 0;
        } finally {
            busy = false;
            get('close').disabled = false;
            progress.hidden = true;
        }
    }

    function summary(item) {
        get('summary').hidden = false;
        for (const key of ['total', 'excluded', 'applied', 'conflicts']) {
            get(key).textContent = item[key] ?? '—';
        }
    }

    function preview(skip) {
        return run(async () => {
            plan = null;
            get('agree').checked = get('skip').checked = false;
            confirm.disabled = get('recalculate').disabled = true;
            confirm.hidden = get('plan').hidden = get('summary').hidden = true;
            const params = source;
            const result = await post('preview', {...params, skip});
            if (source !== params) return;
            const rollback = result.type === 'rollback';
            const catalog = !!result.mode && result.mode !== 'prices';
            dialog.querySelectorAll('[data-plan-catalog]').forEach(node => node.hidden = !catalog);
            dialog.querySelectorAll('[data-plan-prices]').forEach(node => node.hidden = catalog);
            get('title').textContent = (rollback ? ui.textRollback : ui.textApply) + ' · ' + modes[result.mode || 'prices'];
            get('create-warning').hidden = !Number(result.new_count);
            get('new').textContent = result.new_count || 0;
            get('scope').hidden = !rollback && result.mode === 'categories';
            get('shared').hidden = catalog;
            get('products').hidden = result.mode !== 'products';
            const blocked = Number(result.excluded) > 0 && !skip;
            const allowed = !blocked && Number(result.total) > 0 && !!result.token;
            summary(result);
            state.textContent = '';
            get('stores').textContent = result.stores.join(', ') || '—';
            get('expires').textContent = result.expires;
            get('safe').hidden = !rollback;
            get('warning').hidden = !Number(result.external);
            get('external').textContent = result.external;
            get('rows').replaceChildren();
            for (const item of result.rows) {
                const row = get('rows').insertRow();
                cell(row, item.number);
                cell(row, catalog && !Number(item.product_id) ? ui.new : item.product_id || '—');
                if (catalog) {
                    document.getElementById('form-exchange-import').dispatchEvent(new CustomEvent('catalog-comparison', {detail: {row, item}}));
                } else {
                    for (const field of ['price', 'quantity']) {
                        cell(row, item.before?.[field]);
                        const after = cell(row, item.after?.[field]);
                        if (item.before?.[field] !== item.after?.[field]) after.className = 'fw-semibold';
                    }
                }
                cell(row, item.reason || '');
            }
            get('skip-group').hidden = !blocked || !Number(result.total);
            get('none').hidden = Number(result.total) > 0;
            get('agree-apply').hidden = rollback;
            get('agree-rollback').hidden = !rollback;
            get('authorize').hidden = confirm.hidden = !allowed;
            confirm.textContent = rollback ? ui.buttonRestore : ui.buttonApply;
            get('plan').hidden = false;
            dialog.scrollTop = 0;
            plan = allowed ? result : null;
        });
    }

    function render(item) {
        current = item;
        summary(item);
        const running = item.state === 'running';
        const paused = item.state === 'paused';
        state.textContent = names[item.state] + ' · ' + item.processed + ' / ' + item.total;
        progress.max = item.total || 1;
        progress.value = item.processed;
        get('pause').hidden = !running;
        get('resume').hidden = !paused;
        get('stop').hidden = get('stop-help').hidden = !running && !paused;
        report(get('report'), running ? null : item.report);
    }

    function execute(action, params) {
        return run(async () => {
            request = plan = source = null;
            get('plan').hidden = confirm.hidden = get('resume').hidden = get('report').hidden = true;
            get('pause').disabled = get('stop').disabled = false;
            dialog.scrollTop = 0;
            let item = await post(action, params);
            render(item);
            while (item.state === 'running') {
                const operation = item.operation;
                item = request
                    ? await post(request, {operation})
                    : await post('step', {operation, processed: item.processed});
                render(item);
            }
            request = null;
            get('stop').disabled = false;
        });
    }

    function confirmRisk(message) {
        return message && window.ocnRiskText && window.confirm(message + '\n\n' + window.ocnRiskText);
    }

    function interrupt(action) {
        if (request || !current) return;
        if (action === 'cancel' && !confirmRisk(ui.textCancelConfirm)) return;
        if (current.state === 'paused') {
            execute(action, {operation: current.operation});
        } else if (current.state === 'running') {
            request = action;
            get('pause').disabled = get('stop').disabled = true;
            state.textContent = action === 'pause' ? ui.textPausing : ui.textStopping;
        }
    }

    function resume(item) {
        if (item.state === 'paused') {
            execute('resume', {operation: item.operation});
        } else {
            execute('step', {operation: item.operation, processed: item.processed});
        }
    }

    function actionButton(container, label, click) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-primary';
        button.textContent = label;
        button.addEventListener('click', click);
        container.append(button);
    }

    function historyRow(item) {
        const row = history('rows').insertRow();
        const rollback = item.type === 'rollback';
        cell(row, item.created);
        cell(row, item.operator);
        cell(row, [rollback ? ui.textRollback : ui.textApply, modes[item.mode], item.format].filter(Boolean).join(' · '));
        cell(row, item.profile || '—');
        cell(row, item.new_count || 0);
        cell(row, names[item.state]);
        cell(row, item.processed + ' / ' + item.total);
        for (const field of ['applied', 'conflicts', 'excluded', 'seconds', 'expires']) cell(row, item[field]);
        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap gap-1';
        row.insertCell().append(actions);
        const link = document.createElement('a');
        link.className = 'btn btn-sm btn-outline-secondary';
        link.textContent = ui.report;
        report(link, item.report);
        actions.append(link);
        if (item.can_rollback && ui.rollback === '1') {
            actionButton(actions, ui.buttonRollback, () => {
                begin('rollback');
                source = {rollback: item.operation};
                preview(0);
            });
        }
        if (['running', 'paused'].includes(item.state) && (rollback ? ui.rollback : ui.apply) === '1') {
            actionButton(actions, ui.buttonResume, () => {
                begin(item.type);
                resume(item);
            });
            actionButton(actions, ui.buttonStop, () => {
                if (!confirmRisk(ui.textCancelConfirm)) return;
                begin(item.type);
                execute('cancel', {operation: item.operation});
            });
        }
    }

    async function loadHistory(page) {
        const sequence = ++historyRequest;
        history('error').hidden = true;
        history('rows').replaceChildren();
        history('prev').disabled = history('next').disabled = true;
        history('page').textContent = ui.textWait;
        try {
            const data = await post('history', {page});
            if (sequence !== historyRequest) return;
            historyPage = Number(data.page);
            history('page').textContent = historyPage + ' / ' + Math.max(1, data.pages);
            history('prev').disabled = historyPage <= 1;
            history('next').disabled = historyPage >= data.pages;
            data.rows.forEach(historyRow);
            if (!data.rows.length) cell(history('rows').insertRow(), ui.textEmpty).colSpan = 13;
        } catch (reason) {
            if (sequence !== historyRequest) return;
            history('page').textContent = '—';
            history('error').textContent = reason.message;
            history('error').hidden = false;
        }
    }

    apply?.addEventListener('click', () => {
        begin('apply');
        source = {job: apply.dataset.job, revision: apply.dataset.revision};
        preview(0);
    });
    apply?.addEventListener('invalidate', () => {
        if (!source?.job) return;
        source = plan = null;
        dialog.close();
    });
    get('skip').addEventListener('change', () => get('recalculate').disabled = !get('skip').checked);
    get('recalculate').addEventListener('click', () => {
        if (source && get('skip').checked) preview(1);
    });
    get('agree').addEventListener('change', () => confirm.disabled = !plan || !get('agree').checked);
    confirm.addEventListener('click', () => {
        if (busy || !plan || !get('agree').checked) return;
        if (!confirmRisk(get(source.rollback ? 'agree-rollback' : 'agree-apply').textContent)) return;
        confirm.disabled = true;
        if (source.job) {
            apply.disabled = true;
            apply.dataset.confirmed = source.revision;
            document.getElementById('import-recheck').hidden = false;
        }
        execute('confirm', {operation: plan.operation, token: plan.token, confirm: 1});
    });
    get('pause').addEventListener('click', () => interrupt('pause'));
    get('stop').addEventListener('click', () => interrupt('cancel'));
    get('resume').addEventListener('click', () => resume(current));
    get('close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (busy) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        source = plan = null;
        if (history('rows') && document.getElementById('exchange-history').classList.contains('active')) {
            loadHistory(historyPage);
        }
    });
    if (history('rows')) {
        document.getElementById('tab-history').addEventListener('shown.bs.tab', () => loadHistory(1));
        history('refresh').addEventListener('click', () => loadHistory(historyPage));
        history('prev').addEventListener('click', () => loadHistory(historyPage - 1));
        history('next').addEventListener('click', () => loadHistory(historyPage + 1));
    }
})();
