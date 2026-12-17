import { nextTick, ref, type ComponentPublicInstance, type ObjectDirective } from 'vue'
import '@/styles/data-motion.css'

const duration = 1400
const easing = 'cubic-bezier(0.16, 1, 0.3, 1)'
const ease = (t: number) => 1 - (1 - t) ** 4
type MotionPreference = Pick<MediaQueryList, 'matches' | 'addEventListener' | 'removeEventListener'>
// These reporting views explicitly opt into chart motion; other views retain the OS preference.
const motionPreference = (element: Element): MotionPreference => {
  const media = window.matchMedia('(prefers-reduced-motion: reduce)')
  return {
    get matches() { return media.matches && !element.closest('[data-chart-motion="on"]') },
    addEventListener: media.addEventListener.bind(media),
    removeEventListener: media.removeEventListener.bind(media),
  }
}
const replayEvent = 'data-motion-replay'
function onReplay(element: Element, replay: () => void) {
  const scope = element.closest('[data-chart-motion]') ?? element
  scope.addEventListener(replayEvent, replay)
  return () => scope.removeEventListener(replayEvent, replay)
}
export function useDataMotionReplay() {
  const motionScope = ref<HTMLElement | null>(null)
  const setMotionScope = (element: Element | ComponentPublicInstance | null) => {
    motionScope.value = element instanceof HTMLElement ? element : null
  }
  async function replayDataMotion() {
    await nextTick()
    motionScope.value?.dispatchEvent(new Event(replayEvent))
  }
  return { setMotionScope, replayDataMotion }
}
const numberFormat = new Intl.NumberFormat('vi-VN')

/** Compile text/decimal parsing once per animation, keeping money in integer arithmetic. */
export function createMetricInterpolator(from: string, to: string): (progress: number) => string {
  const pattern = /[+-]?\d[\d.]*(?:,\d+)?/g
  const previous = from.match(pattern) ?? []
  const parts: (string | { start: bigint; delta: bigint; factor: bigint; decimals: number; plus: boolean })[] = []
  let index = 0
  let offset = 0
  for (const match of to.matchAll(pattern)) {
    const token = match[0]
    parts.push(to.slice(offset, match.index))
    offset = match.index + token.length
    const old = previous[index++] ?? '0'
    const decimals = token.split(',')[1]?.length ?? 0
    const factor = 10n ** BigInt(decimals)
    const parse = (text: string) => {
      const [whole = '0', fraction = ''] = text.replaceAll('.', '').split(',')
      return BigInt(whole.replace('+', '')) * factor + (whole.startsWith('-') ? -1n : 1n) * BigInt(fraction.padEnd(decimals, '0').slice(0, decimals) || '0')
    }
    const start = parse(old), end = parse(token)
    parts.push({ start, delta: end - start, factor, decimals, plus: token.startsWith('+') })
  }
  parts.push(to.slice(offset))
  return progress => {
    if (progress >= 1) return to
    const step = BigInt(Math.round(Math.max(0, progress) * 10000))
    return parts.map(part => {
      if (typeof part === 'string') return part
      const value = part.start + part.delta * step / 10000n
      const absolute = value < 0n ? -value : value
      return `${value < 0n ? '-' : part.plus ? '+' : ''}${numberFormat.format(absolute / part.factor)}${part.decimals ? ',' + String(absolute % part.factor).padStart(part.decimals, '0') : ''}`
    }).join('')
  }
}
export function interpolateMetric(from: string, to: string, progress: number): string {
  return progress >= 1 ? to : createMetricInterpolator(from, to)(progress)
}

