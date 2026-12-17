<script setup lang="ts">
import { computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import PayosInvoiceCheckout from '@/components/billing/PayosInvoiceCheckout.vue'
import { useTenantResource } from '@/composables/useTenantApi'
import type { Invoice } from '@/types/billing'

const route = useRoute()
const invoicePath = computed(() => `/tenant/invoices/${route.params.id}`)
const { data: invoice, loading, error, status, load, refresh } =
  useTenantResource<Invoice>(() => `/invoices/${route.params.id}`, false)
const billingPeriod = computed(() => {
  const month = invoice.value?.billing_month
  return month ? `${month.slice(5, 7)}/${month.slice(0, 4)}` : null
})

watch(() => route.params.id, load, { immediate: true })
</script>

<template>
  <section class="management-page checkout-page">
    <PageReturnLink :to="invoicePath">chi tiết hóa đơn</PageReturnLink>
    <header class="management-header">
      <div>
        <h1>Thanh toán hóa đơn</h1>
        <p v-if="invoice">
          Phòng {{ invoice.room.room_number }} · {{ invoice.invoice_number }}<template v-if="billingPeriod"> · Kỳ {{ billingPeriod }}</template>
        </p>
      </div>
    </header>
    <UiPageState v-if="loading" kind="loading" title="Đang tải hóa đơn…" />
    <UiPageState v-else-if="error" :kind="status === 404 ? 'not-found' : 'error'" :description="error">
      <UiButton v-if="status !== 404" variant="secondary" @click="load">Tải lại</UiButton>
    </UiPageState>
    <PayosInvoiceCheckout v-else-if="invoice" :key="invoice.id" :invoice="invoice" standalone @confirmed="refresh" />
  </section>
</template>

<style scoped>
.checkout-page { max-width: 58rem; margin-inline: auto; }
</style>
