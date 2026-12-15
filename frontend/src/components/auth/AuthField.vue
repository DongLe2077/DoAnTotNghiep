<script setup lang="ts">
import { ref } from 'vue'
import UiField from '@/components/ui/UiField.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'

const props = withDefaults(defineProps<{
  id: string
  name: string
  label: string
  placeholder: string
  autocomplete: string
  icon?: string
  type?: 'text' | 'tel' | 'password'
  maxLength: number
  minLength?: number
  hint?: string
  error?: string
  showRequired?: boolean
  disabled?: boolean
  visibilityLabel?: string
}>(), { type: 'text' })
const value = defineModel<string>({ required: true })
const visible = ref(false)
</script>

<template>
  <UiField class="auth-field" :id="id" :label="label" :hint="hint" :error="error" :required="showRequired" v-slot="{ describedBy, invalid }">
    <div class="auth-input-wrap" :class="{ 'auth-input-wrap--invalid': invalid }">
      <WorkspaceIcon v-if="icon" :name="icon" />
      <svg v-else viewBox="0 0 20 20" fill="none" aria-hidden="true"><rect x="4" y="8" width="12" height="9" rx="2" stroke="currentColor" stroke-width="1.4" /><path d="M6.5 8V5.5a3.5 3.5 0 0 1 7 0V8M10 11v3" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" /></svg>
      <input :id="id" v-model="value" :name="name" :type="type === 'password' && visible ? 'text' : type"
        :autocomplete="autocomplete" :placeholder="placeholder" :maxlength="maxLength" :minlength="minLength"
        :disabled="disabled" :aria-invalid="invalid" :aria-describedby="describedBy" required />
      <button v-if="type === 'password'" class="auth-visibility" type="button" :disabled="disabled"
        :aria-label="(visible ? 'Ẩn ' : 'Hiện ') + (props.visibilityLabel ?? 'mật khẩu')" :aria-pressed="visible" @click="visible = !visible">
        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M2 10s3-5 8-5 8 5 8 5-3 5-8 5-8-5-8-5Z" stroke="currentColor" stroke-width="1.4" /><circle cx="10" cy="10" r="2.2" stroke="currentColor" stroke-width="1.4" /><path v-if="visible" d="m3 3 14 14" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" /></svg>
      </button>
    </div>
  </UiField>
</template>

<style scoped>
.auth-field { gap: 5px; }
.auth-field :deep(label) { font-weight: 650; }
.auth-field :deep(.hint), .auth-field :deep(.error) { font-size: .79rem; }
.auth-input-wrap {
  display: flex;
  align-items: center;
  min-height: var(--auth-input-height, 46px);
  padding-inline-start: 12px;
  border: 1px solid var(--color-input-border);
  border-radius: 8px;
  background: var(--color-surface);
}
.auth-input-wrap:focus-within { border-color: var(--color-focus); box-shadow: 0 0 0 3px color-mix(in srgb, var(--color-focus) 23%, transparent); }
.auth-input-wrap--invalid { border-color: var(--color-danger); }
.auth-input-wrap > svg, .auth-visibility svg { flex: none; width: 18px; height: 18px; color: var(--color-text-secondary); }
.auth-input-wrap input { flex: 1; min-width: 0; min-height: calc(var(--auth-input-height, 46px) - 2px); padding: 7px 10px; border: 0; outline: 0; background: transparent; color: var(--color-text); font: inherit; font-size: var(--auth-input-font, 16px); }
.auth-input-wrap input::placeholder { color: var(--color-text-muted); }
.auth-visibility { display: grid; place-items: center; flex: none; width: 42px; min-height: 40px; padding: 0; border: 0; border-radius: 6px; background: transparent; cursor: pointer; }
.auth-visibility:hover:not(:disabled), .auth-visibility[aria-pressed='true'] { background: var(--color-primary-soft); }
.auth-visibility:disabled { opacity: .6; cursor: default; }
</style>