interface Counter {
  target: string; displayed: string; frame: number; visible: boolean; changedOnUpdate: boolean
  observer: IntersectionObserver; media: MotionPreference; stop: () => void; disposeReplay: () => void
}
const counters = new WeakMap<HTMLElement, Counter>()
function count(element: HTMLElement, state: Counter) {
  cancelAnimationFrame(state.frame)
  state.frame = 0
  if (!state.visible || state.media.matches) {
    element.textContent = state.target
    if (state.media.matches) state.displayed = state.target
    return
  }
  const from = state.displayed, target = state.target, start = performance.now()
  if (from === target) { element.textContent = target; return }
  const interpolate = createMetricInterpolator(from, target)
  const tick = (now: number) => {
    const t = Math.min(1, (now - start) / duration)
    const displayed = interpolate(ease(t))
    if (displayed !== state.displayed) {
      state.displayed = displayed
      element.textContent = displayed
    }
    if (t < 1) state.frame = requestAnimationFrame(tick)
    else state.frame = 0
  }
  state.frame = requestAnimationFrame(tick)
}
export const vCountUp: ObjectDirective<HTMLElement, string | number> = {
  mounted(element, binding) {
    const media = motionPreference(element)
    const state: Counter = {
      target: String(binding.value), displayed: '0', frame: 0, visible: false, changedOnUpdate: false, media, disposeReplay: () => {},
      observer: new IntersectionObserver(entries => {
        const visible = entries[0]?.isIntersecting ?? false
        if (visible && !state.visible) { state.visible = true; count(element, state) }
        else if (!visible) { state.visible = false; cancelAnimationFrame(state.frame); state.frame = 0 }
      }),
      stop: () => {
        if (media.matches) { cancelAnimationFrame(state.frame); state.frame = 0; state.displayed = state.target; element.textContent = state.target }
      },
    }
    counters.set(element, state)
    state.disposeReplay = onReplay(element, () => {
      if (state.changedOnUpdate && state.frame) return // Preserve interpolation when the amount changed.
      state.displayed = '0'
      count(element, state)
    })
    element.textContent = media.matches ? state.target : interpolateMetric('0', state.target, 0)
    media.addEventListener('change', state.stop)
    state.observer.observe(element)
  },
  updated(element, binding) {
    const state = counters.get(element), target = String(binding.value)
    if (!state) return
    state.changedOnUpdate = target !== state.target
    if (!state.changedOnUpdate) return
    state.target = target
    count(element, state)
  },
  unmounted(element) {
    const state = counters.get(element)
    if (!state) return
    cancelAnimationFrame(state.frame)
    state.observer.disconnect()
    state.disposeReplay()
    state.media.removeEventListener('change', state.stop)
    counters.delete(element)
  },
}

type GrowOptions = { value: number; axis?: 'x' | 'y'; delay?: number }
interface GrowState {
  options: GrowOptions; visible: boolean; observer: IntersectionObserver
  changedOnUpdate: boolean; extent: string
  animation?: Animation; media: MotionPreference; stop: () => void; disposeReplay: () => void
}
const bars = new WeakMap<HTMLElement, GrowState>()
const scale = (options: GrowOptions) => `scale${options.axis === 'x' ? 'X' : 'Y'}(${Math.max(0, options.value)})`
function grow(element: HTMLElement, state: GrowState, initial = false) {
  const from = getComputedStyle(element).transform
  state.animation?.cancel()
  element.style.transform = scale(state.options)
  if (state.media.matches) return
  state.animation = element.animate([{ transform: from }, { transform: scale(state.options) }], {
    duration, delay: initial ? state.options.delay ?? 0 : 0, easing, fill: 'backwards',
  })
}
export const vGrow: ObjectDirective<HTMLElement, GrowOptions> = {
  mounted(element, binding) {
    const media = motionPreference(element)
    element.dataset.motionBar = ''
    element.style.transformOrigin = binding.value.axis === 'x' ? 'left center' : 'center bottom'
    element.style.transform = scale(media.matches ? binding.value : { ...binding.value, value: 0 })
    const state: GrowState = {
      options: binding.value, visible: false, changedOnUpdate: false, extent: element.style.width + '|' + element.style.height, media, disposeReplay: () => {},
      observer: new IntersectionObserver(entries => {
        if (entries[0]?.isIntersecting && !state.visible) { state.visible = true; grow(element, state, true) }
      }),
      stop: () => { if (media.matches) { state.animation?.cancel(); element.style.transform = scale(state.options) } },
    }
    bars.set(element, state)
    state.disposeReplay = onReplay(element, () => {
      if (state.changedOnUpdate) return
      state.animation?.cancel()
      element.style.transform = scale({ ...state.options, value: 0 })
      if (state.visible) grow(element, state, true)
    })
    media.addEventListener('change', state.stop)
    state.observer.observe(element)
  },
  updated(element, binding) {
    const state = bars.get(element)
    if (!state) return
    const changed = binding.value.value !== state.options.value || binding.value.axis !== state.options.axis
    const extent = element.style.width + '|' + element.style.height
    state.changedOnUpdate = changed || extent !== state.extent
    state.extent = extent
    state.options = binding.value
    if (state.visible && changed) grow(element, state)
  },
  unmounted(element) {
    const state = bars.get(element)
    if (!state) return
    state.animation?.cancel(); state.observer.disconnect()
    state.disposeReplay()
    state.media.removeEventListener('change', state.stop)
    bars.delete(element)
  },
}

