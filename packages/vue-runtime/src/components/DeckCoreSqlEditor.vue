<template>
  <div class="fd-sql-editor" :class="{ 'is-readonly': readonly }">
    <div class="fd-sql-editor__toolbar">
      <div class="fd-sql-editor__toolbar-left">
        <span class="fd-sql-editor__badge">StarRocks SQL</span>
        <FdPopover
          v-if="schemaList.length > 0"
          side="bottom"
          align="start"
          :width="520"
        >
          <template #trigger>
            <button type="button" class="fd-sql-editor__schema-btn">
              已注入 {{ schemaList.length }} 张表/视图提示 ▾
            </button>
          </template>
          <div class="fd-sql-editor__schema-pop">
            <FdInput
              v-model="schemaFilter"
              size="sm"
              clearable
              placeholder="搜索表名、用途或字段（点击可插入）"
              style="margin-bottom: 8px"
            />
            <div class="fd-sql-editor__schema-list">
              <div
                v-for="tbl in filteredSchema"
                :key="tbl.name"
                class="fd-sql-editor__schema-item"
              >
                <div class="fd-sql-editor__schema-head">
                  <button
                    type="button"
                    class="fd-sql-editor__schema-table"
                    :disabled="readonly"
                    :title="readonly ? tbl.name : '点击插入表名'"
                    @click="insertText(tbl.name)"
                  >
                    {{ tbl.name }}
                  </button>
                  <FdTag size="sm" variant="outline" tone="neutral">{{ tbl.kind || '表' }}</FdTag>
                  <span v-if="tbl.desc" class="fd-sql-editor__schema-desc">{{ tbl.desc }}</span>
                </div>
                <div v-if="tbl.columns.length > 0" class="fd-sql-editor__schema-cols">
                  <button
                    v-for="col in tbl.columns"
                    :key="col"
                    type="button"
                    class="fd-sql-editor__schema-col"
                    :disabled="readonly"
                    :title="readonly ? col : `点击插入 ${col}`"
                    @click="insertText(col)"
                  >
                    {{ col }}
                  </button>
                </div>
              </div>
              <div v-if="filteredSchema.length === 0" class="fd-sql-editor__schema-empty">
                无匹配的表或字段
              </div>
            </div>
          </div>
        </FdPopover>
        <span v-if="!readonly && schemaList.length > 0" class="fd-sql-editor__shortcut">
          输入表名 / 别名. 触发补全
        </span>
      </div>
      <div class="fd-sql-editor__toolbar-right">
        <FdButton v-if="!readonly" variant="link" size="sm" @click="formatSql">格式化</FdButton>
        <FdButton variant="link" size="sm" @click="copySql">复制 SQL</FdButton>
      </div>
    </div>

    <div v-if="missingPartitionWarning" class="fd-sql-editor__warn">
      ⚠ {{ missingPartitionWarning }}
    </div>

    <div
      ref="editorHostRef"
      class="fd-sql-editor__host"
      :style="{ '--fd-sql-min-h': minHeight, '--fd-sql-max-h': maxHeight }"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { FdButton, FdInput, FdPopover, FdTag } from '../ui'
import { flowDeskToast } from '../services/flowDeskAlert'
import { basicSetup } from 'codemirror'
import { EditorView, placeholder as cmPlaceholder } from '@codemirror/view'
import { Compartment, EditorState } from '@codemirror/state'
import { MySQL, sql } from '@codemirror/lang-sql'
import { autocompletion, type Completion, type CompletionContext, type CompletionResult } from '@codemirror/autocomplete'

export interface SqlSchemaTable {
  name: string
  kind?: string
  desc?: string
  columns: string[]
}

const props = withDefaults(defineProps<{
  modelValue: string
  schema?: SqlSchemaTable[]
  readonly?: boolean
  minHeight?: string
  maxHeight?: string
  placeholder?: string
}>(), {
  schema: () => [],
  readonly: false,
  minHeight: '160px',
  maxHeight: '360px',
  placeholder: '输入只读 SELECT SQL（支持表名、字段与别名. 自动补全）...'
})

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void
}>()

const editorHostRef = ref<HTMLElement | null>(null)
const schemaFilter = ref('')

const schemaList = computed<SqlSchemaTable[]>(() => (
  Array.isArray(props.schema) ? props.schema : []
))

