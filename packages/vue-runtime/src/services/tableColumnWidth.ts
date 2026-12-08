/** Compact spacing shared by action-cell CSS and intrinsic width calculation. */
export const ROW_ACTION_GAP = 4

interface FillableColumnWidth {
  key: string
  width: number
  flexible?: boolean
}

/**
 * 保留每列已经解析出的固有宽度。
 *
 * 每列保留内容测量得到的自然宽度，不为了填满视口强行拉伸普通列。
 * 用户拖拽后的宽度已在 intrinsic 阶段优先处理；这里继续保留旧调用签名，
 * 供虚拟表和非虚拟表共用。
 */
export function fillAvailableColumnWidth(columns: FillableColumnWidth[], _availableWidth: number) {
  const result: Record<string, number> = {}
  columns.forEach((column) => {
    result[column.key] = Math.max(0, Math.round(column.width))
  })
  return result
}

let canvasMeasureCtx: CanvasRenderingContext2D | null | undefined
const canvasWidthCache = new Map<string, number>()

function measureCanvasTextWidth(text: string, font: string): number | null {
  if (canvasMeasureCtx === undefined) {
    canvasMeasureCtx = typeof document !== 'undefined' && typeof CanvasRenderingContext2D !== 'undefined'
      ? document.createElement('canvas').getContext('2d')
      : null
  }
  if (!canvasMeasureCtx) {
    return null
  }
  const cacheKey = `${font}\u0000${text}`
  const cached = canvasWidthCache.get(cacheKey)
  if (cached !== undefined) {
    return cached
  }
  if (canvasMeasureCtx.font !== font) {
    canvasMeasureCtx.font = font
  }
  const width = Math.ceil(canvasMeasureCtx.measureText(text).width)
  if (canvasWidthCache.size >= 6000) {
    canvasWidthCache.clear()
  }
  canvasWidthCache.set(cacheKey, width)
  return width
}

/**
 * 获取文本的“自然宽度”。
 *
 * 优先通过 Canvas 2D 离屏测量（带字体+文本缓存），彻底避免逐单元格
 * cloneNode/appendChild/remove 引发的数千次强制同步回流（Layout Thrashing）；
 * 仅在无 Canvas 的测试环境或含复杂内嵌子节点时回退到 scrollWidth。
 */
function naturalTextWidth(element: HTMLElement, fallbackWidth: number, inheritedFont?: string) {
  const text = element.textContent?.trim() || ''
  if (!text) {
    return Math.max(fallbackWidth, element.scrollWidth, Math.ceil(element.getBoundingClientRect().width))
  }
  const font = inheritedFont || window.getComputedStyle(element).font || '13px sans-serif'
  const measured = measureCanvasTextWidth(text, font)
  if (measured !== null) {
    return Math.max(measured, element.scrollWidth, fallbackWidth)
  }
  return Math.max(element.scrollWidth, fallbackWidth)
}

