<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div v-if="loading" class="text-center py-5"><loader /></div>

        <div v-else-if="p.product.value" class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ __('message.pricing_title', { product: p.product.value.name }) }}
                    <span v-if="p.dirty.value" class="badge bg-warning text-dark ms-1">{{ __('message.pricing_unsaved') }}</span>
                </h4>
                <div class="card-tools">
                    <router-link v-if="p.product.value.group_id" :to="`/products/groups/${p.product.value.group_id}/pricing`" class="btn btn-tool">
                        <i class="fas fa-table-columns me-1" aria-hidden="true"></i>{{ __('message.pricing_compare') }}
                    </router-link>
                    <router-link :to="`/products/${p.product.value.id}/edit`" class="btn btn-tool">
                        <i class="fas fa-box me-1" aria-hidden="true"></i>{{ __('message.edit_product') }}
                    </router-link>
                </div>
            </div>

            <div class="card-body px-0 pt-0">
                <ul class="nav nav-tabs px-3 pt-2" role="tablist" :aria-label="__('message.pricing_title', { product: p.product.value.name })">
                    <li v-for="t in tabs" :key="t.id" class="nav-item" role="presentation">
                        <a :id="`tab-${t.id}`" class="nav-link" :class="{ active: tab === t.id }" href="#" role="tab" :aria-selected="tab === t.id"
                           :aria-controls="`panel-${t.id}`" :tabindex="tab === t.id ? 0 : -1" @click.prevent="tab = t.id" @keydown="onTabKey">
                            <i class="fas me-1" :class="t.icon" aria-hidden="true"></i>{{ t.label }}
                            <span v-if="t.issues" class="badge bg-danger ms-1"><span aria-hidden="true">{{ t.issues }}</span><span class="visually-hidden">{{ __('message.pricing_to_fix', { count: t.issues }) }}</span></span>
                        </a>
                    </li>
                </ul>

                <div class="p-3">
                    <div v-if="tried && p.problems.value.length" class="alert alert-danger" role="alert">
                        <span class="fw-bold d-block mb-1"><i class="fas fa-circle-exclamation me-1" aria-hidden="true"></i>{{ __('message.pricing_cant_save') }}</span>
                        <ul class="mb-0 ps-3"><li v-for="x in p.problems.value" :key="`${x.key}_${x.cur}`">{{ x.text }}</li></ul>
                    </div>
                    <div v-if="p.mixed.value" class="alert alert-info">{{ __('message.pricing_mixed') }}</div>
                    <!-- Warnings are about the saved pricing, so they wait while there are unsaved edits -->
                    <div v-if="p.warnings.value.length && !p.dirty.value" class="alert alert-warning" role="status">
                        <span class="fw-bold d-block mb-1"><i class="fas fa-triangle-exclamation me-1" aria-hidden="true"></i>{{ __('message.pricing_to_fix', { count: p.warnings.value.length }) }}</span>
                        <ul class="mb-0 ps-3"><li v-for="w in p.warnings.value" :key="w">{{ w }}</li></ul>
                    </div>

                    <div class="row">
                        <div class="col-lg-8">
                            <!-- Prices: a row per billing option, a column per currency, then the trial -->
                            <div v-if="tab === 'prices'" id="panel-prices" role="tabpanel" aria-labelledby="tab-prices">
                                <div class="card card-light mb-4">
                                    <div class="card-header">
                                        <h5 class="card-title"><i class="fas fa-tags text-muted me-2" aria-hidden="true"></i>{{ __('message.pricing_billing_options') }}</h5>
                                    </div>
                                    <div class="card-body">
                                        <CurrencyPicker :currencies="p.currencies.value" :all="allCurrencies" @add="p.addCurrency" @remove="removeCurrency" />
                                        <div class="row align-items-center mb-2">
                                            <div class="col-md">
                                                <p class="text-muted small mb-0">{{ __('message.pricing_matrix_help') }}</p>
                                            </div>
                                            <div class="col-md-auto">
                                                <Checkbox name="show_renewal" classname="mb-0" :label="__('message.pricing_show_renewal')" :value="detailed" :onChange="on => (detailed = on)" />
                                            </div>
                                        </div>
                                        <PriceMatrix name="option" enable :rows="shownOptions" :currencies="p.currencies.value" :price="(row, cur) => p.priceOf(row.term, cur)"
                                                     :detailed="detailed" :invalid="tried ? p.missingPrice : null" @toggle="p.setOption">
                                            <template #option="{ row }">
                                                <p v-if="row.term?.live_licenses" class="text-muted small mb-0 mt-1">{{ __('message.pricing_licenses', { count: row.term.live_licenses }) }}</p>
                                                <TextField v-if="row.on" :name="`note_${row.key}`" classname="mb-0 mt-2" :label="__('message.pricing_option_note')"
                                                           :placeholder="__('message.pricing_option_note_example')" :value="row.term.price_description ?? ''"
                                                           :onChange="v => (row.term.price_description = v)" />
                                            </template>
                                        </PriceMatrix>
                                        <button v-if="hiddenOptions" type="button" class="btn btn-link btn-sm px-0 mt-2" :aria-expanded="allOptions" @click="allOptions = !allOptions">
                                            <i class="fas me-1" :class="allOptions ? 'fa-chevron-up' : 'fa-chevron-down'" aria-hidden="true"></i>
                                            {{ allOptions ? __('message.pricing_fewer_options') : __('message.pricing_more_options', { count: hiddenOptions }) }}
                                        </button>
                                    </div>
                                </div>

                                <div class="card card-light mb-4">
                                    <div class="card-header">
                                        <h5 class="card-title"><i class="fas fa-gift text-muted me-2" aria-hidden="true"></i>{{ __('message.pricing_free_trial') }}</h5>
                                    </div>
                                    <div class="card-body">
                                        <TrialSettings :trial="p.trial.value" :invalidDays="tried && p.problems.value.some(x => x.key === 'trial')" @toggle="p.setTrial" />
                                    </div>
                                </div>
                            </div>

                            <!-- Features: set once for every option -->
                            <div v-if="tab === 'features'" id="panel-features" role="tabpanel" aria-labelledby="tab-features">
                                <div aria-live="polite">
                                    <div v-if="removed" class="alert alert-secondary d-flex flex-wrap align-items-center gap-2 py-2">
                                        <span class="me-auto">{{ __('message.pricing_removed', { feature: removed.f.label }) }}</span>
                                        <button type="button" class="btn btn-sm btn-light" @click="undoRemove">
                                            <i class="fas fa-rotate-left me-1" aria-hidden="true"></i>{{ __('message.pricing_undo') }}
                                        </button>
                                    </div>
                                </div>
                                <div class="card card-light mb-4">
                                    <div class="card-header">
                                        <h5 class="card-title">
                                            <i class="fas fa-circle-check text-muted me-2" aria-hidden="true"></i>{{ __('message.pricing_included_limits') }}
                                            <span class="badge bg-secondary ms-1">{{ p.included.value.length }}</span>
                                        </h5>
                                        <div v-if="p.addable.value.length" class="card-tools">
                                            <button type="button" class="btn btn-tool" @click="picking = 'included'">
                                                <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.plan_add_features') }}
                                            </button>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <p class="text-muted small">{{ __('message.pricing_features_help') }}</p>
                                        <ul v-if="p.valued.value.length || datedFeatures.length" class="list-group mb-4">
                                            <FeatureRow v-for="f in p.valued.value" :key="f.id" :feature="f" :rows="p.pricedRows.value" :currencies="p.currencies.value"
                                                        :detailed="detailed" :active="p.shown.value" :trial="p.trial.value"
                                                        @unlimited="on => p.setUnlimited(f, on)" @addon="p.sellAsAddon(f)" @remove="removeFeature(f)" />
                                            <DateFeatureRow v-for="d in datedFeatures" :key="`d${d.id}`" :feature="d" :terms="datedTerms" :termLabel="p.termLabel" :setEnds="p.setEnds" />
                                        </ul>
                                        <FeatureChips :groups="p.switchGroups.value" @addon="p.sellAsAddon" @remove="removeFeature" />
                                    </div>
                                </div>

                                <div class="card card-light mb-4">
                                    <div class="card-header">
                                        <h5 class="card-title">
                                            <i class="fas fa-puzzle-piece text-muted me-2" aria-hidden="true"></i>{{ __('message.pricing_paid_addons') }}
                                            <span class="badge bg-secondary ms-1">{{ p.addons.value.length }}</span>
                                        </h5>
                                        <div v-if="p.addable.value.some(canBeAddon)" class="card-tools">
                                            <button type="button" class="btn btn-tool" @click="picking = 'addon'">
                                                <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.pricing_add_addons') }}
                                            </button>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <p class="text-muted small" :class="{ 'mb-0': !p.addons.value.length }">{{ __('message.plan_mode_help_optional') }}</p>
                                        <ul v-if="p.addons.value.length" class="list-group">
                                            <FeatureRow v-for="f in p.addons.value" :key="f.id" :feature="f" :rows="p.pricedRows.value" :currencies="p.currencies.value"
                                                        :detailed="detailed" :active="p.shown.value" @include="p.include(f)" @remove="removeFeature(f)" />
                                        </ul>
                                    </div>
                                </div>
                            </div>

                        </div>

                        <div class="col-lg-4">
                            <!-- 70px: clears the fixed admin top bar, as Alert.vue does -->
                            <div class="sticky-lg-top" style="top: 70px; z-index: 4">
                                <PricingPreview :productId="p.product.value.id" :currencies="p.currencies.value" :shown="p.shown.value" :paidTerms="p.paidTerms.value"
                                                :trial="p.trial.value" :included="p.included.value" :addons="p.addons.value" :liveLicenses="p.liveLicenses.value"
                                                :termLabel="p.termLabel" :priceOf="p.priceOf" :isPriced="p.isPriced" @pick="c => (p.active.value = c)" />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card-footer position-sticky bottom-0 bg-body border-top" style="z-index: 5">
                <action-button action="save" :loading="saving" :label="saving ? __('message.saving') : __('message.save')" :title="__('message.pricing_save_shortcut')" @click="save" />
                <action-button v-if="p.dirty.value" variant="secondary" icon="fas fa-rotate-left" :label="__('message.pricing_discard')" class="ms-2" @click="discard" />
                <!-- Apply sends what is saved, so unsaved edits must be saved first -->
                <action-button variant="secondary" icon="fas fa-users" class="ms-2" :label="`${__('message.entitlement_apply_existing')} (${p.liveLicenses.value})`"
                               :disabled="p.dirty.value || !p.liveLicenses.value" aria-describedby="apply-help" @click="showApply = true" />
                <!-- Said in words: a disabled button shows no tooltip -->
                <p id="apply-help" class="text-muted small mb-0 mt-1">
                    {{ p.dirty.value ? __('message.plan_save_before_apply') : __('message.pricing_apply_help') }}
                </p>
            </div>
        </div>

        <FeaturePicker v-if="picking" :addable="p.addable.value" :forAddons="picking === 'addon'" @add="e => { p.addPicked(e); picking = false }" @close="picking = false" />

        <!-- Asks before something that drops what was typed -->
        <AppModal :showModal="!!ask" :onClose="() => (ask = null)">
            <template #title><h4>{{ ask?.title }}</h4></template>
            <template #fields><p class="mb-0">{{ ask?.message }}</p></template>
            <template #controls>
                <action-button variant="danger" icon="fas fa-check" :label="ask?.button" @click="() => { ask.run(); ask = null }" />
            </template>
        </AppModal>
        <DeleteModal
            :showModal="showApply"
            :onClose="() => (showApply = false)"
            :deleteUrl="`/pricing/product/${route.params.id}/apply`"
            method="post"
            :componentName="COMPONENT"
            :title="__('message.entitlement_apply_existing')"
            :message="__('message.plan_apply_confirm', { count: p.liveLicenses.value })"
            :btnLabel="__('message.entitlement_apply_button')"
            btnVariant="primary"
            btnIcon="fa-check"
        />
    </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
