<template>
  <span v-if="!items.length" class="fd-cell-text">-</span>
  <FdPopover
    v-else
    v-model:open="popoverVisible"
    side="bottom"
    align="start"
    :width="360"
    content-class="fd-email-tags-popover"
  >
    <template #trigger>
      <div
        class="fd-email-tags"
        @mouseenter="isHovered = true"
        @mouseleave="isHovered = false"
        @click.stop
      >
        <span
          class="fd-email-tag"
          :class="`fd-email-tag--${primaryItem.tone}`"
          :title="`${primaryItem.label}: ${primaryItem.email}`"
        >
          <span class="fd-email-tag__icon" v-html="primaryItem.iconSvg"></span>
          <span class="fd-email-tag__text">{{ primaryItem.email }}</span>
        </span>
        <span v-if="items.length > 1" class="fd-email-tags__more">+{{ items.length - 1 }}</span>
        <span
          class="fd-email-tags__caret"
          :class="{ 'is-visible': isHovered || popoverVisible || items.length > 1, 'is-open': popoverVisible }"
          title="点击下拉查看完整邮箱"
        >
          <svg viewBox="0 0 12 12" width="10" height="10" fill="none">
            <path d="M2.5 4.25L6 7.75L9.5 4.25" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </span>
      </div>
    </template>

    <div class="fd-email-dropdown" @click.stop>
      <div class="fd-email-dropdown__header">
        <span>已绑定邮箱（{{ items.length }}）</span>
        <span class="fd-email-dropdown__hint">点击项可复制邮箱</span>
      </div>
      <div class="fd-email-dropdown__list">
        <button
          v-for="(item, idx) in items"
          :key="`${item.type}-${item.email}-${idx}`"
          type="button"
          class="fd-email-dropdown__item"
          @click="copyEmail(item.email)"
        >
          <span class="fd-email-dropdown__badge" :class="`fd-email-tag--${item.tone}`">
            <span class="fd-email-tag__icon" v-html="item.iconSvg"></span>
            <span>{{ item.label }}</span>
          </span>
          <span class="fd-email-dropdown__addr">{{ item.email }}</span>
          <span class="fd-email-dropdown__copy">复制</span>
        </button>
      </div>
    </div>
  </FdPopover>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { FdPopover } from '../../ui'
import { flowDeskToast } from '../../services/flowDeskAlert'

defineOptions({ name: 'DeckCoreEmailTagsCell' })

interface EmailTagItem {
  type: string
  label: string
  email: string
  tone: string
  iconSvg: string
}

const props = defineProps<{
  value: unknown
}>()

const isHovered = ref(false)
const popoverVisible = ref(false)