/** Measure rendered header/cell content for one-time intrinsic column sizing. */
export function renderedColumnContentWidth(element: HTMLElement, inheritedFont?: string) {
  if (element.classList.contains('fd-table-header-cell')) {
    const title = element.querySelector<HTMLElement>('.fd-table-header-cell__title')
    // 表头通常是加粗字体，不能复用表体普通字重 inheritedFont，否则会低估宽度导致表头省略号。
    const titleWidth = title ? naturalTextWidth(title, title.scrollWidth) : 0
    let accessoryCount = 0
    const accessoryWidth = Array.from(element.children).reduce((width, child) => {
      const childElement = child as HTMLElement
      if (childElement === title || childElement.classList.contains('fd-column-resize-handle')) {
        return width
      }
      accessoryCount += 1
      return width + Math.ceil(childElement.getBoundingClientRect().width)
    }, 0)
    // Flex gaps belong to content width; the resize handle is absolutely positioned.
    const gap = Number.parseFloat(window.getComputedStyle(element).columnGap) || 0
    const gapCount = Math.max(0, accessoryCount + (title ? 1 : 0) - 1)
    return titleWidth + accessoryWidth + gapCount * gap
  }

  if (element.classList.contains('fd-cell')) {
    // Inline edit cells contain an action button but their dominant width is the
    // text. Treat the button as an accessory instead of measuring only buttons.
    if (element.classList.contains('fd-cell--actions')) {
      const actionButtons = Array.from(element.querySelectorAll<HTMLElement>('button, [role="button"]'))
      if (actionButtons.length) {
        return actionButtons.reduce((width, button, index) => {
          return width + Math.ceil(button.getBoundingClientRect().width || button.scrollWidth) + (index > 0 ? ROW_ACTION_GAP : 0)
        }, 0)
      }

      const directChildren = Array.from(element.children) as HTMLElement[]
      if (directChildren.length) {
        return directChildren.reduce((width, child, index) => {
          return width + Math.ceil(child.getBoundingClientRect().width || child.scrollWidth) + (index > 0 ? ROW_ACTION_GAP : 0)
        }, 0)
      }
      return 0
    }

    const inlineEdit = element.querySelector<HTMLElement>('.fd-inline-cell-edit')
    if (inlineEdit) {
      const text = inlineEdit.querySelector<HTMLElement>('.fd-inline-cell-edit__text')
      const trigger = inlineEdit.querySelector<HTMLElement>('.fd-inline-cell-edit__trigger')
      const textWidth = text ? naturalTextWidth(text, text.scrollWidth, inheritedFont) : 0
      const triggerWidth = trigger ? Math.ceil(trigger.getBoundingClientRect().width || trigger.scrollWidth || 22) + ROW_ACTION_GAP : 0
      return textWidth + triggerWidth
    }

    const metricValues = Array.from(element.querySelectorAll<HTMLElement>('.fd-metric-cell__value'))
    if (metricValues.length) {
      return metricValues.reduce((width, value) => {
        return Math.max(width, naturalTextWidth(value, value.scrollWidth, inheritedFont))
      }, 0)
    }

    const tagList = element.querySelector<HTMLElement>('.fd-tag-list')
    if (tagList) {
      const pills = Array.from(tagList.children) as HTMLElement[]
      if (pills.length) {
        const gap = Number.parseFloat(window.getComputedStyle(tagList).columnGap) || 6
        return pills.reduce((width, pill, index) => {
          const rendered = Math.ceil(pill.getBoundingClientRect().width || pill.scrollWidth)
          const tagContent = pill.querySelector<HTMLElement>('.el-tag__content')
          const pillWidth = tagContent
            ? Math.max(naturalTextWidth(tagContent, tagContent.scrollWidth, inheritedFont) + 18, rendered)
            : rendered
          return width + pillWidth + (index > 0 ? gap : 0)
        }, 0)
      }
    }

    const singleTag = element.querySelector<HTMLElement>('.el-tag, .fd-ui-tag')
    if (singleTag) {
      const tagContent = singleTag.querySelector<HTMLElement>('.el-tag__content') || singleTag
      const textWidth = naturalTextWidth(tagContent, tagContent.scrollWidth, inheritedFont)
      const rendered = Math.ceil(singleTag.getBoundingClientRect().width || singleTag.scrollWidth)
      // Reserve tag horizontal padding + border so truncated single-tag cells expand to full text.
      return Math.max(textWidth + 18, rendered)
    }

    const content = element.querySelector<HTMLElement>('.fd-cell-text, .fd-html-cell')
    if (content) {
      return naturalTextWidth(content, content.scrollWidth, inheritedFont)
    }
  }

  return element.scrollWidth
}

/** Measures action content and the shared table-cell padding. */
export function actionColumnWidth(actionLabels: string[], measureText: (value: string) => number) {
  const labels = actionLabels.filter((label) => String(label).length > 0)
  const contentWidth = labels.reduce((width, label) => {
    const dropdownAccessoryWidth = label === '更多' ? 18 : 0
    // Action buttons use their text width and zero horizontal padding. Keep a
    // small floor for short labels so the clickable target remains stable.
    const buttonWidth = Math.max(28, Math.ceil(measureText(label)))
    return width + buttonWidth + dropdownAccessoryWidth
  }, 0)
  const gaps = Math.max(0, labels.length - 1) * ROW_ACTION_GAP
  // Action cells use the same 5px horizontal padding as every other table
  // cell. Reserve that shared padding plus the two table border pixels.
  return Math.max(40, Math.ceil(contentWidth + gaps + 12))
}
