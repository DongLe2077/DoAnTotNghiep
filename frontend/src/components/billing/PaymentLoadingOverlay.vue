<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'

const props = withDefaults(defineProps<{ active: boolean; label?: string }>(), {
  label: 'Đang xác nhận thanh toán…',
})
const dialog = ref<HTMLDialogElement | null>(null)

// The modal top layer also covers payment forms inside other native dialogs.
watch([() => props.active, dialog], async () => {
  await nextTick()
  if (props.active && dialog.value && !dialog.value.open) dialog.value.showModal()
}, { flush: 'post' })
</script>

<template>
  <Teleport to="body">
    <Transition name="payment-overlay" appear>
      <dialog v-if="active" ref="dialog" class="payment-loading-overlay rb7-theme" :aria-label="label"
        aria-busy="true" @cancel.prevent @keydown.stop @wheel.prevent @touchmove.prevent>
        <div class="payment-loading-stage">
          <span class="payment-loading-shadow" aria-hidden="true" />
          <span class="payment-loading-ball" aria-hidden="true" />
          <span class="payment-loading-ground" aria-hidden="true" />
          <p class="payment-loading-label" role="status" aria-live="polite">{{ label }}</p>
        </div>
      </dialog>
    </Transition>
  </Teleport>
</template>

<style scoped>
.payment-loading-overlay {
  position: fixed;
  inset: 0;
  z-index: 2147483647;
  display: grid;
  place-items: center;
  width: 100%;
  height: 100dvh;
  max-width: none;
  max-height: none;
  margin: 0;
  padding: 0;
  border: 0;
  background: rgba(0, 0, 0, 0.45);
  backdrop-filter: blur(2px);
  pointer-events: all;
  overflow: hidden;
  opacity: 1;
  transition: opacity 0.25s ease;
}
.payment-loading-overlay::backdrop { background: transparent; }
.payment-loading-stage { position: relative; width: 160px; height: 100px; }
.payment-loading-ball {
  position: absolute;
  bottom: 1px;
  left: calc(50% - 12px);
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: var(--color-primary, #416bd5);
  transform-origin: center bottom;
  animation: payment-ball-bounce 1s infinite;
  will-change: transform;
}
.payment-loading-ground {
  position: absolute;
  inset: auto 0 0;
  height: 1px;
  background: rgba(255, 255, 255, 0.65);
}
.payment-loading-shadow {
  position: absolute;
  bottom: -3px;
  left: calc(50% - 18px);
  width: 36px;
  height: 6px;
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.6);
  filter: blur(2px);
  animation: payment-contact-shadow 1s ease-in-out infinite;
  will-change: transform, opacity;
}
.payment-loading-label {
  position: absolute;
  top: calc(100% + 18px);
  left: 50%;
  width: min(300px, calc(100vw - 32px));
  margin: 0;
  transform: translateX(-50%);
  color: rgba(255, 255, 255, 0.9);
  font-family: inherit;
  font-size: 14px;
  font-weight: 400;
  line-height: 1.5;
  text-align: center;
}
@keyframes payment-ball-bounce {
  0%, 100% { transform: translateY(0) scale(1.25, 0.72); animation-timing-function: ease-out; }
  12% { transform: translateY(-22px) scale(0.88, 1.12); animation-timing-function: ease-out; }
  42% { transform: translateY(-76px) scale(1, 1); animation-timing-function: ease-in-out; }
  52% { transform: translateY(-76px) scale(1, 1); animation-timing-function: ease-in; }
  85% { transform: translateY(-20px) scale(0.88, 1.12); animation-timing-function: ease-in; }
  94% { transform: translateY(0) scale(1.25, 0.72); animation-timing-function: ease-out; }
}
@keyframes payment-contact-shadow {
  0%, 94%, 100% { transform: scaleX(1); opacity: 0.65; }
  42%, 52% { transform: scaleX(0.35); opacity: 0.15; }
}
.payment-overlay-enter-from, .payment-overlay-leave-to { opacity: 0; }
@media (prefers-reduced-motion: reduce) {
  .payment-loading-ball, .payment-loading-shadow { animation: none; }
}
</style>
