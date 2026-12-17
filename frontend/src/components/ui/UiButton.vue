<script setup lang="ts">
import { computed, watch } from 'vue'

type ConfirmState = 'idle' | 'loading' | 'success'

const props = withDefaults(defineProps<{
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger'
  type?: 'button' | 'submit' | 'reset'
  loading?: boolean
  disabled?: boolean
  confirmState?: ConfirmState
  confirmResetDelay?: number
  confirmAutoReset?: boolean
}>(), { variant: 'primary', type: 'button', loading: false, disabled: false, confirmResetDelay: 1000, confirmAutoReset: true })

const emit = defineEmits<{ 'update:confirmState': [state: ConfirmState]; complete: [] }>()
const isLoading = computed(() => props.confirmState === undefined ? props.loading : props.confirmState === 'loading')
const waveActive = computed(() => props.confirmState === 'loading' || props.confirmState === 'success')

watch(() => props.confirmState, (state, _, onCleanup) => {
  if (state !== 'success') return
  const timer = setTimeout(() => {
    if (props.confirmAutoReset) emit('update:confirmState', 'idle')
    emit('complete')
  }, Math.max(1000, props.confirmResetDelay))
  onCleanup(() => clearTimeout(timer))
}, { immediate: true })
</script>

<template>
  <button :type="type" class="ui-button" :class="`ui-button--${variant}`" :disabled="disabled || isLoading || waveActive"
    :aria-busy="isLoading || undefined" :data-confirm-state="confirmState">
    <template v-if="confirmState === undefined">
      <span v-if="loading" class="ui-button__spinner" aria-hidden="true" /><slot />
    </template>
    <template v-else>
      <span class="confirm-content"><slot /></span>
      <span v-if="waveActive" class="confirm-overlay" aria-hidden="true">
        <span v-if="isLoading" class="confirm-dots">
          <span v-for="dot in 3" :key="dot" />
        </span>
        <template v-else>
          <span class="confirm-ripple" />
          <svg class="confirm-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
            stroke-linecap="round" stroke-linejoin="round" focusable="false">
            <path d="m5 12 4 4L19 6" />
          </svg>
        </template>
      </span>
    </template>
  </button>
</template>

<style scoped>
.ui-button { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 11px 18px; border: 1px solid transparent; border-radius: var(--radius-control); font-size: 14px; font-weight: 600; line-height: 1.5; text-decoration: none; transition: background var(--motion-fast) ease, border-color var(--motion-fast) ease, box-shadow var(--motion-fast) ease; }
.ui-button:active:not(:disabled) { box-shadow: inset 0 0 0 2px rgb(0 0 0 / 10%); }
.ui-button--primary { color: var(--color-action-text, #fff); background: var(--color-action, var(--color-primary)); }
.ui-button--primary:hover:not(:disabled) { background: var(--color-action-hover, var(--color-primary-hover)); }
.ui-button--secondary { color: var(--color-primary); background: var(--color-surface); border-color: var(--color-input-border); }
.ui-button--secondary:hover:not(:disabled), .ui-button--ghost:hover:not(:disabled) { background: var(--color-primary-soft); }
.ui-button--ghost { color: var(--color-primary); background: transparent; }
.ui-button--danger { color: #fff; background: var(--color-danger); }
.ui-button--danger:hover:not(:disabled) { background: #8b3028; }
.ui-button:disabled { opacity: .6; }
.ui-button__spinner { width: 16px; height: 16px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: button-spin .7s linear infinite; }
@keyframes button-spin { to { transform: rotate(360deg); } }
.ui-button[data-confirm-state] { position: relative; }
.confirm-content { display: inline-flex; align-items: center; justify-content: center; gap: inherit; min-width: 0; }
.ui-button:is([data-confirm-state="loading"], [data-confirm-state="success"]) { pointer-events: none; }
.ui-button:is([data-confirm-state="loading"], [data-confirm-state="success"]) .confirm-content { opacity: 0; }
.ui-button:is([data-confirm-state="loading"], [data-confirm-state="success"]):disabled { opacity: 1; }
.confirm-overlay { position: absolute; inset: 0; display: grid; place-items: center; color: var(--confirm-wave-color, currentColor); }
.confirm-dots { display: flex; gap: 7px; }
.confirm-dots span { width: 7px; height: 7px; border-radius: 50%; background: currentColor; animation: confirm-dot 900ms ease-in-out infinite; animation-delay: -900ms; will-change: transform; }
.confirm-dots span:nth-child(2) { animation-delay: -750ms; }
.confirm-dots span:nth-child(3) { animation-delay: -600ms; }
.confirm-check { position: relative; z-index: 1; width: 24px; height: 24px; animation: confirm-check .24s ease-out both; }
.confirm-ripple { position: absolute; width: 22px; height: 22px; border: 2px solid currentColor; background: color-mix(in srgb, currentColor 15%, transparent); border-radius: 50%; animation: confirm-ripple 1000ms ease-out both; pointer-events: none; }
@keyframes confirm-dot { 0%, 100% { transform: translateY(0); } 25% { transform: translateY(-8px); } 50% { transform: translateY(0); } 75% { transform: translateY(8px); } }
@keyframes confirm-check { from { transform: scale(.65); opacity: 0; } to { transform: scale(1); opacity: 1; } }
@keyframes confirm-ripple { from { transform: scale(.65); opacity: .8; } to { transform: scale(3.5); opacity: 0; } }
@media (prefers-reduced-motion: reduce) {
  .confirm-dots span, .confirm-check { animation: none; }
  .confirm-ripple { display: none; }
}
@media (max-width: 640px) { .ui-button { min-height: 48px; } }
</style>