import { isEmpty, canBeAddon } from '../plans/planFeatures'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { usePricing } from './usePricing'
import CurrencyPicker from './components/CurrencyPicker.vue'
import PriceMatrix from './components/PriceMatrix.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import TrialSettings from './components/TrialSettings.vue'
import FeatureChips from './components/FeatureChips.vue'
import FeatureRow from './components/FeatureRow.vue'
import DateFeatureRow from './components/DateFeatureRow.vue'
import PricingPreview from './components/PricingPreview.vue'
import FeaturePicker from './components/FeaturePicker.vue'

/** A product's pricing as one plan; the state and rules are in usePricing. */
const COMPONENT = 'product-pricing'
const route = useRoute()
const router = useRouter()
const p = usePricing(route.params.id)

const loading = ref(true)
const saving = ref(false)
const picking = ref(false)
const showApply = ref(false)
const allCurrencies = ref([])

// The terms this product has, until the admin asks for the rest (2 Months … 9 Years rarely are).
const allOptions = ref(false)
// A product with nothing set up yet shows them all, so there is something to switch on.
const shownOptions = computed(() => (allOptions.value || !p.paidTerms.value.length ? p.optionRows.value : p.optionRows.value.filter(r => r.term)))
const hiddenOptions = computed(() => (p.paidTerms.value.length ? p.optionRows.value.length - p.optionRows.value.filter(r => r.term).length : 0))

