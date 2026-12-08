import type { Component } from 'vue'

export type FlowDeskCustomPageModule = Component | { default: Component }

export type FlowDeskCustomPageRegistration =
  | { component: Component }
  | { loader: () => Promise<FlowDeskCustomPageModule> }

/** One lazy custom-page module emitted by the build manifest. */
export interface FlowDeskCustomPageManifestEntry {
  key: string
  module: string
}

const customPages = new Map<string, FlowDeskCustomPageRegistration>()
const resolvedPages = new Map<string, Component>()
const pendingPages = new Map<string, Promise<Component>>()
const registrationGenerations = new Map<string, number>()

/** Register a custom page explicitly; later registrations replace only the same page key. */
export function registerCustomPage(key: string, registration: FlowDeskCustomPageRegistration) {
  customPages.set(key, registration)
  registrationGenerations.set(key, (registrationGenerations.get(key) || 0) + 1)
  resolvedPages.delete(key)
  pendingPages.delete(key)
}

/** Register versioned lazy modules from the host-provided asset manifest. */
export function registerCustomPageManifest(entries: FlowDeskCustomPageManifestEntry[] = []) {
  entries.forEach((entry) => {
    const key = String(entry?.key || '').trim()
    const moduleUrl = String(entry?.module || '').trim()
    if (!key || !moduleUrl) {
      throw new Error('Custom page manifest entries require key and module.')
    }
    registerCustomPage(key, {
      loader: () => import(/* @vite-ignore */ moduleUrl)
    })
  })
}

/** Returns true when a custom page key is registered in the current runtime. */
export function hasCustomPage(key: string): boolean {
  return customPages.has(String(key || '').trim())
}

/** Resolve and cache one custom component, surfacing missing/invalid modules as errors. */
export function resolveCustomPage(key: string): Promise<Component> {
  const cached = resolvedPages.get(key)
  if (cached) {
    return Promise.resolve(cached)
  }
  const pending = pendingPages.get(key)
  if (pending) {
    return pending
  }
  const registration = customPages.get(key)
  if (!registration) {
    return Promise.reject(new Error(`Custom page is not registered: ${key}`))
  }
  if ('component' in registration) {
    resolvedPages.set(key, registration.component)
    return Promise.resolve(registration.component)
  }

  const generation = registrationGenerations.get(key) || 0
  const promise = registration.loader()
    .then((loaded) => {
      if ((registrationGenerations.get(key) || 0) !== generation) {
        return resolveCustomPage(key)
      }
      const component = isComponentModule(loaded) ? loaded.default : loaded
      resolvedPages.set(key, component)
      if (pendingPages.get(key) === promise) {
        pendingPages.delete(key)
      }
      return component
    })
    .catch((error) => {
      if ((registrationGenerations.get(key) || 0) !== generation) {
        return resolveCustomPage(key)
      }
      if (pendingPages.get(key) === promise) {
        pendingPages.delete(key)
      }
      throw error
    })
  pendingPages.set(key, promise)
  return promise
}

/** Idle-preload registered custom pages with bounded concurrency to protect first-screen work. */
export async function preloadCustomPages(concurrency = 2): Promise<void> {
  const keys = Array.from(customPages.keys())
  const workerCount = Math.max(1, Math.min(keys.length || 1, Math.floor(concurrency) || 1))
  let cursor = 0
  const workers = Array.from({ length: workerCount }, async () => {
    while (cursor < keys.length) {
      const key = keys[cursor]
      cursor += 1
      await resolveCustomPage(key).catch(() => undefined)
    }
  })
  await Promise.all(workers)
}

function isComponentModule(value: FlowDeskCustomPageModule): value is { default: Component } {
  return typeof value === 'object' && value !== null && 'default' in value
}
