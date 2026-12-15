<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import RequestTenantProfile from '@/components/owner/RequestTenantProfile.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { invitationLabels, joinLabels, type Invitation, type JoinStatus, type MembershipAccount, type MembershipSummary, type OwnerJoinRequest, type Paged, type TenantProfileDecision } from '@/types/property-onboarding'

type Section = 'requests' | 'invitations' | 'members'
type Decision = 'approved' | 'rejected'
type Confirmation = { title: string; description: string; method: 'put' | 'delete' | 'rotate'; invitation?: Invitation; url: string; decision?: Decision; request?: OwnerJoinRequest; result: string }

const route = useRoute()
const router = useRouter()
const focusedId = computed(() => typeof route.query.request_id === 'string' && /^[1-9]\d*$/.test(route.query.request_id) ? route.query.request_id : undefined)
const profileDecision = ref<TenantProfileDecision | null>(null)
const section = ref<Section>('requests')
const requestStatus = ref<JoinStatus | 'all'>('pending')
const requests = ref<Paged<OwnerJoinRequest> | null>(null)
const invitations = ref<Paged<Invitation> | null>(null)
const members = ref<MembershipAccount[]>([])
const summary = ref<MembershipSummary>()
const error = ref('')
const notice = ref('')
const loading = ref(false)
const saving = ref(false)
const days = ref(7)
const maxApprovals = ref(10)
const newCode = ref('')
const confirm = ref<Confirmation | null>(null)
const confirmError = ref('')
const inviteOpen = ref(false)
const details = ref<OwnerJoinRequest>()

let loadVersion = 0
onBeforeUnmount(() => { loadVersion++ })
async function load(page = 1, background = false) {
  const version = ++loadVersion
  if (!background) { loading.value = true; error.value = '' }
  const selected = section.value
  try {
    async function retrieve<T>(endpoint: string, params?: Record<string, unknown>) {
      const [result, overview] = await Promise.all([
        api.get<T>(endpoint, { params }),
        api.get<{ data: MembershipSummary }>('/owner/membership-summary'),
      ])
      if (version !== loadVersion) return
      summary.value = overview.data.data
      return result.data
    }

    if (selected === 'requests') {
      const result = await retrieve<Paged<OwnerJoinRequest>>('/owner/join-requests', { page, status: focusedId.value ? 'all' : requestStatus.value, request_id: focusedId.value })
      if (!result) return
      requests.value = result
    } else if (selected === 'invitations') {
      const result = await retrieve<Paged<Invitation>>('/owner/invitations', { page })
      if (!result) return
      invitations.value = result
    } else {
      const result = await retrieve<{ data: MembershipAccount[] }>('/properties/members')
      if (!result) return
      members.value = result.data
    }
    error.value = ''
  } catch (e) {
    if (version !== loadVersion) return
    const failure = toApiError(e)
    const accessLost = [401, 403, 404, 409].includes(failure.status)
    if (accessLost) {
      requests.value = null
      invitations.value = null
      members.value = []
      summary.value = undefined
      confirm.value = null
      details.value = undefined
      inviteOpen.value = false
      newCode.value = ''
    }
    if (!background || accessLost) error.value = failure.message
  } finally {
    if (version === loadVersion) loading.value = false
  }
}

function changeSection(next: Section) {
  if (loading.value || saving.value || next === section.value) return
  section.value = next
  notice.value = ''
  newCode.value = ''
  if (focusedId.value) void router.replace({ query: {} })
  else void load()
}