const detailed = ref(false)
const tab = ref(route.query.tab === 'features' ? 'features' : 'prices')
// Dates matter for what is sold: options on sale and the trial
const datedTerms = computed(() => p.terms.value.filter(t => t.status))
// Updates, support…: shown with the other features once something is on sale
const datedFeatures = computed(() => (datedTerms.value.length ? p.dateFeatures.value : []))
const tabs = computed(() => [
    { id: 'prices', icon: 'fa-tags', label: __('message.pricing_prices'), issues: p.problems.value.length },
    { id: 'features', icon: 'fa-list-check', label: __('message.features'), issues: 0 },
])

// Arrow keys move between tabs, as a tab list should.
function onTabKey(e) {
    const i = tabs.value.findIndex(t => t.id === tab.value)
    const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key]
    if (!step) return
    e.preventDefault()
    tab.value = tabs.value[(i + step + tabs.value.length) % tabs.value.length].id
    nextTick(() => document.getElementById(`tab-${tab.value}`)?.focus())
}

// Missing prices are marked once a save was tried, not while the admin is still typing.
const tried = ref(false)
// A confirmation in our own modal: { title, message, button, run }
const ask = ref(null)

function discard() {
    ask.value = {
        title: __('message.pricing_discard'), message: __('message.pricing_discard_confirm'), button: __('message.pricing_discard'),
        run: () => { p.discard(); tried.value = false; removed.value = null },
    }
}

