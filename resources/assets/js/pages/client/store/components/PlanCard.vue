<template>
  <!-- One plan, top to bottom: name, description, the price (the old one above it), the order and trial
       buttons with what is paid today, then all it includes. Always these 5
       parts: they line up across the carousel's cards (subgrid). The most popular plan is the dark,
       inverted card; badges sit in the top corner, out of the rows. -->
  <article class="relative row-span-5 grid min-w-0 snap-start grid-rows-subgrid content-start rounded-3xl px-6 pt-12 pb-8"
           :class="dark ? 'bg-ink-1 text-surface/80' : 'bg-surface text-ink-2'"
           :aria-labelledby="`plan-${product.id}`">
    <span v-if="product.highlighted || offerPct" class="store-card-tags absolute end-4 top-4 flex gap-1">
      <span v-if="product.highlighted" :class="[tag, 'bg-portal-header text-portal-btn-fg']"><mat-icon icon="fas fa-star" />{{ __('message.store_most_popular') }}</span>
      <span v-if="offerPct" class="store-card-tag-offer" :class="[tag, 'bg-state-bad text-white']">{{ __('message.store_off', { pct: offerPct }) }}</span>
    </span>
    <h2 :id="`plan-${product.id}`" class="m-0 mb-1.5 text-2xl leading-tight font-bold" :class="dark ? 'text-surface' : 'text-ink-1'">{{ product.name }}</h2>
    <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
    <div class="mb-5 text-sm leading-normal [&>*]:m-0" v-html="product.short_description || ''"></div>

    <!-- The price: the old one struck out above it, as the saving's proof -->
    <div class="mb-6 flex flex-col justify-end">
      <!-- No page-wide term (the products sell different periods): this card picks its own. Up to 3
           periods: the same pill switch as the page's term, on one line. More: the browser's own select,
           which wraps nothing and opens the phone's picker (a list attached to the page floated off on scroll). -->
      <select v-if="ownChoice && periodOptions.length > PILLS_MAX" v-model="chosenId" class="store-card-period store-card-period-select mb-4 h-11 w-full cursor-pointer rounded-md border border-solid px-3 text-sm font-semibold"
              :class="dark ? 'border-surface/20 bg-ink-1 text-surface' : 'border-rule bg-surface text-ink-1'" :aria-label="__('message.cart_period')">
        <option v-for="o in periodOptions" :key="o.id" :value="o.id">{{ o.name }}</option>
      </select>
      <div v-else-if="ownChoice" class="store-card-period mb-4 flex w-fit max-w-full flex-wrap gap-1 rounded-full border border-solid p-1"
           :class="dark ? 'border-surface/20' : 'border-rule-soft'" role="group" :aria-label="__('message.cart_period')">
        <button v-for="o in periodOptions" :key="o.id" type="button"
                class="min-h-9 cursor-pointer rounded-full border-0 px-3.5 text-[13px] font-semibold transition-colors"
                :class="o.id === chosenId ? 'bg-portal-header text-portal-btn-fg' : dark ? 'bg-transparent text-surface/80 hover:bg-surface/10' : 'bg-transparent text-ink-2 hover:bg-hover hover:text-ink-1'"
                :aria-pressed="o.id === chosenId" @click="chosenId = o.id">{{ o.name }}</button>
      </div>
      <s v-if="paid && shown.original" class="store-card-was text-sm" :class="dark ? 'text-surface/60' : 'text-ink-4'">{{ currencySymbol }}{{ shown.original }}</s>
      <p class="m-0 flex flex-wrap items-baseline gap-x-1">
        <span v-if="product.button.type === 'contact'" :class="amount">{{ __('message.custom_pricing') }}</span>
        <span v-else-if="!paid" :class="amount">{{ __('message.free') }}</span>
        <template v-else>
          <span :class="amount">{{ currencySymbol }}{{ shown.amount }}</span>
          <span class="text-base" :class="dark ? 'text-surface/70' : 'text-ink-3'">{{ shown.per }}</span>
        </template>
      </p>
      <p v-if="paid && plan.note" class="store-card-note m-0 mt-1 text-sm" :class="dark ? 'text-surface/70' : 'text-ink-3'">{{ plan.note }}</p>
    </div>

    <!-- The order button, the product's free trial (the menu's trial window, this product chosen),
         then the small print: what is paid today and what it renews at -->
    <div class="mb-6">
      <!-- Contact Sales goes to another page: a real link (new tab, copyable) -->
      <a v-if="product.button.type === 'contact'" :href="product.button.url" target="_blank" rel="noopener"
         :class="[btn, 'no-underline']">{{ product.button.label }}</a>
      <!-- No plan on sale (only a free trial): nothing to order, the trial button below is the way in -->
      <button v-else-if="plan" type="button" :class="btn" :disabled="cartStore.loading" @click="handleOrder">
        <!-- Spinner only on the card that was clicked; the others just wait -->
        <mat-icon v-if="adding" icon="fas fa-circle-notch fa-spin" />
        {{ product.button.label }}
      </button>
      <button v-if="product.trial_days && !product.trial_used" type="button" class="store-card-trial mt-3 flex h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-md border-0 text-sm font-semibold transition-colors"
              :class="dark ? 'bg-surface/10 text-surface hover:bg-surface/20' : 'bg-portal-tint text-portal-header hover:bg-portal-chip'"
              @click="openTrial(product.id)">
        <mat-icon icon="fas fa-rocket" />{{ __('message.store_start_trial', { days: product.trial_days }) }}
      </button>
      <p v-else-if="product.trial_days" class="m-0 mt-3 text-[13px]" :class="dark ? 'text-surface/60' : 'text-ink-4'">{{ __('message.store_trial_used') }}</p>
      <p class="store-card-today m-0 mt-3 text-[13px] leading-normal" :class="dark ? 'text-surface/70' : 'text-ink-3'">{{ todayLine }}</p>
    </div>

    <!-- What it includes: the admin's whole list after a line.
         A line with a hidden explanation (.tooltip-text) opens it on hover and focus. -->
    <div class="border-0 border-t border-solid pt-6" :class="dark ? 'border-surface/20' : 'border-rule-soft'">
      <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
      <div ref="descriptionEl" class="text-sm
                  [&_ul]:m-0 [&_ul]:p-0 [&_li]:relative [&_li]:list-none [&_li]:py-1 [&_li]:ps-6 [&_li]:leading-snug
                  [&_li]:before:absolute [&_li]:before:start-0 [&_li]:before:top-1.5 [&_li]:before:font-['Font_Awesome_7_Free'] [&_li]:before:text-xs [&_li]:before:font-black [&_li]:before:text-state-ok [&_li]:before:content-['\f00c']
                  [&_[title]]:cursor-help [&_[title]]:underline [&_[title]]:decoration-dotted [&_[title]]:underline-offset-[3px]
                  [&_.tooltip-text-hover]:relative [&_.tooltip-text-hover]:cursor-help [&_.tooltip-text-hover]:underline [&_.tooltip-text-hover]:decoration-dotted [&_.tooltip-text-hover]:decoration-ink-4 [&_.tooltip-text-hover]:underline-offset-[3px]
                  [&_.tooltip-text]:absolute [&_.tooltip-text]:start-0 [&_.tooltip-text]:bottom-[calc(100%+8px)] [&_.tooltip-text]:z-[5] [&_.tooltip-text]:hidden [&_.tooltip-text]:w-[min(260px,70vw)] [&_.tooltip-text]:rounded-md [&_.tooltip-text]:bg-ink-1 [&_.tooltip-text]:px-3 [&_.tooltip-text]:py-2 [&_.tooltip-text]:text-xs [&_.tooltip-text]:font-normal [&_.tooltip-text]:text-surface [&_.tooltip-text]:no-underline [&_.tooltip-text]:shadow-lg
                  [&_.tooltip-text-hover:hover_.tooltip-text]:block [&_.tooltip-text-hover:focus-visible_.tooltip-text]:block"
           :class="[dark ? 'text-surface' : 'text-ink-1']" v-html="product.description || ''"></div>

    </div>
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
import { useOffers } from '@/themes/client/composables/useNavigation.js'
import CloudDomainField from '@/themes/client/components/offers/CloudDomainField.vue'

