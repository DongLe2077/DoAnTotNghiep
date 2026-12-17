import { nextTick, ref } from 'vue'

export function useConfirmWave() {
  const waveState = ref<'idle' | 'loading' | 'success'>('idle')
  let startedAt = 0

  function startWave() {
    startedAt = performance.now()
  }

  async function showSuccess() {
    waveState.value = 'loading'
    const remaining = 1000 - (performance.now() - startedAt)
    if (remaining > 0) await new Promise<void>(resolve => setTimeout(resolve, remaining))
    waveState.value = 'success'
    await nextTick()
    await new Promise<void>(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve())))
    await new Promise<void>(resolve => setTimeout(resolve, 1000))
    waveState.value = 'idle'
  }

  return { waveState, startWave, showSuccess }
}
