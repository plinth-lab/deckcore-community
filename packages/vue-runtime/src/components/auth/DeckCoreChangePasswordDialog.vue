<script setup lang="ts">
/**
 * Self-service and forced change-password dialog.
 * Posts to the host-provided changePasswordApi and surfaces password strength rules clearly.
 */
import { computed, ref, watch } from 'vue'
import { CheckCircle2, Eye, EyeOff, KeyRound, ShieldAlert, X } from 'lucide-vue-next'
import { requestJson } from '../../services/http'
import { flowDeskMessage } from '../../services/flowDeskAlert'

defineOptions({ name: 'DeckCoreChangePasswordDialog' })

const props = withDefaults(defineProps<{
  visible: boolean
  api?: string
  username?: string
  forced?: boolean
  reason?: string
}>(), {
  api: '/api/deckcore/auth/change-password',
  username: '',
  forced: false,
  reason: ''
})

const emit = defineEmits<{
  (event: 'update:visible', value: boolean): void
  (event: 'changed'): void
}>()

const oldPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const showOld = ref(false)
const showNew = ref(false)
const submitting = ref(false)
const errorText = ref('')

const hasMinLength = computed(() => newPassword.value.length >= 8)
const hasLetter = computed(() => /[A-Za-z]/.test(newPassword.value))
const hasDigit = computed(() => /\d/.test(newPassword.value))
const matchesConfirm = computed(
  () => Boolean(newPassword.value) && newPassword.value === confirmPassword.value
)
const canSubmit = computed(
  () => Boolean(oldPassword.value.trim())
    && hasMinLength.value
    && hasLetter.value
    && hasDigit.value
    && matchesConfirm.value
    && !submitting.value
)

watch(() => props.visible, (open) => {
  if (open) {
    oldPassword.value = ''
    newPassword.value = ''
    confirmPassword.value = ''
    showOld.value = false
    showNew.value = false
    errorText.value = ''
  }
})

function handleClose() {
  if (props.forced || submitting.value) {
    return
  }
  emit('update:visible', false)
}

async function handleSubmit() {
  if (!canSubmit.value) {
    return
  }
  submitting.value = true
  errorText.value = ''
  try {
    await requestJson(props.api || '/api/deckcore/auth/change-password', {
      method: 'POST',
      body: {
        old_password: oldPassword.value,
        oldPassword: oldPassword.value,
        current_password: oldPassword.value,
        currentPassword: oldPassword.value,
        new_password: newPassword.value,
        newPassword: newPassword.value,
        confirm_password: confirmPassword.value,
        confirmPassword: confirmPassword.value
      }
    })
    flowDeskMessage.success('密码修改成功，当前会话已自动刷新')
    emit('changed')
    emit('update:visible', false)
  } catch (err) {
    errorText.value = err instanceof Error ? err.message : '修改密码失败，请检查原密码是否正确'
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div
    v-if="visible"
    class="dc-pwd-backdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="dc-pwd-title"
    @click.self="handleClose"
  >
    <div class="dc-pwd-dialog">
      <header class="dc-pwd-dialog__head">
        <div class="dc-pwd-dialog__title-wrap">
          <span class="dc-pwd-dialog__icon">
            <ShieldAlert v-if="forced" :size="18" />
            <KeyRound v-else :size="18" />
          </span>
          <div>
            <h3 id="dc-pwd-title" class="dc-pwd-dialog__title">
              {{ forced ? '首次登录 / 管理员重置后必须修改密码' : '修改登录密码' }}
            </h3>
            <p class="dc-pwd-dialog__sub">
              {{ reason || (username ? `当前账号：${username}` : '修改后将自动刷新凭据并吊销其他终端旧会话') }}
            </p>
          </div>
        </div>
        <button
          v-if="!forced"
          type="button"
          class="dc-pwd-dialog__close"
          aria-label="关闭"
          @click="handleClose"
        >
          <X :size="16" />
        </button>
      </header>

      <form class="dc-pwd-dialog__body" @submit.prevent="handleSubmit">
        <div v-if="errorText" class="dc-pwd-dialog__error">
          {{ errorText }}
        </div>

        <label class="dc-pwd-field">
          <span class="dc-pwd-field__label">当前密码 / 临时密码</span>
          <div class="dc-pwd-input-wrap">
            <input
              v-model="oldPassword"
              :type="showOld ? 'text' : 'password'"
              class="dc-pwd-input"
              autocomplete="current-password"
              placeholder="请输入当前密码"
              required
            />
            <button
              type="button"
              class="dc-pwd-eye"
              :aria-label="showOld ? '隐藏密码' : '显示密码'"
              @click="showOld = !showOld"
            >
              <EyeOff v-if="showOld" :size="15" />
              <Eye v-else :size="15" />
            </button>
          </div>
        </label>

        <label class="dc-pwd-field">
          <span class="dc-pwd-field__label">新密码</span>
          <div class="dc-pwd-input-wrap">
            <input
              v-model="newPassword"
              :type="showNew ? 'text' : 'password'"
              class="dc-pwd-input"
              autocomplete="new-password"
              placeholder="至少 8 位，需同时包含字母和数字"
              required
            />
            <button
              type="button"
              class="dc-pwd-eye"
              :aria-label="showNew ? '隐藏新密码' : '显示新密码'"
              @click="showNew = !showNew"
            >
              <EyeOff v-if="showNew" :size="15" />
              <Eye v-else :size="15" />
            </button>
          </div>
        </label>

        <label class="dc-pwd-field">
          <span class="dc-pwd-field__label">确认新密码</span>
          <input
            v-model="confirmPassword"
            :type="showNew ? 'text' : 'password'"
            class="dc-pwd-input"
            autocomplete="new-password"
            placeholder="再次输入新密码"
            required
          />
        </label>

        <ul class="dc-pwd-rules">
          <li :class="{ 'is-ok': hasMinLength }">
            <CheckCircle2 :size="13" />
            <span>长度不少于 8 位</span>
          </li>
          <li :class="{ 'is-ok': hasLetter }">
            <CheckCircle2 :size="13" />
            <span>包含英文字母</span>
          </li>
          <li :class="{ 'is-ok': hasDigit }">
            <CheckCircle2 :size="13" />
            <span>包含数字</span>
          </li>
          <li :class="{ 'is-ok': matchesConfirm }">
            <CheckCircle2 :size="13" />
            <span>两次输入一致</span>
          </li>
        </ul>

        <footer class="dc-pwd-dialog__foot">
          <button
            v-if="!forced"
            type="button"
            class="dc-pwd-btn dc-pwd-btn--ghost"
            :disabled="submitting"
            @click="handleClose"
          >
            取消
          </button>
          <button
            type="submit"
            class="dc-pwd-btn dc-pwd-btn--primary"
            :disabled="!canSubmit"
          >
            {{ submitting ? '提交中...' : '确认修改密码' }}
          </button>
        </footer>
      </form>
    </div>
  </div>
</template>

<style scoped>
.dc-pwd-backdrop {
  position: fixed;
  inset: 0;
  z-index: 2600;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  background: var(--fd-bg-overlay);
  backdrop-filter: blur(6px);
}

.dc-pwd-dialog {
  width: 100%;
  max-width: 430px;
  border-radius: 16px;
  background: var(--fd-bg-elevated);
  color: var(--fd-text-primary);
  border: 1px solid var(--fd-border-subtle);
  box-shadow: var(--fd-shadow-dialog);
  overflow: hidden;
}

.dc-pwd-dialog__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding: 18px 20px 14px;
  border-bottom: 1px solid var(--fd-border-subtle);
}

.dc-pwd-dialog__title-wrap {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}

.dc-pwd-dialog__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  flex-shrink: 0;
  border-radius: 10px;
  background: var(--fd-primary-soft);
  color: var(--fd-primary);
}

