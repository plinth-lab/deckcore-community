/**
 * Tracks a single source-change rule for one form session. A pending lookup
 * may fill only while the source remains selected and the target is untouched;
 * callers must resolve candidates against the currently selected source.
 */
export class SourceChangeAutoFill {
  private source = ''
  private target = ''
  private pending = false

  update(source: string, target: string, candidate: unknown, initial = false, preserveInitial = false): unknown | undefined {
    if (initial) {
      this.pending = !preserveInitial && source !== '' && target === ''
    } else if (source !== this.source) {
      this.pending = source !== ''
    } else if (target !== this.target) {
      this.pending = false
    }
    this.source = source
    this.target = target
    if (!this.pending || candidate === null || candidate === undefined || candidate === '') {
      return undefined
    }
    this.pending = false
    this.target = String(candidate)
    return candidate
  }
}