const PROVIDER_META: Record<string, { label: string; tone: string; iconSvg: string }> = {
  gg: {
    label: 'Google',
    tone: 'google',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12"><path fill="#4285F4" d="M15.68 8.18c0-.57-.05-1.12-.15-1.64H8v3.1h4.3a3.68 3.68 0 0 1-1.6 2.42v2h2.58c1.51-1.39 2.4-3.44 2.4-5.88z"/><path fill="#34A853" d="M8 16c2.16 0 3.97-.72 5.29-1.94l-2.58-2c-.72.48-1.63.77-2.71.77-2.08 0-3.85-1.41-4.48-3.3H.86v2.07A8 8 0 0 0 8 16z"/><path fill="#FBBC05" d="M3.52 9.53A4.8 4.8 0 0 1 3.27 8c0-.53.09-1.05.25-1.53V4.4H.86A8 8 0 0 0 0 8c0 1.29.31 2.51.86 3.6l2.66-2.07z"/><path fill="#EA4335" d="M8 3.18c1.17 0 2.23.4 3.06 1.2l2.3-2.3A7.99 7.99 0 0 0 .86 4.4l2.66 2.07C4.15 4.59 5.92 3.18 8 3.18z"/></svg>',
  },
  gp: {
    label: 'Google Play',
    tone: 'google',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12"><path fill="#34A853" d="M2.2 1.4a1 1 0 0 0-.2.6v12a1 1 0 0 0 .2.6l6.7-6.6L2.2 1.4z"/><path fill="#4285F4" d="M11.3 5.7L3.1 1.1c-.3-.2-.7-.1-.9.3l6.7 6.6 2.4-2.3z"/><path fill="#EA4335" d="M8.9 8l-6.7 6.6c.2.4.6.5.9.3l8.2-4.6L8.9 8z"/><path fill="#FBBC05" d="M13.8 7.1l-2.5-1.4L8.9 8l2.4 2.3 2.5-1.4c.7-.4.7-1.4 0-1.8z"/></svg>',
  },
  ap: {
    label: 'Apple',
    tone: 'apple',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12" fill="currentColor"><path d="M11.18 8.43c-.02-1.93 1.58-2.86 1.65-2.9-.9-1.32-2.3-1.49-2.8-1.51-1.18-.12-2.32.7-2.92.7-.61 0-1.54-.68-2.54-.66-1.3.02-2.51.76-3.18 1.93-1.36 2.36-.35 5.85.97 7.77.65.94 1.42 1.99 2.43 1.95.98-.04 1.35-.63 2.53-.63 1.18 0 1.52.63 2.55.61 1.05-.02 1.72-.95 2.36-1.9.75-1.09 1.05-2.15 1.07-2.21-.02-.01-2.1-.81-2.12-3.22zM9.26 2.94c.54-.65.9-1.56.8-2.47-.78.03-1.72.52-2.28 1.17-.5.57-.93 1.5-.81 2.38.87.07 1.75-.44 2.29-1.08z"/></svg>',
  },
  fb: {
    label: 'Facebook',
    tone: 'facebook',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12"><circle cx="8" cy="8" r="8" fill="#1877F2"/><path fill="#fff" d="M10.8 10.3l.35-2.3H8.95V6.5c0-.63.31-1.24 1.3-1.24h1V3.3S10.35 3.15 9.5 3.15c-1.8 0-2.98 1.09-2.98 3.06V8H4.5v2.3h2.02V16h2.43v-5.7h1.85z"/></svg>',
  },
  email_reg: {
    label: '邮箱注册',
    tone: 'mail',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12" fill="none"><rect x="1.5" y="3" width="13" height="10" rx="1.8" stroke="currentColor" stroke-width="1.4"/><path d="M2.5 4.2L8 8.6L13.5 4.2" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  },
  steam: {
    label: 'Steam',
    tone: 'steam',
    iconSvg:
      '<svg viewBox="0 0 16 16" width="12" height="12" fill="currentColor"><path d="M8 0a8 8 0 0 0-7.9 6.77l4.26 1.76a2.3 2.3 0 0 1 1.3-.4l1.9-2.75v-.04a3.1 3.1 0 1 1 3.1 3.1h-.07l-2.7 1.93a2.3 2.3 0 0 1-4.56.34L.2 9.4A8 8 0 1 0 8 0zm2.66 3.5a1.85 1.85 0 1 0 0 3.7 1.85 1.85 0 0 0 0-3.7zm-5.4 6.08a1.45 1.45 0 1 0 1.3 2.1l-1.08-.45a1.1 1.1 0 1 1 .84-2.03l1.05.43a1.45 1.45 0 0 0-2.11-.05z"/></svg>',
  },
}

const DEFAULT_ICON_SVG =
  '<svg viewBox="0 0 16 16" width="12" height="12" fill="none"><rect x="1.5" y="3" width="13" height="10" rx="1.8" stroke="currentColor" stroke-width="1.4"/><path d="M2.5 4.2L8 8.6L13.5 4.2" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>'

function buildItem(rawType: string, rawEmail: string): EmailTagItem {
  const type = rawType.trim().toLowerCase()
  const email = rawEmail.trim()
  const meta = PROVIDER_META[type]
  return {
    type: type || 'email',
    label: meta?.label || (type ? type.toUpperCase() : '邮箱'),
    email,
    tone: meta?.tone || 'default',
    iconSvg: meta?.iconSvg || DEFAULT_ICON_SVG,
  }
}

const items = computed<EmailTagItem[]>(() => {
  const val = props.value
  if (Array.isArray(val)) {
    return val
      .map((entry) => {
        if (entry && typeof entry === 'object' && 'email' in entry) {
          const obj = entry as { type?: unknown; email?: unknown }
          const email = String(obj.email ?? '').trim()
          return email ? buildItem(String(obj.type ?? ''), email) : null
        }
        return null
      })
      .filter((item): item is EmailTagItem => Boolean(item))
  }
  const text = String(val ?? '').trim()
  if (!text || text === '-') {
    return []
  }
  return text
    .split(',')
    .map((part) => part.trim())
    .filter(Boolean)
    .map((part) => {
      const colonIdx = part.indexOf(':')
      if (colonIdx > 0) {
        return buildItem(part.slice(0, colonIdx), part.slice(colonIdx + 1))
      }
      return buildItem('email', part)
    })
    .filter((item) => item.email !== '')
})

const primaryItem = computed<EmailTagItem>(() => items.value[0])

async function copyEmail(email: string) {
  try {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      await navigator.clipboard.writeText(email)
    } else {
      const textarea = document.createElement('textarea')
      textarea.value = email
      textarea.style.position = 'fixed'
      textarea.style.opacity = '0'
      document.body.appendChild(textarea)
      textarea.select()
      document.execCommand('copy')
      document.body.removeChild(textarea)
    }
    flowDeskToast.success(`已复制：${email}`, 1000)
  } catch {
    flowDeskToast.warning('复制失败，请手动复制')
  }
}
</script>

