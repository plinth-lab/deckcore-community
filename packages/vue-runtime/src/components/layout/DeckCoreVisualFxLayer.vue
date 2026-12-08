<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { getFlowDeskThemeState, getThemePresetOption, isDarkThemePreset } from '../../theme/themeRuntime'

interface ClickBurstParticle {
  id: number
  dx: number
  dy: number
  size: number
  rot: number
  color: string
}

interface ClickBurst {
  id: number
  x: number
  y: number
  kind: 'ripple' | 'spark'
  particles: ClickBurstParticle[]
}

const themeState = getFlowDeskThemeState()

const isDark = computed(() => isDarkThemePreset(themeState.value.preset))
const backgroundFx = computed(() => themeState.value.backgroundFx)
const clickFx = computed(() => themeState.value.clickFx)

const showBackdropStage = computed(() => backgroundFx.value !== 'none')

/** Derive rich dual/triple optical colors harmonized with the active theme preset. */
const stagePalette = computed(() => {
  const opt = getThemePresetOption(themeState.value.preset)
  const primary = themeState.value.brandPrimary || opt.defaultPrimary
  const aura1 = opt.auraSwatches?.[0] || primary
  const aura2 = opt.auraSwatches?.[1] || (isDark.value ? '#8b5cf6' : '#6366f1')
  const aura3 = isDark.value ? '#ec4899' : '#38bdf8'
  return { primary, aura1, aura2, aura3 }
})

const stageStyle = computed<Record<string, string>>(() => ({
  '--fd-fx-c1': stagePalette.value.aura1,
  '--fd-fx-c2': stagePalette.value.aura2,
  '--fd-fx-c3': stagePalette.value.aura3
}))

// --- Click Ripple / Spark Burst ---
const bursts = ref<ClickBurst[]>([])
let burstSeq = 0
const burstTimers = new Set<number>()

function spawnClickBurst(ev: PointerEvent) {
  if (ev.button !== 0 && ev.pointerType === 'mouse') return
  const kind = clickFx.value
  if (kind === 'none') return

  const id = ++burstSeq
  const particles: ClickBurstParticle[] = []
  if (kind === 'spark') {
    const colors = [stagePalette.value.primary, stagePalette.value.aura1, stagePalette.value.aura2, '#ffffff']
    const count = 12
    for (let i = 0; i < count; i++) {
      const angle = (Math.PI * 2 * i) / count + (Math.random() - 0.5) * 0.42
      const dist = 28 + Math.random() * 44
      particles.push({
        id: i,
        dx: Math.round(Math.cos(angle) * dist),
        dy: Math.round(Math.sin(angle) * dist),
        size: 3 + Math.round(Math.random() * 4),
        rot: Math.round(Math.random() * 180),
        color: colors[i % colors.length]
      })
    }
  }

  const next = bursts.value.length >= 10 ? bursts.value.slice(-9) : bursts.value.slice()
  next.push({ id, x: ev.clientX, y: ev.clientY, kind, particles })
  bursts.value = next

  const timer = window.setTimeout(() => {
    burstTimers.delete(timer)
    bursts.value = bursts.value.filter((item) => item.id !== id)
  }, kind === 'spark' ? 720 : 660)
  burstTimers.add(timer)
}

// --- Starfield Canvas ---
const starCanvasRef = ref<HTMLCanvasElement | null>(null)
let starRaf = 0

interface StarNode {
  x: number
  y: number
  vx: number
  vy: number
  r: number
  phase: number
  speed: number
}

function parseHexToRgbTuple(hex: string): [number, number, number] {
  const cleaned = hex.replace('#', '')
  if (cleaned.length !== 6) return [56, 189, 248]
  const n = Number.parseInt(cleaned, 16)
  if (Number.isNaN(n)) return [56, 189, 248]
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255]
}

function stopStarfield() {
  if (starRaf) {
    window.cancelAnimationFrame(starRaf)
    starRaf = 0
  }
}