.dc-pwd-dialog__title {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  line-height: 1.35;
}

.dc-pwd-dialog__sub {
  margin: 3px 0 0;
  font-size: 12px;
  color: var(--fd-text-secondary);
  line-height: 1.4;
}

.dc-pwd-dialog__close {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: var(--fd-text-muted);
  cursor: pointer;
}

.dc-pwd-dialog__close:hover {
  background: var(--fd-bg-subtle);
  color: var(--fd-text-primary);
}

.dc-pwd-dialog__body {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 18px 20px 20px;
}

.dc-pwd-dialog__error {
  padding: 9px 12px;
  border-radius: 8px;
  background: var(--fd-danger-soft);
  border: 1px solid color-mix(in srgb, var(--fd-danger) 30%, transparent);
  color: var(--fd-danger-text);
  font-size: 12.5px;
  line-height: 1.45;
}

.dc-pwd-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.dc-pwd-field__label {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--fd-text-primary);
}

.dc-pwd-input-wrap {
  position: relative;
  display: flex;
  align-items: center;
}

.dc-pwd-input {
  width: 100%;
  height: 38px;
  padding: 0 36px 0 12px;
  border-radius: 9px;
  border: 1px solid var(--fd-border-default);
  background: var(--fd-bg-surface);
  color: var(--fd-text-primary);
  font-size: 13px;
  outline: none;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.dc-pwd-input:focus {
  border-color: var(--fd-primary);
  box-shadow: var(--fd-focus-ring);
}

.dc-pwd-eye {
  position: absolute;
  right: 8px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border: none;
  background: transparent;
  color: var(--fd-text-muted);
  cursor: pointer;
}

.dc-pwd-rules {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 6px 12px;
  margin: 0;
  padding: 10px 12px;
  list-style: none;
  border-radius: 9px;
  background: var(--fd-bg-subtle);
  font-size: 12px;
  color: var(--fd-text-muted);
}

.dc-pwd-rules li {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.dc-pwd-rules li.is-ok {
  color: var(--fd-success-text);
  font-weight: 600;
}

.dc-pwd-dialog__foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 4px;
}

.dc-pwd-btn {
  height: 35px;
  padding: 0 16px;
  border-radius: 9px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid transparent;
  transition: opacity 0.15s ease, background-color 0.15s ease;
}

.dc-pwd-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.dc-pwd-btn--ghost {
  background: transparent;
  border-color: var(--fd-border-default);
  color: var(--fd-text-primary);
}

.dc-pwd-btn--primary {
  background: var(--fd-primary);
  color: var(--fd-primary-foreground);
}
</style>
