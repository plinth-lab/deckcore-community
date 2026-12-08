<script setup lang="ts">
/** Explicitly refreshed DevToolbox diagnostics with offline bundle copying. */
import { shallowRef } from 'vue'
import { Activity, Copy, RefreshCw, Trash2 } from 'lucide-vue-next'
import { FdButton, FdTag } from '../../ui'
import { copyTextOffline } from '../../services/devToolbox'
import {
  buildPerfDiagnosticBundle,
  clearPerfTelemetry,
  getPerfSnapshot
} from '../../services/perfTelemetry'

defineOptions({ name: 'FdPerfInspector' })

const snapshot = shallowRef(getPerfSnapshot())
const copyMessage = shallowRef('')
const copying = shallowRef(false)
let copyGeneration = 0

function refresh(): void {
  snapshot.value = getPerfSnapshot()
}

function clear(): void {
  // Invalidate pending copy feedback when starting a fresh measurement session.
  copyGeneration += 1
  clearPerfTelemetry()
  copyMessage.value = ''
  refresh()
}

function formatFps(value: number | null): string {
  return value === null ? '暂无采样' : value.toFixed(1)
}

async function copyBundle(): Promise<void> {
  if (copying.value) {
    return
  }
  const generation = ++copyGeneration
  copying.value = true
  copyMessage.value = ''
  refresh()
  try {
    const copied = await copyTextOffline(buildPerfDiagnosticBundle())
    if (generation === copyGeneration) {
      copyMessage.value = copied ? '诊断包已复制' : '复制失败，请重试'
    }
  } catch {
    if (generation === copyGeneration) {
      copyMessage.value = '复制失败，请重试'
    }
  } finally {
    copying.value = false
  }
}
</script>

<template>
  <section class="fd-perf" aria-label="性能诊断">
    <header class="fd-perf__toolbar">
      <Activity :size="18" aria-hidden="true" />
      <h3>性能诊断</h3>
      <FdButton size="sm" aria-label="刷新诊断" @click="refresh">
        <RefreshCw :size="14" aria-hidden="true" />
        刷新
      </FdButton>
      <FdButton size="sm" aria-label="清空诊断" @click="clear">
        <Trash2 :size="14" aria-hidden="true" />
        清空
      </FdButton>
      <FdButton
        size="sm"
        variant="primary"
        :disabled="copying"
        @click="copyBundle"
      >
        <Copy :size="14" aria-hidden="true" />
        复制诊断包
      </FdButton>
    </header>
    <p role="status" class="fd-perf__feedback">{{ copyMessage }}</p>
    <dl class="fd-perf__fps">
      <div>
        <dt>当前 FPS</dt>
        <dd data-metric="current-fps">{{ formatFps(snapshot.currentFps) }}</dd>
      </div>
      <div>
        <dt>平均 FPS</dt>
        <dd data-metric="average-fps">{{ formatFps(snapshot.averageFps) }}</dd>
      </div>
      <div>
        <dt>已保留 API</dt>
        <dd>{{ snapshot.apiTimings.length }} / 50</dd>
      </div>
    </dl>
    <h4>慢接口（≥ 1000 ms）</h4>
    <p v-if="!snapshot.slowApis.length" class="fd-perf__empty">暂无慢接口</p>
    <div v-else class="fd-perf__scroll">
      <table class="fd-perf__table">
        <caption>按耗时降序排列的近期慢接口</caption>
        <thead>
          <tr>
            <th scope="col">接口</th>
            <th scope="col">方法</th>
            <th scope="col">耗时</th>
            <th scope="col">状态</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(api, index) in snapshot.slowApis" :key="index">
            <td class="fd-perf__url">{{ api.url }}</td>
            <td>{{ api.method }}</td>
            <td>{{ api.durationMs.toFixed(1) }} ms</td>
            <td>
              <FdTag :variant="api.ok ? 'success' : 'danger'">{{ api.status }}</FdTag>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <h4>最近运行错误</h4>
    <p v-if="!snapshot.errors.length" class="fd-perf__empty">暂无运行错误</p>
    <ol v-else class="fd-perf__errors">
      <li v-for="(error, index) in [...snapshot.errors].reverse()" :key="index">
        <strong>{{ error.message }}</strong>
        <time :datetime="error.timestamp">{{ error.timestamp }}</time>
        <p v-if="error.source">{{ error.source }}</p>
        <pre v-if="error.stack">{{ error.stack }}</pre>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.fd-perf {
  padding: 16px;
  color: var(--fd-text-primary, #1f2937);
  background: var(--fd-bg-surface, #ffffff);
  border: 1px solid var(--fd-border-default, #dbe2ea);
  border-radius: var(--fd-radius-md, 8px);
  font-size: var(--fd-font-size-sm, 14px);
}

.fd-perf__toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.fd-perf__toolbar h3 {
  flex: 1;
  margin: 0;
  font-size: var(--fd-font-size-md, 16px);
}

.fd-perf__feedback {
  min-height: 20px;
  color: var(--fd-text-secondary, #64748b);
}

.fd-perf__fps {
  display: flex;
  flex-wrap: wrap;
  gap: 24px;
  padding: 12px;
  background: var(--fd-bg-subtle, #f8fafc);
  border-radius: var(--fd-radius-sm, 4px);
}

.fd-perf__fps dt {
  color: var(--fd-text-secondary, #64748b);
}

.fd-perf__fps dd {
  margin: 6px 0 0;
  font-size: var(--fd-font-size-lg, 20px);
  font-variant-numeric: tabular-nums;
}

.fd-perf__scroll {
  overflow-x: auto;
}

.fd-perf__table {
  width: 100%;
  border-collapse: collapse;
}

.fd-perf__table th,
.fd-perf__table td {
  padding: 8px;
  border-bottom: 1px solid var(--fd-border-default, #dbe2ea);
  text-align: left;
}

.fd-perf__table caption {
  padding-bottom: 8px;
  color: var(--fd-text-secondary, #64748b);
  text-align: left;
}

.fd-perf__url {
  max-width: 440px;
  overflow-wrap: anywhere;
}

.fd-perf__errors {
  padding-left: 20px;
}

.fd-perf__errors li {
  margin-bottom: 12px;
  color: var(--fd-danger-text, #b91c1c);
  overflow-wrap: anywhere;
}

.fd-perf__errors time {
  display: block;
  margin-top: 4px;
  color: var(--fd-text-secondary, #64748b);
}

.fd-perf__errors pre {
  max-height: 180px;
  overflow: auto;
  white-space: pre-wrap;
}

.fd-perf__empty {
  color: var(--fd-text-secondary, #64748b);
}
</style>
