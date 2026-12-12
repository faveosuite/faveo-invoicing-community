<template>
  <!-- One plan: badges, name, price for the page's term, the order button, what you pay today /
       it renews at, then the admin's feature list. The highlighted product is the dark one.
       Always these 6 parts: they line up across cards on the grid's rows. -->
  <article class="store-card" :class="{ 'is-featured': product.highlighted }" :aria-labelledby="`plan-${product.id}`">
    <h2 :id="`plan-${product.id}`" class="store-card-name">{{ product.name }}</h2>
    <!-- Badges sit in the top corner, out of the rows, so a card without them loses no space -->
    <span v-if="product.highlighted || offerPct" class="store-card-tags">
      <span v-if="product.highlighted" class="store-card-tag store-card-tag-popular"><i class="fas fa-star" aria-hidden="true"></i>{{ __('message.store_most_popular') }}</span>
      <span v-if="offerPct" class="store-card-tag store-card-tag-offer">{{ __('message.store_off', { pct: offerPct }) }}</span>
    </span>
    <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
    <div class="store-card-lede" v-html="product.short_description || ''"></div>

    <div class="store-card-price">
      <!-- No page-wide term (the products sell different periods): this card picks its own -->
      <!-- appendToBody: the sliding card row would clip a list that opens inside it -->
      <DynamicSelect v-if="ownChoice" class="store-card-period" :name="`period-${product.id}`" :label="__('message.cart_period')"
                     :elements="periodOptions" :value="periodOptions.find(o => o.id === chosenId)"
                     :clearable="false" :searchable="false" appendToBody :onChange="o => o && (chosenId = o.id)" />
      <template v-if="product.button.type === 'contact'">
        <span class="store-card-amount">{{ __('message.custom_pricing') }}</span>
      </template>
      <template v-else-if="!plan || plan.free">
        <span class="store-card-amount">{{ __('message.free') }}</span>
      </template>
      <template v-else>
        <s v-if="shown.original" class="store-card-was">{{ currencySymbol }}{{ shown.original }}</s>
        <span class="store-card-amount tabular-nums">{{ currencySymbol }}{{ shown.amount }}</span>
        <span class="store-card-per">{{ shown.per }}</span>
      </template>
    </div>

    <!-- Contact Sales goes to another page: a real link (new tab, copyable) -->
    <a v-if="product.button.type === 'contact'" :href="product.button.url" target="_blank" rel="noopener"
       class="btn store-card-btn" :class="product.highlighted ? 'btn-primary' : 'btn-outline-primary'">{{ product.button.label }}</a>
    <button v-else type="button" class="btn store-card-btn" :class="product.highlighted ? 'btn-primary' : 'btn-outline-primary'"
            :disabled="cartStore.loading" @click="handleOrder">
      <!-- Spinner only on the card that was clicked; the others just wait -->
      <span v-if="adding" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
      {{ product.button.label }}
    </button>

    <p class="store-card-today">{{ todayLine }}</p>

    <!-- Features: the admin's list, with its hover explanations -->
    <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
    <div ref="descriptionEl" class="product-description store-card-features" v-html="product.description || ''"></div>
  </article>

  <!-- Cloud domain modal — uses the shared Modal component -->
  <Modal
    :showModal="showDomainModal"
    :onClose="() => { showDomainModal = false; domainError = '' }"
    :showCloseBtn="false"
    :closeOnBackdrop="true"
    classname="modal-md"
  >
    <template #title>
      <h2 class="modal-title h5 fw-bold">{{ __('message.cloud_heading') }}</h2>
    </template>

    <template #fields>
      <!-- Domain input -->
      <ClientField
        name="domain"
        :label="__('message.cloud_field_label')"
        :placeholder="__('message.cloud_domain')"
        :modelValue="domain"
        :error="domainError"
        autocomplete="off"
        :spellcheck="false"
        @update:modelValue="domain = $event; domainError = ''"
        @keyup.enter="onDomainConfirmed"
      >
        <template #append>
          <span class="input-group-text bg-primary text-white border-primary fw-semibold">
            .{{ cloudSubdomain }}
          </span>
        </template>
      </ClientField>

      <!-- Data center -->
      <DynamicSelect
        v-if="dataCenters.length"
        name="data_center_id"
        :label="__('message.choose_data_center')"
        :elements="dataCenters"
        :value="selectedDataCenter"
        :onChange="(val) => selectedDataCenter = val"
        :clearable="false"
        optionLabel="name"
      />
    </template>

    <template #controls>
      <action-button action="cancel" @click="showDomainModal = false; domainError = ''" />
      <action-button action="confirm" :label="__('message.add_to_cart')" :loading="modalLoading" @click="onDomainConfirmed" />
    </template>
  </Modal>
