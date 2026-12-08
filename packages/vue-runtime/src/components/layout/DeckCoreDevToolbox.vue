<template>
  <div class="fd-fe-page" data-fd-toolbox-page>
    <header class="fd-fe__topbar fd-fe__topbar--page">
      <div class="fd-fe__brand">
        <span class="fd-fe__logo">FD</span>
        <span class="fd-fe__title">工具工作台</span>
        <span class="fd-fe__badge">100% 本地离线 · 数据不出浏览器</span>
      </div>
    </header>

    <div class="fd-fe" data-fd-toolbox>
      <!-- 左侧 FeHelper 风格工具导航栏 -->
      <aside class="fd-fe__nav" aria-label="工具列表">
        <button
          v-for="tool in TOOL_ITEMS"
          :key="tool.key"
          type="button"
          class="fd-fe__nav-item"
          :class="{ 'is-active': activeTool === tool.key }"
          :data-fd-toolbox-tab="tool.key"
          @click="activeTool = tool.key"
        >
          <span class="fd-fe__nav-icon">{{ tool.icon }}</span>
          <span class="fd-fe__nav-meta">
            <span class="fd-fe__nav-title">{{ tool.title }}</span>
            <span class="fd-fe__nav-desc">{{ tool.desc }}</span>
          </span>
        </button>
      </aside>

      <!-- 右侧沉浸式分栏工作区 -->
      <main class="fd-fe__stage">
        <!-- 1. JSON 格式化查看器（FeHelper 核心体验：左粘贴、右实时可折叠高亮树 + 路径面包屑） -->
        <section v-if="activeTool === 'json'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdButton size="sm" variant="primary" @click="runJsonFormat(2)">美化</FdButton>
            <FdButton size="sm" @click="runJsonSort">Key 排序</FdButton>
            <FdButton size="sm" @click="runJsonMinify">压缩</FdButton>
            <FdButton size="sm" @click="runJsonUnescape">去转义</FdButton>
            <FdButton
              size="sm"
              :variant="jsonDiffMode ? 'secondary' : 'default'"
              @click="jsonDiffMode = !jsonDiffMode"
            >
              {{ jsonDiffMode ? '返回实时树' : 'JSON 对比' }}
            </FdButton>
            <FdButton size="sm" variant="link" @click="copyText(jsonInput)">复制原文</FdButton>
            <FdButton size="sm" variant="ghost" @click="jsonInput = ''; jsonError = ''; selectedJsonPath = '$'">清空</FdButton>
            <span v-if="!jsonDiffMode && liveJsonState.valid" class="fd-fe__status-ok">
              ✓ 合法 JSON · {{ allJsonTreeNodes.length }} 个节点
            </span>
            <span v-else-if="jsonError || liveJsonState.error" class="fd-fe__status-err">
              {{ jsonError || liveJsonState.error }}
            </span>
          </div>

          <div v-if="!jsonDiffMode" class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>原始 JSON 输入（粘贴即自动解析）</span>
              </div>
              <textarea
                v-model="jsonInput"
                class="fd-fe__editor"
                spellcheck="false"
                placeholder='粘贴 JSON、pkg_config、ext_data 或日志里的转义字符串，例如：{"app_id":"h1000291","plat":"firebase"}'
              ></textarea>
            </div>
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>实时树形视图</span>
                <div class="fd-fe__pane-tools">
                  <input
                    v-model="jsonTreeFilter"
                    class="fd-fe__search"
                    placeholder="过滤键名或值..."
                  />
                  <button type="button" class="fd-fe__mini" @click="setAllTreeCollapsed(false)">展开</button>
                  <button type="button" class="fd-fe__mini" @click="setAllTreeCollapsed(true)">折叠</button>
                </div>
              </div>
              <div v-if="selectedJsonPath" class="fd-fe__breadcrumb">
                <span class="fd-fe__muted">路径：</span>
                <code class="fd-fe__mono">{{ selectedJsonPath }}</code>
                <button type="button" class="fd-fe__mini" @click="copyText(selectedJsonPath)">复制路径</button>
              </div>
              <div v-if="liveJsonState.valid" class="fd-fe__json-tree">
                <div
                  v-for="(node, lineIdx) in visibleJsonTreeNodes"
                  :key="node.path"
                  class="fd-fe__tree-line"
                  :class="{ 'is-selected': selectedJsonPath === node.path }"
                  @click="selectedJsonPath = node.path"
                >
                  <span class="fd-fe__lineno">{{ lineIdx + 1 }}</span>
                  <span class="fd-fe__tree-body" :style="{ paddingLeft: `${node.depth * 16}px` }">
                    <button
                      v-if="node.expandable"
                      type="button"
                      class="fd-fe__tree-toggle"
                      @click.stop="toggleTreeNode(node.path)"
                    >
                      {{ collapsedPaths.has(node.path) ? '▸' : '▾' }}
                    </button>
                    <span v-else class="fd-fe__tree-spacer"></span>
                    <span v-if="node.label !== ''" class="fd-fe__jkey">"{{ node.label }}"</span>
                    <span v-if="node.label !== ''" class="fd-fe__jpunct">: </span>
                    <span :class="`fd-fe__jval fd-fe__jval--${node.valueKind}`">{{ node.preview }}</span>
                  </span>
                  <span class="fd-fe__tree-ops">
                    <button type="button" @click.stop="copyText(node.path)">路径</button>
                    <button type="button" @click.stop="copyText(node.copyValue)">值</button>
                  </span>
                </div>
              </div>
              <div v-else class="fd-fe__empty">
                {{ jsonInput.trim() ? (liveJsonState.error || '等待合法 JSON...') : '在左侧粘贴 JSON，右侧将实时渲染可折叠高亮树' }}
              </div>
            </div>
          </div>

          <div v-else class="fd-fe__diff-panel">
            <div class="fd-fe__split fd-fe__split--diff">
              <div class="fd-fe__pane">
                <div class="fd-fe__pane-head"><span>旧值 / 左侧 JSON</span></div>
                <textarea v-model="jsonInput" class="fd-fe__editor" spellcheck="false" />
              </div>
              <div class="fd-fe__pane">
                <div class="fd-fe__pane-head">
                  <span>新值 / 右侧 JSON</span>
                  <FdButton size="sm" variant="primary" @click="runJsonDiff">立即对比</FdButton>
                </div>
                <textarea v-model="jsonCompareInput" class="fd-fe__editor" spellcheck="false" />
              </div>
            </div>
            <div v-if="jsonDiffRan" class="fd-fe__diff-results">
              <div class="fd-fe__pane-head">
                <span>差异明细（共 {{ jsonDiffList.length }} 处）</span>
              </div>
              <div v-if="!jsonDiffList.length" class="fd-fe__empty">两侧 JSON 完全一致</div>
              <div v-else class="fd-fe__list-scroll">
                <div v-for="(item, idx) in jsonDiffList" :key="idx" class="fd-fe__diff-row">
                  <span class="fd-fe__diff-tag" :class="`fd-fe__diff-tag--${item.type}`">
                    {{ item.type === 'added' ? '新增' : item.type === 'removed' ? '删除' : '变更' }}
                  </span>
                  <code class="fd-fe__mono">{{ item.path }}</code>
                  <span class="fd-fe__diff-vals">
                    <template v-if="item.type === 'changed'">
                      <del>{{ formatShortJson(item.left) }}</del> → <ins>{{ formatShortJson(item.right) }}</ins>
                    </template>
                    <template v-else-if="item.type === 'added'">
                      <ins>{{ formatShortJson(item.right) }}</ins>
                    </template>
                    <template v-else>
                      <del>{{ formatShortJson(item.left) }}</del>
                    </template>
                  </span>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 2. 时间戳 & 多时区（FeHelper 风格大时钟 + 左右双栏） -->
        <section v-else-if="activeTool === 'timestamp'" class="fd-fe__panel">
          <div class="fd-fe__clock-card">
            <div class="fd-fe__clock-item">
              <span class="fd-fe__clock-label">当前 Unix 秒</span>
              <code class="fd-fe__clock-num">{{ nowSec }}</code>
              <FdButton size="sm" variant="link" @click="copyText(String(nowSec))">复制</FdButton>
            </div>
            <div class="fd-fe__clock-item">
              <span class="fd-fe__clock-label">当前毫秒</span>
              <code class="fd-fe__clock-num">{{ nowMs }}</code>
              <FdButton size="sm" variant="link" @click="copyText(String(nowMs))">复制</FdButton>
            </div>
            <div class="fd-fe__clock-item">
              <span class="fd-fe__clock-label">当前时间</span>
              <code class="fd-fe__clock-date">{{ nowFormatted }}</code>
            </div>
            <div class="fd-fe__clock-controls">
              <FdButton size="sm" @click="clockPaused = !clockPaused">
                {{ clockPaused ? '继续走时' : '暂停' }}
              </FdButton>
              <div style="width: 108px">
                <FdSelect v-model="tzOffset" :options="tzOptions" size="sm" />
              </div>
            </div>
          </div>

          <div class="fd-fe__split">
            <div class="fd-fe__pane fd-fe__pane--padded">
              <div class="fd-fe__pane-head"><span>单条精准互转（UTC{{ tzOffset >= 0 ? `+${tzOffset}` : tzOffset }}）</span></div>
              <div class="fd-fe__form-group">
                <label class="fd-fe__field-label">时间戳（自动识别秒 / 毫秒）</label>
                <div class="fd-fe__inline">
                  <FdInput v-model="tsInput" size="sm" clearable placeholder="如 1764432000" />
                  <FdButton size="sm" variant="primary" @click="runTsToDate">转日期 →</FdButton>
                  <FdButton size="sm" variant="link" @click="copyText(tsInput)">复制</FdButton>
                </div>
              </div>
              <div class="fd-fe__form-group">
                <label class="fd-fe__field-label">日期时间（YYYY-MM-DD HH:mm:ss）</label>
                <div class="fd-fe__inline">
                  <FdInput v-model="dateInput" size="sm" clearable placeholder="如 2026-11-30 00:00:00" />
                  <FdButton size="sm" @click="runDateToTs">← 转时间戳</FdButton>
                  <FdButton size="sm" variant="link" @click="copyText(dateInput)">复制</FdButton>
                </div>
              </div>
              <p v-if="tsError" class="fd-fe__status-err">{{ tsError }}</p>
            </div>

            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>批量多行互转（每行一个，自动识别方向）</span>
                <button type="button" class="fd-fe__mini" @click="copyBatchTimestamps">复制全部结果</button>
              </div>
              <textarea
                v-model="tsBatchInput"
                class="fd-fe__editor fd-fe__editor--half"
                spellcheck="false"
                placeholder="每行粘贴一个时间戳或日期时间，例如：&#10;1764432000&#10;2026-11-30 12:00:00"
              ></textarea>
              <div class="fd-fe__list-scroll">
                <div v-if="!tsBatchResults.length" class="fd-fe__empty">输入多行时间戳或日期后实时显示结果</div>
                <div v-for="(line, idx) in tsBatchResults" :key="idx" class="fd-fe__result-row">
                  <code class="fd-fe__mono-muted">{{ line.input }}</code>
                  <span>→</span>
                  <code v-if="!line.error" class="fd-fe__mono">{{ line.output }}</code>
                  <span v-else class="fd-fe__status-err">{{ line.error }}</span>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 3. 信息编解码 / JWT（左右分栏实时转换） -->
        <section v-else-if="activeTool === 'codec'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdRadioGroup v-model="codecKind" :options="CODEC_KIND_OPTIONS" variant="button" size="sm" />
            <FdCheckbox
              v-if="codecKind === 'base64'"
              :model-value="base64UrlSafe"
              size="sm"
              label="URL-Safe (- / _)"
              @update:model-value="base64UrlSafe = $event === true"
            />
            <FdButton v-if="codecKind !== 'jwt'" size="sm" variant="primary" @click="runCodec('encode')">编码 →</FdButton>
            <FdButton size="sm" :variant="codecKind === 'jwt' ? 'primary' : 'default'" @click="runCodec('decode')">
              {{ codecKind === 'jwt' ? '解析 JWT' : '← 解码' }}
            </FdButton>
            <FdButton size="sm" variant="link" @click="copyText(codecOutput)">复制结果</FdButton>
            <FdButton size="sm" variant="ghost" @click="codecInput = ''; codecOutput = ''; codecError = ''; jwtDecoded = null">清空</FdButton>
            <span v-if="codecError" class="fd-fe__status-err">{{ codecError }}</span>
          </div>

          <div class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head"><span>输入</span></div>
              <textarea
                v-model="codecInput"
                class="fd-fe__editor"
                spellcheck="false"
                :placeholder="codecKind === 'jwt' ? '粘贴 JWT Token（可带 Bearer 前缀）...' : '粘贴待编解码的文本...'"
              ></textarea>
            </div>
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>{{ codecKind === 'jwt' ? 'JWT 解析结果（Header & Payload）' : '输出结果' }}</span>
                <button type="button" class="fd-fe__mini" @click="copyText(codecOutput)">复制</button>
              </div>
              <div v-if="codecKind === 'jwt' && jwtDecoded?.timestamps.length" class="fd-fe__jwt-times">
                <div v-for="ts in jwtDecoded.timestamps" :key="ts.field" class="fd-fe__result-row">
                  <span class="fd-fe__muted">{{ ts.field }}</span>
                  <code class="fd-fe__mono">{{ ts.unix }} → {{ ts.formatted }} (UTC+{{ tzOffset }})</code>
                </div>
              </div>
              <textarea :value="codecOutput" readonly class="fd-fe__editor fd-fe__editor--readonly" spellcheck="false"></textarea>
            </div>
          </div>
        </section>

        <!-- 4. URL 编解码 & Query 参数工作台 -->
        <section v-else-if="activeTool === 'url'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdButton size="sm" variant="primary" @click="runUrlDecode('component')">URL Decode</FdButton>
            <FdButton size="sm" @click="runUrlEncode('component')">URL Encode</FdButton>
            <FdButton size="sm" @click="runUrlParse">拆解 Query 参数</FdButton>
            <FdButton v-if="urlParams.length" size="sm" variant="secondary" @click="runUrlRebuild">重组 URL</FdButton>
            <FdButton size="sm" variant="link" @click="copyText(urlOutput || urlInput)">复制结果</FdButton>
            <span v-if="urlError" class="fd-fe__status-err">{{ urlError }}</span>
          </div>

          <div class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head"><span>原始 URL / 发货 cp_url / 归因链接</span></div>
              <textarea v-model="urlInput" class="fd-fe__editor fd-fe__editor--half" spellcheck="false" placeholder="粘贴完整链接或 query 参数..." />
              <div class="fd-fe__pane-head"><span>编解码 / 重组结果</span></div>
              <textarea :value="urlOutput" readonly class="fd-fe__editor fd-fe__editor--half fd-fe__editor--readonly" spellcheck="false" />
            </div>
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>Query 参数表（{{ urlParams.length }} 项，可直接编辑）</span>
                <button v-if="urlParams.length" type="button" class="fd-fe__mini" @click="urlParams.push({ key: '', value: '' })">+ 新增参数</button>
              </div>
              <div class="fd-fe__list-scroll">
                <div v-if="!urlParams.length" class="fd-fe__empty">点击「拆解 Query 参数」可在此逐项查看、修改和复制</div>
                <div v-for="(param, idx) in urlParams" :key="idx" class="fd-fe__query-row">
                  <FdInput v-model="param.key" size="sm" class="w-[170px] shrink-0" placeholder="key" />
                  <FdInput v-model="param.value" size="sm" placeholder="value" />
                  <FdButton size="sm" variant="link" @click="copyText(param.value)">复制</FdButton>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 5. 正则实时测试（融合业务同源常用正则库 + 逐行校验 / 全文提取） -->
        <section v-else-if="activeTool === 'regex'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdInput v-model="regexPattern" size="sm" class="flex-1 min-w-[260px]" placeholder="正则表达式（不含前后斜杠），如 ([a-z]\d{7})" clearable />
            <FdInput v-model="regexFlags" size="sm" class="w-[72px] shrink-0" placeholder="flags" />
            <FdButton size="sm" :disabled="!regexPattern" @click="copyText(regexPattern)">复制正则</FdButton>
            <FdRadioGroup v-model="regexMode" :options="REGEX_MODE_OPTIONS" variant="button" size="sm" />
          </div>
          <div class="fd-fe__preset-bar">
            <span class="fd-fe__muted">业务同源：</span>
            <button
              v-for="preset in bizRegexPresets"
              :key="preset.label"
              type="button"
              class="fd-fe__preset-chip fd-fe__preset-chip--biz"
              :class="{ 'is-active': regexPattern === preset.pattern }"
              :title="preset.desc"
              @click="applyRegexPreset(preset)"
            >
              <span>{{ preset.label }}</span>
            </button>
            <span class="fd-fe__muted" style="margin-left: 6px">常用：</span>
            <button
              v-for="preset in commonRegexPresets"
              :key="preset.label"
              type="button"
              class="fd-fe__preset-chip"
              :class="{ 'is-active': regexPattern === preset.pattern }"
              :title="preset.desc"
              @click="applyRegexPreset(preset)"
            >
              <span>{{ preset.label }}</span>
            </button>
          </div>
          <div v-if="activeRegexPreset" class="fd-fe__preset-note">
            <span v-if="activeRegexPreset.biz" class="fd-fe__biz-badge">业务同源</span>
            <strong>{{ activeRegexPreset.label }}</strong>
            <span class="fd-fe__muted">{{ activeRegexPreset.desc }}</span>
          </div>
          <p v-if="regexMode === 'extract' ? regexResult.error : regexLineResult.error" class="fd-fe__status-err">
            {{ regexMode === 'extract' ? regexResult.error : regexLineResult.error }}
          </p>
          <div class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>测试文本{{ regexMode === 'line' ? '（每行一条独立校验）' : '' }}</span>
                <button
                  v-if="regexText"
                  type="button"
                  class="fd-fe__mini"
                  @click="regexText = ''"
                >
                  清空
                </button>
              </div>
              <textarea v-model="regexText" class="fd-fe__editor" spellcheck="false" placeholder="粘贴日志、订单文本或每行一条待校验样本..." />
            </div>
            <div class="fd-fe__pane">
              <template v-if="regexMode === 'line'">
                <div class="fd-fe__pane-head">
                  <span>
                    逐行校验结果（通过 {{ regexLineResult.matchedCount }} / {{ regexLineResult.lines.length }} 行）
                  </span>
                  <button
                    v-if="regexLineResult.matchedCount > 0"
                    type="button"
                    class="fd-fe__mini"
                    @click="copyText(regexLineResult.lines.filter((l) => l.matched).map((l) => l.text).join('\n'))"
                  >
                    复制通过行
                  </button>
                </div>
                <div class="fd-fe__list-scroll">
                  <div v-if="!regexLineResult.lines.length" class="fd-fe__empty">输入正则与测试文本（每行一条）后实时展示逐行校验结果</div>
                  <div v-for="(line, idx) in regexLineResult.lines" :key="idx" class="fd-fe__result-row">
                    <span class="fd-fe__match-pill" :class="line.matched ? 'is-ok' : 'is-fail'">
                      {{ line.matched ? '匹配' : '不匹配' }}
                    </span>
                    <code class="fd-fe__mono">{{ line.text }}</code>
                  </div>
                </div>
              </template>
              <template v-else>
                <div class="fd-fe__pane-head">
                  <span>实时匹配结果（共 {{ regexResult.items.length }} 处）</span>
                  <button
                    v-if="regexResult.items.length"
                    type="button"
                    class="fd-fe__mini"
                    @click="copyText(regexResult.items.map(i => i.match).join('\n'))"
                  >
                    复制全部
                  </button>
                </div>
                <div class="fd-fe__list-scroll">
                  <div v-if="!regexResult.items.length" class="fd-fe__empty">输入正则与测试文本后实时列出匹配项与捕获组</div>
                  <div v-for="(item, idx) in regexResult.items" :key="idx" class="fd-fe__result-row">
                    <span class="fd-fe__muted">#{{ idx + 1 }} @{{ item.index }}</span>
                    <code class="fd-fe__mono">{{ item.match }}</code>
                    <span v-if="item.groups.length" class="fd-fe__muted">
                      {{ item.groups.map((g, gi) => `$${gi + 1}=${g}`).join(', ') }}
                    </span>
                  </div>
                </div>
              </template>
            </div>
          </div>
        </section>

        <!-- 6. 列表清洗 / SQL IN / 哈希 & 随机 MD5 -->
        <section v-else-if="activeTool === 'list'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdCheckbox :model-value="listDedupe" size="sm" label="去重" @update:model-value="listDedupe = $event === true" />
            <FdCheckbox :model-value="listSort" size="sm" label="排序" @update:model-value="listSort = $event === true" />
            <FdCheckbox :model-value="listSqlIn" size="sm" label="SQL IN (...)" @update:model-value="listSqlIn = $event === true" />
            <div style="width: 108px">
              <FdSelect v-model="listQuote" :options="LIST_QUOTE_OPTIONS" size="sm" />
            </div>
            <FdButton size="sm" variant="secondary" @click="copyText(listResult.output)">
              复制列表（{{ listResult.uniqueCount }}/{{ listResult.totalLines }}）
            </FdButton>
          </div>
          <div class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head"><span>原始 ID 列表（按换行/逗号自动拆分）</span></div>
              <textarea v-model="listInput" class="fd-fe__editor fd-fe__editor--half" spellcheck="false" placeholder="粘贴一列 app_id / order_sn / user_id..." />
              <div class="fd-fe__pane-head"><span>清洗结果</span></div>
              <textarea :value="listResult.output" readonly class="fd-fe__editor fd-fe__editor--half fd-fe__editor--readonly" spellcheck="false" />
            </div>
            <div class="fd-fe__pane fd-fe__pane--padded fd-fe__hash-pane">
              <div class="fd-fe__pane-head">
                <span>文本摘要哈希（纯 JS 离线计算）</span>
                <FdSwitch v-model="hashUppercase" size="sm" active-text="大写" inactive-text="小写" />
              </div>
              <textarea v-model="hashInput" class="fd-fe__editor fd-fe__editor--compact" spellcheck="false" placeholder="输入待计算 MD5 / SHA-256 的文本..." />
              <div class="fd-fe__hash-box">
                <div class="fd-fe__result-row">
                  <span class="fd-fe__muted" style="width: 68px">MD5 32位</span>
                  <code class="fd-fe__mono">{{ formattedMd5 || '-' }}</code>
                  <FdButton v-if="formattedMd5" size="sm" variant="link" @click="copyText(formattedMd5)">复制</FdButton>
                </div>
                <div class="fd-fe__result-row">
                  <span class="fd-fe__muted" style="width: 68px">MD5 16位</span>
                  <code class="fd-fe__mono">{{ formattedMd516 || '-' }}</code>
                  <FdButton v-if="formattedMd516" size="sm" variant="link" @click="copyText(formattedMd516)">复制</FdButton>
                </div>
                <div class="fd-fe__result-row">
                  <span class="fd-fe__muted" style="width: 68px">SHA-256</span>
                  <code class="fd-fe__mono">{{ formattedSha256 || '-' }}</code>
                  <FdButton v-if="formattedSha256" size="sm" variant="link" @click="copyText(formattedSha256)">复制</FdButton>
                </div>
              </div>

              <div class="fd-fe__pane-head" style="margin-top: 10px">
                <span>随机 MD5 生成器（加密随机数 · 密钥 / Token）</span>
              </div>
              <div class="fd-fe__random-md5-bar">
                <FdButton size="sm" variant="primary" @click="generateRandomMd5(1)">生成 1 个</FdButton>
                <FdButton size="sm" @click="generateRandomMd5(5)">批量 5 个</FdButton>
                <FdButton size="sm" @click="generateRandomMd5(10)">批量 10 个</FdButton>
                <FdButton size="sm" :disabled="formattedRandomMd5s.length === 0" @click="copyText(formattedRandomMd5s.join('\n'))">
                  复制全部
                </FdButton>
              </div>
              <div class="fd-fe__list-scroll fd-fe__random-md5-list">
                <div
                  v-for="(item, idx) in formattedRandomMd5s"
                  :key="idx"
                  class="fd-fe__result-row fd-fe__result-row--clickable"
                  @click="copyText(item)"
                >
                  <span class="fd-fe__muted">#{{ idx + 1 }}</span>
                  <code class="fd-fe__mono">{{ item }}</code>
                  <FdButton size="sm" variant="link" @click.stop="copyText(item)">复制</FdButton>
                </div>
              </div>
            </div>
          </div>
        </section>
        <!-- 7. Crontab 解析（参考 crontab.guru） -->
        <section v-else-if="activeTool === 'crontab'" class="fd-fe__panel">
          <div class="fd-fe__cron-hero">
            <div class="fd-fe__cron-quote" :class="{ 'is-error': !cronParsed.valid }">
              <template v-if="cronParsed.valid">“{{ cronParsed.summary }}”</template>
              <template v-else>{{ cronParsed.error }}</template>
            </div>
            <div v-if="cronParsed.valid && cronParsed.nextRuns.length > 0" class="fd-fe__cron-next">
              下次执行：<strong>{{ cronParsed.nextRuns[0].formatted }}</strong>
              <span>（{{ cronParsed.nextRuns[0].weekday }} · {{ cronParsed.nextRuns[0].relative }}）</span>
            </div>
            <div class="fd-fe__cron-input-row">
              <input
                ref="cronInputRef"
                v-model="cronExpression"
                type="text"
                class="fd-fe__cron-input"
                spellcheck="false"
                placeholder="例如：*/5 * * * * 或 30 9 * * 1-5"
                @click="syncCronActiveField"
                @keyup="syncCronActiveField"
              />
              <div style="width: 108px">
                <FdSelect v-model="cronTzOffset" :options="tzOptions" size="sm" />
              </div>
              <FdButton size="sm" @click="copyText(cronExpression)">复制表达式</FdButton>
            </div>
            <div class="fd-fe__cron-fields">
              <button
                v-for="(field, idx) in cronParsed.fields"
                :key="field.key"
                type="button"
                class="fd-fe__cron-field"
                :class="{
                  'is-active': cronActiveFieldIndex === idx,
                  'is-invalid': !field.valid
                }"
                @click="focusCronField(idx)"
              >
                <span class="fd-fe__cron-field-token">{{ field.raw || '?' }}</span>
                <span class="fd-fe__cron-field-label">{{ field.label }} <small>{{ field.range }}</small></span>
                <span class="fd-fe__cron-field-desc">{{ field.description }}</span>
              </button>
            </div>
          </div>

          <div class="fd-fe__split">
            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>常用预设与语法速查</span>
                <span class="fd-fe__muted">支持 @daily / @hourly / MON-FRI / JAN-DEC</span>
              </div>
              <div class="fd-fe__cron-body">
                <div class="fd-fe__cron-presets">
                  <button
                    v-for="preset in CRONTAB_PRESETS"
                    :key="preset.expression"
                    type="button"
                    class="fd-fe__cron-preset"
                    :class="{ 'is-active': cronExpression.trim() === preset.expression }"
                    @click="applyCronPreset(preset.expression)"
                  >
                    <span class="fd-fe__cron-preset-name">{{ preset.label }}</span>
                    <code class="fd-fe__cron-preset-expr">{{ preset.expression }}</code>
                  </button>
                </div>
                <div class="fd-fe__cron-cheatsheet">
                  <div><code>*</code> 任意值（每分/每时/每日）</div>
                  <div><code>,</code> 枚举多值（如 <code>1,15,30</code>）</div>
                  <div><code>-</code> 连续范围（如 <code>1-5</code> 周一至周五）</div>
                  <div><code>/</code> 步长间隔（如 <code>*/5</code> 每 5 分钟）</div>
                  <div><code>0 或 7</code> 均代表周日；支持 <code>@daily</code> / <code>@weekly</code> 等宏</div>
                </div>
              </div>
            </div>

            <div class="fd-fe__pane">
              <div class="fd-fe__pane-head">
                <span>未来 10 次触发时间（{{ cronTzOffset >= 0 ? `UTC+${cronTzOffset}` : `UTC${cronTzOffset}` }}）</span>
                <FdButton
                  v-if="cronParsed.nextRuns.length > 0"
                  size="sm"
                  variant="ghost"
                  @click="copyCronNextRuns"
                >复制全部</FdButton>
              </div>
              <div class="fd-fe__list-scroll">
                <div v-if="!cronParsed.valid" class="fd-fe__empty">请输入合法的 5 段 Crontab 表达式</div>
                <div v-else-if="cronParsed.nextRuns.length === 0" class="fd-fe__empty">当前表达式无固定周期触发时间</div>
                <div v-for="(run, idx) in cronParsed.nextRuns" :key="run.timestampMs" class="fd-fe__result-row">
                  <span class="fd-fe__cron-run-idx">#{{ idx + 1 }}</span>
                  <span class="fd-fe__mono">{{ run.formatted }}</span>
                  <span class="fd-fe__muted">{{ run.weekday }}</span>
                  <span class="fd-fe__cron-run-rel">{{ run.relative }}</span>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 8. 服务端账号与订单分表定位（app-service + 批量/自定义） -->
        <section v-else-if="activeTool === 'shard'" class="fd-fe__panel">
          <div class="fd-fe__toolbar">
            <FdRadioGroup v-model="shardScene" :options="SHARD_SCENE_OPTIONS" variant="button" size="sm" />
            <span class="fd-fe__muted">与服务端 PHP <code>sprintf('%u', crc32(...))</code> 比特级一致</span>
          </div>

          <!-- 场景 1：海外用户主表 + 订单表 + 支付单映射表 -->
          <div v-if="shardScene === 'hw_user'" class="fd-fe__split">
            <div class="fd-fe__pane fd-fe__pane--padded fd-fe__shard-form-pane">
              <div class="fd-fe__pane-head">
                <span>海外用户 &amp; 订单参数（app-service）</span>
                <button type="button" class="fd-fe__mini" @click="fillHwUserShardSample">填入示例</button>
              </div>
              <div class="fd-fe__shard-form">
                <div class="fd-fe__shard-field">
                  <label>user_id（用户 ID）</label>
                  <FdInput v-model="shardHwUserId" size="sm" placeholder="例如：u:jp:jp:4694-000170" clearable />
                </div>
                <div class="fd-fe__shard-field">
                  <label>uapp_id（母应用 / 渠道根 app_id）</label>
                  <FdInput v-model="shardHwUappId" size="sm" placeholder="例如：h1000203" clearable />
                </div>
                <div class="fd-fe__shard-divider"><span>可选：按订单号 / 渠道支付单号定位</span></div>
                <div class="fd-fe__shard-field">
                  <label>order_sn（海外订单号，直接取末两位）</label>
                  <FdInput v-model="shardHwOrderSn" size="sm" placeholder="例如：jp2026120212345607" clearable />
                </div>
                <div class="fd-fe__shard-inline">
                  <div class="fd-fe__shard-field" style="flex: 0 0 130px">
                    <label>pay_type（支付渠道）</label>
                    <FdInput v-model="shardHwPayType" size="sm" placeholder="如 gp / apple / stripe" clearable />
                  </div>
                  <div class="fd-fe__shard-field" style="flex: 1 1 auto">
                    <label>pay_sn（渠道交易单号）</label>
                    <FdInput v-model="shardHwPaySn" size="sm" placeholder="渠道返回的 transaction / GPA 单号" clearable />
                  </div>
                </div>
              </div>
            </div>

            <div class="fd-fe__pane fd-fe__pane--padded">
              <div class="fd-fe__pane-head">
                <span>分表计算结果</span>
                <span v-if="hwPlatformUid" class="fd-fe__muted">
                  研发 UID 参考：<code class="fd-fe__mono">{{ hwPlatformUid }}</code>
                  <button type="button" class="fd-fe__mini" style="margin-left: 4px" @click="copyText(hwPlatformUid)">复制</button>
                </span>
              </div>
              <div class="fd-fe__list-scroll fd-fe__shard-results">
                <div v-if="!hwUserShardResults.length" class="fd-fe__empty">输入 user_id + uapp_id，或 order_sn / pay_sn 立即定位分表</div>
                <div v-for="item in hwUserShardResults" :key="item.key" class="fd-fe__shard-card">
                  <div class="fd-fe__shard-card-head">
                    <span class="fd-fe__shard-label">{{ item.label }}</span>
                    <code class="fd-fe__shard-table" @click="copyText(item.table)">{{ item.table }}</code>
                    <span class="fd-fe__shard-meta">索引 {{ item.tableSuffix }} / {{ item.tableCount }}表</span>
                    <FdButton size="sm" variant="link" @click="copyText(item.table)">复制表名</FdButton>
                    <FdButton size="sm" variant="link" @click="copyText(item.sql)">复制 SQL</FdButton>
                  </div>
                  <div class="fd-fe__shard-card-detail">
                    <span>公式：<code>{{ item.formula }}</code></span>
                    <span v-if="item.crc32 !== null">CRC32：<code>{{ item.crc32 }}</code></span>
                    <span>入参：<code>{{ item.hashInput }}</code></span>
                  </div>
                  <div v-if="item.note" class="fd-fe__shard-card-note">{{ item.note }}</div>
                  <pre class="fd-fe__shard-sql">{{ item.sql }}</pre>
                </div>
              </div>
            </div>
          </div>

          <!-- 场景 2：海外第三方 / 邮箱 / 自建账号 / 设备映射表 -->
          <div v-else-if="shardScene === 'hw_third'" class="fd-fe__split">
            <div class="fd-fe__pane fd-fe__pane--padded fd-fe__shard-form-pane">
              <div class="fd-fe__pane-head">
                <span>海外第三方 / 账号映射参数（hwflow_user_third00~15）</span>
                <button type="button" class="fd-fe__mini" @click="fillHwThirdShardSample">填入示例</button>
              </div>
              <div class="fd-fe__shard-form">
                <div class="fd-fe__shard-field">
                  <label>uapp_id（根应用 ID）</label>
                  <FdInput v-model="shardThirdUappId" size="sm" placeholder="例如：h1000203" clearable />
                </div>
                <div class="fd-fe__shard-field">
                  <label>type（登录 / 绑定类型，同源 HandlerLoginType）</label>
                  <FdSelect v-model="shardThirdType" :options="HW_THIRD_LOGIN_TYPES" size="sm" />
                </div>
                <div class="fd-fe__shard-field">
                  <label>third_id（{{ activeThirdTypeMeta?.thirdIdHint || '第三方标识 / 邮箱 / 账号' }}）</label>
                  <FdInput
                    v-model="shardThirdId"
                    size="sm"
                    :placeholder="activeThirdTypeMeta?.thirdIdHint || '输入邮箱、账号名或第三方 ID'"
                    clearable
                  />
                </div>
                <div v-if="shardThirdType === 'email_reg'" class="fd-fe__shard-helper">
                  <FdCheckbox
                    :model-value="shardEmailAutoLower"
                    size="sm"
                    label="按服务端 EmailRegService 规则自动转小写（推荐）"
                    @update:model-value="shardEmailAutoLower = $event === true"
                  />
                </div>
                <div v-else-if="shardThirdType === 'token'" class="fd-fe__shard-helper">
                  <FdInput
                    v-model="shardThirdTokenAppId"
                    size="sm"
                    class="w-[180px]"
                    placeholder="可选 app_id（用于拼接 ^app_id）"
                    clearable
                  />
                  <FdButton
                    size="sm"
                    :disabled="!shardThirdId.trim() || !shardThirdTokenAppId.trim()"
                    @click="appendTokenAppId"
                  >
                    拼为 did^app_id
                  </FdButton>
                </div>
                <div v-else-if="shardThirdType === 'fbdid'" class="fd-fe__shard-helper">
                  <FdButton
                    size="sm"
                    :disabled="!shardThirdId.trim() || shardThirdId.trim().startsWith('fbdid:')"
                    @click="shardThirdId = `fbdid:${shardThirdId.trim()}`"
                  >
                    补全 fbdid: 前缀
                  </FdButton>
                </div>
                <div v-if="activeThirdTypeMeta?.note" class="fd-fe__preset-note">
                  <span class="fd-fe__biz-badge">规则说明</span>
                  <span>{{ activeThirdTypeMeta.note }}</span>
                </div>
              </div>
            </div>

            <div class="fd-fe__pane fd-fe__pane--padded">
              <div class="fd-fe__pane-head"><span>第三方映射分表结果</span></div>
              <div class="fd-fe__list-scroll fd-fe__shard-results">
                <div v-if="!hwThirdShardResult" class="fd-fe__empty">输入 uapp_id + type + third_id 立即定位 hwflow_user_third 分表</div>
                <div v-else class="fd-fe__shard-card">
                  <div class="fd-fe__shard-card-head">
                    <span class="fd-fe__shard-label">{{ hwThirdShardResult.label }}</span>
                    <code class="fd-fe__shard-table" @click="copyText(hwThirdShardResult.table)">{{ hwThirdShardResult.table }}</code>
                    <span class="fd-fe__shard-meta">索引 {{ hwThirdShardResult.tableSuffix }} / {{ hwThirdShardResult.tableCount }}表</span>
                    <FdButton size="sm" variant="link" @click="copyText(hwThirdShardResult.table)">复制表名</FdButton>
                    <FdButton size="sm" variant="link" @click="copyText(hwThirdShardResult.sql)">复制 SQL</FdButton>
                  </div>
                  <div class="fd-fe__shard-card-detail">
                    <span>公式：<code>{{ hwThirdShardResult.formula }}</code></span>
                    <span>CRC32：<code>{{ hwThirdShardResult.crc32 }}</code></span>
                    <span>拼接串：<code>{{ hwThirdShardResult.hashInput }}</code></span>
                  </div>
                  <div v-if="hwThirdShardResult.note" class="fd-fe__shard-card-note">{{ hwThirdShardResult.note }}</div>
                  <pre class="fd-fe__shard-sql">{{ hwThirdShardResult.sql }}</pre>
                </div>
              </div>
            </div>
          </div>

          <!-- 场景 3：批量分表定位 & 自定义 CRC32 取模 -->
          <div v-else class="fd-fe__split">
            <div class="fd-fe__pane fd-fe__pane--padded">
              <div class="fd-fe__pane-head">
                <span>批量参数与多行输入（每行一条）</span>
              </div>
              <div class="fd-fe__shard-batch-bar">
                <div style="width: 220px">
                  <FdSelect v-model="shardBatchRule" :options="SHARD_BATCH_RULE_OPTIONS" size="sm" />
                </div>
                <FdInput
                  v-if="shardBatchRule === 'hw_user' || shardBatchRule === 'hw_third'"
                  v-model="shardBatchDefaultUapp"
                  size="sm"
                  class="w-[120px]"
                  placeholder="默认 uapp_id"
                />
                <div v-if="shardBatchRule === 'hw_third'" style="width: 132px">
                  <FdSelect v-model="shardBatchDefaultType" :options="THIRD_TYPE_VALUE_OPTIONS" size="sm" />
                </div>
                <FdInput
                  v-if="shardBatchRule === 'hw_pay2order'"
                  v-model="shardBatchDefaultPayType"
                  size="sm"
                  class="w-[112px]"
                  placeholder="默认 pay_type"
                />
                <template v-if="shardBatchRule === 'custom'">
                  <FdInput v-model="shardCustomPrefix" size="sm" class="w-[128px]" placeholder="表前缀，如 tbl_" />
                  <FdInput
                    type="number"
                    size="sm"
                    class="w-[96px]"
                    :min="1"
                    :max="4096"
                    :model-value="shardCustomCount"
                    @update:model-value="shardCustomCount = clampShardCount($event)"
                  />
                  <div style="width: 92px">
                    <FdSelect v-model="shardCustomPad" :options="SHARD_PAD_OPTIONS" size="sm" />
                  </div>
                </template>
              </div>
              <textarea
                v-model="shardBatchInput"
                class="fd-fe__editor"
                spellcheck="false"
                :placeholder="shardBatchPlaceholder"
              />
            </div>

            <div class="fd-fe__pane fd-fe__pane--padded">
              <div class="fd-fe__pane-head">
                <span>批量定位结果（共 {{ shardBatchRows.length }} 条 · 涉及 {{ shardBatchGroupedCount }} 张表）</span>
                <div class="fd-fe__pane-tools">
                  <button
                    v-if="shardBatchRows.length"
                    type="button"
                    class="fd-fe__mini"
                    @click="copyText(shardBatchRows.map((r) => `${r.raw}\t${r.table}\t${r.crc32 ?? ''}`).join('\n'))"
                  >
                    复制 TSV
                  </button>
                  <button
                    v-if="shardBatchRows.length"
                    type="button"
                    class="fd-fe__mini"
                    @click="copyText(shardBatchGroupedSql)"
                  >
                    复制分组 SQL
                  </button>
                </div>
              </div>
              <div class="fd-fe__list-scroll">
                <div v-if="!shardBatchRows.length" class="fd-fe__empty">在左侧每行粘贴一条记录，实时批量输出对应分表与分组 SQL</div>
                <div v-for="(row, idx) in shardBatchRows" :key="idx" class="fd-fe__result-row">
                  <span class="fd-fe__muted">#{{ idx + 1 }}</span>
                  <code class="fd-fe__shard-table fd-fe__shard-table--sm" @click="copyText(row.table)">{{ row.table }}</code>
                  <code class="fd-fe__mono" style="flex: 1 1 auto">{{ row.raw }}</code>
                  <span class="fd-fe__muted">CRC32={{ row.crc32 }}</span>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 9. 主题与外观工坊（12 套风格 · 毛玻璃质感 · 实时组件与表格预览） -->
        <section v-else-if="activeTool === 'theme'" class="fd-fe__panel fd-fe__panel--workshop">
          <DeckCoreThemeWorkshop />
        </section>

        <!-- 10. 前端性能与慢渲染诊断面板 -->
        <section v-else-if="activeTool === 'perf'" class="fd-fe__panel">
          <FdPerfInspector />
        </section>

      </main>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, defineAsyncComponent, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue'
