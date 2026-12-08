<template>
  <div class="fd-upload" :key="`${fieldKey}-${inputRevision}`">
    <input
      ref="fileInputRef"
      type="file"
      class="fd-upload__native-input"
      :disabled="disabled"
      @change="handleNativeChange"
    />
    <FdButton size="sm" :disabled="disabled" @click="triggerFilePicker">
      <Upload :size="13" aria-hidden="true" />
      <span>选择文件</span>
    </FdButton>
    <div v-if="previewSrc" class="fd-upload__preview-wrap">
      <img
        class="fd-upload__preview"
        :src="previewSrc"
        alt="上传预览"
        @click="lightboxOpen = true"
      />
    </div>
    <div v-if="displayValue || downloadHref" class="fd-upload__tip">
      <span class="fd-upload__name">{{ displayValue || downloadName }}</span>
      <a
        v-if="downloadHref"
        class="fd-upload-download"
        :href="downloadHref"
        :download="downloadName"
        :target="isExternalUrl ? '_blank' : undefined"
        rel="noopener noreferrer"
        @click.stop
      >
        下载
      </a>
      <button v-if="!disabled" type="button" class="fd-upload-clear" @click.stop="handleRemove">清空</button>
    </div>
    <div v-if="errorMessage" class="fd-upload__error" role="alert">{{ errorMessage }}</div>
    <div v-if="warningMessage" class="fd-upload__warning" role="status">{{ warningMessage }}</div>

    <FdDialog v-if="previewSrc" v-model:open="lightboxOpen" title="图片预览" width="min(760px, 92vw)">
      <div class="fd-upload__lightbox-body">
        <img :src="previewSrc" alt="预览大图" class="fd-upload__lightbox-img" />
      </div>
    </FdDialog>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { Upload } from 'lucide-vue-next'
import { FdButton, FdDialog } from '../../ui'

export interface FlowDeskUploadFilePayload {
  name: string
  size?: number
  raw?: File
  uid?: number
}

const props = defineProps<{
  fieldKey: string
  inputRevision: number
  disabled: boolean
  displayValue: string
  downloadHref: string
  downloadName: string
  isImage?: boolean
  errorMessage: string
  warningMessage: string
}>()

const IMAGE_EXT_RE = /\.(png|jpe?g|gif|webp|svg|bmp|avif)(?:[?#].*)?$/i
const fileInputRef = ref<HTMLInputElement | null>(null)
const lightboxOpen = ref(false)

const isExternalUrl = computed(() => /^https?:\/\//i.test(props.downloadHref || ''))

const previewSrc = computed(() => {
  const href = String(props.downloadHref || '').trim()
  if (!href) return ''
  if (/^data:image\//i.test(href)) return href
  if (props.isImage && /^(https?:\/\/|\/)/i.test(href)) return href
  if (/^(https?:\/\/|\/)/i.test(href) && (IMAGE_EXT_RE.test(href) || IMAGE_EXT_RE.test(props.downloadName || ''))) {
    return href
  }
  return ''
})

const emit = defineEmits<{
  change: [file: FlowDeskUploadFilePayload]
  remove: []
}>()

function triggerFilePicker() {
  if (props.disabled) return
  fileInputRef.value?.click()
}

function handleNativeChange(event: Event) {
  const input = event.target as HTMLInputElement
  const raw = input.files?.[0]
  if (!raw) return
  emit('change', {
    name: raw.name,
    size: raw.size,
    raw,
    uid: Date.now()
  })
  input.value = ''
}

function handleRemove() {
  if (fileInputRef.value) {
    fileInputRef.value.value = ''
  }
  emit('remove')
}
</script>

<style scoped>
.fd-upload { width: 100%; }
.fd-upload__native-input { display: none; }
.fd-upload__preview-wrap { margin-top: 8px; }
.fd-upload__preview { width: 64px; height: 64px; object-fit: cover; border-radius: 6px; border: 1px solid #e5e7eb; cursor: zoom-in; }
.fd-upload__lightbox-body { display: flex; align-items: center; justify-content: center; max-height: 72vh; overflow: auto; }
.fd-upload__lightbox-img { max-width: 100%; max-height: 70vh; object-fit: contain; border-radius: 6px; }
.fd-upload__tip { margin-top: 6px; color: #65758b; font-size: 12px; line-height: 1.4; word-break: break-all; }
.fd-upload__name { max-width: 280px; display: inline-block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
.fd-upload__error { color: #c45656; font-size: 12px; line-height: 1.5; }
.fd-upload__warning { color: #ad6000; font-size: 12px; line-height: 1.5; }
.fd-upload-download { margin-left: 8px; color: var(--fd-link); text-decoration: none; white-space: nowrap; }
.fd-upload-download:hover { text-decoration: underline; }
.fd-upload-clear { margin-left: 8px; padding: 0; border: 0; background: transparent; color: #d94848; font-size: 12px; line-height: 1.4; cursor: pointer; white-space: nowrap; }
.fd-upload-clear:hover { text-decoration: underline; }
</style>
