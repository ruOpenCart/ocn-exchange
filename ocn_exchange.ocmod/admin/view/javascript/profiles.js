(() => {
    'use strict';

    const list = document.getElementById('profile-list');
    if (!list) return;
    const ui = list.dataset;
    const rows = document.getElementById('profile-rows');
    const message = document.getElementById('profile-message');
    const editors = new Map();
    let busy = false;

    function notify(target, text, failed = false) {
        target.textContent = text;
        target.className = failed ? 'text-danger my-2' : 'text-success my-2';
    }

    async function send(action, values = {}, target = message, success = '') {
        if (busy) return;
        if (action === 'delete' || (action === 'save' && Number(values.id))) {
            const risk = action === 'delete' ? ui.confirm : ui.replace;
            if (!risk || !window.ocnRiskText || !window.confirm(values.name + '\n' + risk + '\n\n' + window.ocnRiskText)) return;
            values.ocn_risk_ack = '1';
            if (action === 'delete') delete values.name;
        }
        busy = true;
        notify(target, '');
        const body = new FormData();
        for (const [name, value] of Object.entries(values)) body.set(name, value);
        const controls = [...list.querySelectorAll('button'), ...document.querySelectorAll('[data-profile-editor] button')];
        controls.forEach(button => button.disabled = true);
        try {
            const response = await fetch(list.getAttribute('data-url-' + action), {method: 'POST', mode: 'same-origin', body});
            const data = await response.json();
            if (data?.error) {
                notify(target, data.error, true);
                return;
            }
            if (!response.ok || !Array.isArray(data.profiles)) throw new Error();
            render(data.profiles);
            notify(target, success);
            return data;
        } catch {
            notify(target, ui.failure, true);
        } finally {
            controls.forEach(button => button.disabled = false);
            busy = false;
        }
    }

    function select(editor, profile) {
        editor.id = profile?.id || 0;
        editor.form.dataset.profileId = String(editor.id);
        editor.name.value = profile?.name || '';
        editor.update.hidden = !editor.id;
        if (editor.detach) editor.detach.hidden = !editor.id;
        editor.form.dispatchEvent(new CustomEvent('profile-selected', {detail: profile?.settings}));
    }

    document.addEventListener('ocn-flow-export', event => load(event.detail));

    function load(profile) {
        const editor = editors.get(profile.kind);
        if (!editor) return notify(message, ui.unavailable, true);
        if (editor.controls.disabled) return notify(message, ui.busy, true);
        const detail = {config: profile.settings, name: profile.name, loaded: false};
        editor.form.dispatchEvent(new CustomEvent('profile-load', {detail}));
        if (!detail.loaded) return notify(message, ui.unavailable, true);
        select(editor, profile);
        notify(editor.message, '');
        document.getElementById('tab-' + profile.kind).click();
    }

    function button(target, title, click) {
        const action = document.createElement('button');
        action.type = 'button';
        action.className = 'btn btn-sm btn-outline-secondary';
        action.textContent = title;
        action.addEventListener('click', click);
        target.append(action);
    }

    function render(profiles) {
        rows.replaceChildren();
        if (!profiles.length) {
            const empty = rows.insertRow().insertCell();
            empty.textContent = ui.empty;
            empty.colSpan = 4;
        }
        for (const profile of profiles) {
            const row = rows.insertRow();
            const config = profile.settings;
            row.insertCell().textContent = profile.name;
            const type = config.supplier === '1' ? 'supplier' : config.mode || config.entity;
            row.insertCell().textContent = ui[profile.kind] + ' · ' + (ui[type] || '—');
            row.insertCell().textContent = config.format.toUpperCase();
            const actions = document.createElement('div');
            actions.className = 'd-flex flex-wrap gap-2';
            row.insertCell().append(actions);
            button(actions, ui.load, () => load(profile));
            button(actions, ui.copy, () => {
                const name = window.prompt(ui.copyName, profile.name)?.trim();
                if (name) send('save', {id: 0, name, kind: profile.kind, settings: JSON.stringify(config)}, message, ui.copied);
            });
            button(actions, ui.delete, () => {
                send('delete', {id: profile.id, name: profile.name}, message, ui.deleted);
            });
        }
        for (const editor of editors.values()) {
            if (editor.id && !profiles.some(profile => profile.id === editor.id)) select(editor, null);
        }
    }

    for (const host of document.querySelectorAll('[data-profile-editor]')) {
        host.append(document.getElementById('profile-editor').content.cloneNode(true));
        const kind = host.dataset.profileEditor;
        const editor = {
            id: 0, form: host.closest('form'), controls: host.closest('fieldset'),
            name: host.querySelector('[data-profile-name]'), update: host.querySelector('[data-profile-update]'),
            detach: kind === 'import' ? document.getElementById('import-detach') : null,
            message: host.querySelector('[data-profile-message]')
        };
        editors.set(kind, editor);
        async function save(id) {
            const name = editor.name.value.trim();
            if (!name) {
                notify(editor.message, ui.invalidName, true);
                editor.name.focus();
                return;
            }
            const detail = {};
            editor.form.dispatchEvent(new CustomEvent('profile-read', {detail}));
            if (!detail.config) return notify(editor.message, kind === 'import' ? ui.check : ui.unavailable, true);
            editor.controls.disabled = true;
            try {
                const data = await send('save', {id, kind, name, settings: JSON.stringify(detail.config)}, editor.message, ui.saved);
                if (data) select(editor, data.profiles.find(profile => profile.id === data.id));
            } finally {
                editor.controls.disabled = false;
            }
        }
        editor.name.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        editor.update.addEventListener('click', () => save(editor.id));
        const detach = () => {
            select(editor, null);
            notify(editor.message, '');
        };
        editor.form.addEventListener('profile-detach', detach);
        editor.detach?.addEventListener('click', detach);
        host.querySelector('[data-profile-save]').addEventListener('click', () => save(0));
    }
    document.getElementById('profile-refresh').addEventListener('click', () => send('list'));
    document.getElementById('tab-profiles').addEventListener('shown.bs.tab', () => send('list'));
})();
