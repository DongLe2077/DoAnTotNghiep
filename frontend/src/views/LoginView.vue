<script setup lang="ts">
import { useConfirmWave } from '@/composables/useConfirmWave'
const { waveState, startWave, showSuccess } = useConfirmWave()
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '@/lib/api'
import { marketRedirect, safeRedirect } from '@/router/navigation'
import { useAuthStore } from '@/stores/auth'
import AuthPageFrame from '@/components/auth/AuthPageFrame.vue'
import AuthField from '@/components/auth/AuthField.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const username = ref('')
const password = ref('')
const helpOpen = ref(false)
const submitting = ref(false)
const fieldErrors = ref<Record<string, string[]>>({})
const errorMessage = ref('')
const errorBox = ref<HTMLElement | null>(null)
const retrySeconds = ref(0)
const registrationEnabled = ref(false)
onMounted(async () => {
  try {
    registrationEnabled.value = (await api.get<{ data: { enabled: boolean } }>('/auth/registration')).data.data.enabled
  } catch { /* An older backend can still serve the login screen. */ }
})
let retryTimer: ReturnType<typeof setInterval> | undefined

const notice = computed(() => {
  if (route.query.reason === 'password-changed') return 'Đã đổi mật khẩu thành công. Vui lòng đăng nhập bằng mật khẩu mới.'
  if (route.query.reason === 'session-expired') return 'Phiên đăng nhập đã kết thúc. Vui lòng đăng nhập lại để tiếp tục.'
  if (route.query.reason === 'logged-out') return 'Bạn đã đăng xuất an toàn.'
  return ''
})

function clearField(name: string) {
  delete fieldErrors.value[name]
}

function startRetryCountdown(seconds: number) {
  if (retryTimer) clearInterval(retryTimer)
  const deadline = Date.now() + Math.max(1, Math.ceil(seconds)) * 1000
  retrySeconds.value = Math.max(1, Math.ceil(seconds))
  retryTimer = setInterval(() => {
    retrySeconds.value = Math.max(0, Math.ceil((deadline - Date.now()) / 1000))
    if (!retrySeconds.value && retryTimer) clearInterval(retryTimer)
  }, 250)
}

async function submit() {
  if (waveState.value !== 'idle' || submitting.value || retrySeconds.value > 0) return
  errorMessage.value = ''
  fieldErrors.value = {}
  if (!username.value.trim()) fieldErrors.value.username = ['Vui lòng nhập tên đăng nhập.']
  if (!password.value) fieldErrors.value.password = ['Vui lòng nhập mật khẩu.']
  if (Object.keys(fieldErrors.value).length) return

  submitting.value = true
  startWave()
  try {
    const user = await auth.login(username.value.trim(), password.value)
    password.value = ''
    await showSuccess()
    const destination = safeRedirect(route.query.redirect, user.role)
    await router.replace(
      marketRedirect(route.query.redirect) ?? (user.needs_property ? '/properties'
        : user.properties && user.role === 'tenant' && destination === '/tenant' ? '/tenant/workspace' : destination),
    )
  } catch (error) {
    if (error instanceof ApiError) {
      fieldErrors.value = error.errors ?? {}
      errorMessage.value = error.status === 419
        ? 'Phiên bảo mật đã thay đổi. Vui lòng nhấn đăng nhập lại.'
        : error.message
      if (error.status === 429 && error.retryAfter) startRetryCountdown(error.retryAfter)
    } else {
      errorMessage.value = 'Chưa thể đăng nhập. Vui lòng thử lại.'
    }
    await nextTick()
    errorBox.value?.focus()
  } finally {
    submitting.value = false
  }
}

onBeforeUnmount(() => {
  password.value = ''
  if (retryTimer) clearInterval(retryTimer)
})
</script>