import { flowDeskToast } from '../../services/flowDeskAlert'
import DeckCoreThemeWorkshop from './DeckCoreThemeWorkshop.vue'

const FdPerfInspector = defineAsyncComponent(() => import('./FdPerfInspector.vue'))
import {
  FdButton,
  FdCheckbox,
  FdInput,
  FdRadioGroup,
  FdSelect,
  FdSwitch,
  type FdRadioOption,
  type FdSelectOption
} from '../../ui'
import {
  DEV_TOOLBOX_REGEX_PRESETS,
  flattenJsonTree,
  formatShortJson,
  type RegexPresetItem
} from '../../services/devToolboxHelpers'

const CODEC_KIND_OPTIONS: FdRadioOption[] = [
  { value: 'base64', label: 'Base64' },
  { value: 'unicode', label: 'Unicode (\\u)' },
  { value: 'html', label: 'HTML 实体' },
  { value: 'jwt', label: 'JWT 解析' }
]

const REGEX_MODE_OPTIONS: FdRadioOption[] = [
  { value: 'extract', label: '全文提取' },
  { value: 'line', label: '逐行校验' }
]

const LIST_QUOTE_OPTIONS: FdSelectOption[] = [
  { value: 'none', label: '无引号' },
  { value: 'single', label: "单引号 ''" },
  { value: 'double', label: '双引号 ""' }
]

