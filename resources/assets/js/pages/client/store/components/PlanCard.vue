<template>
  <!-- One plan: badges, name, price for the page's term, the order button, what you pay today /
       it renews at, then the admin's feature list. The highlighted product gets the brand border.
       Always these 6 parts: they line up across cards on the carousel's rows (subgrid). -->
  <article class="relative row-span-6 grid min-w-0 snap-start grid-rows-subgrid content-start rounded-lg border-solid bg-surface px-6 pt-10 pb-7 text-ink-2"
           :class="product.highlighted ? 'border-2 border-portal-header shadow-lg' : 'border border-rule-soft'"
           :aria-labelledby="`plan-${product.id}`">
    <h2 :id="`plan-${product.id}`" class="m-0 mb-1.5 text-[22px] leading-tight font-bold text-ink-1">{{ product.name }}</h2>
    <!-- Badges sit in the top corner, out of the rows, so a card without them loses no space -->
    <span v-if="product.highlighted || offerPct" class="store-card-tags absolute end-4 top-3 flex gap-1">
      <span v-if="product.highlighted" :class="[tag, 'bg-portal-header text-portal-btn-fg']"><mat-icon icon="fas fa-star" />{{ __('message.store_most_popular') }}</span>
      <span v-if="offerPct" class="store-card-tag-offer" :class="[tag, 'bg-state-bad text-white']">{{ __('message.store_off', { pct: offerPct }) }}</span>
    </span>
    <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
    <div class="mb-4 text-sm leading-normal [&>*]:m-0" v-html="product.short_description || ''"></div>

    <div class="mb-5 flex flex-wrap content-end items-baseline gap-x-1.5">
      <!-- No page-wide term (the products sell different periods): this card picks its own -->
      <!-- appendToBody: the sliding card row would clip a list that opens inside it -->
      <dynamic-select v-if="ownChoice" class="store-card-period basis-full" panel="client" :name="`period-${product.id}`" :label="__('message.cart_period')"
                      :elements="periodOptions" :value="periodOptions.find(o => o.id === chosenId)"
                      :clearable="false" :searchable="false" appendToBody :onChange="o => o && (chosenId = o.id)" />
      <span v-if="product.button.type === 'contact'" :class="amount">{{ __('message.custom_pricing') }}</span>
      <span v-else-if="!plan || plan.free" :class="amount">{{ __('message.free') }}</span>
      <template v-else>
        <s v-if="shown.original" class="store-card-was basis-full text-sm text-ink-4">{{ currencySymbol }}{{ shown.original }}</s>
        <span :class="amount">{{ currencySymbol }}{{ shown.amount }}</span>
        <span class="text-[16px] text-ink-3">{{ shown.per }}</span>
      </template>
    </div>

    <!-- Contact Sales goes to another page: a real link (new tab, copyable) -->
    <a v-if="product.button.type === 'contact'" :href="product.button.url" target="_blank" rel="noopener"
       :class="[btn, 'no-underline']">{{ product.button.label }}</a>
    <button v-else type="button" :class="btn" :disabled="cartStore.loading" @click="handleOrder">
      <!-- Spinner only on the card that was clicked; the others just wait -->
      <mat-icon v-if="adding" icon="fas fa-circle-notch fa-spin" />
      {{ product.button.label }}
    </button>

    <p class="store-card-today m-0 mt-3 text-[13px] leading-normal text-ink-3">{{ todayLine }}</p>

    <!-- Features: the admin's list. A line with a hidden explanation (.tooltip-text) opens it on hover and focus. -->
    <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
    <div ref="descriptionEl" class="mt-5 border-0 border-t border-solid border-rule-soft pt-5 text-sm text-ink-1
                [&_ul]:m-0 [&_ul]:p-0 [&_li]:relative [&_li]:list-none [&_li]:py-1 [&_li]:ps-6 [&_li]:leading-snug
                [&_li]:before:absolute [&_li]:before:start-0 [&_li]:before:top-1.5 [&_li]:before:font-['Font_Awesome_7_Free'] [&_li]:before:text-xs [&_li]:before:font-black [&_li]:before:text-state-ok [&_li]:before:content-['\f00c']
                [&_[title]]:cursor-help [&_[title]]:underline [&_[title]]:decoration-dotted [&_[title]]:underline-offset-[3px]
                [&_.tooltip-text-hover]:relative [&_.tooltip-text-hover]:cursor-help [&_.tooltip-text-hover]:underline [&_.tooltip-text-hover]:decoration-dotted [&_.tooltip-text-hover]:decoration-ink-4 [&_.tooltip-text-hover]:underline-offset-[3px]
                [&_.tooltip-text]:absolute [&_.tooltip-text]:start-0 [&_.tooltip-text]:bottom-[calc(100%+8px)] [&_.tooltip-text]:z-[5] [&_.tooltip-text]:hidden [&_.tooltip-text]:w-[min(260px,70vw)] [&_.tooltip-text]:rounded-md [&_.tooltip-text]:bg-ink-1 [&_.tooltip-text]:px-3 [&_.tooltip-text]:py-2 [&_.tooltip-text]:text-xs [&_.tooltip-text]:font-normal [&_.tooltip-text]:text-surface [&_.tooltip-text]:no-underline [&_.tooltip-text]:shadow-lg
                [&_.tooltip-text-hover:hover_.tooltip-text]:block [&_.tooltip-text-hover:focus-visible_.tooltip-text]:block"
         v-html="product.description || ''"></div>
  </article>

  <!-- Cloud products: the site name and data center come first, then the cart -->
  <modal :showModal="showDomainModal" :onClose="closeDomainModal" :showCloseBtn="false">
    <template #title>
      <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.cloud_heading') }}</h2>
    </template>

    <template #fields>
      <CloudDomainField v-model="domain" :subdomain="cloudSubdomain" :error="domainError"
                        @update:modelValue="domainError = ''" @enter="onDomainConfirmed" />

      <dynamic-select v-if="dataCenters.length" name="data_center_id" panel="client" :label="__('message.choose_data_center')"
                      :elements="dataCenters" :value="selectedDataCenter" :onChange="(val) => selectedDataCenter = val"
                      :clearable="false" optionLabel="name" />
    </template>

    <template #controls>
      <button type="button" class="client-btn-alt" @click="closeDomainModal">{{ __('message.cancel') }}</button>
      <button type="button" class="client-btn" :disabled="modalLoading" @click="onDomainConfirmed">
        <mat-icon v-if="modalLoading" icon="fas fa-circle-notch fa-spin" />{{ __('message.add_to_cart') }}
      </button>
    </template>
  </modal>
