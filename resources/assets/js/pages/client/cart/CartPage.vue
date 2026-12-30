<template>
  <div class="pb-6">
    <PageHeader :title="__('message.shopping_cart')" />

    <!-- Loading -->
<Skeleton v-if="cartStore.loading && !cartStore.items.length" class="grid items-start gap-5 lg:grid-cols-3">
      <div class="flex flex-col gap-4 lg:col-span-2"><Skeleton v-for="n in 2" :key="n" card title :lines="2" /></div>
      <Skeleton card title :lines="4" />
    </Skeleton>

    <!-- Error -->
    <StatusCard v-else-if="cartStore.error" icon="fas fa-exclamation-circle" :text="cartStore.error" alert
                to="/store" :linkLabel="__('message.browse_products')" />

    <!-- Empty -->
    <StatusCard v-else-if="cartStore.items.length === 0" icon="fas fa-shopping-cart" headingTag="h2"
                :title="__('message.cart_empty_title')" :text="__('message.cart_empty_hint')"
                to="/store" :linkLabel="__('message.browse_products')" />

    <!-- Cart -->
    <template v-else>
      <!-- Back link at the top, as on checkout -->
      <BackLink to="/store" :label="__('message.cart_continue_shopping')" />
      <div class="grid items-start gap-5 lg:grid-cols-3">
        <!-- Items -->
        <section class="min-w-0 lg:col-span-2" aria-labelledby="cart-h">
          <h2 id="cart-h" class="sr-only">{{ __('message.cart_your_cart') }}</h2>
          <!-- Said once, after a change that did more than asked (a new plan dropping add-ons) -->
          <output v-if="cartStore.notice" class="m-0 mb-3 flex items-start gap-2 rounded-md border border-solid border-brand-soft-rule bg-brand-soft px-3 py-2 text-[13px] text-ink-1">
            <mat-icon icon="fas fa-circle-info" class="mt-0.5 shrink-0 text-portal-header" />
            <span class="flex-1">{{ cartStore.notice }}</span>
            <button type="button" class="flex size-6 shrink-0 cursor-pointer items-center justify-center rounded border-0 bg-transparent text-ink-3 hover:text-ink-1"
                    :aria-label="__('message.close')" @click="cartStore.notice = null"><mat-icon icon="fas fa-xmark" /></button>
          </output>
          <ul class="m-0 flex flex-col gap-4 p-0">
            <CartItemRow
              v-for="item in cartStore.items"
              :key="item.id"
              :item="item"
              :busy="cartStore.loading"
              @remove="removingId = $event"
              @update="onUpdate"
              @plan="onUpdate"
            />
          </ul>
        </section>

        <!-- Order summary -->
        <OrderSummary :items="summaryItems" :symbol="symbol" :savings="cartStore.savings" :busy="cartStore.loading">
          <!-- The totals are read out when they change (quantity, coupon, removing a line) -->
          <div aria-live="polite" aria-atomic="true">
            <!-- Subtotal only differs from the total when a coupon takes something off -->
            <SummaryRow v-if="hasDiscount" :amount="symbol + cartStore.subtotal">{{ __('message.subtotal') }}</SummaryRow>
            <SummaryRow v-if="hasDiscount" kind="discount" :amount="`−${symbol}${cartStore.couponDiscount}`">
              {{ __('message.coupon') }}: <strong>{{ cartStore.couponCode }}</strong>
            </SummaryRow>
            <SummaryRow kind="total" :amount="symbol + cartStore.total">{{ __('message.total') }}</SummaryRow>
          </div>
          <template #footer>
            <p class="m-0 mt-3 mb-3 text-xs text-ink-3">{{ __('message.cart_tax_note') }}</p>
            <button type="button" data-checkout class="client-btn w-full" @click="checkout">
              <mat-icon icon="fas fa-lock" />{{ __('message.proceed_checkout') }}
            </button>
          </template>
        </OrderSummary>
      </div>
    </template>

    <CartDomainModal :show="showDomainModal" :items="domainItems" :error="domainError"
                     @close="showDomainModal = false" @save="saveDomains" />

    <!-- Removing a plan takes its add-ons and settings with it: ask first, like every other delete in the panel -->
    <modal v-if="removing" :showModal="!!removing" :onClose="() => (removingId = null)" :showCloseBtn="false">
      <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.cart_remove_heading') }}</h2></template>
      <template #fields><p class="m-0 text-sm text-ink-2">{{ __('message.cart_remove_title', { name: removing?.name ?? '' }) }} {{ __('message.cart_remove_body') }}</p></template>
      <template #controls>
        <button type="button" class="client-btn-alt" @click="removingId = null">{{ __('message.cancel') }}</button>
        <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="cartStore.loading" @click="confirmRemove">
          <mat-icon v-if="cartStore.loading" icon="fas fa-circle-notch fa-spin" />{{ __('message.cart_remove_confirm') }}
        </button>
      </template>
    </modal>
  </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { computed, onMounted, ref, watch } from 'vue'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { useRouter, useRoute } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import { useAlertStore } from '@/core/stores/alert'
