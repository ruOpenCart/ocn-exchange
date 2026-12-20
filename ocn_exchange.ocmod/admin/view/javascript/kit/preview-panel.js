(() => {
  'use strict'

  const panel = document.querySelector('dialog[data-preview-panel]')
  if (!panel) return
  const layout = panel.parentElement
  const reset = document.querySelector('[data-settings-reset]')
  reset?.addEventListener('click', () => {
    if (layout.querySelector('form[aria-busy="true"]') || !confirm(reset.dataset.confirm)) return
    layout.querySelector('[data-settings-history]')?.dispatchEvent(new Event('ocn:settings-reload'))
    location.reload()
  })
  const trigger = document.querySelector('[data-preview-open]')
  const close = panel.querySelector('[data-preview-close]')
  const pin = panel.querySelector('[data-preview-pin]')
  const drawer = panel.querySelector('[data-preview-drawer]')
  const bottom = panel.querySelector('[data-preview-bottom]')
  const positions = { drawer, pinned: pin, bottom }
  let canPin = layout.clientWidth >= 920
  // data-preview-storage keeps the saved position of editors that used another key before.
  const key = panel.dataset.previewStorage || 'ocn.preview.' + panel.dataset.previewPanel

  function preference(name, value) {
    try {
      if (value === undefined) return localStorage.getItem(key + '.' + name)
      localStorage.setItem(key + '.' + name, value)
    } catch {
      // The panel remains usable when storage is unavailable.
    }
  }

  const saved = preference('position')
  let preferred = Object.hasOwn(positions, saved) ? saved : preference('pinned') === '1' ? 'pinned' : 'drawer'
  const available = () => preferred === 'pinned' && !canPin ? 'drawer' : preferred

  function display(mode, focus = true) {
    if (panel.open) panel.close()
    const open = mode !== 'closed'
    layout.classList.toggle('ocn-preview-pinned', mode === 'pinned')
    layout.classList.toggle('ocn-preview-bottom', mode === 'bottom')
    trigger.setAttribute('aria-expanded', String(open))
    pin.hidden = !canPin
    for (const [name, button] of Object.entries(positions)) {
      button.setAttribute('aria-pressed', String(mode === name))
    }
    if (mode === 'drawer') panel.showModal()
    else if (open) panel.open = true
    if (open) panel.dispatchEvent(new Event('ocn:preview-show'))
    if (!focus) return
    const target = !open ? trigger : mode === 'drawer' ? close : positions[mode]
    target.focus({ preventScroll: true })
    if (mode === 'bottom' || mode === 'pinned') {
      // On long forms the newly selected position may be outside the viewport.
      const actions = trigger.parentElement
      const offset = getComputedStyle(actions).position === 'sticky' ? actions.offsetHeight : 0
      const top = panel.getBoundingClientRect().top
      if (top < offset || top + 200 > innerHeight) window.scrollBy({ top: top - offset - 12, behavior: 'instant' })
    } else if (!open) {
      trigger.scrollIntoView({ block: 'nearest' })
    }
  }
  function dismiss() {
    preference('open', '0')
    display('closed')
  }
  trigger.addEventListener('click', () => {
    if (panel.open) return dismiss()
    preference('open', '1')
    display(available())
  })
  close.addEventListener('click', dismiss)
  panel.addEventListener('cancel', event => {
    event.preventDefault()
    dismiss()
  })
  panel.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !event.defaultPrevented && !panel.matches(':modal')) {
      event.preventDefault()
      dismiss()
    }
  })
  panel.addEventListener('click', event => {
    if (event.target === panel && panel.matches(':modal') && event.clientX < panel.getBoundingClientRect().left) dismiss()
  })
  for (const [name, button] of Object.entries(positions)) {
    button.addEventListener('click', () => {
      if (preferred === name) return
      preferred = name
      preference('position', name)
      preference('open', '1')
      display(name)
    })
  }
  const tabs = layout.querySelector('form [role="tablist"]')
  if (tabs) new ResizeObserver(() => {
    panel.style.setProperty('--ocn-tabs-height', tabs.getBoundingClientRect().height + 'px')
  }).observe(tabs, { box: 'border-box' })
  new ResizeObserver(() => {
    const fits = layout.clientWidth >= 920
    if (fits === canPin) return
    canPin = fits
    pin.hidden = !canPin
    if (panel.open && preferred === 'pinned') display(available(), panel.contains(document.activeElement))
  }).observe(layout)
  const restore = available() !== 'drawer' && preference('open') === '1'
  display(restore ? preferred : 'closed', false)

  // Editors that render their own iframe have no local sample to scale.
  if (!panel.querySelector('[data-preview-screen]')) return

  function appearance(mode) {
    panel.dataset.appearance = mode
    for (const button of panel.querySelectorAll('[data-preview-mode]')) {
      button.setAttribute('aria-pressed', String(button.dataset.previewMode === mode))
    }
    for (const sample of panel.querySelectorAll('[data-preview-sample]')) {
      sample.hidden = sample.dataset.previewSample !== mode
    }
  }
  for (const button of panel.querySelectorAll('[data-preview-mode]')) {
    button.addEventListener('click', () => {
      appearance(button.dataset.previewMode)
      preference('appearance', panel.dataset.appearance)
    })
  }
  appearance(preference('appearance') === 'dark' ? 'dark' : 'light')

  // Keep the sample's layout width independent of the space beside the editor.
  const devices = [...panel.querySelectorAll('[data-device]')]
  const screens = [...panel.querySelectorAll('[data-preview-screen]')]
  for (const screen of screens) {
    const viewport = document.createElement('div')
    viewport.className = 'ocn-preview-viewport'
    screen.before(viewport)
    viewport.append(screen)
  }
  function fitScreens() {
    for (const screen of screens) {
      const viewport = screen.parentElement
      if (!screen.offsetWidth || !viewport.clientWidth) continue
      const scale = Math.min(1, viewport.clientWidth / screen.offsetWidth)
      screen.style.transform = 'scale(' + scale + ')'
      viewport.style.height = Math.ceil(screen.offsetHeight * scale) + 'px'
    }
  }
  const observer = new ResizeObserver(fitScreens)
  for (const screen of screens) {
    observer.observe(screen)
    observer.observe(screen.parentElement)
  }
  function sizeSample(size) {
    // Editing a laptop or wide desktop column count previews that exact range.
    const extra = { lg: 1120, xxl: 1600 }[size]
    const active = extra ? 'xl' : size
    for (const button of devices) {
      const selected = button.dataset.device === active
      const width = selected && extra ? extra : Number(button.dataset.width)
      button.setAttribute('aria-pressed', String(selected))
      button.querySelector('small').textContent = width + ' px'
      if (selected) for (const screen of screens) screen.style.width = width + 'px'
    }
    fitScreens()
  }
  const phone = matchMedia('(max-width: 767px)')
  const tablet = matchMedia('(max-width: 1023px)')
  let chosen = false
  panel.addEventListener('click', event => {
    const button = event.target.closest('[data-device]')
    if (!button) return
    if (event.isTrusted) chosen = true
    sizeSample(button.dataset.device)
  })
  layout.addEventListener('input', event => {
    if (!event.target.matches('select[data-size]')) return
    chosen = true
    sizeSample(event.target.dataset.size)
  })
  function syncDevice() {
    if (chosen) return
    const size = phone.matches ? 'sm' : tablet.matches ? 'md' : 'xl'
    devices.find(button => button.dataset.device === size).click()
  }
  phone.addEventListener('change', syncDevice)
  tablet.addEventListener('change', syncDevice)
  syncDevice()
})()