const SHARD_SCENE_OPTIONS: FdRadioOption[] = [
  { value: 'hw_user', label: '用户 / 订单' },
  { value: 'hw_third', label: '第三方 / 邮箱 / 账号' },
  { value: 'batch', label: '批量 / 自定义 CRC32' }
]

const SHARD_BATCH_RULE_OPTIONS: FdSelectOption[] = [
  { value: 'hw_user', label: '用户主表 hwflow_user (64)' },
  { value: 'hw_third', label: '第三方/账号表 hwflow_user_third (16)' },
  { value: 'hw_order_uid', label: '订单表 hwflow_order (16)' },
  { value: 'hw_pay2order', label: '支付单映射 hwflow_pay2order (16)' },
  { value: 'custom', label: '自定义 CRC32 取模' }
]

const SHARD_PAD_OPTIONS: FdSelectOption[] = [
  { value: 2, label: '补2位' },
  { value: 3, label: '补3位' },
  { value: 0, label: '不补零' }
]

const THIRD_TYPE_VALUE_OPTIONS: FdSelectOption[] = HW_THIRD_LOGIN_TYPES.map((opt) => ({
  value: opt.value,
  label: opt.value
}))

function clampShardCount(raw: string | number | undefined): number {
  const n = Number.parseInt(String(raw ?? ''), 10)
  if (!Number.isFinite(n)) return 16
  return Math.max(1, Math.min(4096, n))
}
import {
  CRONTAB_PRESETS,
  HW_THIRD_LOGIN_TYPES,
  batchConvertTimestamps,
  buildUrlQuery,
  copyTextOffline,
  decodeBase64Utf8,
  decodeHtmlEntities,
  decodeJwtOffline,
  decodeUnicode,
  decodeUrlText,
  diffJsonValues,
  encodeBase64Utf8,
  encodeHtmlEntities,
  encodeUnicode,
  encodeUrlText,
  formatHwPlatformUid,
  formatJson,
  formatTimestampInOffset,
  md5Hex,
  minifyJson,
  parseCrontab,
  parseDateTimeInOffset,
  parseUrlQuery,
  resolveCustomCrc32Shard,
  resolveHwOrderByOrderSnShard,
  resolveHwOrderByUidShard,
  resolveHwPay2OrderShard,
  resolveHwUserShard,
  resolveHwUserThirdShard,
  runRegexTest,
  sha256HexSync,
  sortJsonKeys,
  transformTextList,
  unescapeJsonString,
  type DecodedJwtResult,
  type JsonDiffEntry,
  type ShardTableResult
} from '../../services/devToolbox'