const filteredSchema = computed(() => {
  const kw = schemaFilter.value.trim().toLowerCase()
  if (!kw) return schemaList.value
  return schemaList.value.filter((t) => (
    t.name.toLowerCase().includes(kw)
    || (t.desc || '').toLowerCase().includes(kw)
    || t.columns.some((c) => c.toLowerCase().includes(kw))
  ))
})

const LARGE_EVENT_TABLES = [
  'logs_flow_app_event_save',
  'logs_flow_app_event',
  'logs_flow_app_start',
  'logs_flow_flow_ad',
  'logs_flow_flow_adview',
  'logs_flow_flow_ad_all'
]

const missingPartitionWarning = computed(() => {
  const text = (props.modelValue || '').trim()
  if (!text) return ''
  const lower = text.toLowerCase()
  const hitTables = LARGE_EVENT_TABLES.filter((t) => new RegExp(`\\b${t}\\b`, 'i').test(lower))
  if (hitTables.length === 0) return ''
  if (/\brecdate\b/i.test(lower)) return ''
  return `检测到海量日志表（${hitTables.join('、')}）未包含 recdate 分区过滤，建议补充时间条件以免全表扫描超时。`
})

const SQL_KEYWORDS = [
  'SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'NOT', 'IN', 'BETWEEN', 'LIKE', 'IS NULL', 'IS NOT NULL',
  'GROUP BY', 'HAVING', 'ORDER BY', 'ASC', 'DESC', 'LIMIT', 'WITH', 'AS', 'DISTINCT',
  'JOIN', 'LEFT JOIN', 'INNER JOIN', 'RIGHT JOIN', 'ON', 'UNION ALL',
  'CASE WHEN', 'THEN', 'ELSE', 'END', 'COALESCE', 'IFNULL', 'ROUND', 'SUM', 'COUNT', 'MAX', 'MIN', 'AVG',
  'DATE', 'DATE_SUB', 'DATE_ADD', 'CURRENT_DATE'
]

/** Extract table aliases from FROM / JOIN clauses in current SQL text (supports db.table). */
function extractTableAliases(docText: string, knownTables: Map<string, SqlSchemaTable>) {
  const aliases = new Map<string, string>()
  const referencedTables = new Set<string>()
  const shortToFull = new Map<string, string>()
  for (const fullName of knownTables.keys()) {
    const dot = fullName.lastIndexOf('.')
    if (dot > 0) {
      shortToFull.set(fullName.slice(dot + 1).toLowerCase(), fullName)
    }
  }
  const re = /\b(?:FROM|JOIN)\s+`?([a-zA-Z_][a-zA-Z0-9_.]*)`?(?:\s+(?:AS\s+)?`?([a-zA-Z_][a-zA-Z0-9_]*)`?)?/gi
  const reserved = new Set([
    'WHERE', 'ON', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'OUTER', 'CROSS', 'GROUP', 'ORDER',
    'HAVING', 'LIMIT', 'UNION', 'SET', 'VALUES', 'SELECT', 'AND', 'OR', 'USING'
  ])
  let m: RegExpExecArray | null
  while ((m = re.exec(docText)) !== null) {
    const rawName = m[1]
    if (!rawName) continue
    const tableName = knownTables.has(rawName)
      ? rawName
      : shortToFull.get(rawName.toLowerCase())
    if (!tableName) continue
    referencedTables.add(tableName)
    aliases.set(tableName.toLowerCase(), tableName)
    const dot = tableName.lastIndexOf('.')
    if (dot > 0) {
      aliases.set(tableName.slice(dot + 1).toLowerCase(), tableName)
    }
    const alias = m[2]
    if (alias && !reserved.has(alias.toUpperCase())) {
      aliases.set(alias.toLowerCase(), tableName)
    }
  }
  return { aliases, referencedTables }
}