interface SweepState { observer: IntersectionObserver; visible: boolean; animation?: Animation; media: MotionPreference; stop: () => void; disposeReplay: () => void }
const rings = new WeakMap<HTMLElement, SweepState>()
function sweep(element: HTMLElement, state: SweepState) {
  state.animation?.cancel()
  if (!state.media.matches) state.animation = element.animate([{ '--data-sweep': '0%' }, { '--data-sweep': '100%' }], { duration, easing })
}
export const vSweep: ObjectDirective<HTMLElement, string> = {
  mounted(element) {
    const media = motionPreference(element)
    element.dataset.motionRing = ''
    const state: SweepState = { visible: false, media, disposeReplay: () => {},
      observer: new IntersectionObserver(entries => {
        if (entries[0]?.isIntersecting && !state.visible) { state.visible = true; sweep(element, state) }
      }),
      stop: () => { if (media.matches) state.animation?.cancel() },
    }
    rings.set(element, state); state.observer.observe(element)
    state.disposeReplay = onReplay(element, () => {
      if (state.visible) sweep(element, state)
    })
    media.addEventListener('change', state.stop)
  },
  updated(element, binding) {
    const state = rings.get(element)
    if (state?.visible && binding.value !== binding.oldValue) sweep(element, state)
  },
  unmounted(element) {
    const state = rings.get(element)
    if (!state) return
    state.observer.disconnect(); state.animation?.cancel()
    state.disposeReplay()
    state.media.removeEventListener('change', state.stop); rings.delete(element)
  },
}