defineOptions({ name: 'DeckCoreDevToolbox' })

const TOOL_ITEMS = [
  { key: 'json', icon: '{}', title: 'JSON 格式化', desc: '实时树形 · 路径 · 对比' },
  { key: 'timestamp', icon: '⏱', title: '时间戳转换', desc: '多时区 · 批量互转' },
  { key: 'crontab', icon: '⏰', title: 'Crontab 解析', desc: '语义解读 · 下次执行' },
  { key: 'shard', icon: '⊞', title: '账号分表定位', desc: '用户 · 第三方 · 订单' },
  { key: 'codec', icon: '⇄', title: '编解码 / JWT', desc: 'Base64 · Unicode · JWT' },
  { key: 'url', icon: '🔗', title: 'URL / 参数', desc: '编解码 · Query 拆解' },
  { key: 'regex', icon: '.*', title: '正则测试', desc: '业务常用 · 逐行/捕获组' },
  { key: 'list', icon: '#', title: '列表 / 哈希', desc: 'SQL IN · MD5 · 随机MD5' },
  { key: 'theme', icon: '✦', title: '主题工坊', desc: '风格 · 毛玻璃 · 实时预览' },
  { key: 'perf', icon: '⚡', title: '性能诊断', desc: '慢接口 · FPS · 诊断包' }
] as const