const props = defineProps({
  product:        { type: Object,  required: true },
  currencySymbol: { type: String,  default: '$' },
  cloudSubdomain: { type: String,  default: '' },
  dataCenters:    { type: Array,   default: () => [] },
  term:           { type: String,  default: null }, // the page's billing term ("1 Year"); null when there's none
})

// The most popular plan is the dark card, its order button the one solid one
const dark = computed(() => !!props.product.highlighted)
// Repeated class lists: the corner badges, the big price, the order button
const tag        = 'store-card-tag inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-bold'
const amount     = computed(() => ['store-card-amount text-[clamp(1.9rem,2.6vw,2.6rem)] leading-[1.05] font-bold tracking-tight tabular-nums', dark.value ? 'text-surface' : 'text-ink-1'])
const btn        = computed(() => [dark.value ? 'client-btn' : 'client-btn-outline', 'w-full !h-12'])


const cartStore = useCartStore()
const router    = useRouter()
const { openTrial } = useOffers()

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
// starts on its cheapest plan and, selling more than one period (a free one counts), offers its own choice.
// Two plans of the page's term are a choice too.
const choices   = computed(() => (props.term ? props.product.plans.filter(p => p.term === props.term) : props.product.plans))
const ownChoice = computed(() => props.product.button.type !== 'contact' && choices.value.length > 1)
const PILLS_MAX = 3 // more than this would wrap the pills onto ragged rows
const picked    = ref(props.product.fallback_plan_id)
const chosenId  = computed({ get: () => plan.value?.id, set: (id) => { picked.value = id } })
// Plans of the same period are told apart by their price, and by the admin's note when that is the same too
const priceText = p => (p.free ? __('message.free') : `${props.currencySymbol}${p.price}`)
const periodOptions = computed(() => choices.value.map(p => {
  const twins = choices.value.filter(o => o.term === p.term)
  if (twins.length < 2) return { id: p.id, name: p.term }
  const samePrice = twins.filter(o => priceText(o) === priceText(p)).length > 1
  return { id: p.id, name: [p.term, priceText(p), samePrice && p.note].filter(Boolean).join(' · ') }
}))
const plan = computed(() =>
  choices.value.find(p => p.id === picked.value)
  || choices.value[0]
  || props.product.plans.find(p => p.id === picked.value)
  || props.product.plans[0] || null)

// Longer terms read as a monthly price; the rest as the price for the term
// A price to show: not contact-sales, and a plan that costs something
const paid = computed(() => props.product.button.type !== 'contact' && !!plan.value && !plan.value.free)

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
  if (!p.renew) return today
  const renews = __('message.store_renews_at', { amount: `${props.currencySymbol}${p.renew}` })
  return `${today} ${renews}`
})

// The cart's billing-cycle value for a plan's term, from what the plan is (not its name)
function resolveCycle(p) {
  if (!p || p.one_time || !p.interval_months) return 'onetime'
  return p.interval_months >= 12 ? 'yearly' : 'monthly'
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