function startStarfield() {
  stopStarfield()
  if (typeof window === 'undefined') return
  const canvas = starCanvasRef.value
  if (!canvas) return
  const ctx = canvas.getContext('2d')
  if (!ctx) return

  const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  let width = 0
  let height = 0
  const dpr = Math.min(window.devicePixelRatio || 1, 2)

  const resize = () => {
    width = window.innerWidth
    height = window.innerHeight
    canvas.width = Math.max(1, Math.floor(width * dpr))
    canvas.height = Math.max(1, Math.floor(height * dpr))
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
  }
  resize()

  const count = 56
  const stars: StarNode[] = Array.from({ length: count }, () => ({
    x: Math.random() * width,
    y: Math.random() * height,
    vx: (Math.random() - 0.5) * 0.28,
    vy: (Math.random() - 0.5) * 0.28,
    r: 1.1 + Math.random() * 1.8,
    phase: Math.random() * Math.PI * 2,
    speed: 0.012 + Math.random() * 0.018
  }))

  let lastResizeW = width
  let lastResizeH = height

  const drawFrame = () => {
    if (backgroundFx.value !== 'starfield') {
      stopStarfield()
      return
    }
    if (document.hidden) {
      starRaf = window.requestAnimationFrame(drawFrame)
      return
    }
    if (window.innerWidth !== lastResizeW || window.innerHeight !== lastResizeH) {
      lastResizeW = window.innerWidth
      lastResizeH = window.innerHeight
      resize()
    }

    ctx.clearRect(0, 0, width, height)
    const [r1, g1, b1] = parseHexToRgbTuple(stagePalette.value.aura1)
    const [r2, g2, b2] = parseHexToRgbTuple(stagePalette.value.aura2)
    const baseAlpha = isDark.value ? 0.72 : 0.42
    const lineAlpha = isDark.value ? 0.16 : 0.12

    for (let i = 0; i < stars.length; i++) {
      const s = stars[i]
      if (!reduced) {
        s.x += s.vx
        s.y += s.vy
        s.phase += s.speed
        if (s.x < -10) s.x = width + 10
        if (s.x > width + 10) s.x = -10
        if (s.y < -10) s.y = height + 10
        if (s.y > height + 10) s.y = -10
      }

      const twinkle = 0.45 + 0.55 * Math.sin(s.phase)
      const useSecond = i % 3 === 0
      const cr = useSecond ? r2 : r1
      const cg = useSecond ? g2 : g1
      const cb = useSecond ? b2 : b1

      ctx.beginPath()
      ctx.arc(s.x, s.y, s.r, 0, Math.PI * 2)
      ctx.fillStyle = `rgba(${cr}, ${cg}, ${cb}, ${(baseAlpha * twinkle).toFixed(3)})`
      ctx.fill()

      // Constellation link to nearby stars
      for (let j = i + 1; j < stars.length; j++) {
        const o = stars[j]
        const dx = s.x - o.x
        const dy = s.y - o.y
        const distSq = dx * dx + dy * dy
        if (distSq < 12800) {
          const ratio = 1 - Math.sqrt(distSq) / 113
          ctx.beginPath()
          ctx.moveTo(s.x, s.y)
          ctx.lineTo(o.x, o.y)
          ctx.strokeStyle = `rgba(${r1}, ${g1}, ${b1}, ${(lineAlpha * ratio).toFixed(3)})`
          ctx.lineWidth = 0.8
          ctx.stroke()
        }
      }
    }

    if (!reduced) {
      starRaf = window.requestAnimationFrame(drawFrame)
    }
  }

  drawFrame()
}

// --- Reactive listener lifecycle ---
let clickBound = false

function syncClickListener() {
  if (typeof window === 'undefined') return
  const needClick = clickFx.value !== 'none'
  if (needClick && !clickBound) {
    window.addEventListener('pointerdown', spawnClickBurst, { passive: true })
    clickBound = true
  } else if (!needClick && clickBound) {
    window.removeEventListener('pointerdown', spawnClickBurst)
    clickBound = false
  }
}

watch(backgroundFx, () => {
  if (backgroundFx.value === 'starfield') {
    window.setTimeout(() => startStarfield(), 0)
  } else {
    stopStarfield()
  }
})