<style scoped>
.fd-email-tags {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  cursor: pointer;
  vertical-align: middle;
}

.fd-email-tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  max-width: 196px;
  height: 24px;
  padding: 0 8px 0 6px;
  border-radius: 999px;
  border: 1px solid #d9e2ec;
  background: #f5f8fc;
  color: #243b53;
  font-size: 12px;
  line-height: 1;
  transition: border-color 0.16s ease, background 0.16s ease;
}

.fd-email-tags:hover .fd-email-tag {
  border-color: #9fb3c8;
  background: #eef4fa;
}

.fd-email-tag--google {
  background: #f3f7ff;
  border-color: #d0e1fd;
  color: #1d4ed8;
}

.fd-email-tag--apple {
  background: #f5f5f7;
  border-color: #d6d9df;
  color: #1f2937;
}

.fd-email-tag--facebook {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #1e40af;
}

.fd-email-tag--mail {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #065f46;
}

.fd-email-tag--steam {
  background: #f1f5f9;
  border-color: #cbd5e1;
  color: #1e293b;
}

.fd-email-tag__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.fd-email-tag__text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.fd-email-tags__more {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  height: 20px;
  padding: 0 6px;
  border-radius: 999px;
  background: #e6f4f1;
  color: #0f766e;
  font-size: 11px;
  font-weight: 600;
}

.fd-email-tags__caret {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: 16px;
  height: 16px;
  border-radius: 4px;
  color: #64748b;
  opacity: 0;
  transition: opacity 0.15s ease, transform 0.15s ease, background 0.15s ease;
}

.fd-email-tags__caret.is-visible {
  opacity: 1;
}

.fd-email-tags:hover .fd-email-tags__caret {
  background: #e2e8f0;
  color: #0f172a;
}

.fd-email-tags__caret.is-open {
  transform: rotate(180deg);
}

.fd-email-dropdown__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
  padding-bottom: 6px;
  border-bottom: 1px solid #edf2f7;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
}

.fd-email-dropdown__hint {
  font-weight: 400;
  color: #94a3b8;
  font-size: 11px;
}

.fd-email-dropdown__list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fd-email-dropdown__item {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 6px 8px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.fd-email-dropdown__item:hover {
  border-color: #14b8a6;
  background: #f0fdfa;
}

.fd-email-dropdown__badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  flex: 0 0 auto;
  padding: 2px 7px;
  border-radius: 999px;
  border: 1px solid transparent;
  font-size: 11px;
  font-weight: 500;
}

.fd-email-dropdown__addr {
  flex: 1 1 auto;
  min-width: 0;
  font-size: 12px;
  color: #0f172a;
  word-break: break-all;
}

.fd-email-dropdown__copy {
  flex: 0 0 auto;
  font-size: 11px;
  color: #0f766e;
  opacity: 0.75;
}

.fd-email-dropdown__item:hover .fd-email-dropdown__copy {
  opacity: 1;
}
</style>
