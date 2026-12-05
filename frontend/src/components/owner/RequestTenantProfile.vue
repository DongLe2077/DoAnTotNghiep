<script setup lang="ts">
import { computed, ref, useId, watch, watchEffect } from 'vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import type { TenantProfileCandidate, TenantProfileDecision } from '@/types/property-onboarding'

const props = defineProps<{
  contactName: string | null
  contactPhone: string | null
  source: 'registration' | 'request'
  linkedId?: number | null
  linkedName?: string | null
  linkedPhone?: string | null
  candidates?: TenantProfileCandidate[]
  disabled?: boolean
}>()
const decision = defineModel<TenantProfileDecision | null>({ required: true })
const groupName = useId()
const choice = ref<number | 'separate' | null>(null)
const manualIds = ref<number[]>([])
const manualProfile = ref<TenantProfileCandidate>()
const useRequestPhone = ref(false)
const phoneLabel = computed(() => props.source === 'registration' ? 'Số đăng ký' : 'Số khách gửi')
const canCreate = computed(() => Boolean(props.contactName?.trim() && props.contactPhone?.trim()))
const candidates = computed(() => props.candidates ?? [])
const hasCandidates = computed(() => candidates.value.length > 0)
const showPicker = computed(() => !props.linkedId && (
  (!hasCandidates.value && props.source === 'request') ||
  (!canCreate.value && !candidates.value.some(profile => !profile.linked_to_other_account))
))
const selectedProfile = computed(() => {
  if (props.linkedId) {
    return { id: props.linkedId, phone_number: props.linkedPhone, linked_to_other_account: false }
  }
  if (showPicker.value && manualProfile.value && manualIds.value.includes(manualProfile.value.id)) return manualProfile.value
  return candidates.value.find(profile => profile.id === choice.value)
})
const hasDifferentPhone = computed(() => Boolean(
  selectedProfile.value && !selectedProfile.value.linked_to_other_account &&
  props.contactPhone && props.contactPhone.trim() !== (selectedProfile.value.phone_number ?? '').trim(),
))

function onManualChoice(profile: Record<string, unknown>) {
  manualProfile.value = {
    id: Number(profile.id),
    full_name: String(profile.full_name),
    phone_number: typeof profile.phone_number === 'string' ? profile.phone_number : null,
    linked_to_other_account: Boolean(profile.account),
  }
}

watch(() => [selectedProfile.value?.id, selectedProfile.value?.phone_number, props.contactPhone], () => {
  useRequestPhone.value = false
}, { flush: 'sync' })

watchEffect(() => {
  const profile = selectedProfile.value
  if (profile) {
    decision.value = profile.linked_to_other_account ? null : {
      ...(props.linkedId ? {} : { tenant_id: profile.id }),
      ...(hasDifferentPhone.value && useRequestPhone.value ? { use_request_phone: true } : {}),
    }
  } else if (choice.value === 'separate' && canCreate.value) {
    decision.value = { create_separate_profile: true }
  } else {
    decision.value = !hasCandidates.value && canCreate.value ? {} : null
  }
})
</script>

<template>
  <fieldset class="request-profile" :disabled="disabled">
    <legend>Hồ sơ người thuê</legend>
    <dl class="profile-facts">
      <div><dt>Họ tên {{ source === 'registration' ? 'đăng ký' : 'khách gửi' }}</dt><dd>{{ contactName || 'Chưa có' }}</dd></div>
      <div><dt>{{ phoneLabel }}</dt><dd>{{ contactPhone || 'Chưa có' }}</dd></div>
    </dl>
    <template v-if="linkedId">
      <p class="help-text">Hệ thống sẽ dùng hồ sơ đã liên kết với tài khoản này.</p>
      <RouterLink class="record-link" :to="'/owner/tenants/' + linkedId">{{ linkedName || 'Xem hồ sơ đã liên kết' }}</RouterLink>
    </template>
    <template v-else>
      <template v-if="hasCandidates">
        <p class="help-text">Có hồ sơ cùng tên hoặc số điện thoại. Hãy đối chiếu và chọn hồ sơ đúng. Nếu đây là người khác, chọn tạo hồ sơ riêng.</p>
        <div class="profile-choices">
          <label v-for="profile in candidates" :key="profile.id">
            <input v-model="choice" type="radio" :name="groupName" :value="profile.id" :disabled="profile.linked_to_other_account" />
            <span>{{ profile.full_name }} · {{ profile.phone_number || 'Chưa có số điện thoại' }}<small v-if="profile.linked_to_other_account">Đã liên kết tài khoản khác</small></span>
          </label>
          <label v-if="canCreate">
            <input v-model="choice" type="radio" :name="groupName" value="separate" />
            <span>Tạo hồ sơ riêng từ thông tin trên</span>
          </label>
        </div>
      </template>
      <p v-else-if="canCreate && !selectedProfile" class="help-text">Hệ thống sẽ tạo và liên kết hồ sơ từ thông tin trên.</p>
      <p v-if="!canCreate" class="help-text">Chưa đủ họ tên và số điện thoại để tạo hồ sơ. Hãy chọn hồ sơ có sẵn.</p>
      <template v-if="showPicker">
        <details v-if="canCreate">
          <summary>Chọn hồ sơ có sẵn</summary>
          <RemotePicker v-model="manualIds" path="/tenants" label-key="full_name" label="Tìm hồ sơ của khách" @choose="onManualChoice" />
        </details>
        <RemotePicker v-else v-model="manualIds" path="/tenants" label-key="full_name" label="Tìm hồ sơ của người gửi" @choose="onManualChoice" />
        <p v-if="selectedProfile?.linked_to_other_account" class="form-error" role="alert">Hồ sơ này đã liên kết tài khoản khác. Hãy chọn hồ sơ khác hoặc bỏ chọn.</p>
      </template>
    </template>
    <template v-if="hasDifferentPhone">
      <dl class="profile-facts">
        <div><dt>Số trong hồ sơ</dt><dd>{{ selectedProfile?.phone_number || 'Chưa có' }}</dd></div>
      </dl>
      <label class="profile-phone-choice"><input v-model="useRequestPhone" type="checkbox" /> Cập nhật số trong hồ sơ theo số {{ source === 'registration' ? 'đăng ký' : 'khách gửi' }}</label>
      <p v-if="!useRequestPhone" class="help-text">Số điện thoại trong hồ sơ sẽ được giữ nguyên.</p>
    </template>
  </fieldset>
</template>

<style scoped>
.request-profile { display: grid; gap: 10px; margin: 0; padding: 0; border: 0; min-width: 0; }
.request-profile legend { padding: 0; margin-bottom: 8px; font-weight: 650; }
.request-profile p { margin: 0; }
.profile-facts { display: grid; gap: 4px; margin: 0; }
.profile-facts div { display: flex; flex-wrap: wrap; column-gap: 12px; justify-content: space-between; }
.profile-facts dt, .profile-choices small { color: var(--color-text-secondary); }
.profile-facts dd { margin: 0; font-weight: 650; overflow-wrap: anywhere; }
.profile-choices { display: grid; gap: 4px; }
.profile-choices label, .profile-phone-choice { display: flex; align-items: baseline; gap: 8px; padding-block: 6px; }
.profile-choices small { display: block; }
.request-profile summary { cursor: pointer; }
</style>