/** Coalesce pointer bursts to one read/write pass per paint; keyboard focus remains immediate. */
function framePointer(move: (event: PointerEvent | FocusEvent) => void) {
  let frame = 0
  let pending: PointerEvent | FocusEvent | undefined
  return {
    handle(event: PointerEvent | FocusEvent) {
      if (event.type === 'focus') { move(event); return }
      pending = event
      if (!frame) frame = requestAnimationFrame(() => {
        frame = 0
        if (pending) move(pending)
        pending = undefined
      })
    },
    cancel() { cancelAnimationFrame(frame); frame = 0; pending = undefined },
  }
}
interface TooltipState { text: string; host: HTMLElement; move: (event: PointerEvent | FocusEvent) => void; leave: () => void; cancelPointer: () => void }
const tips = new WeakMap<HTMLElement, TooltipState>()
export const vChartTooltip: ObjectDirective<HTMLElement, string> = {
  mounted(element, binding) {
    const host = element.closest<HTMLElement>('.trend-chart, .rb7-chart, .record-card')!
    host.classList.add('data-tooltip-host')
    const state: TooltipState = {
      text: binding.value, host, cancelPointer: () => {},
      move(event) {
        if ('pointerType' in event && event.pointerType === 'touch') return
        const bounds = host.getBoundingClientRect(), mark = element.getBoundingClientRect()
        const x = 'clientX' in event ? event.clientX : mark.left + mark.width / 2
        const y = 'clientY' in event ? event.clientY : mark.top
        if (host.dataset.chartTooltip !== state.text) host.dataset.chartTooltip = state.text
        host.style.setProperty('--data-tip-x', `${Math.max(8, Math.min(bounds.width - 228, x - bounds.left - 110))}px`)
        host.style.setProperty('--data-tip-y', `${Math.max(8, Math.min(bounds.height - 110, y - bounds.top + 18))}px`)
      },
      leave() { state.cancelPointer(); if (host.dataset.chartTooltip === state.text) delete host.dataset.chartTooltip },
    }
    const pointer = framePointer(state.move)
    state.move = pointer.handle; state.cancelPointer = pointer.cancel
    tips.set(element, state)
    element.addEventListener('pointermove', state.move); element.addEventListener('pointerleave', state.leave)
    element.addEventListener('focus', state.move); element.addEventListener('blur', state.leave)
  },
  updated(element, binding) { const state = tips.get(element); if (state) { state.leave(); state.text = binding.value } },
  unmounted(element) {
    const state = tips.get(element)
    if (!state) return
    state.leave()
    element.removeEventListener('pointermove', state.move); element.removeEventListener('pointerleave', state.leave)
    element.removeEventListener('focus', state.move); element.removeEventListener('blur', state.leave)
    tips.delete(element)
  },
}

