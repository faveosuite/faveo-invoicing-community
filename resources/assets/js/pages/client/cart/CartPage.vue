<template>
  <div class="main shop pb-4">
    <div class="container pt-4">
      <!-- The page title, except on the empty cart: its centred card carries the heading there -->
      <h1 v-if="!(cartStore.items.length === 0 && !cartStore.loading && !cartStore.error)" class="page-title">{{ __('message.shopping_cart') }}</h1>

      <!-- Loading -->
      <div v-if="cartStore.loading && !cartStore.items.length" class="row justify-content-center py-3" role="status" aria-busy="true">
        <loader /><span class="visually-hidden">{{ __('message.cart_loading') }}</span>
      </div>

      <!-- Error -->
      <div v-else-if="cartStore.error"
           class="d-flex flex-column align-items-center justify-content-center text-center py-5">
        <i class="fas fa-exclamation-circle fa-3x text-danger mb-3 d-block" aria-hidden="true"></i>
        <p class="text-color-grey mb-4" role="alert">{{ cartStore.error }}</p>
        <router-link to="/store" class="btn btn-primary btn-modern btn-px-4 py-3">
          {{ __('message.browse_products') }}
        </router-link>
      </div>

      <!-- Empty -->
      <div v-else-if="cartStore.items.length === 0" class="py-4">
        <div class="empty-state">
          <span class="empty-state-icon" aria-hidden="true"><i class="fas fa-shopping-cart"></i></span>
          <h1 class="empty-state-title">{{ __('message.cart_empty_title') }}</h1>
          <p class="empty-state-text">{{ __('message.cart_empty_hint') }}</p>
          <RouterLink to="/store" class="btn btn-primary btn-modern btn-px-4">{{ __('message.browse_products') }}</RouterLink>
        </div>
      </div>

      <!-- Cart -->
      <div v-else class="pb-5">
        <!-- Back link at the top, as on checkout -->
        <RouterLink to="/store" class="co-link mb-3">
          <i class="fas fa-arrow-left" aria-hidden="true"></i>{{ __('message.cart_continue_shopping') }}
        </RouterLink>
        <div class="row g-4">
          <!-- Items -->
          <div class="col-lg-8">
            <section aria-labelledby="cart-h">
              <h2 id="cart-h" class="visually-hidden">{{ __('message.cart_your_cart') }}</h2>
              <!-- Said once, after a change that did more than asked (a new plan dropping add-ons) -->
              <p v-if="cartStore.notice" class="alert alert-info d-flex align-items-start gap-2 mb-3" role="status">
                <i class="fas fa-circle-info mt-1" aria-hidden="true"></i>
                <span class="flex-grow-1">{{ cartStore.notice }}</span>
                <button type="button" class="btn-close" :aria-label="__('message.close')" @click="cartStore.notice = null"></button>
              </p>
              <ul class="list-unstyled mb-0 cart-items">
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
          </div>

          <!-- Order summary -->
          <div class="col-lg-4">
            <aside class="co-card co-summary cart-summary" aria-labelledby="sum-h">
              <div class="co-card-header"><h2 id="sum-h" class="co-title">{{ __('message.cart_totals') }}</h2></div>
              <div class="co-card-body" :class="{ 'co-busy': cartStore.loading }" :aria-busy="cartStore.loading">
                <!-- Each plan: its period (before and after the offer), then its add-ons -->
                <div v-for="item in cartStore.items" :key="item.id" class="cart-sum-item">
                  <div class="fw-semibold text-color-dark text-break">{{ item.name }}<template v-if="item.quantity > 1"> × {{ item.quantity }}</template></div>
                  <div class="co-row">
                    <span>{{ item.period ? __('message.cart_period_line', { term: item.period }) : __('message.cart_base_plan') }}</span>
                    <span class="co-amt"><s v-if="item.plan_original_total" class="cart-sum-was">{{ symbol }}{{ item.plan_original_total }}</s>{{ symbol }}{{ item.plan_total }}</span>
                  </div>
                  <div v-if="addonCount(item)" class="co-row">
                    <span>{{ addonText(item) }}</span>
                    <span class="co-amt">+{{ symbol }}{{ item.extras_total }}</span>
                  </div>
                </div>
                <!-- Subtotal only differs from the total when a coupon takes something off -->
                <div v-if="hasDiscount" class="co-row">
                  <span>{{ __('message.subtotal') }}</span>
                  <span class="co-amt">{{ symbol }}{{ cartStore.subtotal }}</span>
                </div>
                <div v-if="hasDiscount" class="co-row is-discount">
                  <span>{{ __('message.coupon') }}: <strong>{{ cartStore.couponCode }}</strong></span>
                  <span class="co-amt">−{{ symbol }}{{ cartStore.couponDiscount }}</span>
                </div>
                <!-- The total is read out when it changes (quantity, coupon, removing a line) -->
                <div class="co-row is-total" aria-live="polite" aria-atomic="true">
                  <span>{{ __('message.total') }}</span>
                  <span class="co-amt">{{ symbol }}{{ cartStore.total }}</span>
                </div>
                <p v-if="cartStore.savings" class="cart-saving"><i class="fas fa-tag" aria-hidden="true"></i>{{ __('message.cart_you_save', { amount: symbol + cartStore.savings }) }}</p>
                <p class="co-note mb-3">{{ __('message.cart_tax_note') }}</p>
                <button type="button" class="btn btn-primary btn-modern w-100 py-3 checkout" @click="checkout">
                  <i class="fas fa-lock me-2" aria-hidden="true"></i>{{ __('message.proceed_checkout') }}
                </button>
              </div>
            </aside>
          </div>
        </div>

      </div>
    </div>

    <CartDomainModal :show="showDomainModal" :items="domainItems" :error="domainError"
                     @close="showDomainModal = false" @save="saveDomains" />

    <!-- Removing a plan takes its add-ons and settings with it: ask first -->
    <!-- Same confirm as every other delete in the panel (e.g. My Invoices) -->
    <Modal :showModal="!!removing" :onClose="() => (removingId = null)" :showCloseBtn="false">
      <template #title><h2 class="modal-title h5 fw-bold">{{ __('message.cart_remove_heading') }}</h2></template>
      <template #fields><p class="mb-0">{{ __('message.cart_remove_title', { name: removing?.name ?? '' }) }} {{ __('message.cart_remove_body') }}</p></template>
      <template #controls>
        <action-button action="cancel" @click="removingId = null" />
        <action-button action="delete" :label="__('message.cart_remove_confirm')" :loading="cartStore.loading" @click="confirmRemove" />
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import { useAlertStore } from '@/core/stores/alert'
import { __ } from '@/plugins/i18n'
import CartItemRow from '@/themes/porto/components/cart/CartItemRow.vue'
import CartDomainModal from '@/themes/porto/components/cart/CartDomainModal.vue'
import Modal from '@/themes/porto/components/common/Modal.vue'
import { useAuthStore } from '@/core/stores/auth'

const router     = useRouter()
const route      = useRoute()
const cartStore  = useCartStore()

// Removing the last item swaps the table for the short "empty" message — bring it into view
// instead of leaving the user scrolled down past it.
watch(() => cartStore.items.length === 0, (empty) => { if (empty) window.scrollTo({ top: 0 }) })
const alertStore = useAlertStore()
const authStore  = useAuthStore()

const symbol = computed(() => cartStore.currencySymbol)

// Money comes formatted ("1,000.00"): strip separators before comparing.
const hasDiscount = computed(() => (parseFloat(String(cartStore.couponDiscount).replace(/,/g, '')) || 0) > 0)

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

// How many add-ons a plan holds (order summary), in words: "Plan only" / "Plan + 1 add-on" / "Plan + 3 add-ons".
const addonCount = item => (item.extras ?? []).filter(e => e.quantity > 0).length
function addonText(item) {
  const n = addonCount(item)
  return n === 0 ? __('message.cart_plan_only') : n === 1 ? __('message.cart_plan_with_addon') : __('message.cart_plan_with_addons', { count: n })
}

// The plan waiting for the admin's "Remove" confirmation.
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

<style scoped>
.min-w-0 { min-width: 0; }
</style>
