(() => {
    'use strict';

    const form = document.getElementById('form-exchange-export');
    if (!form) return;

    const ui = form.dataset;
    const get = key => form.querySelector('[data-' + key + ']');
    const options = get('options');
    const columns = get('columns');
    const total = get('total');
    const message = get('message');
    const progress = get('progress');
    const stop = get('stop');
    const download = get('download');
    const error = get('error');
    let timer;
    let revision = 0;
    let cancelling = false;

    function invalidateFile() {
        download.hidden = true;
        download.removeAttribute('href');
        message.textContent = '';
        error.hidden = true;
    }

    form.addEventListener('input', invalidateFile);

    function parameters() {
        const data = new FormData(form);
        if (!data.has('subcategories')) data.set('subcategories', '0');
        return data;
    }

    async function post(url, body) {
        let result;
        try {
            const response = await fetch(url, {method: 'POST', body, mode: 'same-origin'});
            result = await response.json();
            if (!response.ok && !result?.error) throw new Error();
        } catch {
            throw new Error(ui.failure);
        }
        if (!result || typeof result !== 'object') throw new Error(ui.failure);
        if (result.error) throw new Error(result.error);
        return result;
    }

    function showError(reason) {
        error.textContent = reason.message;
        error.hidden = false;
    }

    function refreshCount() {
        const current = ++revision;
        clearTimeout(timer);
        total.textContent = '…';
        error.hidden = true;
        timer = setTimeout(async () => {
            try {
                const result = await post(ui.count, parameters());
                if (current === revision) total.textContent = result.total;
            } catch (reason) {
                if (current !== revision) return;
                total.textContent = '—';
                showError(reason);
            }
        }, 350);
    }

    function updateButtons() {
        for (const row of columns.children) {
            row.querySelector('[data-move="up"]').disabled = !row.previousElementSibling;
            row.querySelector('[data-move="down"]').disabled = !row.nextElementSibling;
        }
    }

    columns.addEventListener('click', event => {
        const button = event.target.closest('[data-move]');
        if (!button) return;
        const row = button.closest('li');
        invalidateFile();
        if (button.dataset.move === 'up') {
            row.previousElementSibling.before(row);
        } else {
            row.nextElementSibling.after(row);
        }
        updateButtons();
        (button.disabled ? row.querySelector('[data-move]:enabled') : button).focus();
    });

    function updateFormat() {
        for (const element of form.querySelectorAll('[data-csv]')) {
            element.hidden = form.elements.format.value !== 'csv';
        }
    }

    stop.addEventListener('click', () => {
        cancelling = true;
        stop.disabled = true;
        message.textContent = ui.cancelling;
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (options.disabled) return;
        const data = parameters();
        const template = event.submitter?.hasAttribute('data-template');
        data.set('template', template ? '1' : '0');
        clearTimeout(timer);
        revision++;
        options.disabled = true;
        cancelling = false;
        error.hidden = download.hidden = true;
        stop.hidden = stop.disabled = progress.hidden = false;
        progress.removeAttribute('value');
        message.textContent = ui.preparing;

        try {
            let result = await post(ui.start, data);
            while (!result.done) {
                if (!result.job) throw new Error(ui.failure);
                const next = new FormData();
                next.set('job', result.job);
                if (cancelling) {
                    await post(ui.cancel, next);
                    message.textContent = ui.cancelled;
                    return;
                }
                progress.max = result.total || 1;
                progress.value = result.processed;
                message.textContent = ui.processed + ' ' + result.processed + ' / ' + result.total;
                if (!template) total.textContent = result.total;
                result = await post(ui.step, next);
            }
            if (!result.download) throw new Error(ui.failure);
            const url = new URL(result.download.replaceAll('&amp;', '&'), document.baseURI);
            if (url.origin !== location.origin) throw new Error(ui.failure);
            if (!template) total.textContent = result.total;
            download.href = url.href;
            download.hidden = false;
            message.textContent = ui.ready;
        } catch (reason) {
            message.textContent = '';
            showError(reason);
        } finally {
            options.disabled = false;
            stop.hidden = progress.hidden = true;
            if (total.textContent === '…') total.textContent = '—';
        }
    });

    get('filters').addEventListener('input', refreshCount);
    form.elements.format.addEventListener('change', updateFormat);
    options.disabled = false;
    updateButtons();
    updateFormat();
    refreshCount();
})();