const activeTool = ref<(typeof TOOL_ITEMS)[number]['key']>('json')

// 1. JSON live workbench
const jsonInput = ref('')
const jsonCompareInput = ref('')
const jsonError = ref('')
const jsonDiffMode = ref(false)
const jsonDiffRan = ref(false)
const jsonDiffList = ref<JsonDiffEntry[]>([])
const jsonTreeFilter = ref('')
const selectedJsonPath = ref('$')
const collapsedPaths = ref<Set<string>>(new Set())

const liveJsonState = computed(() => {
  const raw = jsonInput.value.trim()
  if (!raw) return { valid: false, value: null as unknown, error: '' }
  try {
    return { valid: true, value: JSON.parse(raw) as unknown, error: '' }
  } catch (error) {
    return { valid: false, value: null as unknown, error: error instanceof Error ? error.message : String(error) }
  }
})

const allJsonTreeNodes = computed(() => (
  liveJsonState.value.valid ? flattenJsonTree(liveJsonState.value.value) : []
))

const visibleJsonTreeNodes = computed(() => {
  const filter = jsonTreeFilter.value.trim().toLowerCase()
  if (filter) {
    return allJsonTreeNodes.value.filter((n) => (
      n.label.toLowerCase().includes(filter) || n.preview.toLowerCase().includes(filter)
    ))
  }
  const hidden = new Set<string>()
  return allJsonTreeNodes.value.filter((node) => {
    if (node.parentPath && (collapsedPaths.value.has(node.parentPath) || hidden.has(node.parentPath))) {
      hidden.add(node.path)
      return false
    }
    return true
  })
})