// Removing a currency drops its prices, so it asks when any were entered.
function removeCurrency(cur) {
    const typed = p.terms.value.some(t => !isEmpty(t.prices[cur]?.add_price))
    if (!typed) return p.removeCurrency(cur)
    ask.value = {
        title: __('message.pricing_remove_currency', { currency: cur }), message: __('message.pricing_remove_currency_confirm', { currency: cur }),
        button: __('message.remove'), run: () => p.removeCurrency(cur),
    }
}

// A removed feature can be brought back at once.
const removed = ref(null)
function removeFeature(f) {
    removed.value = { f, mode: f.mode }
    p.remove(f)
}
function undoRemove() {
    const { f, mode } = removed.value
    f.mode = mode
    removed.value = null
}

// Tab in the URL, so a refresh or a shared link opens the same one
watch(tab, t => router.replace({ query: { ...route.query, tab: t === 'prices' ? undefined : t } }))

// The sticky footer must not hide the field being typed in
onMounted(() => { document.documentElement.style.scrollPaddingBottom = '6rem' })
onBeforeUnmount(() => { document.documentElement.style.scrollPaddingBottom = '' })

// Ctrl/Cmd + S saves, as in an editor.
const saveKey = e => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        e.preventDefault()
        if (!saving.value) save()
    }
}
window.addEventListener('keydown', saveKey)
onBeforeUnmount(() => window.removeEventListener('keydown', saveKey))

const warnOnUnload = e => { if (p.dirty.value) e.preventDefault() }
onBeforeRouteLeave(() => !p.dirty.value || confirm(__('message.unsaved_changes_confirm')))
window.addEventListener('beforeunload', warnOnUnload)
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnOnUnload))

onMounted(async () => {
    try {
        const res = await http.get('/dependency/currencies')
        allCurrencies.value = res.data?.data?.currencies ?? []
        await p.load(allCurrencies.value[0]?.id)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

async function save() {
    if (p.problems.value.length) {
        // Say what's missing where it is, instead of a server error
        tried.value = true
        tab.value = 'prices'
        await nextTick()
        document.querySelector('#panel-prices [aria-invalid="true"], #panel-prices input[name="trial_days"]')?.focus()
        return
    }
    saving.value = true
    try {
        successHandler(await p.save(), COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        saving.value = false
    }
}

defineExpose({ p, save })
</script>
