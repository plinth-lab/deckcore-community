export interface FlatJsonTreeNode {
  path: string
  parentPath: string
  depth: number
  label: string
  expandable: boolean
  valueKind: 'string' | 'number' | 'boolean' | 'null' | 'container'
  preview: string
  copyValue: string
}

export function flattenJsonTree(
  value: unknown,
  path = '$',
  parentPath = '',
  depth = 0,
  label = ''
): FlatJsonTreeNode[] {
  const isArr = Array.isArray(value)
  const isObj = value !== null && typeof value === 'object' && !isArr
  if (isArr || isObj) {
    const entries = isArr
      ? (value as unknown[]).map((v, i) => [String(i), v] as [string, unknown])
      : Object.entries(value as Record<string, unknown>)
    const node: FlatJsonTreeNode = {
      path,
      parentPath,
      depth,
      label,
      expandable: entries.length > 0,
      valueKind: 'container',
      preview: isArr ? `Array[${entries.length}]` : `Object{${entries.length}}`,
      copyValue: JSON.stringify(value, null, 2)
    }
    const result: FlatJsonTreeNode[] = [node]
    entries.forEach(([k, v]) => {
      const childPath = isArr ? `${path}[${k}]` : `${path}.${k}`
      result.push(...flattenJsonTree(v, childPath, path, depth + 1, k))
    })
    return result
  }
  const kind = value === null ? 'null' : typeof value === 'number' ? 'number' : typeof value === 'boolean' ? 'boolean' : 'string'
  return [{
    path,
    parentPath,
    depth,
    label,
    expandable: false,
    valueKind: kind,
    preview: kind === 'string' ? JSON.stringify(value) : String(value),
    copyValue: kind === 'string' ? String(value) : JSON.stringify(value)
  }]
}

export function formatShortJson(value: unknown): string {
  const text = JSON.stringify(value)
  return text.length > 80 ? `${text.slice(0, 77)}...` : text
}

export interface RegexPresetItem {
  label: string
  pattern: string
  flags: string
  desc: string
  sample: string
  mode: 'extract' | 'line'
  biz?: boolean
}

export const DEV_TOOLBOX_REGEX_PRESETS: RegexPresetItem[] = [
  {
    label: '业务邮箱',
    pattern: '^[A-Z0-9a-z._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,64}$',
    flags: '',
    desc: 'app-service 与 EmailRegService & App Kotlin 完全一致（总长 ≤ 50 字符）',
    sample: 'player.01@gmail.com\ninvalid-email@\nuser_test@sub.domain.co',
    mode: 'line',
    biz: true
  },
  {
    label: '业务密码',
    pattern: '^(?=.*[a-z])(?=.*[A-Z]).{5,18}$',
    flags: '',
    desc: 'app-service 与 LoginUtil::checkPassword & App Kotlin 一致（5~18 位，必含大小写字母）',
    sample: 'Abcd1234\nalllower123\nShort1A\nALLUPPER123',
    mode: 'line',
    biz: true
  },
  {
    label: '业务账号',
    pattern: '^[a-zA-Z0-9_.@#$!%*?&]{4,30}$',
    flags: '',
    desc: 'app-service 与 LoginUtil::checkAccount 一致（4~30 位字母/数字/允许符号）',
    sample: 'hero_player_01\nab\nplayer@2026',
    mode: 'line',
    biz: true
  },
  {
    label: '6位验证码',
    pattern: '^\\d{6}$',
    flags: '',
    desc: 'app-service 与 EmailRegService 验证码校验一致（6 位纯数字）',
    sample: '482910\n12345\n12345a',
    mode: 'line',
    biz: true
  },
  {
    label: 'App ID',
    pattern: '[a-z]\\d{7}',
    flags: 'g',
    desc: '提取 8 位应用编号（如 h1000291、f1200012）',
    sample: 'app=h1000291, mother=f1200012, invalid=12345',
    mode: 'extract'
  },
  {
    label: 'URL',
    pattern: 'https?://[^\\s"\'<>]+',
    flags: 'gi',
    desc: '提取 HTTP / HTTPS 链接',
    sample: '访问 https://admin.example.com/flowdesk 或 http://example.com/a?b=1',
    mode: 'extract'
  },
  {
    label: 'IPv4',
    pattern: '^(?:(?:25[0-5]|2[0-4]\\d|[01]?\\d\\d?)\\.){3}(?:25[0-5]|2[0-4]\\d|[01]?\\d\\d?)$',
    flags: '',
    desc: '标准 IPv4 地址校验',
    sample: '183.236.63.2\n999.1.1.1\n192.168.1.10',
    mode: 'line'
  },
  {
    label: '手机号',
    pattern: '^1[3-9]\\d{9}$',
    flags: '',
    desc: '中国大陆 11 位标准手机号码',
    sample: '13800138000\n12800138000',
    mode: 'line'
  },
  {
    label: '日期 YYYY-MM-DD',
    pattern: '^\\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\\d|3[01])$',
    flags: '',
    desc: '标准自然日格式',
    sample: '2026-12-02\n2026-13-40',
    mode: 'line'
  },
  {
    label: '包名',
    pattern: '[a-z][a-z0-9_]*(?:\\.[a-z0-9_]+){2,}',
    flags: 'g',
    desc: '提取 Android / iOS 应用包名',
    sample: 'pkg=com.example.app.demo, bad=foo.bar',
    mode: 'extract'
  }
]
