<script setup lang="ts">
import { computed, useId } from 'vue'
import UiField from '@/components/ui/UiField.vue'
import { formatMoney, formatMoneyUnits } from '@/lib/format'
const props = withDefaults(defineProps<{ modelValue: string | number; label: string; name: string; errors?: Record<string, string[]>; hint?: string; currency?: boolean; required?: boolean; type?: string; maxLength?: number; min?: string; max?: string; step?: string; autocomplete?: string }>(), { type: 'text' })
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const id = useId()
const error = computed(() => props.errors?.[props.name]?.[0])
const preview = computed(() => {
  if (!props.currency) return ''
  const formatted = formatMoney(String(props.modelValue))
  return formatted === '—' ? '' : formatted
})
const units = computed(() => preview.value ? formatMoneyUnits(String(props.modelValue)) : '')
</script>
<template>
  <UiField :id="id" :label="label" :error="error" :hint="hint" :required="required" v-slot="{ describedBy, invalid }">
    <input :id="id" :name="name" class="ui-input" :type="type" :value="modelValue" :required="required" :maxlength="maxLength" :min="min" :max="max" :step="step" :aria-describedby="currency ? [describedBy, id + '-amount-preview'].filter(Boolean).join(' ') : describedBy" :aria-invalid="invalid" :autocomplete="autocomplete ?? (type === 'password' ? 'new-password' : 'off')" @input="emit('update:modelValue', ($event.target as HTMLInputElement).value)" />
    <output v-if="currency" :id="id + '-amount-preview'" :for="id" aria-live="off" class="amount-preview">
      <template v-if="preview">
        <strong>{{ preview }}</strong>
        <span v-if="units">{{ units }}</span>
      </template>
      <span v-else>Ví dụ 150000 → 150.000 ₫</span>
    </output>
  </UiField>
</template>

<style scoped>
.amount-preview {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px 10px;
  min-height: 24px;
  color: var(--color-text-secondary);
  font-size: 13px;
  overflow-wrap: anywhere;
}

.amount-preview strong {
  color: var(--color-primary);
  font-size: 17px;
  font-variant-numeric: tabular-nums;
}
</style>
