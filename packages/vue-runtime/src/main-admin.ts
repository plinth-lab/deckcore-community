import { loadFlowDeskBootstrap } from './bootstrap'
import { flowDeskErrorMessage } from './services/http'
import { mount } from './main'

async function boot() {
  const root = document.querySelector('#app')
  try {
    await loadFlowDeskBootstrap()
  } catch (error) {
    if (root) {
      const message = document.createElement('div')
      message.className = 'fd-admin-bootstrap-error'
      message.textContent = flowDeskErrorMessage(error, '磐台 DeckCore 启动失败')
      root.replaceChildren(message)
    }
    return
  }

  mount({ el: '#app', admin: true })
}

boot()