function toggleTreeNode(path: string) {
  const next = new Set(collapsedPaths.value)
  if (next.has(path)) next.delete(path)
  else next.add(path)
  collapsedPaths.value = next
}

function setAllTreeCollapsed(collapsed: boolean) {
  if (!collapsed) {
    collapsedPaths.value = new Set()
    return
  }
  collapsedPaths.value = new Set(allJsonTreeNodes.value.filter((n) => n.expandable && n.depth > 0).map((n) => n.path))
}

function runJsonFormat(indent: number) {
  jsonError.value = ''
  try {
    jsonInput.value = formatJson(jsonInput.value, indent)
  } catch (error) {
    jsonError.value = `JSON 解析失败: ${error instanceof Error ? error.message : String(error)}`
  }
}

function runJsonSort() {
  jsonError.value = ''
  try {
    jsonInput.value = JSON.stringify(sortJsonKeys(JSON.parse(jsonInput.value.trim())), null, 2)
  } catch (error) {
    jsonError.value = `JSON 排序失败: ${error instanceof Error ? error.message : String(error)}`
  }
}

function runJsonMinify() {
  jsonError.value = ''
  try {
    jsonInput.value = minifyJson(jsonInput.value)
  } catch (error) {
    jsonError.value = `JSON 解析失败: ${error instanceof Error ? error.message : String(error)}`
  }
}

function runJsonUnescape() {
  jsonError.value = ''
  try {
    jsonInput.value = unescapeJsonString(jsonInput.value, 2)
  } catch (error) {
    jsonError.value = `去转义失败: ${error instanceof Error ? error.message : String(error)}`
  }
}

function runJsonDiff() {
  jsonError.value = ''
  jsonDiffRan.value = false
  try {
    const left = JSON.parse(jsonInput.value.trim() || '{}')
    const right = JSON.parse(jsonCompareInput.value.trim() || '{}')
    jsonDiffList.value = diffJsonValues(left, right)
    jsonDiffRan.value = true
  } catch (error) {
    jsonError.value = `对比失败（请确认两侧均为合法 JSON）: ${error instanceof Error ? error.message : String(error)}`
  }
}

// 2. Timestamp
const nowMs = ref(Date.now())
const nowSec = computed(() => Math.floor(nowMs.value / 1000))
const clockPaused = ref(false)
const tzOffset = ref(8)
const nowFormatted = computed(() => formatTimestampInOffset(nowMs.value, tzOffset.value))
const tzOptions = Array.from({ length: 27 }, (_, idx) => {
  const offset = idx - 12
  return { value: offset, label: offset >= 0 ? `UTC+${offset}` : `UTC${offset}` }
})
const tsInput = ref(String(Math.floor(Date.now() / 1000)))
const dateInput = ref(formatTimestampInOffset(Date.now(), 8))
const tsError = ref('')
const tsBatchInput = ref('')
const tsBatchResults = computed(() => batchConvertTimestamps(tsBatchInput.value, tzOffset.value))