</template>

<script setup>
import {ref, computed, watch, onMounted, onBeforeUnmount, nextTick} from 'vue'
import { useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useCartStore } from '@/core/stores/cart'
import Modal from '../common/Modal.vue'
import ClientField from '../forms/ClientField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const props = defineProps({
  product:        { type: Object,  required: true },
  currencySymbol: { type: String,  default: '$' },
  cloudSubdomain: { type: String,  default: '' },
  dataCenters:    { type: Array,   default: () => [] },
  term:           { type: String,  default: null }, // the page's billing term ("1 Year"); null when there's none
})

const cartStore = useCartStore()
const router    = useRouter()

const descriptionEl      = ref(null)
const showDomainModal    = ref(false)
const modalLoading       = ref(false)
const domain             = ref('')
const domainError        = ref('')
const selectedDataCenter = ref(null)

function initTooltips() {
  // Lines with a hidden explanation (.tooltip-text): reachable by keyboard, so it opens on focus too
  descriptionEl.value?.querySelectorAll('.tooltip-text-hover').forEach(node => { if (node.tabIndex < 0) node.tabIndex = 0 })
  if (!descriptionEl.value || !globalThis.bootstrap?.Tooltip) return
  descriptionEl.value.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(node => {
    globalThis.bootstrap.Tooltip.getInstance(node)?.dispose()
    // Admin-authored spans: make them reachable so the tooltip also opens on keyboard focus.
    if (node.tabIndex < 0) node.tabIndex = 0
    const _tooltip = new globalThis.bootstrap.Tooltip(node, { customClass: 'porto-tooltip', offset: [0, 10] })
  })
}

function destroyTooltips() {
  descriptionEl.value?.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(node => {
    globalThis.bootstrap.Tooltip.getInstance(node)?.dispose()
  })
}

onMounted(() => nextTick(() => { initTooltips() }))
watch(() => props.product.description, () => nextTick(() => { initTooltips() }))
onBeforeUnmount(destroyTooltips)

// The page's term picks the plan when there is one (every product sells it). Without one, the card
// starts on its cheapest paid plan and, selling more than one period, offers its own choice.
const paidPlans = computed(() => props.product.plans.filter(p => !p.free))
const ownChoice = computed(() => !props.term && props.product.button.type !== 'contact' && paidPlans.value.length > 1)
const chosenId  = ref(props.product.fallback_plan_id)
const periodOptions = computed(() => paidPlans.value.map(p => ({ id: p.id, name: p.term })))
const plan = computed(() =>
  (props.term && props.product.plans.find(p => p.term === props.term))
  || props.product.plans.find(p => p.id === chosenId.value)
  || props.product.plans[0] || null)

// Longer terms read as a monthly price (like the original); the rest as the price for the term
const shown = computed(() => {
  const p = plan.value
  if (p.per_month) return { amount: p.per_month, original: p.original_per_month, per: __('message.store_per_mo') }
  if (p.one_time) return { amount: p.price, original: p.original, per: p.term }
  return { amount: p.price, original: p.original, per: /^1 month$/i.test(p.term) ? __('message.store_per_mo') : `/ ${p.term}` }
})

const offerPct = computed(() => (props.product.button.type === 'contact' ? 0 : plan.value?.offer_pct || 0))

// "You pay ₹X today for 1 Year. Renews at ₹Y." Free and contact-sales cards get their own line, so no card has a hole
const todayLine = computed(() => {
  const p = plan.value
  if (props.product.button.type === 'contact') return __('message.store_contact_today')
  if (!p || p.free) return __('message.store_free_today')
  const amount = `${props.currencySymbol}${p.price}`
  const today = p.one_time ? __('message.store_pay_today_once', { amount }) : __('message.store_pay_today', { amount, term: p.term })
  return p.renew ? `${today} ${__('message.store_renews_at', { amount: `${props.currencySymbol}${p.renew}` })}` : today
})