import { __ } from '@/plugins/i18n'
import CartItemRow from './components/CartItemRow.vue'
import CartDomainModal from './components/CartDomainModal.vue'
import OrderSummary from './components/OrderSummary.vue'
import SummaryRow from './components/SummaryRow.vue'
import StatusCard from './components/StatusCard.vue'
import { cartSummaryLine } from './components/useCartLine'
import BackLink from './components/BackLink.vue'
import { useAuthStore } from '@/core/stores/auth'

const router     = useRouter()
const route      = useRoute()
const cartStore  = useCartStore()

// Removing the last item swaps the table for the short "empty" message — bring it into view
// instead of leaving the user scrolled down past it.
watch(() => cartStore.items.length === 0, (empty) => { if (empty) document.getElementById('main-content')?.scrollTo?.({ top: 0 }) })
const alertStore = useAlertStore()
const authStore  = useAuthStore()

const symbol = computed(() => cartStore.currencySymbol)

// Money comes formatted ("1,000.00"): strip separators before comparing.
const hasDiscount = computed(() => (Number.parseFloat(String(cartStore.couponDiscount).replaceAll(',', '')) || 0) > 0)

onMounted(async () => {
    // /pricing?id=… (redirected here) adds a product: the marketing site's pricing cards link here,
    // with plan= and cycle= when the visitor picked a plan, the same as ordering from the store.
    const { id: productId, plan, cycle } = route.query
    if (productId) {
        try {
            await cartStore.addItem({
                product_id: Number(productId),
                ...(plan ? { plan_id: Number(plan) } : {}),
                ...(['monthly', 'yearly', 'onetime'].includes(cycle) ? { billing_cycle: cycle } : {}),
            })
        } catch {
            await cartStore.fetchCart()
        }
        router.replace({ path: '/cart' })
    } else {
        await cartStore.fetchCart()
    }
})

// The summary's lines: period, then add-ons
const summaryItems = computed(() => cartStore.items.map(cartSummaryLine))

// The plan waiting for the customer's "Remove" confirmation.
const removingId = ref(null)
const removing = computed(() => cartStore.items.find(i => i.id === removingId.value) ?? null)
async function confirmRemove() {
  await cartStore.removeItem(removingId.value)
  removingId.value = null
}

// Products whose license is locked to a domain: asked in a modal before checkout.
const domainItems = computed(() => cartStore.items.filter(item => item.require_domain))
const showDomainModal = ref(false)

function checkout() {
  if (!authStore.isAuthenticated) {
    // Back to the cart after login (it handles the domain prompt before checkout).
    router.push({ path: '/login', query: { redirect: '/cart' } }).then(() => {
      alertStore.setAlert({
        message: __('message.please_login_to_checkout'),
        type: 'warning',
        component_name: 'client-page',
      })
    })
    return
  }
  if (domainItems.value.length) {
    showDomainModal.value = true
    return
  }
  router.push('/checkout')
}

// { [itemId]: domain } from the modal: save the changed ones, then continue. A refused domain
// stays in the modal (next to the fields), instead of swapping the whole cart for the error screen.
const domainError = ref('')
watch(showDomainModal, open => { if (open) domainError.value = '' })
async function saveDomains(domains) {
  domainError.value = ''
  for (const item of domainItems.value) {
    if (domains[item.id] === item.domain) continue
    await cartStore.updateItem(item.id, { domain: domains[item.id] })
    if (cartStore.error) {
      domainError.value = cartStore.error
      cartStore.error = null // the cart itself is unchanged: keep showing it
      return
    }
  }
  showDomainModal.value = false
  router.push('/checkout')
}

// A card's period picker and options emit { id, plan_id | quantity | extras }.
function onUpdate({ id, ...payload }) {
  cartStore.updateItem(id, payload)
}
</script>