<template>
  <AuthPageFrame heading-id="login-heading">
    <h1 id="login-heading">Đăng nhập <span class="auth-sparkle" aria-hidden="true">✦</span></h1>
    <p class="auth-intro">Dùng tài khoản RentBase để tiếp tục.</p>

    <UiNotice v-if="notice" tone="success" class="login-notice">{{ notice }}</UiNotice>
    <div v-if="errorMessage" ref="errorBox" class="error-banner" role="alert" tabindex="-1">
      {{ errorMessage }}
      <span v-if="retrySeconds > 0" class="retry-countdown">Có thể thử lại sau {{ retrySeconds }} giây.</span>
    </div>

    <form class="login-form" novalidate :aria-busy="submitting" @submit.prevent="submit">
      <AuthField id="login-username" v-model="username" name="username" label="Tên đăng nhập" icon="person"
        autocomplete="username" placeholder="Nhập tên đăng nhập" :max-length="80" :disabled="submitting"
        :error="fieldErrors.username?.[0]" @update:model-value="clearField('username')" />
      <AuthField id="login-password" v-model="password" name="password" label="Mật khẩu" type="password"
        autocomplete="current-password" placeholder="Nhập mật khẩu" :max-length="255" :disabled="submitting"
        :error="fieldErrors.password?.[0]" @update:model-value="clearField('password')" />

      <button class="login-help" type="button" @click="helpOpen = true">Quên mật khẩu?</button>
      <UiButton class="auth-submit" type="submit" :confirm-state="waveState !== 'idle' ? waveState : submitting ? 'loading' : 'idle'" :disabled="retrySeconds > 0">
        {{ submitting ? 'Đang đăng nhập…' : retrySeconds > 0 ? `Thử lại sau ${retrySeconds} giây` : 'Đăng nhập' }}
        <WorkspaceIcon v-if="!submitting && !retrySeconds" name="arrow-right" />
      </UiButton>
    </form>

    <div v-if="registrationEnabled" class="login-options">
      <p>Chưa có tài khoản?</p>
      <div class="login-option-links">
        <RouterLink class="record-link" :to="{ name: 'register', query: { redirect: marketRedirect(route.query.redirect) ?? undefined } }"><WorkspaceIcon name="person" />Tạo tài khoản</RouterLink>
        <RouterLink class="record-link" to="/find-rooms"><WorkspaceIcon name="pin" />Tìm phòng trọ</RouterLink>
      </div>
    </div>
    <p v-else class="account-note">Cần hỗ trợ tài khoản? Hãy liên hệ chủ trọ.</p>

    <UiDialog v-model:open="helpOpen" title="Hỗ trợ mật khẩu">
      <p>Nếu bạn dùng tài khoản do chủ trọ cấp, hãy liên hệ chủ trọ để được hỗ trợ lấy lại quyền truy cập. Nếu bạn là chủ trọ, hãy liên hệ quản trị viên RentBase.</p>
      <template #actions><UiButton variant="secondary" @click="helpOpen = false">Đã hiểu</UiButton></template>
    </UiDialog>
  </AuthPageFrame>
</template>

<style scoped>
.auth-sparkle { color: #b77717; font-size: .63em; vertical-align: .17em; }
.login-form { display: grid; gap: 16px; }
.login-help { justify-self: end; margin-top: -10px; padding: 4px 0; border: 0; background: transparent; color: #254573; font: inherit; font-size: .84rem; text-align: end; cursor: pointer; }
.login-help:hover { text-decoration: underline; }
.login-notice, .error-banner { margin-bottom: 16px; }
.error-banner { padding: 12px 14px; border: 1px solid var(--color-danger); border-radius: 8px; color: var(--color-danger); background: var(--color-danger-soft); font-size: .88rem; }
.retry-countdown { display: block; margin-top: 6px; font-weight: 600; }
.login-options > p { display: flex; align-items: center; gap: 10px; margin: 18px 0 10px; color: var(--color-text-secondary); font-size: .82rem; }
.login-options > p::before, .login-options > p::after { content: ''; flex: 1; border-top: 1px solid var(--color-border); }
.login-option-links { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.login-option-links .record-link { display: flex; align-items: center; justify-content: center; gap: 6px; padding-inline: 6px; text-align: center; }
.account-note { margin: 14px 0 0; color: var(--color-text-secondary); font-size: .82rem; }
</style>