let clockTimer: number | null = null
function startClockTimer() {
  if (clockTimer !== null) return
  clockTimer = window.setInterval(() => {
    if (!clockPaused.value && !document.hidden) nowMs.value = Date.now()
  }, 1000)
}
function stopClockTimer() {
  if (clockTimer !== null) {
    window.clearInterval(clockTimer)
    clockTimer = null
  }
}
onMounted(() => {
  startClockTimer()
})
onActivated(() => {
  if (!clockPaused.value) nowMs.value = Date.now()
  startClockTimer()
})
onDeactivated(() => {
  stopClockTimer()
})
onBeforeUnmount(() => {
  stopClockTimer()
})

function runTsToDate() {
  tsError.value = ''
  try {
    const raw = tsInput.value.trim()
    dateInput.value = formatTimestampInOffset(raw, tzOffset.value, Math.abs(Number(raw)) >= 1e11)
  } catch (error) {
    tsError.value = error instanceof Error ? error.message : String(error)
  }
}

function runDateToTs() {
  tsError.value = ''
  try {
    tsInput.value = String(parseDateTimeInOffset(dateInput.value, tzOffset.value).seconds)
  } catch (error) {
    tsError.value = error instanceof Error ? error.message : String(error)
  }
}

function copyBatchTimestamps() {
  copyText(tsBatchResults.value.map((r) => r.error ? `${r.input}\tERROR: ${r.error}` : `${r.input}\t${r.output}`).join('\n'))
}

// 2.5 Crontab Guru
const cronExpression = ref('*/5 * * * *')
const cronTzOffset = ref(8)
const cronActiveFieldIndex = ref(-1)
const cronInputRef = ref<HTMLInputElement | null>(null)
const cronParsed = computed(() => parseCrontab(cronExpression.value, {
  nowMs: nowMs.value,
  count: 10,
  offsetMinutes: cronTzOffset.value * 60
}))

function syncCronActiveField() {
  const input = cronInputRef.value
  if (!input) return
  const pos = input.selectionStart ?? 0
  const before = cronExpression.value.slice(0, pos)
  const trimmed = before.trimStart()
  if (!trimmed) {
    cronActiveFieldIndex.value = 0
    return
  }
  const parts = trimmed.split(/\s+/)
  const idx = /\s$/.test(before) ? parts.length : parts.length - 1
  cronActiveFieldIndex.value = Math.max(0, Math.min(4, idx))
}

function focusCronField(index: number) {
  cronActiveFieldIndex.value = index
  const input = cronInputRef.value
  if (!input) return
  const expr = cronExpression.value
  const matches = Array.from(expr.matchAll(/\S+/g))
  const m = matches[index]
  input.focus()
  if (m && m.index !== undefined) {
    input.setSelectionRange(m.index, m.index + m[0].length)
  }
}

function applyCronPreset(expr: string) {
  cronExpression.value = expr
  cronActiveFieldIndex.value = -1
}

function copyCronNextRuns() {
  copyText(cronParsed.value.nextRuns.map((r, i) => `${i + 1}. ${r.formatted} (${r.weekday})`).join('\n'))
}

// 3. Codec / JWT
const codecKind = ref<'base64' | 'unicode' | 'html' | 'jwt'>('base64')
const codecInput = ref('')
const codecOutput = ref('')
const codecError = ref('')
const base64UrlSafe = ref(false)
const jwtDecoded = ref<DecodedJwtResult | null>(null)

function runCodec(direction: 'encode' | 'decode') {
  codecError.value = ''
  jwtDecoded.value = null
  try {
    if (codecKind.value === 'base64') {
      codecOutput.value = direction === 'encode'
        ? encodeBase64Utf8(codecInput.value, base64UrlSafe.value)
        : decodeBase64Utf8(codecInput.value, base64UrlSafe.value)
    } else if (codecKind.value === 'unicode') {
      codecOutput.value = direction === 'encode' ? encodeUnicode(codecInput.value) : decodeUnicode(codecInput.value)
    } else if (codecKind.value === 'html') {
      codecOutput.value = direction === 'encode' ? encodeHtmlEntities(codecInput.value) : decodeHtmlEntities(codecInput.value)
    } else {
      const decoded = decodeJwtOffline(codecInput.value, tzOffset.value)
      jwtDecoded.value = decoded
      codecOutput.value = JSON.stringify({ header: decoded.header, payload: decoded.payload }, null, 2)
    }
  } catch (error) {
    codecError.value = error instanceof Error ? error.message : String(error)
  }
}

// 4. URL
const urlInput = ref('')
const urlOutput = ref('')
const urlError = ref('')
const urlBase = ref('')
const urlHash = ref('')
const urlParams = ref<Array<{ key: string; value: string }>>([])

function runUrlDecode(mode: 'component' | 'uri') {
  urlError.value = ''
  try { urlOutput.value = decodeUrlText(urlInput.value, mode) } catch (e) { urlError.value = String(e) }
}
function runUrlEncode(mode: 'component' | 'uri') {
  urlError.value = ''
  try { urlOutput.value = encodeUrlText(urlInput.value, mode) } catch (e) { urlError.value = String(e) }
}
function runUrlParse() {
  urlError.value = ''
  const parsed = parseUrlQuery(urlInput.value)
  urlBase.value = parsed.baseUrl
  urlHash.value = parsed.hash
  urlParams.value = parsed.params
  if (!parsed.params.length) urlError.value = '未解析到 Query 参数'
}
function runUrlRebuild() {
  urlOutput.value = buildUrlQuery(urlBase.value, urlParams.value, urlHash.value)
}

// 5. Regex (FeHelper live extract + app-service business regex library & line validator)
const regexPresets = DEV_TOOLBOX_REGEX_PRESETS
const bizRegexPresets = regexPresets.filter((item) => item.biz)
const commonRegexPresets = regexPresets.filter((item) => !item.biz)
const regexPattern = ref(regexPresets[0].pattern)
const regexFlags = ref(regexPresets[0].flags)
const regexText = ref(regexPresets[0].sample)
const regexMode = ref<'extract' | 'line'>(regexPresets[0].mode)
const lastPresetSample = ref(regexPresets[0].sample)

const activeRegexPreset = computed(() => regexPresets.find((item) => item.pattern === regexPattern.value) || null)

function applyRegexPreset(preset: RegexPresetItem) {
  regexPattern.value = preset.pattern
  regexFlags.value = preset.flags
  regexMode.value = preset.mode
  if (!regexText.value.trim() || regexText.value === lastPresetSample.value) {
    regexText.value = preset.sample
    lastPresetSample.value = preset.sample
  }
}

const regexResult = computed(() => {
  if (!regexPattern.value || !regexText.value) return { items: [], error: '' }
  try {
    return { items: runRegexTest(regexPattern.value, regexFlags.value, regexText.value), error: '' }
  } catch (error) {
    return { items: [], error: `正则语法错误: ${error instanceof Error ? error.message : String(error)}` }
  }
})

const regexLineResult = computed(() => {
  if (!regexPattern.value || !regexText.value) {
    return { lines: [] as Array<{ text: string; matched: boolean }>, matchedCount: 0, error: '' }
  }
  try {
    const cleanFlags = regexFlags.value.replace(/g/g, '')
    const re = new RegExp(regexPattern.value, cleanFlags)
    const lines = regexText.value
      .split(/\r?\n/)
      .filter((line) => line !== '')
      .map((text) => {
        re.lastIndex = 0
        return { text, matched: re.test(text) }
      })
    const matchedCount = lines.filter((line) => line.matched).length
    return { lines, matchedCount, error: '' }
  } catch (error) {
    return {
      lines: [] as Array<{ text: string; matched: boolean }>,
      matchedCount: 0,
      error: `正则语法错误: ${error instanceof Error ? error.message : String(error)}`
    }
  }
})

// 6. List & Live Hash + Random MD5 Generator
const listInput = ref('')
const listDedupe = ref(true)
const listSort = ref(false)
const listSqlIn = ref(false)
const listQuote = ref<'none' | 'single' | 'double'>('single')
const listResult = computed(() => transformTextList(listInput.value, {
  dedupe: listDedupe.value,
  sort: listSort.value,
  quote: listQuote.value,
  wrapSqlIn: listSqlIn.value
}))
const hashInput = ref('')
const hashUppercase = ref(false)
const liveMd5 = computed(() => hashInput.value ? md5Hex(hashInput.value) : '')
const liveSha256 = computed(() => hashInput.value ? sha256HexSync(hashInput.value) : '')
const formattedMd5 = computed(() => (hashUppercase.value ? liveMd5.value.toUpperCase() : liveMd5.value))
const formattedMd516 = computed(() => (formattedMd5.value ? formattedMd5.value.slice(8, 24) : ''))
const formattedSha256 = computed(() => (hashUppercase.value ? liveSha256.value.toUpperCase() : liveSha256.value))

const randomMd5List = ref<string[]>([])
const formattedRandomMd5s = computed(() => randomMd5List.value.map((hex) => (hashUppercase.value ? hex.toUpperCase() : hex)))

