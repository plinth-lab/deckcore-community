/** Pure filter tree contracts, immutable normalization and local row evaluation. */

/** Supported comparisons shared by the editor and evaluator. */
export type FdFilterOperator =
  | 'eq' | 'neq' | 'contains' | 'not_contains' | 'starts_with'
  | 'gt' | 'gte' | 'lt' | 'lte' | 'in' | 'is_empty' | 'not_empty'

/** Editor controls supported by a field definition. */
export type FdFilterFieldType = 'text' | 'number' | 'select' | 'date'

/** A typed choice for a select field. */
export interface FdFilterFieldOption {
  label: string
  value: string | number
  disabled?: boolean
}

/** Public field metadata; keys address own properties of a row. */
export interface FdFilterFieldDef {
  key: string
  label: string
  type: FdFilterFieldType
  options?: readonly FdFilterFieldOption[]
}

/** One editable predicate. Incomplete predicates are ignored during evaluation. */
export interface FdFilterCondition {
  kind: 'rule'
  id: string
  field: string
  operator: FdFilterOperator
  value: unknown
}

/** An AND/OR branch containing rules or further branches. */
export interface FdFilterGroup {
  kind: 'group'
  id: string
  logic: 'and' | 'or'
  children: FdFilterNode[]
}

/** A recursive filter tree node. */
export type FdFilterNode = FdFilterCondition | FdFilterGroup

let sequence = 0

function nextId(): string {
  sequence += 1
  return `fd-filter-${Date.now().toString(36)}-${sequence}`
}

/** Create an independent editable rule, optionally initialized from field metadata. */
export function createFilterRule(
  field: string | FdFilterFieldDef = '',
  operator?: FdFilterOperator,
  value: unknown = ''
): FdFilterCondition {
  return {
    kind: 'rule',
    id: nextId(),
    field: typeof field === 'string' ? field : field.key,
    operator: operator ?? operatorsForFieldType(typeof field === 'string' ? 'text' : field.type)[0]!,
    value: Array.isArray(value) ? [...value] : value
  }
}

/** Create a group without retaining mutable references to its child tree. */
export function createFilterGroup(
  logic: 'and' | 'or' = 'and',
  children: FdFilterNode[] = []
): FdFilterGroup {
  return { kind: 'group', id: nextId(), logic, children: children.map(copyNode) }
}

/** Return a fresh list of comparisons appropriate for the chosen control type. */
export function operatorsForFieldType(type: FdFilterFieldType): FdFilterOperator[] {
  const base: FdFilterOperator[] = ['eq', 'neq']
  if (type === 'text') base.push('contains', 'not_contains', 'starts_with', 'in')
  if (type === 'select') base.push('in')
  if (type === 'number' || type === 'date') base.push('gt', 'gte', 'lt', 'lte', 'in')
  return [...base, 'is_empty', 'not_empty']
}

/** Empty/not-empty comparisons operate without an operand. */
export function operatorNeedsValue(operator: FdFilterOperator): boolean {
  return operator !== 'is_empty' && operator !== 'not_empty'
}

function isEmpty(value: unknown): boolean {
  return value === null || value === undefined || value === '' ||
    (Array.isArray(value) && value.length === 0)
}

function isActive(rule: FdFilterCondition): boolean {
  return rule.field.trim() !== '' && (!operatorNeedsValue(rule.operator) || !isEmpty(rule.value))
}

function copyNode(node: FdFilterNode): FdFilterNode {
  if (node.kind === 'group') {
    return { ...node, children: node.children.map(copyNode) }
  }
  return { ...node, value: Array.isArray(node.value) ? [...node.value] : node.value }
}

/** Copy a tree for submission, dropping unfinished rules and empty nested groups. */
export function normalizeFilterGroup(group: FdFilterGroup): FdFilterGroup {
  const children: FdFilterNode[] = []
  for (const child of group.children) {
    if (child.kind === 'group') {
      const normalized = normalizeFilterGroup(child)
      if (normalized.children.length > 0) children.push(normalized)
    } else if (isActive(child)) {
      children.push(copyNode(child))
    }
  }
  return { ...group, children }
}

/** Count usable predicates; zero and false are valid operands. */
export function countActiveFilterRules(group: FdFilterGroup): number {
  return group.children.reduce((total, child) => total + (
    child.kind === 'group' ? countActiveFilterRules(child) : Number(isActive(child))
  ), 0)
}

function comparable(value: unknown): number | string | null {
  if (typeof value === 'number') return Number.isFinite(value) ? value : null
  if (value instanceof Date) return Number.isFinite(value.getTime()) ? value.getTime() : null
  if (typeof value !== 'string' || value.trim() === '') return null
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : value
}

function evaluateRule(row: Record<string, unknown>, rule: FdFilterCondition): boolean {
  // Own-property lookup avoids matching inherited fields such as constructor/prototype.
  const actual = Object.prototype.hasOwnProperty.call(row, rule.field) ? row[rule.field] : undefined
  const expected = rule.value
  switch (rule.operator) {
    case 'eq': return actual === expected
    case 'neq': return actual !== expected
    case 'is_empty': return isEmpty(actual)
    case 'not_empty': return !isEmpty(actual)
    case 'contains':
      return Array.isArray(actual) ? actual.includes(expected) :
        typeof actual === 'string' && actual.includes(String(expected))
    case 'not_contains':
      return Array.isArray(actual) ? !actual.includes(expected) :
        typeof actual === 'string' && !actual.includes(String(expected))
    case 'starts_with': return typeof actual === 'string' && actual.startsWith(String(expected))
    case 'in': return Array.isArray(expected) && expected.includes(actual)
    default: {
      const left = comparable(actual)
      const right = comparable(expected)
      if (left === null || right === null || typeof left !== typeof right) return false
      if (rule.operator === 'gt') return left > right
      if (rule.operator === 'gte') return left >= right
      if (rule.operator === 'lt') return left < right
      if (rule.operator === 'lte') return left <= right
      return false
    }
  }
}

/** Evaluate a nested tree; unfinished rules and empty groups impose no restriction. */
export function evaluateFilterGroup(row: Record<string, unknown>, group: FdFilterGroup): boolean {
  const active = normalizeFilterGroup(group)
  if (active.children.length === 0) return true
  const matches = (node: FdFilterNode): boolean => node.kind === 'group'
    ? evaluateFilterGroup(row, node)
    : evaluateRule(row, node)
  return active.logic === 'and' ? active.children.every(matches) : active.children.some(matches)
}
