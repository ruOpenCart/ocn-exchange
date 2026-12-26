(() => {
  'use strict'

  // OCN kit: release check and in-place update on the package's "Version" tab.
  for (const root of document.querySelectorAll('[data-ocn-version]')) {
    const check = root.querySelector('[data-ocn-version-check]')
    if (!check) continue
    const message = root.querySelector('[data-ocn-version-message]')
    const list = root.querySelector('[data-ocn-version-list]')
    const text = root.dataset
    const status = root.querySelector('[data-ocn-version-status]')
    let busy = false

    function notify(content, type = 'info') {
      message.className = 'alert alert-' + type
      message.textContent = content
      message.hidden = !content
    }

    async function request(body) {
      const response = await fetch(text.url, { method: 'POST', body, headers: { Accept: 'application/json' } })
      const data = await response.json()
      if (!response.ok || !data || typeof data !== 'object') throw new Error(text.failure)
      if (data.error) throw new Error(data.error)
      return data
    }

    function cell(row, content) {
      const td = row.insertCell()
      if (content instanceof Node) td.append(content)
      else td.textContent = content
      return td
    }

    function render(data) {
      const body = list.tBodies[0]
      body.replaceChildren()
      for (const item of data.releases) {
        const row = body.insertRow()
        const link = document.createElement('a')
        link.href = item.url
        link.target = '_blank'
        link.rel = 'noopener noreferrer'
        link.textContent = item.version
        cell(row, link)
        cell(row, item.beta ? text.beta : item.beta === false ? text.stable : '—')
        if (item.can_update) {
          const button = document.createElement('button')
          button.type = 'button'
          button.className = 'btn btn-sm ' + (item.downgrade ? 'btn-outline-danger' : 'btn-primary')
          button.textContent = text.install
          button.dataset.version = item.version
          button.dataset.downgrade = item.downgrade ? '1' : ''
          cell(row, button)
        } else {
          cell(row, item.reason)
        }
      }
      list.hidden = !data.releases.length
      notify(data.limited ? text.limited : data.releases.length ? '' : text.empty, data.limited ? 'warning' : 'info')
    }

    check.addEventListener('click', async () => {
      if (busy) return
      busy = true
      check.disabled = true
      status.textContent = text.checking
      try {
        const body = new FormData()
        body.set('action', 'check')
        const data = await request(body)
        render(data)
        status.textContent = data.summary
      } catch (error) {
        status.textContent = text.unavailable
        list.hidden = true
        notify(error.message || text.failure, 'danger')
      } finally {
        busy = false
        check.disabled = false
      }
    })

    list.addEventListener('click', async event => {
      const button = event.target.closest('button[data-version]')
      if (!button || busy) return
      const prompt = button.dataset.downgrade ? text.confirmDowngrade : text.confirm
      if (!text.risk || !prompt) return notify(text.failure, 'danger')
      if (!window.confirm(prompt.replace('%s', button.dataset.version) + '\n\n' + text.risk)) return
      busy = true
      root.inert = true
      notify(text.installing)
      try {
        const body = new FormData()
        body.set('action', 'apply')
        body.set('ocn_risk_ack', '1')
        body.set('version', button.dataset.version)
        body.set('downgrade', button.dataset.downgrade)
        const data = await request(body)
        notify(data.success || text.installed, 'success')
        setTimeout(() => location.reload(), 1200)
      } catch (error) {
        notify(error.message || text.failure, 'danger')
        root.inert = false
        busy = false
      }
    })
  }
})()
