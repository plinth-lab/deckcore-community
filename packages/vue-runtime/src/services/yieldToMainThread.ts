/**
 * Yield between bounded CPU batches without relying on zero-delay timers.
 *
 * Browsers can defer background-tab timers for seconds or minutes, leaving a
 * completed network stream unconsumed. The scheduler API yields cooperatively;
 * MessageChannel provides the same task boundary where that API is unavailable.
 */
export function yieldToMainThread(): Promise<void> {
  const taskScheduler = (globalThis as typeof globalThis & {
    scheduler?: { yield?: () => Promise<void> }
  }).scheduler
  if (typeof taskScheduler?.yield === 'function') {
    return taskScheduler.yield()
  }
  if (typeof MessageChannel !== 'undefined') {
    return new Promise<void>((resolve) => {
      const channel = new MessageChannel()
      channel.port1.onmessage = () => {
        channel.port1.close()
        channel.port2.close()
        resolve()
      }
      channel.port2.postMessage(0)
    })
  }
  return new Promise<void>((resolve) => setTimeout(resolve, 0))
}
