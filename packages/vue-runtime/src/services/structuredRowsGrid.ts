/** Excel-compatible TSV clipboard codec. Values stay text, including long IDs and leading zeroes. */
export function parseGridClipboard(text: string): string[][] {
  const rows: string[][] = []
  let row: string[] = []
  let cell = ''
  let quoted = false
  for (let i = 0; i < text.length; i += 1) {
    const char = text[i]
    if (char === '"' && (quoted || cell === '')) {
      if (quoted && text[i + 1] === '"') { cell += '"'; i += 1 }
      else quoted = !quoted
    } else if (!quoted && char === '\t') {
      row.push(cell); cell = ''
    } else if (!quoted && (char === '\n' || char === '\r')) {
      if (char === '\r' && text[i + 1] === '\n') i += 1
      row.push(cell); rows.push(row); row = []; cell = ''
    } else cell += char
  }
  if (cell !== '' || row.length || !rows.length) { row.push(cell); rows.push(row) }
  return rows
}

/** Quote tabs, line breaks and quotes so a copied multiline cell remains one Excel cell. */
export function encodeGridClipboard(rows: string[][]): string {
  return rows.map(row => row.map(cell => /["\t\r\n]/.test(cell)
    ? `"${cell.replace(/"/g, '""')}"` : cell).join('\t')).join('\r\n')
}