function buildCompletionSource() {
  return (context: CompletionContext): CompletionResult | null => {
    const tables = schemaList.value
    const tableMap = new Map<string, SqlSchemaTable>()
    for (const t of tables) {
      tableMap.set(t.name, t)
    }
    const docText = context.state.doc.toString()
    const { aliases, referencedTables } = extractTableAliases(docText, tableMap)

    // 1. Dot completion: `schema.` -> tables in schema, OR `alias.` / `table.` -> columns
    const dotMatch = context.matchBefore(/[a-zA-Z_][a-zA-Z0-9_.]*\.[a-zA-Z0-9_]*/)
    if (dotMatch) {
      const dotIdx = dotMatch.text.lastIndexOf('.')
      const prefix = dotMatch.text.slice(0, dotIdx).toLowerCase()
      const targetName = aliases.get(prefix)
      if (targetName && tableMap.has(targetName)) {
        const tbl = tableMap.get(targetName)!
        const options: Completion[] = tbl.columns.map((col) => ({
          label: col,
          type: 'property',
          detail: tbl.name,
          info: tbl.desc || undefined,
          boost: 50
        }))
        return {
          from: dotMatch.from + dotIdx + 1,
          options,
          validFor: /^[a-zA-Z0-9_]*$/
        }
      }
      // Schema prefix completion (e.g. `result_admin_flow.`)
      const schemaMatches = tables.filter((t) => t.name.toLowerCase().startsWith(`${prefix}.`))
      if (schemaMatches.length > 0) {
        const options: Completion[] = schemaMatches.map((t) => ({
          label: t.name.slice(prefix.length + 1),
          type: 'class',
          detail: t.kind || '结果表',
          info: t.desc || undefined,
          boost: 60
        }))
        return {
          from: dotMatch.from + dotIdx + 1,
          options,
          validFor: /^[a-zA-Z0-9_]*$/
        }
      }
    }

    // 2. General identifier completion
    const word = context.matchBefore(/[a-zA-Z_][a-zA-Z0-9_]*/)
    if (!word && !context.explicit) {
      return null
    }
    const from = word ? word.from : context.pos
    const beforeText = docText.slice(Math.max(0, from - 24), from)
    const afterFromOrJoin = /\b(?:FROM|JOIN)\s+$/i.test(beforeText)

    const options: Completion[] = []

    // Tables / views
    for (const t of tables) {
      options.push({
        label: t.name,
        type: 'class',
        detail: t.kind || '表',
        info: t.desc ? `${t.desc}\n常用字段：${t.columns.slice(0, 14).join(', ')}${t.columns.length > 14 ? ' ...' : ''}` : undefined,
        boost: afterFromOrJoin ? 80 : 25
      })
    }

    // Columns (deduplicated, prioritizing tables already referenced in the SQL)
    const colSources = new Map<string, { tables: string[]; inQuery: boolean }>()
    for (const t of tables) {
      const inQuery = referencedTables.has(t.name)
      for (const col of t.columns) {
        const entry = colSources.get(col)
        if (entry) {
          entry.tables.push(t.name)
          if (inQuery) entry.inQuery = true
        } else {
          colSources.set(col, { tables: [t.name], inQuery })
        }
      }
    }
    for (const [col, meta] of colSources.entries()) {
      const detail = meta.tables.length <= 2
        ? meta.tables.join(', ')
        : `${meta.tables[0]} 等 ${meta.tables.length} 张表`
      options.push({
        label: col,
        type: 'property',
        detail,
        boost: afterFromOrJoin ? -10 : (meta.inQuery ? 45 : 10)
      })
    }

    // SQL keywords
    for (const kw of SQL_KEYWORDS) {
      options.push({
        label: kw,
        type: 'keyword',
        boost: 0
      })
    }

    return {
      from,
      options,
      validFor: /^[a-zA-Z0-9_]*$/
    }
  }
}

let view: EditorView | null = null
const readonlyComp = new Compartment()
const sqlLangComp = new Compartment()
const completionComp = new Compartment()
let syncingFromProp = false

function buildCmSchema(): Record<string, readonly string[]> {
  const map: Record<string, readonly string[]> = {}
  for (const t of schemaList.value) {
    map[t.name] = t.columns
  }
  return map
}

