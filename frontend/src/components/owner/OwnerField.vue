<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import UiField from '@/components/ui/UiField.vue'
import { formatMoney, formatMoneyUnits } from '@/lib/format'
import { formatUnitPrice } from '@/lib/unit-price'
import { currencyValidity, formatCurrencyInput, parseCurrencyInput } from '@/lib/currency-input'
const props = withDefaults(defineProps<{ modelValue: string | number; label: string; name: string; errors?: Record<string, string[]>; hint?: string; currency?: boolean; unitPrice?: boolean; required?: boolean; type?: string; maxLength?: number; min?: string; max?: string; step?: string; autocomplete?: string }>(), { type: 'text' })
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const id = useId()
const error = computed(() => props.errors?.[props.name]?.[0])
const precision = computed(() => props.unitPrice ? 4 : 2)
const moneyInput = ref<HTMLInputElement | null>(null), focused = ref(false), draft = ref(''), localError = ref('')
const inputHint = computed(() => props.currency ? [props.hint, 'Dấu chấm tách hàng nghìn, dấu phẩy cho phần lẻ.'].filter(Boolean).join(' ') : props.hint)
const normalized = computed(() => parseCurrencyInput(String(props.modelValue).replace('.', ','), precision.value))
const display = computed(() => focused.value ? draft.value : formatCurrencyInput(String(props.modelValue), precision.value))
let lastEmitted: string | undefined
function validate(value: string | null) {
  localError.value = currencyValidity(value, precision.value, props.min, props.max)
  moneyInput.value?.setCustomValidity(localError.value)
}
function focusAmount(event: FocusEvent) {
  const field = event.target as HTMLInputElement
  // Never rewrite an existing value on focus: the browser may already have
  // selected it for replacement/paste. Parse either grouped or plain text.
  draft.value = field.value
  focused.value = true
}
function changeAmount(event: Event) {
  draft.value = (event.target as HTMLInputElement).value
  const value = parseCurrencyInput(draft.value, precision.value)
  lastEmitted = value ?? draft.value
  validate(value)
  emit('update:modelValue', lastEmitted)
}
function blurAmount() {
  focused.value = false
  validate(parseCurrencyInput(draft.value, precision.value))
}
watch(() => [props.modelValue, props.currency, props.min, props.max, props.unitPrice], async () => {
  if (!props.currency) return
  if (focused.value && String(props.modelValue) === lastEmitted) return
  if (focused.value) draft.value = normalized.value === null ? String(props.modelValue) : normalized.value.replace('.', ',')
  await nextTick()
  validate(normalized.value)
}, { immediate: true })
const preview = computed(() => {
  if (!props.currency) return ''
  const formatted = (props.unitPrice ? formatUnitPrice : formatMoney)(String(props.modelValue))
  return formatted === '—' ? '' : formatted
})
const units = computed(() => preview.value ? formatMoneyUnits(String(props.modelValue)) : '')
</script>
<template>
  <UiField :id="id" :label="label" :error="error || (currency ? localError || undefined : undefined)" :hint="inputHint" :required="required" v-slot="{ describedBy, invalid }">
    <input v-if="currency" ref="moneyInput" :id="id" :name="name" class="ui-input currency-input" type="text" inputmode="decimal" :value="display" :required="required" maxlength="28" :aria-describedby="[describedBy, id + '-amount-preview'].filter(Boolean).join(' ')" :aria-invalid="invalid" autocomplete="off" @focus="focusAmount" @input="changeAmount" @blur="blurAmount" />
    <input v-else :id="id" :name="name" class="ui-input" :type="type" :value="modelValue" :required="required" :maxlength="maxLength" :min="min" :max="max" :step="step" :aria-describedby="describedBy" :aria-invalid="invalid" :autocomplete="autocomplete ?? (type === 'password' ? 'new-password' : 'off')" @input="emit('update:modelValue', ($event.target as HTMLInputElement).value)" />
    <output v-if="currency" :id="id + '-amount-preview'" :for="id" aria-live="off" class="amount-preview">
      <template v-if="preview">
        <strong>{{ preview }}</strong>
        <span v-if="units">{{ units }}</span>
      </template>
      <span v-else>Ví dụ {{ unitPrice ? '2500,5 → 2.500,5 ₫' : '150000 → 150.000 ₫' }}</span>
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
  padding: 5px 8px;
  border-radius: 6px;
  background: var(--color-primary-soft);
}
.currency-input { font-variant-numeric: tabular-nums; font-weight: 600; }

.amount-preview strong {
  color: var(--color-primary);
  font-size: 17px;
  font-variant-numeric: tabular-nums;
}
</style>