// The cart's billing-cycle value for a plan's term
function resolveCycle(p) {
  const term = (p?.term ?? '').toLowerCase()
  if (term.includes('year')) return 'yearly'
  if (term.includes('month')) return 'monthly'
  return 'onetime'
}

async function handleOrder() {
  if (props.product.is_cloud) {
    domain.value             = ''
    domainError.value        = ''
    selectedDataCenter.value = props.dataCenters[0] ?? null
    showDomainModal.value    = true
    return
  }

  await addToCart()
}

const adding = ref(false)
async function addToCart(domain = null, dataCenterId = null) {
  if (adding.value) return false // Enter / double-click while the first add is running
  adding.value = true
  const chosen    = plan.value
  const productId = props.product.button.product_id ?? props.product.id

  try {
    await cartStore.addItem({
      product_id:     productId,
      plan_id:        chosen?.id ?? null,
      quantity:       1,
      // No agents: the server uses the plan's own count (what its price covers).
      billing_cycle:  resolveCycle(chosen),
      ...(domain       ? { domain }                         : {}),
      ...(dataCenterId ? { data_center_id: dataCenterId }   : {}),
    })
    router.push('/cart')
    return true
  } catch (e) {
    // Field errors (e.g. domain taken) come back as { domain: '…' }; show them on the domain field.
    const msg = e?.response?.data?.message
    if (domain) domainError.value = msg?.domain ?? (typeof msg === 'string' ? msg : __('message.something_went_wrong'))
    return false
  } finally {
    adding.value = false
  }
}

async function onDomainConfirmed() {
  if (modalLoading.value) return
  domain.value = domain.value.trim()
  if (! domain.value) {
    domainError.value = __('message.deploy_domain_required')
    return
  }
  if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/i.test(domain.value)) {
    domainError.value = __('message.domain_alphanumeric_hyphen_only')
    return
  }
  modalLoading.value = true
  try {
    if (await addToCart(domain.value, selectedDataCenter.value?.id ?? null)) {
      showDomainModal.value = false
    }
  } finally {
    modalLoading.value = false
  }
}
</script>

<style scoped>
/* Admin feature list: small check rows; on the dark card the text turns light */
:deep(.product-description ul) { margin: 0; padding: 0; }
:deep(.product-description ul li) {
  position: relative;
  padding: .3rem 0 .3rem 1.6rem;
  list-style: none;
  color: var(--c-ink);
  font-size: .9rem;
  line-height: 1.45;
}
:deep(.product-description ul li)::before {
  content: "\f00c";
  position: absolute;
  top: .4rem;
  left: 0;
  font-family: "Font Awesome 7 Free", sans-serif;
  font-size: .8rem;
  font-weight: 900;
  color: var(--c-success);
}
:deep(.product-description ul li [data-bs-toggle="tooltip"]) {
  cursor: help;
  text-decoration: underline dotted;
  text-underline-offset: 3px;
}
.is-featured :deep(.product-description ul li) { color: #e5e9f0; }
/* The card's own period choice sits above its price, on a line of its own */
.store-card-period { display: flex; align-items: center; gap: .5rem; flex-basis: 100%; margin-bottom: .75rem !important; }
.store-card-period :deep(.form-label) { margin: 0 !important; font-size: .8125rem; font-weight: 600; color: var(--c-muted) !important; }
.store-card-period :deep(.v-select) { flex: 1; min-width: 0; max-width: 10rem; }
.is-featured .store-card-period :deep(.form-label) { color: #cbd5e1 !important; }
.is-featured :deep(.product-description ul li)::before { color: #6ee7b7; }
</style>

<style>
.porto-tooltip .tooltip-inner {
  color: #fff;
  border-radius: 4px;
  padding: 8px 14px;
  font-size: 1rem;
  line-height: 1.5;
  max-width: 300px;
  text-align: left;
}
</style>
