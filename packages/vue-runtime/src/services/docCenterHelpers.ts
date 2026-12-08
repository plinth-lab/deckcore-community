export interface DocSummary {
  id: number
  space_type: 'shared' | 'personal'
  space_key: string
  parent_id: number
  sort_order: number
  title: string
  revision: number
  owner: string
  share_mode: 'private' | 'org_view' | 'org_edit'
  created_by: string
  updated_by: string
  updated_at: string
  can_edit: boolean
  can_manage: boolean
}

export interface Collaborator {
  username: string
  role: 'viewer' | 'editor'
}

export interface DocDetail extends DocSummary {
  content_html: string
  share_token: string
  collaborators?: Collaborator[]
}

export interface DocRevision {
  id: number
  doc_id: number
  revision: number
  title: string
  content_html: string
  updated_by: string
  created_at: string
}

export interface AccessRequest {
  id: number
  doc_id: number
  doc_title: string
  requester: string
  reason: string
  status: string
  created_at: string
}

export function htmlToMarkdown(title: string, html: string): string {
  const parser = new DOMParser()
  const doc = parser.parseFromString(html || '', 'text/html')

  function walk(node: Node): string {
    if (node.nodeType === Node.TEXT_NODE) {
      return node.textContent || ''
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
      return ''
    }
    const el = node as HTMLElement
    const tag = el.tagName.toLowerCase()
    const inner = Array.from(el.childNodes).map(walk).join('')

    if (tag === 'h1') return `# ${inner.trim()}\n\n`
    if (tag === 'h2') return `## ${inner.trim()}\n\n`
    if (tag === 'h3') return `### ${inner.trim()}\n\n`
    if (tag === 'h4') return `#### ${inner.trim()}\n\n`
    if (tag === 'p') return inner.trim() ? `${inner.trim()}\n\n` : '\n'
    if (tag === 'br') return '\n'
    if (tag === 'strong' || tag === 'b') return `**${inner}**`
    if (tag === 'em' || tag === 'i') return `*${inner}*`
    if (tag === 's' || tag === 'del') return `~~${inner}~~`
    if (tag === 'code') return el.parentElement?.tagName.toLowerCase() === 'pre' ? inner : `\`${inner}\``
    if (tag === 'pre') return `\`\`\`\n${el.textContent || ''}\n\`\`\`\n\n`
    if (tag === 'blockquote') {
      return inner.trim().split('\n').map((line) => `> ${line}`).join('\n') + '\n\n'
    }
    if (tag === 'hr') return `---\n\n`
    if (tag === 'a') {
      const href = el.getAttribute('href') || ''
      return href ? `[${inner || href}](${href})` : inner
    }
    if (tag === 'img') {
      const src = el.getAttribute('src') || ''
      const alt = el.getAttribute('alt') || 'image'
      return src ? `![${alt}](${src})\n\n` : ''
    }
    if (tag === 'ul') {
      const items = Array.from(el.children).map((li) => `- ${walk(li).trim()}`).join('\n')
      return `${items}\n\n`
    }
    if (tag === 'ol') {
      const start = Number(el.getAttribute('start') || 1)
      const items = Array.from(el.children)
        .map((li, idx) => `${start + idx}. ${walk(li).trim()}`)
        .join('\n')
      return `${items}\n\n`
    }
    if (tag === 'li') return inner
    if (tag === 'table') {
      const rows = Array.from(el.querySelectorAll('tr')).map((tr) =>
        Array.from(tr.children).map((cell) => walk(cell).trim().replace(/\n+/g, ' '))
      )
      if (!rows.length) return ''
      const header = `| ${rows[0].join(' | ')} |`
      const sep = `| ${rows[0].map(() => '---').join(' | ')} |`
      const body = rows.slice(1).map((r) => `| ${r.join(' | ')} |`).join('\n')
      return [header, sep, body].filter(Boolean).join('\n') + '\n\n'
    }
    return inner
  }

  const bodyMd = Array.from(doc.body.childNodes).map(walk).join('').replace(/\n{3,}/g, '\n\n').trim()
  return `# ${title || '无标题文档'}\n\n${bodyMd}\n`
}

export function buildStandaloneDocHtml(title: string, cleanHtml: string): string {
  const safeTitle = title.replace(/</g, '&lt;')
  return `<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8" />
<title>${safeTitle}</title>
<style>
  body { max-width: 860px; margin: 36px auto; padding: 0 24px; font-family: -apple-system, BlinkMacSystemFont, "PingFang SC", "Helvetica Neue", sans-serif; color: #1f2329; line-height: 1.75; }
  h1.doc-title { font-size: 28px; margin: 0 0 20px; padding-bottom: 12px; border-bottom: 1px solid #e5e7eb; }
  ol { padding-left: 26px; }
  ol > li:has(> h1) { font-size: 22px; font-weight: 700; line-height: 1.4; }
  ol > li:has(> h2) { font-size: 18px; font-weight: 700; line-height: 1.45; }
  ol > li:has(> h3) { font-size: 15px; font-weight: 700; line-height: 1.5; }
  ol > li > h1, ol > li > h2, ol > li > h3 { margin: 8px 0 6px; font-size: inherit; font-weight: inherit; line-height: inherit; }
  pre { background: #f6f8fa; padding: 12px 14px; border-radius: 6px; overflow-x: auto; }
  code { background: #f3f4f6; padding: 2px 5px; border-radius: 4px; }
  blockquote { border-left: 3px solid #3370ff; margin: 12px 0; padding: 4px 12px; color: #4b5563; }
  table { border-collapse: collapse; width: 100%; margin: 12px 0; }
  th, td { border: 1px solid #d1d5db; padding: 6px 10px; text-align: left; }
  img { max-width: 100%; }
</style>
</head>
<body>
  <h1 class="doc-title">${safeTitle}</h1>
  ${cleanHtml}
</body>
</html>`
}

export function downloadTextBlob(content: string, filename: string, mime: string): void {
  const blob = new Blob([content], { type: mime })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}
