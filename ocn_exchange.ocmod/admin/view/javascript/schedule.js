(() => {
    'use strict';

    const get = key => document.getElementById('schedule-' + key);
    const panel = get('panel');
    if (!panel) return;
    const ui = panel.dataset;
    const form = document.getElementById('form-exchange-schedule');
    const profiles = get('profile');
    const rows = get('rows');
    const url = get('url');
    const feedback = get('feedback');
    const enabled = value => value === true || value === 1 || value === '1';
    let busy = false;

    function limitsChanged() {
        get('limits').hidden = get('limits').disabled = !get('auto').checked;
    }

    function authorize(name) {
        return ui.autoConfirm && window.ocnRiskText && window.confirm(name + '\n' + ui.autoConfirm + '\n\n' + window.ocnRiskText);
    }

    function sourceChanged() {
        const sftp = /^sftp:/i.test(url.value);
        get('key').hidden = !sftp;
        get('pin').disabled = !sftp;
        get('pin').required = sftp;
        get('secret').required = sftp;
        get('origin').textContent = (sftp ? 'sftp' : 'https') + '://supplier.example';
        url.setCustomValidity('');
    }

    function validSource() {
        try {
            const parsed = new URL(url.value);
            const format = profiles.selectedOptions[0]?.dataset.format;
            return /^(https|sftp):\/\//i.test(url.value) && !/[\s\\?#]/.test(url.value)
                && !url.value.split('/')[2].includes('@') && parsed.hostname
                && (!parsed.port || (parsed.protocol === 'sftp:' && parsed.port === '22'))
                && ['csv', 'xlsx', 'xml', 'yml'].includes(format) && parsed.pathname.toLowerCase().endsWith('.' + format);
        } catch {
            return false;
        }
    }

    function render(data) {
        const previous = profiles.value;
        profiles.replaceChildren();
        for (const profile of data.profiles) {
            const format = profile.format.toLowerCase();
            const option = new Option(profile.name + ' · ' + format.toUpperCase(), profile.id);
            option.dataset.format = format;
            profiles.add(option);
        }
        if ([...profiles.options].some(item => item.value === previous)) profiles.value = previous;
        get('no-profiles').hidden = !!profiles.length;
        get('fields').hidden = !profiles.length;
        url.setCustomValidity('');
        rows.replaceChildren();
        if (!data.schedules.length) {
            const empty = document.createElement('p');
            empty.className = 'm-3 text-muted';
            empty.textContent = ui.empty;
            rows.append(empty);
        }
        for (const task of data.schedules) {
            const card = get('row').content.cloneNode(true);
            const field = key => card.querySelector('[data-' + key + ']');
            const active = enabled(task.enabled);
            const automatic = enabled(task.auto_apply);
            if (automatic) {
                field('auto').hidden = false;
                for (const key of ['rows', 'price', 'stock']) field('auto-' + key).textContent = task['auto_' + key];
                if (Number.isInteger(task.applied)) {
                    field('count').hidden = false;
                    field('applied').textContent = task.applied;
                }
            }
            const name = task.name || ui.missing;
            field('name').textContent = name;
            field('source').textContent = task.url;
            field('disabled').hidden = active;
            for (const badge of card.querySelectorAll('[data-state]')) badge.hidden = badge.dataset.state !== task.status;
            field('frequency').textContent = [...get('interval').options].find(item => item.value === String(task.interval))?.textContent || '—';
            field('email').hidden = !enabled(task.email);
            field('last').textContent = task.last || '—';
            field('next').textContent = active && task.next || '—';
            field('message').textContent = task.message || '';
            if (task.status === 'error') field('message').classList.add('text-danger');
            if (task.job && task.revision && !task.operation) {
                field('review').hidden = false;
                field('review').addEventListener('click', () => {
                    document.dispatchEvent(new CustomEvent('ocn-exchange-review', {detail: {job: task.job, revision: task.revision}}));
                });
            }
            field('run').hidden = !active;
            field('run').addEventListener('click', () => {
                if (automatic) {
                    if (authorize(name)) send('run', {id: task.id, auto_ack: '1', ocn_risk_ack: '1'});
                } else send('run', {id: task.id});
            });
            field('toggle').textContent = active ? ui.disable : ui.enable;
            field('toggle').addEventListener('click', () => {
                if (automatic && !active) {
                    if (authorize(name)) send('toggle', {id: task.id, auto_ack: '1', ocn_risk_ack: '1'});
                } else send('toggle', {id: task.id});
            });
            field('delete').addEventListener('click', () => {
                if (ui.confirm && window.ocnRiskText && window.confirm(name + '\n' + ui.confirm + '\n\n' + window.ocnRiskText)) {
                    send('delete', {id: task.id, ocn_risk_ack: '1'});
                }
            });
            rows.append(card);
        }
    }

    function notify(text, failure = false) {
        feedback.textContent = text;
        feedback.className = !text ? '' : 'alert ' + (failure ? 'alert-danger' : 'alert-info');
    }

    async function send(action, values = {}) {
        if (busy) return;
        busy = true;
        get('fields').disabled = true;
        get('refresh').disabled = true;
        rows.querySelectorAll('button').forEach(button => button.disabled = true);
        notify(action === 'run' ? ui.running : ui.loading);
        try {
            const body = new FormData();
            for (const [key, value] of Object.entries(values)) body.set(key, value);
            const response = await fetch(panel.getAttribute('data-url-' + action), {method: 'POST', mode: 'same-origin', body});
            const data = await response.json();
            if (data?.error) return notify(data.error, true);
            if (!response.ok || !Array.isArray(data.profiles) || !Array.isArray(data.schedules)) throw new Error();
            if (action === 'save') {
                form.reset();
                limitsChanged();
                sourceChanged();
            }
            render(data);
            notify(action === 'save' ? ui.saved : action === 'delete' ? ui.deleted : '');
        } catch {
            notify(ui.failure, true);
        } finally {
            get('fields').disabled = !profiles.length;
            get('refresh').disabled = false;
            rows.querySelectorAll('button').forEach(button => button.disabled = false);
            busy = false;
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || !profiles.length) return;
        if (!validSource()) {
            url.setCustomValidity(ui.invalid);
            return url.reportValidity();
        }
        const options = {};
        if (get('auto').checked) {
            if (!authorize(profiles.selectedOptions[0].text)) return;
            Object.assign(options, {auto_apply: '1', auto_ack: '1', ocn_risk_ack: '1'});
            for (const key of ['rows', 'price', 'stock']) options['auto_' + key] = get('auto-' + key).value;
        }
        send('save', {
            ...options,
            profile_id: profiles.value, url: url.value, secret: get('secret').value,
            pin: get('pin').disabled ? '' : get('pin').value, interval: get('interval').value,
            email: get('email').checked ? '1' : '0'
        });
    });
    url.addEventListener('input', sourceChanged);
    get('auto').addEventListener('change', limitsChanged);
    limitsChanged();
    profiles.addEventListener('change', sourceChanged);
    get('import').addEventListener('click', () => document.getElementById('tab-import').click());
    get('refresh').addEventListener('click', () => send('list'));
    document.getElementById('tab-schedule').addEventListener('shown.bs.tab', () => send('list'));
    sourceChanged();
})();