const editorTheme = EditorView.theme({
  '&': {
    fontSize: '12.5px',
    backgroundColor: '#ffffff',
    color: '#1e293b'
  },
  '.cm-scroller': {
    fontFamily: "'JetBrains Mono', 'SFMono-Regular', Menlo, Monaco, Consolas, monospace",
    lineHeight: '1.55',
    minHeight: 'var(--fd-sql-min-h, 160px)',
    maxHeight: 'var(--fd-sql-max-h, 360px)',
    overflow: 'auto'
  },
  '.cm-content': {
    padding: '8px 0'
  },
  '.cm-gutters': {
    backgroundColor: '#f8fafc',
    color: '#94a3b8',
    borderRight: '1px solid #e2e8f0'
  },
  '.cm-activeLineGutter': {
    backgroundColor: '#eef2ff',
    color: '#475569'
  },
  '.cm-activeLine': {
    backgroundColor: '#f8fafc'
  },
  '&.cm-focused': {
    outline: 'none'
  },
  '.cm-tooltip.cm-tooltip-autocomplete': {
    border: '1px solid #cbd5e1',
    borderRadius: '6px',
    boxShadow: '0 8px 24px rgba(15, 23, 42, 0.12)',
    overflow: 'hidden',
    zIndex: '4000'
  },
  '.cm-tooltip-autocomplete ul li': {
    padding: '4px 8px',
    fontSize: '12px'
  },
  '.cm-tooltip-autocomplete ul li[aria-selected]': {
    backgroundColor: '#2563eb',
    color: '#ffffff'
  },
  '.cm-completionDetail': {
    marginLeft: '10px',
    fontStyle: 'normal',
    opacity: '0.72',
    fontSize: '11px'
  },
  '.cm-tooltip.cm-completionInfo': {
    maxWidth: '320px',
    fontSize: '12px',
    lineHeight: '1.45',
    padding: '6px 10px',
    backgroundColor: '#ffffff',
    border: '1px solid #cbd5e1',
    borderRadius: '6px',
    color: '#334155',
    whiteSpace: 'pre-wrap'
  }
})

function createEditor() {
  if (!editorHostRef.value) return
  const state = EditorState.create({
    doc: props.modelValue || '',
    extensions: [
      basicSetup,
      editorTheme,
      EditorView.lineWrapping,
      cmPlaceholder(props.placeholder),
      readonlyComp.of([
        EditorState.readOnly.of(props.readonly),
        EditorView.editable.of(!props.readonly)
      ]),
      sqlLangComp.of(sql({
        dialect: MySQL,
        schema: buildCmSchema(),
        upperCaseKeywords: true
      })),
      completionComp.of(autocompletion({
        override: [buildCompletionSource()],
        activateOnTyping: true,
        maxRenderedOptions: 40
      })),
      EditorView.updateListener.of((update) => {
        if (update.docChanged && !syncingFromProp) {
          emit('update:modelValue', update.state.doc.toString())
        }
      })
    ]
  })
  view = new EditorView({
    state,
    parent: editorHostRef.value
  })
}

watch(() => props.modelValue, (next) => {
  if (!view) return
  const cur = view.state.doc.toString()
  const val = next || ''
  if (cur === val) return
  syncingFromProp = true
  view.dispatch({
    changes: { from: 0, to: cur.length, insert: val }
  })
  syncingFromProp = false
})

watch(() => props.readonly, (ro) => {
  if (!view) return
  view.dispatch({
    effects: readonlyComp.reconfigure([
      EditorState.readOnly.of(ro),
      EditorView.editable.of(!ro)
    ])
  })
})

watch(schemaList, () => {
  if (!view) return
  view.dispatch({
    effects: [
      sqlLangComp.reconfigure(sql({
        dialect: MySQL,
        schema: buildCmSchema(),
        upperCaseKeywords: true
      })),
      completionComp.reconfigure(autocompletion({
        override: [buildCompletionSource()],
        activateOnTyping: true,
        maxRenderedOptions: 40
      }))
    ]
  })
})

function insertText(text: string) {
  if (!view || props.readonly) return
  const sel = view.state.selection.main
  view.dispatch({
    changes: { from: sel.from, to: sel.to, insert: text },
    selection: { anchor: sel.from + text.length }
  })
  view.focus()
}