function generateRandomMd5(count: number) {
  const out: string[] = []
  for (let i = 0; i < count; i += 1) {
    const bytes = new Uint8Array(24)
    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
      crypto.getRandomValues(bytes)
    } else {
      for (let j = 0; j < bytes.length; j += 1) {
        bytes[j] = Math.floor(Math.random() * 256)
      }
    }
    const seed = `${Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')}-${Date.now()}-${Math.random()}-${i}`
    out.push(md5Hex(seed))
  }
  randomMd5List.value = out
}
generateRandomMd5(1)

// 7. Server Account & Order Sharding Workbench
const shardScene = ref<'hw_user' | 'hw_third' | 'batch'>('hw_user')
const shardHwUserId = ref('')
const shardHwUappId = ref('')
const shardHwOrderSn = ref('')
const shardHwPayType = ref('')
const shardHwPaySn = ref('')

const hwPlatformUid = computed(() => formatHwPlatformUid(shardHwUserId.value, shardHwUappId.value))
const hwUserShardResults = computed<ShardTableResult[]>(() => {
  const results: ShardTableResult[] = []
  const uid = shardHwUserId.value.trim()
  const uapp = shardHwUappId.value.trim()
  if (uid && uapp) {
    results.push(resolveHwUserShard(uid, uapp))
  }
  if (uid) {
    results.push(resolveHwOrderByUidShard(uid))
  }
  const orderSn = shardHwOrderSn.value.trim()
  if (orderSn) {
    const snRes = resolveHwOrderByOrderSnShard(orderSn)
    if (snRes) {
      results.push(snRes)
    }
  }
  const payType = shardHwPayType.value.trim()
  const paySn = shardHwPaySn.value.trim()
  if (payType && paySn) {
    results.push(resolveHwPay2OrderShard(payType, paySn))
  }
  return results
})

function fillHwUserShardSample() {
  shardHwUserId.value = 'u:jp:jp:4694-000170'
  shardHwUappId.value = 'h1000203'
  shardHwOrderSn.value = 'jp2026120210002307'
  shardHwPayType.value = 'gp'
  shardHwPaySn.value = 'GPA.3312-4456-7789-00123'
}

const shardThirdUappId = ref('')
const shardThirdType = ref('email_reg')
const shardThirdId = ref('')
const shardEmailAutoLower = ref(true)
const shardThirdTokenAppId = ref('')

const activeThirdTypeMeta = computed(() => HW_THIRD_LOGIN_TYPES.find((item) => item.value === shardThirdType.value) || null)
const hwThirdShardResult = computed<ShardTableResult | null>(() => {
  if (!shardThirdUappId.value.trim() || !shardThirdType.value.trim() || !shardThirdId.value.trim()) {
    return null
  }
  return resolveHwUserThirdShard(shardThirdUappId.value, shardThirdType.value, shardThirdId.value, {
    normalizeEmail: shardEmailAutoLower.value
  })
})

function appendTokenAppId() {
  const did = shardThirdId.value.trim()
  const appId = shardThirdTokenAppId.value.trim()
  if (!did || !appId) return
  shardThirdId.value = did.includes('^') ? did : `${did}^${appId}`
}

function fillHwThirdShardSample() {
  shardThirdUappId.value = 'h1000203'
  shardThirdType.value = 'email_reg'
  shardThirdId.value = 'Player.01@Gmail.com'
}

const shardBatchRule = ref<'hw_user' | 'hw_third' | 'hw_order_uid' | 'hw_pay2order' | 'custom'>('hw_user')
const shardBatchDefaultUapp = ref('h1000203')
const shardBatchDefaultType = ref('email_reg')
const shardBatchDefaultPayType = ref('gp')
const shardCustomPrefix = ref('hwflow_user')
const shardCustomCount = ref(64)
const shardCustomPad = ref(2)
const shardBatchInput = ref('')

const shardBatchPlaceholder = computed(() => {
  if (shardBatchRule.value === 'hw_user') {
    return '每行一条：user_id 或 user_id,uapp_id（缺省 uapp_id 时使用上方默认值）\n例如：\nu:jp:jp:4694-000170\nu:sg:kr:0001-123456,h1000242'
  }
  if (shardBatchRule.value === 'hw_third') {
    return '每行一条：third_id 或 uapp_id,type,third_id（缺省时使用上方默认 uapp_id/type）\n例如：\nplayer01@gmail.com\nh1000203,gg,1145141919810'
  }
  if (shardBatchRule.value === 'hw_order_uid') {
    return '每行一个 user_id，批量计算对应 hwflow_order00~15 分表'
  }
  if (shardBatchRule.value === 'hw_pay2order') {
    return '每行一条：pay_sn 或 pay_type,pay_sn（缺省 pay_type 时使用上方默认值）\n例如：\nGPA.3312-4456-7789-00123\napple,2000000812345678'
  }
  return '每行一个原始字符串，按自定义 CRC32 % 表数 计算分表名'
})

interface ShardBatchRow {
  raw: string
  keyCol: string
  keyVal: string
  table: string
  crc32: number | null
}

const shardBatchRows = computed<ShardBatchRow[]>(() => {
  const lines = shardBatchInput.value
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean)
  const out: ShardBatchRow[] = []
  for (const raw of lines) {
    const parts = raw.split(/[\t,]+/).map((p) => p.trim()).filter(Boolean)
    if (shardBatchRule.value === 'hw_user') {
      const uid = parts[0] || ''
      const uapp = parts[1] || shardBatchDefaultUapp.value.trim()
      if (!uid || !uapp) continue
      const res = resolveHwUserShard(uid, uapp)
      out.push({ raw: `${uid} (${uapp})`, keyCol: 'user_id', keyVal: uid, table: res.table, crc32: res.crc32 })
    } else if (shardBatchRule.value === 'hw_third') {
      const uapp = parts.length >= 3 ? parts[0] : shardBatchDefaultUapp.value.trim()
      const type = parts.length >= 3 ? parts[1] : shardBatchDefaultType.value.trim()
      const tid = parts.length >= 3 ? parts[2] : (parts.length === 2 ? parts[1] : parts[0])
      if (!uapp || !type || !tid) continue
      const res = resolveHwUserThirdShard(uapp, type, tid, { normalizeEmail: true })
      const normalizedTid = type === 'email_reg' ? tid.toLowerCase() : tid
      out.push({ raw: `${uapp} | ${type} | ${normalizedTid}`, keyCol: 'third_id', keyVal: normalizedTid, table: res.table, crc32: res.crc32 })
    } else if (shardBatchRule.value === 'hw_order_uid') {
      const res = resolveHwOrderByUidShard(raw)
      out.push({ raw, keyCol: 'user_id', keyVal: raw, table: res.table, crc32: res.crc32 })
    } else if (shardBatchRule.value === 'hw_pay2order') {
      const payType = parts.length >= 2 ? parts[0] : shardBatchDefaultPayType.value.trim()
      const paySn = parts.length >= 2 ? parts[1] : parts[0]
      if (!payType || !paySn) continue
      const res = resolveHwPay2OrderShard(payType, paySn)
      out.push({ raw: `${payType} | ${paySn}`, keyCol: 'pay_sn', keyVal: paySn, table: res.table, crc32: res.crc32 })
    } else {
      const res = resolveCustomCrc32Shard(shardCustomPrefix.value, raw, shardCustomCount.value, shardCustomPad.value)
      out.push({ raw, keyCol: 'id', keyVal: raw, table: res.table, crc32: res.crc32 })
    }
  }
  return out
})

const shardBatchGroupedCount = computed(() => new Set(shardBatchRows.value.map((r) => r.table)).size)

const shardBatchGroupedSql = computed(() => {
  const groups = new Map<string, { keyCol: string; values: Set<string> }>()
  for (const row of shardBatchRows.value) {
    let g = groups.get(row.table)
    if (!g) {
      g = { keyCol: row.keyCol, values: new Set<string>() }
      groups.set(row.table, g)
    }
    g.values.add(row.keyVal)
  }
  const statements: string[] = []
  Array.from(groups.entries())
    .sort(([a], [b]) => a.localeCompare(b))
    .forEach(([table, { keyCol, values }]) => {
      const inList = Array.from(values)
        .map((v) => `'${v.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`)
        .join(', ')
      statements.push(`SELECT * FROM ${table} WHERE ${keyCol} IN (${inList});`)
    })
  return statements.join('\n')
})

async function copyText(text: string) {
  if (!text) return
  const ok = await copyTextOffline(text)
  if (ok) flowDeskToast.success('已复制到剪贴板')
  else flowDeskToast.warning('剪贴板不可用，请手动复制')
}
</script>

<style scoped src="./DeckCoreDevToolbox.css"></style>