</template>

<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useCartStore } from '@/core/stores/cart'
import CloudDomainField from '@/themes/client/components/offers/CloudDomainField.vue'

const props = defineProps({
  product:        { type: Object,  required: true },
  currencySymbol: { type: String,  default: '$' },
  cloudSubdomain: { type: String,  default: '' },
  dataCenters:    { type: Array,   default: () => [] },
  term:           { type: String,  default: null }, // the page's billing term ("1 Year"); null when there's none
})

// Repeated class lists: the badges, the big price, and the order button (solid on the highlighted card)
const tag    = 'store-card-tag inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-bold'
const amount = 'store-card-amount text-[clamp(1.6rem,2.1vw,2.25rem)] leading-[1.1] font-bold tracking-tight text-ink-1 tabular-nums'
const btn    = computed(() => [props.product.highlighted ? 'client-btn' : 'client-btn-outline', 'w-full !h-12'])

const cartStore = useCartStore()
const router    = useRouter()

const descriptionEl      = ref(null)
const showDomainModal    = ref(false)
const modalLoading       = ref(false)
const domain             = ref('')
const domainError        = ref('')
const selectedDataCenter = ref(null)

// Feature lines with an explanation: reachable by keyboard, so it also opens on focus
function focusableHints() {
  descriptionEl.value?.querySelectorAll('.tooltip-text-hover, [title]').forEach(node => { if (node.tabIndex < 0) node.tabIndex = 0 })
}
onMounted(focusableHints)
watch(() => props.product.description, () => nextTick(focusableHints))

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

// Longer terms read as a monthly price; the rest as the price for the term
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

function closeDomainModal() {
  showDomainModal.value = false
  domainError.value = ''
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
