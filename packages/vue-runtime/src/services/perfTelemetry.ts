/**
 * In-memory bounded performance telemetry. Recording is explicit and installs no
 * global listeners; snapshots never expose mutable internal buffer references.
 */

/** One completed API call, measured by its caller using a monotonic clock. */
export interface ApiTimingInput {
  url: string
  method: string
  durationMs: number
  status: number
  ok: boolean
}

/** Runtime error details supplied by the owning error boundary or listener. */
export interface RuntimeErrorInput {
  message: string
  source?: string
  stack?: string
}

/** A timestamped API sample retained in insertion order. */
export interface ApiTimingSample extends ApiTimingInput {
  timestamp: string
}

/** A timestamped runtime error with bounded string payloads. */
export interface RuntimeErrorSample extends RuntimeErrorInput {
  timestamp: string
}

/** One valid nonnegative FPS observation. */
export interface FrameRateSample {
  fps: number
  timestamp: string
}

/** Detached telemetry plus derived slow-request and frame-rate summaries. */
export interface PerfSnapshot {
  apiTimings: ApiTimingSample[]
  slowApis: ApiTimingSample[]
  errors: RuntimeErrorSample[]
  fpsSamples: FrameRateSample[]
  currentFps: number | null
  averageFps: number | null
}

const API_LIMIT = 50
const ERROR_LIMIT = 30
const FPS_LIMIT = 30
const SLOW_API_MS = 1000
const TEXT_LIMIT = 4096

/** Fixed-capacity ring with O(1) insertion and oldest-first snapshot iteration. */
class RingBuffer<T extends object> {
  private readonly values: T[] = []
  private cursor = 0

  constructor(private readonly capacity: number) {}

  push(value: T): void {
    if (this.values.length < this.capacity) {
      this.values.push(value)
      return
    }
    this.values[this.cursor] = value
    this.cursor = (this.cursor + 1) % this.capacity
  }

  snapshot(): T[] {
    const ordered = this.values.length < this.capacity
      ? this.values
      : [...this.values.slice(this.cursor), ...this.values.slice(0, this.cursor)]
    return ordered.map((value) => ({ ...value }))
  }

  clear(): void {
    this.values.length = 0
    this.cursor = 0
  }
}

const apiTimings = new RingBuffer<ApiTimingSample>(API_LIMIT)
const errors = new RingBuffer<RuntimeErrorSample>(ERROR_LIMIT)
const fpsSamples = new RingBuffer<FrameRateSample>(FPS_LIMIT)

function timestamp(): string {
  return new Date().toISOString()
}

function boundedText(value: string): string {
  return value.slice(0, TEXT_LIMIT)
}

function safeUrl(value: string): string {
  // Query strings and fragments can carry tokens or personal data in diagnostics.
  const withoutQuery = value.split(/[?#]/, 1)[0]
  return boundedText(withoutQuery.replace(/\/\/[^/]*@/, '//[redacted]@'))
}

/** Record a finite nonnegative API duration; malformed timings are discarded. */
export function recordApiTiming(input: ApiTimingInput): void {
  if (!Number.isFinite(input.durationMs) || input.durationMs < 0) {
    return
  }
  apiTimings.push({
    url: safeUrl(input.url),
    method: boundedText(input.method.toUpperCase()),
    durationMs: input.durationMs,
    status: Number.isFinite(input.status) ? input.status : 0,
    ok: input.ok,
    timestamp: timestamp()
  })
}

/** Record one FPS sample; zero represents a stalled renderer, not missing data. */
export function recordFrameRate(fps: number): void {
  if (!Number.isFinite(fps) || fps < 0) {
    return
  }
  fpsSamples.push({ fps, timestamp: timestamp() })
}

/** Retain a bounded error payload without retaining Error/DOM object references. */
export function recordRuntimeError(input: RuntimeErrorInput): void {
  errors.push({
    message: boundedText(input.message),
    source: input.source === undefined ? undefined : safeUrl(input.source),
    stack: input.stack === undefined ? undefined : boundedText(input.stack),
    timestamp: timestamp()
  })
}

/** Return detached buffers and stable descending ranking of APIs taking >= 1s. */
export function getPerfSnapshot(): PerfSnapshot {
  const api = apiTimings.snapshot()
  const fps = fpsSamples.snapshot()
  return {
    apiTimings: api,
    slowApis: api.filter((sample) => sample.durationMs >= SLOW_API_MS)
      .map((sample) => ({ ...sample }))
      .sort((left, right) => right.durationMs - left.durationMs),
    errors: errors.snapshot(),
    fpsSamples: fps,
    currentFps: fps.length ? fps[fps.length - 1].fps : null,
    // Divide before summing so individually finite samples cannot overflow.
    averageFps: fps.length
      ? fps.reduce((sum, sample) => sum + sample.fps / fps.length, 0)
      : null
  }
}

/** Serialize an offline diagnostic bundle; no requests, clipboard or IO occur. */
export function buildPerfDiagnosticBundle(): string {
  return JSON.stringify({
    version: 1,
    generatedAt: timestamp(),
    limits: { apiTimings: API_LIMIT, errors: ERROR_LIMIT, fpsSamples: FPS_LIMIT },
    slowApiThresholdMs: SLOW_API_MS,
    snapshot: getPerfSnapshot()
  }, null, 2)
}

/** Reset every buffer and its cursor, for a fresh measurement session. */
export function clearPerfTelemetry(): void {
  apiTimings.clear()
  errors.clear()
  fpsSamples.clear()
}
