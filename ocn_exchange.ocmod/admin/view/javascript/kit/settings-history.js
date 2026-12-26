(() => {
  'use strict'

  const icons = {
    list: 'arrows-rotate', clear: 'eraser', backup: 'plus', import: 'file-import',
    download: 'download', restore: 'clock-rotate-left', delete: 'trash-can', deleteAll: 'trash-can'
  }

  function element(tag, className, text) {
    const node = document.createElement(tag)
    if (className) node.className = className
    if (text !== undefined) node.textContent = text
    return node
  }

  function valueText(value) {
    if (value === null || value === undefined || value === '') return '—'
    return typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value)
  }

  function mount(section) {
    const text = JSON.parse(section.dataset.labels)
    const form = section.closest('form') || section.parentElement
    const backupPanel = form.querySelector('section[data-settings-backups]')
    const panels = backupPanel ? [section, backupPanel] : [section]
    const active = () => panels.find(panel => !panel.hidden)
    // Module instances get an id when first saved. Setting groups always pass a store id, "0" included.
    const isNew = () => !section.dataset.id
    const message = element('div', 'alert mb-0')
    message.dataset.historyMessage = ''
    message.setAttribute('role', 'status')
    message.tabIndex = -1
    message.hidden = true

    function notify(content, type = 'info') {
      message.className = 'alert mb-0 alert-' + type
      message.textContent = content
      message.hidden = !content
      if (type === 'danger' && active()?.contains(message)) {
        message.focus({ preventScroll: true })
        message.scrollIntoView({ block: 'center' })
      }
    }

    function button(action, style = 'outline-primary', record) {
      const control = element('button', 'btn btn-' + style)
      control.type = 'button'
      control.dataset.historyAction = action
      const icon = element('i', 'fa-solid fa-' + icons[action])
      icon.setAttribute('aria-hidden', 'true')
      control.append(icon, document.createTextNode(text[action]))
      if (record) {
        control.dataset.record = record.id
        control.setAttribute('aria-label', [text[action], record.date, record.user].join(' · '))
      }
      return control
    }

    function block(title, buttons = []) {
      const box = element('div', 'ocn-history-block')
      const header = element('div', 'ocn-history-header')
      const actions = element('div', 'ocn-history-actions')
      actions.append(...buttons)
      header.append(element('h2', '', title), actions)
      box.append(header)
      return box
    }

    const content = element('div', 'ocn-history')
    const refresh = button('list', 'light')
    const clear = button('clear', 'outline-danger')
    const history = block(text.history, [refresh, clear])
    const records = element('div', 'ocn-history-records')
    history.append(records)
    const create = button('backup', 'primary')
    const deleteAll = button('deleteAll', 'outline-danger')
    deleteAll.disabled = true
    const backups = block(text.backups, [create, deleteAll])
    const copies = element('div', 'ocn-history-copies')
    backups.append(element('p', 'form-text m-0', text.backupHelp), copies)

    const uploader = element('div', 'ocn-history-upload')
    const file = element('input', 'form-control')
    file.dataset.historyFile = ''
    file.type = 'file'
    file.accept = '.json,application/json'
    // Keep the editor form and its unsaved-changes snapshot independent.
    file.setAttribute('form', 'ocn-history-import')
    const field = element('label')
    field.append(element('span', 'form-label', text.importTitle), file)
    const hint = element('div', 'form-text m-0', text.importHelp)
    hint.id = (backupPanel || section).id + '-import-help'
    file.setAttribute('aria-describedby', hint.id)
    uploader.append(field, button('import'), hint)
    backups.append(uploader)
    content.append(history)
    section.replaceChildren(message, content)
    const blocks = [content]
    if (backupPanel) {
      const backupContent = element('div', 'ocn-history')
      backupContent.append(backups)
      backupPanel.replaceChildren(backupContent)
      blocks.push(backupContent)
    } else {
      // Older standalone editors may still have a single history panel.
      content.append(backups)
    }

    function metadata(row) {
      const meta = element('span', 'ocn-history-meta')
      meta.append(element('strong', '', row.date || text.unknown), element('span', '', row.user || text.unknown))
      return meta
    }

    function comparison(row, index) {
      const details = element('details', 'ocn-history-record')
      details.dataset.historyRecord = row.id
      details.open = index === 0
      const summary = element('summary')
      const arrow = element('i', 'fa-solid fa-chevron-right')
      arrow.setAttribute('aria-hidden', 'true')
      summary.append(arrow, metadata(row))
      details.append(summary)
      if (!row.changes?.length) {
        details.append(element('p', 'ocn-history-empty', text.emptyChanges))
        return details
      }

      const table = element('table', 'table mb-0')
      const head = table.createTHead().insertRow()
      const keys = ['field', 'before', 'after']
      for (const key of keys) {
        const title = element('th', '', text[key])
        title.scope = 'col'
        head.append(title)
      }

      const body = table.createTBody()
      for (const change of row.changes) {
        const tr = body.insertRow()
        for (const key of keys) {
          const cell = element(key === 'field' ? 'th' : 'td', '', valueText(change[key]))
          if (key === 'field') cell.scope = 'row'
          cell.dataset.label = text[key]
          tr.append(cell)
        }
      }
      details.append(table)
      return details
    }

    function render(data) {
      clear.hidden = !data.history.length
      deleteAll.disabled = !data.backups.length
      records.replaceChildren(...data.history.map(comparison))
      if (!data.history.length) records.append(element('p', 'ocn-history-empty', text.emptyHistory))
      copies.replaceChildren()
      for (const row of data.backups) {
        const backup = element('div', 'ocn-history-backup')
        backup.dataset.historyBackup = row.id
        backup.dataset.date = row.date || text.unknown
        const actions = element('div', 'ocn-history-actions')
        actions.append(button('restore', 'outline-primary', row), button('download', 'light', row), button('delete', 'outline-danger', row))
        backup.append(metadata(row), actions)
        copies.append(backup)
      }
      if (!data.backups.length) copies.append(element('p', 'ocn-history-empty', text.emptyBackups))
    }

    function download(raw, id, record) {
      const blob = new Blob([raw], { type: 'application/json;charset=utf-8' })
      const link = document.createElement('a')
      link.download = ['ocn', section.dataset.kind, id, record].join('-') + '.json'
      link.href = URL.createObjectURL(blob)
      ;(backupPanel || section).append(link)
      link.click()
      link.remove()
      setTimeout(() => URL.revokeObjectURL(link.href), 30000)
    }

    let busy = false
    let pending = false
    async function request(action, control) {
      const panel = active()
      if (busy || !panel || isNew()) return
      const id = section.dataset.id || '0'
      const record = control?.dataset.record
      const body = new FormData()
      body.set('kind', section.dataset.kind)
      body.set('id', id)
      body.set('action', action)
      if (record) body.set('record', record)
      if (action === 'import') {
        const upload = file.files[0]
        if (!upload || !upload.size || upload.size > 1024 * 1024 || !/\.json$/i.test(upload.name)) {
          notify(upload ? text.invalid : text.choose, 'danger')
          file.focus()
          return
        }
        body.set('file', upload)
      }

      const prompt = text['confirm' + action[0].toUpperCase() + action.slice(1)]
      const date = control?.closest('[data-history-backup]')?.dataset.date
      if (['clear', 'delete', 'deleteAll', 'restore', 'import'].includes(action)) {
        if (!text.risk || !prompt) return notify(text.failed, 'danger')
        if (!window.confirm(prompt.replace('%s', date || '') + '\n\n' + text.risk)) return
        body.set('ocn_risk_ack', '1')
      }
      busy = true
      for (const block of blocks) {
        block.inert = true
        block.setAttribute('aria-busy', 'true')
      }
      notify(action === 'list' ? text.loading : text.working)
      try {
        const response = await fetch(section.dataset.url, {
          method: 'POST', body, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        const raw = await response.text()
        if (id !== (section.dataset.id || '0')) return
        const data = JSON.parse(raw)
        if (typeof data?.error === 'string' && data.error) {
          notify(data.error, 'danger')
          return
        }
        if (!response.ok || !data || typeof data !== 'object') throw new Error()
        if (action === 'download') {
          download(raw, id, record)
          notify(text.downloaded, 'success')
        } else if (action === 'restore' || action === 'import') {
          if (!data.success) throw new Error()
          notify(data.success, 'success')
          section.dispatchEvent(new Event('ocn:settings-reload', { bubbles: true }))
          location.reload()
        } else {
          if (!Array.isArray(data.history) || !Array.isArray(data.backups)) throw new Error()
          render(data)
          notify(data.success || '', 'success')
        }
      } catch {
        notify(text.failed, 'danger')
      } finally {
        busy = false
        for (const block of blocks) {
          block.inert = false
          block.removeAttribute('aria-busy')
        }
        if (pending) load()
        else if (control && active() && document.activeElement === document.body) {
          const fallback = active() === backupPanel ? create : refresh
          const target = active().contains(control) && !control.hidden && !control.disabled ? control : fallback
          target.focus({ preventScroll: true })
        }
      }
    }

    function load() {
      const panel = active()
      if (!panel) return
      for (const block of blocks) block.hidden = isNew()
      if (busy) {
        pending = true
        return
      }
      pending = false
      if (!panel.contains(message)) panel.prepend(message)
      if (isNew()) notify(panel === backupPanel ? text.newBackups : text.newModule)
      else request('list')
    }

    form.addEventListener('click', event => {
      const control = event.target.closest('[data-history-action]')
      if (control && active()?.contains(control)) request(control.dataset.historyAction, control)
    })
    section.addEventListener('ocn:settings-saved', load)
    const observer = new MutationObserver(load)
    for (const panel of panels) observer.observe(panel, { attributes: true, attributeFilter: ['hidden'] })
    load()
  }

  document.querySelectorAll('section[data-settings-history]').forEach(mount)
})()