async function issue(replace?: Invitation) {
  if (saving.value || loading.value) return
  saving.value = true
  error.value = ''
  notice.value = ''
  newCode.value = ''
  try {
    await prepareCsrf()
    const path = replace ? '/owner/invitations/' + replace.id + '/rotate' : '/owner/invitations'
    const response = await api.post<{ data: Invitation & { code: string } }>(path, { days: days.value, max_approvals: maxApprovals.value })
    newCode.value = response.data.data.code
    notice.value = replace ? 'Đã thu hồi mã cũ và tạo mã mới.' : 'Đã tạo mã mời.'
    inviteOpen.value = false
    section.value = 'invitations'
    if (focusedId.value) {
      await router.replace({ query: {} })
      return
    }
    await load()
  } catch (e) {
    const failure = toApiError(e)
    error.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally {
    saving.value = false
  }
}

async function copyCode() {
  try {
    await navigator.clipboard.writeText(newCode.value)
    notice.value = 'Đã sao chép mã mời.'
  } catch {
    notice.value = 'Hãy chọn và sao chép mã trong ô bên dưới.'
  }
}

function decide(row: OwnerJoinRequest, decision: Decision) {
  const approve = decision === 'approved'
  profileDecision.value = null
  confirmError.value = ''
  confirm.value = {
    title: approve ? 'Duyệt yêu cầu tham gia?' : 'Từ chối yêu cầu tham gia?',
    description: approve
      ? 'Đối chiếu thông tin trước khi duyệt. Khách sẽ vào được khu trọ và hồ sơ được liên kết trong cùng lần lưu.'
      : 'Người này sẽ thấy yêu cầu đã bị từ chối. Tài khoản vẫn có thể sử dụng RentBase.',
    method: 'put', url: '/owner/join-requests/' + row.id, decision, request: approve ? row : undefined,
    result: approve ? 'Đã duyệt tài khoản và liên kết hồ sơ.' : 'Đã từ chối yêu cầu.',
  }
}

function revoke(kind: 'invite' | 'member', id: number) {
  confirmError.value = ''
  confirm.value = kind === 'invite'
    ? { title: 'Thu hồi mã mời?', description: 'Các yêu cầu chờ dùng mã này cần nhập mã mới. Thành viên đã được duyệt giữ quyền hiện tại.', method: 'delete', url: '/owner/invitations/' + id, result: 'Đã thu hồi mã mời.' }
    : { title: 'Thu hồi quyền thành viên?', description: 'Người này sẽ mất quyền vào khu và xem hóa đơn của khu. Hồ sơ thuê và lịch sử thu tiền vẫn được lưu.', method: 'delete', url: '/owner/members/' + id, result: 'Đã thu hồi quyền thành viên.' }
}

function confirmRotation(invitation: Invitation) {
  confirmError.value = ''
  confirm.value = {
    title: 'Đổi mã mời?',
    description: 'Mã cũ sẽ bị thu hồi. Các yêu cầu đang chờ cần nhập mã mới. Hạn và số lượt của mã mới lấy từ biểu mẫu phía trên.',
    method: 'rotate', invitation, url: '', result: '',
  }
}

async function submitDecision() {
  const action = confirm.value
  if (!action || saving.value || (action.request && profileDecision.value === null)) return
  if (action.method === 'rotate') {
    confirm.value = null
    await issue(action.invitation)
    return
  }
  saving.value = true
  confirmError.value = ''
  notice.value = ''
  try {
    await prepareCsrf()
    if (action.method === 'put') await api.put(action.url, { decision: action.decision, ...profileDecision.value })
    else await api.delete(action.url)
    confirm.value = null
    notice.value = action.result
    await load()
  } catch (e) {
    const failure = toApiError(e)
    confirmError.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally {
    saving.value = false
  }
}

watch(focusedId, () => { void load() }, { immediate: true })
useLiveRefresh('property', () => {
  if (loading.value || saving.value) return false
  const current = section.value === 'requests' ? requests.value : invitations.value
  return load(current?.meta.current_page, true)
})
</script>

<template>
  <section class="management-page onboarding-page">
    <header class="management-header onboarding-header">
      <div>
        <h1><WorkspaceIcon name="people" />Thành viên khu trọ</h1>
        <p>Gửi mã mời, duyệt yêu cầu và quản lý ai được vào khu này.</p>
      </div>
      <div class="button-row">
        <UiButton variant="secondary" :loading="loading" :disabled="saving" @click="load()"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
        <UiButton :disabled="saving || loading" aria-haspopup="dialog" @click="error = ''; inviteOpen = true"><WorkspaceIcon name="plus" />Gửi mã mời</UiButton>
      </div>
    </header>

    <div class="onboarding-toolbar">
    <div class="button-row section-switch" role="group" aria-label="Mục tiếp nhận">
      <UiButton :variant="section === 'requests' ? 'primary' : 'secondary'" :aria-pressed="section === 'requests'" :disabled="loading || saving" @click="changeSection('requests')">
        Yêu cầu tham gia<span v-if="summary" class="section-count">{{ summary.pending_requests }}</span>
      </UiButton>
      <UiButton :variant="section === 'invitations' ? 'primary' : 'secondary'" :aria-pressed="section === 'invitations'" :disabled="loading || saving" @click="changeSection('invitations')">Mã mời</UiButton>
      <UiButton :variant="section === 'members' ? 'primary' : 'secondary'" :aria-pressed="section === 'members'" :disabled="loading || saving" @click="changeSection('members')">Thành viên<span v-if="summary" class="section-count">{{ summary.active_members }}</span></UiButton>
    </div>
    <RouterLink v-if="section === 'requests' && focusedId" class="record-link" to="/owner/members">Xem mọi yêu cầu</RouterLink>
    <label v-else-if="section === 'requests'" class="filter-control"><span>Trạng thái yêu cầu</span>
      <select v-model="requestStatus" :disabled="loading || saving" @change="load()">
        <option value="pending">Chờ duyệt</option>
        <option value="approved">Đã duyệt</option>
        <option value="rejected">Đã từ chối</option>
        <option value="withdrawn">Đã rút</option>
        <option value="all">Tất cả</option>
      </select>
    </label>
    </div>
    <p v-if="error && !inviteOpen" class="form-error" role="alert">{{ error }}</p>
    <p v-if="notice" class="action-notice" role="status">{{ notice }}</p>
    <p v-if="loading" role="status" class="help-text">Đang tải…</p>

    <div v-if="section === 'requests'" class="onboarding-requests">
      <div class="onboarding-list" :aria-busy="loading">
        <UiPageState v-if="!loading && !error && !requests?.data.length" title="Không có yêu cầu ở trạng thái này." />
        <article v-for="row in loading ? [] : requests?.data" :key="row.id" class="member-request">
          <header class="record-top">
            <h2><span class="member-avatar" aria-hidden="true">{{ (row.full_name || row.username).trim().slice(0, 1).toLocaleUpperCase('vi') }}</span>{{ row.full_name || row.username }}</h2>
            <UiBadge :tone="row.status === 'pending' ? 'warning' : row.status === 'approved' ? 'success' : 'neutral'">{{ joinLabels[row.status] }}</UiBadge>
          </header>
          <div class="member-request-body">
            <dl class="member-facts">
              <div><WorkspaceIcon name="person" /><dt>Tên đăng nhập</dt><dd>{{ row.username }}</dd></div>
              <div><WorkspaceIcon name="phone" /><dt>Số điện thoại / liên hệ</dt><dd>{{ row.contact_phone || 'Chưa có' }}</dd></div>
              <div><WorkspaceIcon name="calendar" /><dt>Thời gian gửi</dt><dd>{{ formatDateTime(row.created_at) }}</dd></div>
              <div><WorkspaceIcon name="home" /><dt>Khu trọ đăng ký</dt><dd>{{ row.property_name }}</dd></div>
              <div v-if="row.invitation_suffix"><WorkspaceIcon name="ticket" /><dt>Mã mời sử dụng</dt><dd>Kết thúc bằng {{ row.invitation_suffix }}</dd></div>
            </dl>
            <p v-if="row.status === 'pending' && row.invitation_status !== 'active'" class="member-info member-info--warning"><WorkspaceIcon name="warning" />{{ invitationLabels[row.invitation_status] }}. Người gửi cần nhập mã mới trước khi được duyệt.</p>
            <p v-else-if="row.full_name && row.contact_phone" class="member-info"><WorkspaceIcon name="check-circle" />Đã cung cấp họ tên và số liên hệ.</p>
          </div>
          <footer class="member-request-actions">
            <div v-if="row.status === 'pending'" class="button-row">
              <UiButton :disabled="saving || loading || row.invitation_status !== 'active'" @click="decide(row, 'approved')"><WorkspaceIcon name="check-circle" />Duyệt tham gia</UiButton>
              <UiButton class="reject-member" variant="secondary" :disabled="saving || loading" @click="decide(row, 'rejected')">Từ chối</UiButton>
            </div>
            <RouterLink v-else-if="row.status === 'approved' && row.membership_status === 'approved'" :to="row.tenant_id ? '/owner/tenants/' + row.tenant_id : '/owner/tenants'" class="record-link">
              {{ row.tenant_id ? 'Xem hồ sơ đã liên kết' : 'Mở danh sách hồ sơ để liên kết' }} <WorkspaceIcon name="arrow-right" />
            </RouterLink>
            <UiButton class="member-detail" variant="ghost" aria-haspopup="dialog" @click="details = row">Xem hồ sơ chi tiết <WorkspaceIcon name="arrow-right" /></UiButton>
          </footer>
        </article>
        <OwnerPager v-if="requests && requests.meta.last_page > 1" :page="requests.meta.current_page" :last-page="requests.meta.last_page" :total="requests.meta.total" :loading="loading" @change="load" />
      </div>
      <aside v-if="summary" class="member-summary" aria-label="Thống kê thành viên khu trọ">
        <div><WorkspaceIcon name="invoice" /><strong>{{ summary.pending_requests }}</strong><span>yêu cầu chờ duyệt</span></div>
        <div><WorkspaceIcon name="people" /><strong>{{ summary.active_members }} thành viên</strong><span>đang có quyền vào khu</span></div>
        <div><WorkspaceIcon name="ticket" /><strong>{{ summary.active_invitations }} mã mời</strong><span>đang hoạt động</span></div>
      </aside>
    </div>

    <template v-else-if="section === 'invitations'">
      <form class="record-card invite-controls" @submit.prevent="issue()">
        <label>Hạn sử dụng (ngày)<input v-model.number="days" class="ui-input" type="number" min="1" max="30" required /></label>
        <label>Số lượt duyệt tối đa<input v-model.number="maxApprovals" class="ui-input" type="number" min="1" max="100" required /></label>
        <UiButton type="submit" :loading="saving" :disabled="loading">Tạo mã mời</UiButton>
      </form>
      <section v-if="newCode" class="record-card form-grid code-reveal">
        <h2>Mã mời mới</h2>
        <p class="help-text">Sao chép trước khi rời mục này. Mã đầy đủ chỉ hiển thị lúc tạo.</p>
        <input :value="newCode" class="ui-input" aria-label="Mã mời mới" readonly />
        <UiButton variant="secondary" @click="copyCode">Sao chép mã</UiButton>
      </section>
      <p v-if="!loading && !error && !invitations?.data.length" class="record-card">Chưa có mã mời nào.</p>
      <div v-else class="management-grid">
        <article v-for="invite in invitations?.data" :key="invite.id" class="record-card form-grid">
          <div class="record-top"><h2>Mã kết thúc bằng {{ invite.suffix }}</h2><UiBadge :tone="invite.status === 'active' ? 'success' : 'neutral'">{{ invitationLabels[invite.status] }}</UiBadge></div>
          <dl class="record-facts">
            <div><dt>Đã dùng</dt><dd>{{ invite.approvals }} / {{ invite.max_approvals }} lượt duyệt</dd></div>
            <div><dt>Hết hạn</dt><dd>{{ formatDateTime(invite.expires_at) }}</dd></div>
          </dl>
          <div v-if="invite.status !== 'revoked'" class="button-row">
            <UiButton variant="secondary" :disabled="saving || loading" @click="confirmRotation(invite)">Đổi mã</UiButton>
            <UiButton variant="ghost" :disabled="saving || loading" @click="revoke('invite', invite.id)">Thu hồi mã</UiButton>
          </div>
        </article>
      </div>
      <OwnerPager v-if="invitations && invitations.meta.last_page > 1" :page="invitations.meta.current_page" :last-page="invitations.meta.last_page" :total="invitations.meta.total" :loading="loading" @change="load" />
    </template>

    <template v-else>
      <p v-if="!loading && !error && !members.length" class="record-card">Chưa có thành viên được duyệt.</p>
      <div v-else class="management-grid">
        <article v-for="member in members" :key="member.id" class="record-card form-grid">
          <h2>{{ member.full_name || member.username }}</h2>
          <span class="help-text">{{ member.username }} <template v-if="member.contact_phone">· {{ member.contact_phone }}</template></span>
          <UiBadge :tone="member.tenant_id ? 'success' : 'neutral'">{{ member.tenant_id ? 'Đã liên kết hồ sơ thuê' : 'Chưa liên kết hồ sơ thuê' }}</UiBadge>
          <div class="button-row">
            <RouterLink class="record-link" :to="member.tenant_id ? '/owner/tenants/' + member.tenant_id : '/owner/tenants'">{{ member.tenant_id ? 'Xem hồ sơ' : 'Chọn hồ sơ thuê' }} →</RouterLink>
            <UiButton variant="secondary" :disabled="saving || loading" @click="revoke('member', member.id)">Thu hồi quyền</UiButton>
          </div>
        </article>
      </div>
    </template>

    <UiDialog :open="inviteOpen" title="Gửi mã mời" description="Tạo mã để sao chép và chia sẻ cho người thuê."
      @update:open="value => { if (!value && !saving) { inviteOpen = false; error = '' } }">
      <form class="form-grid onboarding-invite-form" @submit.prevent="issue()">
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <label>Hạn sử dụng (ngày)<input v-model.number="days" class="ui-input" type="number" min="1" max="30" required :disabled="saving" /></label>
        <label>Số lượt duyệt tối đa<input v-model.number="maxApprovals" class="ui-input" type="number" min="1" max="100" required :disabled="saving" /></label>
        <UiButton type="submit" :loading="saving">Tạo mã mời</UiButton>
      </form>
    </UiDialog>
    <UiDialog :open="Boolean(details)" :title="details ? details.full_name || details.username : 'Hồ sơ yêu cầu'"
      @update:open="value => { if (!value) details = undefined }">
      <dl v-if="details" class="record-facts">
        <div><dt>Tên đăng nhập</dt><dd>{{ details.username }}</dd></div>
        <div><dt>Số liên hệ</dt><dd>{{ details.contact_phone || 'Chưa có' }}</dd></div>
        <div><dt>Khu trọ đăng ký</dt><dd>{{ details.property_name }}</dd></div>
        <div><dt>Trạng thái</dt><dd>{{ joinLabels[details.status] }}</dd></div>
        <div><dt>Thời gian gửi</dt><dd>{{ formatDateTime(details.created_at) }}</dd></div>
        <div v-if="details.decided_at"><dt>Thời gian xử lý</dt><dd>{{ formatDateTime(details.decided_at) }}</dd></div>
        <div><dt>Hồ sơ thuê</dt><dd>{{ details.tenant_name || (details.tenant_id ? 'Đã liên kết' : 'Chưa liên kết') }}</dd></div>
      </dl>
      <template v-if="details?.tenant_id" #actions><RouterLink class="record-link" :to="'/owner/tenants/' + details.tenant_id">Mở hồ sơ thuê <WorkspaceIcon name="arrow-right" /></RouterLink></template>
    </UiDialog>
    <UiDialog :open="!!confirm" :title="confirm?.title ?? ''" :description="confirm?.description" @update:open="value => { if (!value && !saving) confirm = null }">
      <RequestTenantProfile v-if="confirm?.request" :key="confirm.request.id" v-model="profileDecision" source="registration"
        :contact-name="confirm.request.full_name" :contact-phone="confirm.request.contact_phone"
        :linked-id="confirm.request.tenant_id" :linked-phone="confirm.request.tenant_phone"
        :candidates="confirm.request.profile_candidates" :disabled="saving" />
      <p v-if="confirmError" class="form-error" role="alert">{{ confirmError }}</p>
      <template #actions>
        <UiButton variant="secondary" :disabled="saving" @click="confirm = null">Quay lại</UiButton>
        <UiButton :variant="confirm?.method === 'delete' ? 'danger' : 'primary'" :loading="saving" :disabled="!!confirm?.request && profileDecision === null" @click="submitDecision">Xác nhận</UiButton>
      </template>
    </UiDialog>
  </section>
</template>

<style scoped>
.onboarding-page { display: grid; gap: 18px; }
.onboarding-page > .onboarding-header { margin-bottom: 12px; align-items: center; }
.onboarding-header h1 { display: flex; align-items: center; gap: 10px; font-size: clamp(28px, 3vw, 35px); }
.onboarding-header h1 svg { width: .95em; height: .95em; }
.onboarding-page h2 { margin: 0; overflow-wrap: anywhere; }
.record-top, .invite-controls { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
.invite-controls { align-items: end; justify-content: start; }
.invite-controls label, .onboarding-invite-form label { display: grid; gap: 6px; }
.onboarding-toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; }
.onboarding-toolbar .ui-button, .onboarding-header .ui-button { min-height: 39px; padding: 6px 12px; }
.section-count { border-radius: 99px; padding: 0 6px; color: #23446e; background: #edf2f9; font-size: 11px; }
.filter-control { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; min-height: 39px; padding: 2px 8px 2px 10px; border: 1px solid var(--color-border); border-radius: 8px; background: #fff; color: var(--color-text-secondary); font-size: 13px; }
.filter-control select { min-height: 32px; padding: 3px; border: 0; color: var(--color-text); background: transparent; font: inherit; }
.onboarding-requests { display: grid; grid-template-columns: minmax(0,1fr) minmax(215px,270px); gap: 20px; align-items: start; }
.onboarding-list, .member-summary { display: grid; min-width: 0; gap: 12px; }
.member-request, .member-summary > div { min-width: 0; border: 1px solid var(--color-border); border-radius: 11px; background: #fff; }
.member-request > :is(header, footer), .member-request-body { padding: 18px 21px; }
.member-request > header { border-bottom: 1px solid var(--color-border); }
.member-request > header h2 { display: flex; align-items: center; gap: 10px; font-size: 20px; }
.member-request .ui-badge { max-width: 100%; border-radius: 99px; white-space: normal; }
.member-avatar { display: grid; place-items: center; width: 39px; height: 39px; flex: none; border-radius: 50%; color: #265289; background: #e3effc; font-size: 16px; font-weight: 700; }
.member-facts { display: grid; grid-template-columns: repeat(3, minmax(0,1fr)); gap: 14px 8px; margin: 0; }
.member-facts > div, .member-summary > div { display: grid; grid-template-columns: 34px minmax(0,1fr); gap: 1px 8px; align-items: center; }
.member-facts svg, .member-summary svg { grid-row: 1 / 3; width: 33px; height: 33px; padding: 7px; border-radius: 8px; color: #2e486b; background: #f2f5fa; }
.member-facts dt, .member-summary span { color: var(--color-text-secondary); font-size: 12px; }
.member-facts dd { grid-column: 2; margin: 0; font-size: 14px; font-weight: 550; overflow-wrap: anywhere; }
.member-summary > div { padding: 12px; }
.member-summary strong { font-size: 15px; }
.member-info { display: flex; align-items: center; gap: 8px; margin: 16px 0 0; padding: 9px 11px; border: 1px solid #c9e7d9; border-radius: 7px; color: #215e48; background: #edf8f2; font-size: 13px; }
.member-info--warning { border-color: #eedfaf; color: #6c5219; background: #fff8df; }
.member-request-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; border-top: 1px solid var(--color-border); }
.member-request-actions .member-detail { margin-left: auto; color: var(--color-text); }
.member-request-actions .reject-member { border-color: #dfb8b3; color: #873f37; }
.action-notice { margin: 0; padding: 12px 16px; background: var(--color-primary-soft); border-radius: var(--radius-control); }
.code-reveal input { max-width: 100%; font-family: monospace; }
.code-reveal button { justify-self: start; }
@media (max-width: 900px) {
  .onboarding-requests { grid-template-columns: minmax(0,1fr); gap: 13px; }
  .member-summary { grid-template-columns: repeat(auto-fit, minmax(min(100%,175px),1fr)); }
}
@media (max-width: 620px) {
  .member-facts { grid-template-columns: repeat(2, minmax(0,1fr)); }
  .member-request > :is(header, footer), .member-request-body { padding: 13px; }
  .onboarding-toolbar .ui-button, .onboarding-header .ui-button { min-height: 44px; }
}
@media (max-width: 450px) {
  .onboarding-toolbar .ui-button { padding-inline: 8px; gap: 5px; font-size: 12px; }
}
</style>