watch(clickFx, () => {
  syncClickListener()
})

onMounted(() => {
  syncClickListener()
  if (backgroundFx.value === 'starfield') {
    startStarfield()
  }
})

onBeforeUnmount(() => {
  stopStarfield()
  if (clickBound) {
    window.removeEventListener('pointerdown', spawnClickBurst)
  }
  for (const timer of burstTimers) {
    window.clearTimeout(timer)
  }
  burstTimers.clear()
})
</script>

<template>
  <!-- Backdrop Stage: sits beneath frosted sidebar, topbar & cards -->
  <div
    v-if="showBackdropStage"
    class="fd-fx-stage"
    :class="{
      'is-dark': isDark,
      'is-aurora': backgroundFx === 'aurora',
      'is-mesh-grid': backgroundFx === 'mesh-grid',
      'is-starfield': backgroundFx === 'starfield'
    }"
    :style="stageStyle"
    aria-hidden="true"
    data-fd-visual-fx-stage
  >
    <!-- Drifting Aurora Orbs -->
    <div v-if="backgroundFx === 'aurora'" class="fd-fx-orbs">
      <span class="fd-fx-orb fd-fx-orb--1" />
      <span class="fd-fx-orb fd-fx-orb--2" />
      <span class="fd-fx-orb fd-fx-orb--3" />
      <span class="fd-fx-orb fd-fx-orb--4" />
    </div>

    <!-- Subtle Ambient Dot Matrix & Soft Horizon Glow -->
    <div v-if="backgroundFx === 'mesh-grid'" class="fd-fx-grid">
      <div class="fd-fx-grid__dots" />
      <div class="fd-fx-grid__sheen" />
    </div>

    <!-- Starfield Canvas -->
    <canvas
      v-if="backgroundFx === 'starfield'"
      ref="starCanvasRef"
      class="fd-fx-stars"
    />
  </div>

  <!-- Interactive Overlay FX: Click Ripples / Sparks -->
  <div
    v-if="clickFx !== 'none'"
    class="fd-fx-overlay"
    :class="{ 'is-dark': isDark }"
    :style="stageStyle"
    aria-hidden="true"
    data-fd-visual-fx-overlay
  >

    <template v-for="burst in bursts" :key="burst.id">
      <div
        v-if="burst.kind === 'ripple'"
        class="fd-fx-ripple"
        :style="{ left: `${burst.x}px`, top: `${burst.y}px` }"
        data-fd-click-burst="ripple"
      >
        <span class="fd-fx-ripple__ring fd-fx-ripple__ring--outer" />
        <span class="fd-fx-ripple__ring fd-fx-ripple__ring--inner" />
      </div>

      <div
        v-else
        class="fd-fx-spark-burst"
        :style="{ left: `${burst.x}px`, top: `${burst.y}px` }"
        data-fd-click-burst="spark"
      >
        <span class="fd-fx-spark-flash" />
        <span
          v-for="p in burst.particles"
          :key="p.id"
          class="fd-fx-spark-dot"
          :style="{
            '--fx-dx': `${p.dx}px`,
            '--fx-dy': `${p.dy}px`,
            '--fx-rot': `${p.rot}deg`,
            width: `${p.size}px`,
            height: `${p.size}px`,
            background: p.color
          }"
        />
      </div>
    </template>
  </div>
</template>

<style scoped>
.fd-fx-stage {
  position: absolute;
  inset: 0;
  z-index: 0;
  pointer-events: none;
  overflow: hidden;
  contain: strict;
}

.fd-fx-orbs {
  position: absolute;
  inset: -12%;
  filter: blur(66px) saturate(165%);
  transform: translateZ(0);
}

.fd-fx-stage.is-dark .fd-fx-orbs {
  filter: blur(88px) saturate(165%);
}

.fd-fx-orb {
  position: absolute;
  border-radius: 999px;
  will-change: transform;
}

.fd-fx-orb--1 {
  top: -10%;
  left: -4%;
  width: 54vw;
  height: 54vw;
  max-width: 720px;
  max-height: 720px;
  background: radial-gradient(circle, var(--fd-fx-c1) 0%, transparent 68%);
  opacity: 0.56;
}

