<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import AuthPageFrame from '@/components/auth/AuthPageFrame.vue'
import AuthField from '@/components/auth/AuthField.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, toApiError } from '@/lib/api'
import { marketRedirect } from '@/router/navigation'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const enabled = ref(false)
const checked = ref(false)
const busy = ref(false)
const error = ref('')
const fields = ref<Record<string, string[]>>({})
const form = reactive({ full_name: '', contact_phone: '', username: '', password: '', password_confirmation: '' })

const errorBox = ref<HTMLElement | null>(null)
const loginLink = computed(() => ({ name: 'login', query: { redirect: marketRedirect(route.query.redirect) ?? undefined } }))

async function checkRegistration() {
  checked.value = false
  error.value = ''
  try {
    const result = await api.get<{ data: { enabled: boolean } }>('/auth/registration')
    enabled.value = result.data.data.enabled
  } catch (e) {
    error.value = toApiError(e).message
  } finally {
    checked.value = true
  }
}
onMounted(checkRegistration)

async function register() {
  if (busy.value || !enabled.value) return
  error.value = ''
  fields.value = {}
  busy.value = true
  try {
    await auth.register({ ...form, contact_phone: form.contact_phone.replace(/\s/g, '') })
    form.password = ''
    form.password_confirmation = ''
    await router.replace(marketRedirect(route.query.redirect) ?? '/properties')
  } catch (e) {
    const failure = toApiError(e)
    error.value = failure.message
    fields.value = failure.errors
    await nextTick()
    errorBox.value?.focus()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AuthPageFrame heading-id="register-title" compact>
    <h1 id="register-title">Tạo tài khoản</h1>
    <p class="auth-intro">Tạo tài khoản để tìm phòng hoặc tham gia khu trọ bằng mã mời của chủ trọ.</p>
    <p v-if="error" ref="errorBox" class="register-error" role="alert" tabindex="-1">{{ error }}</p>
    <p v-if="!checked" role="status">Đang mở biểu mẫu đăng ký…</p>
    <template v-else-if="!enabled">
      <UiButton v-if="error" variant="secondary" @click="checkRegistration">Thử lại</UiButton>
      <p v-else>Bản đang chạy chưa mở đăng ký tài khoản mới.</p>
    </template>
    <form v-else class="register-form" :aria-busy="busy" @submit.prevent="register">
      <fieldset :disabled="busy">
        <AuthField id="register-name" v-model="form.full_name" name="full_name" label="Họ và tên" icon="person"
          autocomplete="name" placeholder="Nhập họ và tên của bạn" :max-length="150" show-required :error="fields.full_name?.[0]" />
        <AuthField id="register-phone" v-model="form.contact_phone" name="contact_phone" label="Số điện thoại" type="tel" icon="phone"
          autocomplete="tel" placeholder="Nhập số điện thoại (VD: 0905…)" :max-length="20" show-required :error="fields.contact_phone?.[0]" />
        <AuthField id="register-username" v-model="form.username" name="username" label="Tên đăng nhập" icon="person"
          autocomplete="username" placeholder="Nhập tên đăng nhập mong muốn" :min-length="4" :max-length="80"
          hint="Từ 4 ký tự, dùng chữ không dấu, số, dấu chấm hoặc gạch." show-required :error="fields.username?.[0]" />
        <AuthField id="register-password" v-model="form.password" name="password" label="Mật khẩu" type="password"
          autocomplete="new-password" placeholder="Nhập mật khẩu (tối thiểu 8 ký tự)" :min-length="8" :max-length="72"
          show-required :error="fields.password?.[0]" />
        <AuthField id="register-password-confirmation" v-model="form.password_confirmation" name="password_confirmation"
          label="Nhập lại mật khẩu" type="password" autocomplete="new-password" placeholder="Nhập lại mật khẩu vừa tạo"
          :max-length="72" visibility-label="mật khẩu xác nhận" show-required :error="fields.password_confirmation?.[0]" />
      </fieldset>
      <UiButton class="auth-submit" type="submit" :loading="busy">Đăng ký tài khoản <WorkspaceIcon v-if="!busy" name="arrow-right" /></UiButton>
    </form>
    <p class="registration-login">Đã có tài khoản? <RouterLink :to="loginLink">Đăng nhập ngay</RouterLink></p>
  </AuthPageFrame>
</template>

<style scoped>
.register-form { --auth-input-height: 38px; --auth-input-font: 14px; display: grid; gap: 12px; }
.register-form fieldset { display: grid; gap: 10px; min-width: 0; margin: 0; padding: 0; border: 0; }
.register-form :deep(.auth-visibility) { min-height: 36px; }
.register-error { margin: 0 0 14px; color: var(--color-danger); }
.registration-login { margin: 14px 0 0; color: var(--color-text-secondary); font-size: .85rem; text-align: center; }
.registration-login a { color: var(--color-primary); font-weight: 650; text-underline-offset: .16em; }
@media (max-width: 620px) {
  .register-form { --auth-input-height: 44px; --auth-input-font: 16px; }
}
</style>
