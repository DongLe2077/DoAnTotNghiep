import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { DirectiveBinding } from 'vue'
import { vCountUp } from './data-motion'

describe('KPI motion under reduced-motion and manual refresh', () => {
  let now: number, nextId: number
  let frames: Map<number, FrameRequestCallback>
  let enterView: IntersectionObserverCallback
  let scope: EventTarget
  const binding = (value: string): DirectiveBinding<string | number> => ({ value, oldValue: value, instance: null, modifiers: {}, dir: vCountUp })
  const vnode = {} as Parameters<NonNullable<typeof vCountUp.mounted>>[2]
  const element = (optIn: boolean) => ({
    textContent: '',
    closest: (selector: string) => selector.includes('="on"') && !optIn ? null : scope,
  }) as unknown as HTMLElement
  function step(milliseconds: number) {
    now += milliseconds
    const pending = [...frames.values()]
    frames.clear()
    pending.forEach(callback => callback(now))
  }
  function mount(el: HTMLElement, value: string) {
    vCountUp.mounted!(el, binding(value), vnode, null)
    enterView([{ isIntersecting: true } as IntersectionObserverEntry], {} as IntersectionObserver)
  }
  beforeEach(() => {
    now = 0; nextId = 0; frames = new Map(); scope = new EventTarget()
    vi.spyOn(performance, 'now').mockImplementation(() => now)
    vi.stubGlobal('window', { matchMedia: () => ({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() }) })
    vi.stubGlobal('IntersectionObserver', class {
      constructor(callback: IntersectionObserverCallback) { enterView = callback }
      observe() {}
      disconnect() {}
    })
    vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) => { frames.set(++nextId, callback); return nextId })
    vi.stubGlobal('cancelAnimationFrame', (id: number) => { frames.delete(id) })
  })
  afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks() })

  it('runs the explicitly enabled dashboard despite the OS reduce flag', () => {
    const el = element(true)
    mount(el, '1.234')
    expect(el.textContent).toBe('0')
    step(350)
    expect(el.textContent).not.toBe('0')
    expect(el.textContent).not.toBe('1.234')
    step(1050)
    expect(el.textContent).toBe('1.234')
  })
  it('replays an unchanged value only on an explicit refresh event', () => {
    const el = element(true)
    mount(el, '1.234'); step(1400)
    vCountUp.updated!(el, binding('1.234'), vnode, vnode)
    expect(frames.size).toBe(0)
    scope.dispatchEvent(new Event('data-motion-replay'))
    step(350)
    expect(el.textContent).not.toBe('1.234')
    step(1050)
    expect(el.textContent).toBe('1.234')
  })
  it('preserves interpolation from the previous amount when the target changes', () => {
    const el = element(true)
    mount(el, '1.000'); step(1400)
    vCountUp.updated!(el, binding('2.000'), vnode, vnode)
    scope.dispatchEvent(new Event('data-motion-replay'))
    step(350)
    expect(Number(el.textContent?.replaceAll('.', ''))).toBeGreaterThan(1000)
    step(1050)
    expect(el.textContent).toBe('2.000')
  })
  it('retains the OS preference outside an explicitly enabled reporting view', () => {
    const el = element(false)
    mount(el, '1.234')
    expect(el.textContent).toBe('1.234')
    expect(frames.size).toBe(0)
  })
  it('removes refresh listeners and pending frames on unmount', () => {
    const el = element(true)
    mount(el, '1.234')
    vCountUp.unmounted!(el, binding('1.234'), vnode, null)
    scope.dispatchEvent(new Event('data-motion-replay'))
    expect(frames.size).toBe(0)
  })
})
