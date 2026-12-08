import { formatMetricValue, type ChartModel } from './reportChartModel'

export function svgDataUrlToPngBlob(svgDataUrl: string, scale = 2, backgroundColor = '#ffffff'): Promise<Blob> {
  return new Promise((resolve, reject) => {
    const img = new Image()
    img.onload = () => {
      const w = Math.max(1, Math.round((img.width || 960) * scale))
      const h = Math.max(1, Math.round((img.height || 360) * scale))
      const canvas = document.createElement('canvas')
      canvas.width = w
      canvas.height = h
      const ctx = canvas.getContext('2d')
      if (!ctx) {
        reject(new Error('Canvas context unavailable'))
        return
      }
      ctx.fillStyle = backgroundColor || '#ffffff'
      ctx.fillRect(0, 0, w, h)
      ctx.drawImage(img, 0, 0, w, h)
      canvas.toBlob((blob) => {
        if (blob) resolve(blob)
        else reject(new Error('PNG export failed'))
      }, 'image/png')
    }
    img.onerror = () => reject(new Error('SVG image decode failed'))
    img.src = svgDataUrl
  })
}

export function buildChartCsv(dimensionTitle: string, model: ChartModel): string {
  const lines = [
    [dimensionTitle || '维度', ...model.series.map((series) => series.name)],
    ...model.categories.map((category, index) => [
      category,
      ...model.series.map((series) => formatMetricValue(series.data[index], series.unit))
    ])
  ]
  return `\uFEFF${lines.map((line) => line.map(csvCell).join(',')).join('\r\n')}`
}

export function csvCell(value: unknown): string {
  const text = safeSpreadsheetText(value)
  return `"${text.replace(/"/g, '""')}"`
}

export function safeSpreadsheetText(value: unknown): string {
  const text = String(value ?? '')
  const formulaProbe = text.replace(/^[\x00-\x20\x7F]+/, '')
  const unsafePrefix = /^[=+@]/.test(formulaProbe)
    || (formulaProbe.startsWith('-') && !/^-\d+(?:\.\d+)?%?$/.test(formulaProbe))
  return unsafePrefix ? `'${text}` : text
}