function formatSql() {
  if (!view || props.readonly) return
  const raw = view.state.doc.toString().trim()
  if (!raw) return
  // Lightweight readable SQL clause formatter (preserves strings/comments safely for SELECT queries)
  const clauseRegex = /\b(WITH|SELECT|FROM|LEFT\s+JOIN|RIGHT\s+JOIN|INNER\s+JOIN|JOIN|WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|UNION\s+ALL|UNION)\b/gi
  let formatted = raw.replace(/\r\n/g, '\n').replace(/[ \t]+/g, ' ')
  formatted = formatted.replace(/\s*\n\s*/g, '\n')
  formatted = formatted.replace(clauseRegex, (match, _p1, offset) => {
    const upper = match.replace(/\s+/g, ' ').toUpperCase()
    return offset === 0 ? upper : `\n${upper}`
  })
  formatted = formatted.replace(/\n{2,}/g, '\n').trim()
  view.dispatch({
    changes: { from: 0, to: view.state.doc.length, insert: formatted }
  })
}

async function copySql() {
  const text = view ? view.state.doc.toString() : (props.modelValue || '')
  if (!text.trim()) {
    flowDeskToast.info('SQL 内容为空')
    return
  }
  try {
    await navigator.clipboard.writeText(text)
    flowDeskToast.success('已复制 SQL')
  } catch {
    const ta = document.createElement('textarea')
    ta.value = text
    document.body.appendChild(ta)
    ta.select()
    document.execCommand('copy')
    document.body.removeChild(ta)
    flowDeskToast.success('已复制 SQL')
  }
}

onMounted(() => {
  createEditor()
})

onBeforeUnmount(() => {
  view?.destroy()
  view = null
})
</script>

<style scoped>
.fd-sql-editor {
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  background: #ffffff;
  overflow: hidden;
  transition: border-color 0.15s ease;
}

.fd-sql-editor:focus-within {
  border-color: #2563eb;
}

.fd-sql-editor.is-readonly {
  border-color: #e2e8f0;
  background: #f8fafc;
}

.fd-sql-editor__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 5px 10px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  flex-wrap: wrap;
}

.fd-sql-editor__toolbar-left {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  flex-wrap: wrap;
}

.fd-sql-editor__toolbar-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.fd-sql-editor__badge {
  font-size: 11px;
  font-weight: 600;
  color: #1d4ed8;
  background: #dbeafe;
  padding: 1px 6px;
  border-radius: 4px;
}

.fd-sql-editor__schema-btn {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-size: 11.5px;
  padding: 1px 8px;
  border-radius: 4px;
  cursor: pointer;
  line-height: 1.6;
}

.fd-sql-editor__schema-btn:hover {
  border-color: #2563eb;
  color: #1d4ed8;
}

.fd-sql-editor__shortcut {
  font-size: 11.5px;
  color: #64748b;
}

.fd-sql-editor__warn {
  padding: 5px 10px;
  background: #fffbeb;
  border-bottom: 1px solid #fde68a;
  color: #b45309;
  font-size: 12px;
  line-height: 1.45;
}

.fd-sql-editor__host {
  width: 100%;
}

.fd-sql-editor__schema-pop {
  max-height: 360px;
  display: flex;
  flex-direction: column;
}

.fd-sql-editor__schema-list {
  overflow-y: auto;
  max-height: 310px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fd-sql-editor__schema-item {
  border: 1px solid #e2e8f0;
  border-radius: 5px;
  padding: 6px 8px;
  background: #f8fafc;
}

.fd-sql-editor__schema-head {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  margin-bottom: 4px;
}

.fd-sql-editor__schema-table {
  border: none;
  background: transparent;
  padding: 0;
  font-family: 'JetBrains Mono', Menlo, monospace;
  font-size: 12px;
  font-weight: 600;
  color: #1d4ed8;
  cursor: pointer;
}

.fd-sql-editor__schema-table:disabled {
  color: #334155;
  cursor: default;
}

.fd-sql-editor__schema-desc {
  font-size: 11.5px;
  color: #475569;
}

.fd-sql-editor__schema-cols {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.fd-sql-editor__schema-col {
  border: 1px solid #e2e8f0;
  background: #ffffff;
  color: #334155;
  font-family: 'JetBrains Mono', Menlo, monospace;
  font-size: 11px;
  padding: 1px 5px;
  border-radius: 3px;
  cursor: pointer;
}

.fd-sql-editor__schema-col:hover:not(:disabled) {
  border-color: #2563eb;
  color: #1d4ed8;
  background: #eff6ff;
}

.fd-sql-editor__schema-col:disabled {
  cursor: default;
}

.fd-sql-editor__schema-empty {
  text-align: center;
  color: #94a3b8;
  font-size: 12px;
  padding: 16px 0;
}
</style>