.fd-fx-orb--2 {
  top: 12%;
  right: -6%;
  width: 50vw;
  height: 50vw;
  max-width: 680px;
  max-height: 680px;
  background: radial-gradient(circle, var(--fd-fx-c2) 0%, transparent 68%);
  opacity: 0.50;
}

.fd-fx-orb--3 {
  bottom: -16%;
  left: 28%;
  width: 52vw;
  height: 46vw;
  max-width: 700px;
  max-height: 620px;
  background: radial-gradient(circle, var(--fd-fx-c3) 0%, transparent 70%);
  opacity: 0.42;
}

.fd-fx-orb--4 {
  top: 38%;
  left: 10%;
  width: 38vw;
  height: 38vw;
  max-width: 520px;
  max-height: 520px;
  background: radial-gradient(circle, var(--fd-fx-c1) 0%, var(--fd-fx-c2) 45%, transparent 72%);
  opacity: 0.28;
}

.fd-fx-stage.is-dark .fd-fx-orb--1 {
  opacity: 0.46;
}

.fd-fx-stage.is-dark .fd-fx-orb--2 {
  opacity: 0.42;
}

.fd-fx-stage.is-dark .fd-fx-orb--3 {
  opacity: 0.28;
}

.fd-fx-stage.is-dark .fd-fx-orb--4 {
  opacity: 0.30;
}

/* Smooth GPU Aurora Drift Animations */
.fd-fx-stage.is-aurora .fd-fx-orb--1 {
  animation: fd-aurora-drift-1 22s ease-in-out infinite alternate;
}

.fd-fx-stage.is-aurora .fd-fx-orb--2 {
  animation: fd-aurora-drift-2 26s ease-in-out infinite alternate;
}

.fd-fx-stage.is-aurora .fd-fx-orb--3 {
  animation: fd-aurora-drift-3 24s ease-in-out infinite alternate;
}

.fd-fx-stage.is-aurora .fd-fx-orb--4 {
  animation: fd-aurora-drift-4 19s ease-in-out infinite alternate;
}

@keyframes fd-aurora-drift-1 {
  0% {
    transform: translate3d(0, 0, 0) scale(1);
  }
  50% {
    transform: translate3d(12%, 10%, 0) scale(1.12);
  }
  100% {
    transform: translate3d(6%, 22%, 0) scale(0.95);
  }
}

@keyframes fd-aurora-drift-2 {
  0% {
    transform: translate3d(0, 0, 0) scale(1);
  }
  50% {
    transform: translate3d(-14%, 14%, 0) scale(1.14);
  }
  100% {
    transform: translate3d(-8%, -10%, 0) scale(0.92);
  }
}

@keyframes fd-aurora-drift-3 {
  0% {
    transform: translate3d(0, 0, 0) scale(1);
  }
  50% {
    transform: translate3d(-12%, -14%, 0) scale(1.15);
  }
  100% {
    transform: translate3d(14%, -8%, 0) scale(0.94);
  }
}

@keyframes fd-aurora-drift-4 {
  0% {
    transform: translate3d(0, 0, 0) scale(0.92);
  }
  100% {
    transform: translate3d(24%, -14%, 0) scale(1.16);
  }
}