export type SparkPoint = { x: number; y: number; label: string }
type SparkOptions = { points: SparkPoint[]; period: string }
interface SparkState {
  options: SparkOptions; host: HTMLElement; frame: number; observer: ResizeObserver
  changedOnUpdate: boolean
  animation?: Animation; areaAnimation?: Animation; media: MotionPreference; disposeReplay: () => void
  move: (event: PointerEvent) => void; leave: () => void; stop: () => void
  cancelPointer: () => void
}
const sparks = new WeakMap<SVGSVGElement, SparkState>()
function area(element: SVGSVGElement, state: SparkState, points: SparkPoint[]) {
  const { width, height } = element.viewBox.baseVal
  const coordinates = points.map(point => `${point.x / width * 100}% ${point.y / height * 100}%`)
  coordinates.push(`${(points.at(-1)?.x ?? width) / width * 100}% 100%`, `${(points[0]?.x ?? 0) / width * 100}% 100%`)
  state.host.style.setProperty('--data-line-area', `polygon(${coordinates.join(',')})`)
}
function draw(element: SVGSVGElement, state: SparkState, old: SparkPoint[] = []) {
  cancelAnimationFrame(state.frame); state.animation?.cancel(); state.areaAnimation?.cancel()
  area(element, state, state.options.points)
  const line = element.querySelector('polyline')
  if (!line || state.media.matches) return
  const length = line.getTotalLength()
  state.animation = line.animate([{ strokeDasharray: `${length} ${length}`, strokeDashoffset: length }, { strokeDasharray: `${length} ${length}`, strokeDashoffset: 0 }], { duration, easing: 'ease-in-out' })
  state.areaAnimation = state.host.animate([{ opacity: 0 }, { opacity: 1 }], { pseudoElement: '::before', duration, easing: 'ease-out' })
  if (old.length !== state.options.points.length) return
  const points = state.options.points, start = performance.now()
  const tick = (now: number) => {
    const progress = Math.min(1, (now - start) / duration), t = ease(progress)
    const displayed = points.map((point, i) => ({ ...point, y: old[i]!.y + (point.y - old[i]!.y) * t }))
    line.setAttribute('points', displayed.map(point => `${point.x},${point.y}`).join(' '))
    area(element, state, displayed)
    if (progress < 1) state.frame = requestAnimationFrame(tick)
  }
  state.frame = requestAnimationFrame(tick)
}
export const vSparkline: ObjectDirective<SVGSVGElement, SparkOptions> = {
  mounted(element, binding) {
    const host = element.closest<HTMLElement>('.finance-current')!, media = motionPreference(element)
    host.classList.add('data-line-host')
    const align = () => {
      const box = element.getBoundingClientRect(), parent = host.getBoundingClientRect()
      host.style.setProperty('--data-line-x', `${box.left - parent.left}px`)
      host.style.setProperty('--data-line-y', `${box.top - parent.top}px`)
      host.style.setProperty('--data-line-width', `${box.width}px`)
      host.style.setProperty('--data-line-height', `${box.height}px`)
      host.style.setProperty('--data-line-color', getComputedStyle(element).color)
    }
    const state: SparkState = {
      options: binding.value, host, frame: 0, changedOnUpdate: false, media, observer: new ResizeObserver(align), disposeReplay: () => {}, cancelPointer: () => {},
      move(event) {
        if (event.pointerType === 'touch') return
        const bounds = element.getBoundingClientRect(), width = element.viewBox.baseVal.width
        const x = (event.clientX - bounds.left) / bounds.width * width
        const point = state.options.points.reduce<SparkPoint | undefined>((nearest, point) => !nearest || Math.abs(point.x - x) < Math.abs(nearest.x - x) ? point : nearest, undefined)
        if (!point) return
        if (host.dataset.chartTooltip !== point.label) host.dataset.chartTooltip = point.label
        host.style.setProperty('--data-tip-x', `${Math.max(0, Math.min(host.clientWidth - 220, event.clientX - host.getBoundingClientRect().left - 110))}px`)
        element.style.setProperty('--data-crosshair-x', `${point.x / width * 100}%`)
        element.classList.add('data-line-active')
        const dot = element.querySelector('circle'); dot?.setAttribute('cx', String(point.x)); dot?.setAttribute('cy', String(point.y))
      },
      leave() {
        state.cancelPointer()
        delete host.dataset.chartTooltip; element.classList.remove('data-line-active')
        const last = state.options.points.at(-1), dot = element.querySelector('circle')
        if (last) { dot?.setAttribute('cx', String(last.x)); dot?.setAttribute('cy', String(last.y)) }
      },
      stop() {
        if (!media.matches) return
        cancelAnimationFrame(state.frame); state.animation?.cancel(); state.areaAnimation?.cancel()
        element.querySelector('polyline')?.setAttribute('points', state.options.points.map(point => `${point.x},${point.y}`).join(' '))
        area(element, state, state.options.points)
      },
    }
    const move = state.move
    // Capture the raw handler before replacing it to avoid scheduling recursively.
    const scheduled = framePointer(event => move(event as PointerEvent))
    state.move = scheduled.handle; state.cancelPointer = scheduled.cancel
    sparks.set(element, state); align(); state.observer.observe(element); state.observer.observe(host)
    state.disposeReplay = onReplay(element, () => {
      if (!state.changedOnUpdate) draw(element, state)
    })
    media.addEventListener('change', state.stop)
    element.addEventListener('pointermove', state.move); element.addEventListener('pointerleave', state.leave)
    draw(element, state)
  },
  updated(element, binding) {
    const state = sparks.get(element)
    if (!state) return
    const old = state.options
    state.options = binding.value
    state.changedOnUpdate = old.period !== binding.value.period || old.points.length !== binding.value.points.length
      || old.points.some((point, index) => {
        const next = binding.value.points[index]
        return !next || point.x !== next.x || point.y !== next.y || point.label !== next.label
      })
    if (!state.changedOnUpdate) return
    state.leave(); draw(element, state, old.points)
  },
  unmounted(element) {
    const state = sparks.get(element)
    if (!state) return
    cancelAnimationFrame(state.frame); state.animation?.cancel(); state.areaAnimation?.cancel()
    state.observer.disconnect(); state.leave(); state.host.classList.remove('data-line-host')
    state.disposeReplay()
    element.removeEventListener('pointermove', state.move); element.removeEventListener('pointerleave', state.leave)
    state.media.removeEventListener('change', state.stop); sparks.delete(element)
  },
}