/* Cyber Grid + Travelling Neon Beams */
.fd-fx-grid {
  position: absolute;
  inset: 0;
  overflow: hidden;
  -webkit-mask-image: radial-gradient(ellipse 86% 78% at 50% 34%, #000 30%, transparent 100%);
  mask-image: radial-gradient(ellipse 86% 78% at 50% 34%, #000 30%, transparent 100%);
}

.fd-fx-grid__dots {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(
    circle at 1px 1px,
    color-mix(in srgb, var(--fd-fx-c1) 24%, transparent) 1px,
    transparent 0
  );
  background-size: 24px 24px;
  opacity: 0.72;
}

.fd-fx-stage.is-dark .fd-fx-grid__dots {
  background-image: radial-gradient(
    circle at 1px 1px,
    color-mix(in srgb, var(--fd-fx-c1) 30%, transparent) 1px,
    transparent 0
  );
  opacity: 0.78;
}

.fd-fx-grid__sheen {
  position: absolute;
  inset: -12% 0 auto 0;
  height: 62%;
  background:
    radial-gradient(60% 70% at 24% 12%, color-mix(in srgb, var(--fd-fx-c1) 14%, transparent), transparent 72%),
    radial-gradient(52% 65% at 78% 18%, color-mix(in srgb, var(--fd-fx-c2) 12%, transparent), transparent 75%);
  animation: fd-sheen-breathe 22s ease-in-out infinite alternate;
}

@keyframes fd-sheen-breathe {
  0% {
    opacity: 0.72;
    transform: translate3d(0, 0, 0);
  }
  100% {
    opacity: 0.96;
    transform: translate3d(0, 12px, 0);
  }
}

.fd-fx-stars {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  display: block;
}

/* Interactive Overlay Layer */
.fd-fx-overlay {
  position: fixed;
  inset: 0;
  z-index: 9999;
  pointer-events: none;
  overflow: hidden;
}

/* Click Ripple */
.fd-fx-ripple {
  position: fixed;
  width: 0;
  height: 0;
  pointer-events: none;
}

.fd-fx-ripple__ring {
  position: absolute;
  left: 0;
  top: 0;
  border-radius: 999px;
  transform: translate(-50%, -50%) scale(0.12);
}

.fd-fx-ripple__ring--outer {
  width: 84px;
  height: 84px;
  border: 2px solid color-mix(in srgb, var(--fd-primary) 85%, #ffffff);
  box-shadow: 0 0 18px color-mix(in srgb, var(--fd-primary) 55%, transparent);
  animation: fd-ripple-expand 0.62s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}

.fd-fx-ripple__ring--inner {
  width: 48px;
  height: 48px;
  background: radial-gradient(circle, color-mix(in srgb, var(--fd-primary) 34%, transparent) 0%, transparent 72%);
  animation: fd-ripple-expand 0.48s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}

@keyframes fd-ripple-expand {
  0% {
    transform: translate(-50%, -50%) scale(0.12);
    opacity: 0.95;
  }
  100% {
    transform: translate(-50%, -50%) scale(1.25);
    opacity: 0;
  }
}

/* Click Spark Burst */
.fd-fx-spark-burst {
  position: fixed;
  width: 0;
  height: 0;
  pointer-events: none;
}

.fd-fx-spark-flash {
  position: absolute;
  left: 0;
  top: 0;
  width: 22px;
  height: 22px;
  border-radius: 999px;
  background: radial-gradient(circle, #ffffff 0%, var(--fd-primary) 45%, transparent 72%);
  transform: translate(-50%, -50%) scale(0.2);
  animation: fd-spark-flash 0.38s ease-out forwards;
}

.fd-fx-spark-dot {
  position: absolute;
  left: 0;
  top: 0;
  border-radius: 2px;
  box-shadow: 0 0 8px currentColor;
  transform: translate(-50%, -50%);
  animation: fd-spark-fly 0.68s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}

@keyframes fd-spark-flash {
  0% {
    transform: translate(-50%, -50%) scale(0.2);
    opacity: 1;
  }
  100% {
    transform: translate(-50%, -50%) scale(2.1);
    opacity: 0;
  }
}

@keyframes fd-spark-fly {
  0% {
    transform: translate(-50%, -50%) rotate(0deg) scale(1);
    opacity: 1;
  }
  70% {
    opacity: 0.9;
  }
  100% {
    transform: translate(calc(-50% + var(--fx-dx)), calc(-50% + var(--fx-dy))) rotate(var(--fx-rot)) scale(0.15);
    opacity: 0;
  }
}

@media (prefers-reduced-motion: reduce) {
  .fd-fx-orb,
  .fd-fx-grid__sheen,
  .fd-fx-ripple__ring,
  .fd-fx-spark-dot,
  .fd-fx-spark-flash {
    animation: none !important;
  }
}
</style>
