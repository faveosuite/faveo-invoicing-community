<template>
    <div class="pp">
        <AppAlert :componentName="COMPONENT" />
        <div v-if="loading" class="text-center py-5"><loader /></div>

        <!-- One card around it all: a clear product header, tabs, the tab's own cards, Save -->
        <div v-else-if="p.product.value" class="card card-light pp-workspace">
            <header class="pp-hero">
                <div class="pp-hero-main">
                    <p class="pp-eyebrow"><i class="fas fa-tags me-1" aria-hidden="true"></i>{{ __('message.pricing') }}</p>
                    <div class="pp-row pp-title-row">
                        <h2 class="pp-title">{{ p.product.value.name }}</h2>
                        <div class="pp-row pp-badges" :aria-label="__('message.status')">
                            <span v-if="p.pricedRows.value.length" class="pp-tag"><i class="fas fa-check me-1" aria-hidden="true"></i>{{ __('message.pricing_on_sale') }}</span>
                            <span v-else class="pp-tag gray">{{ __('message.pricing_off') }}</span>
                            <span v-if="p.trial.value?.status" class="pp-note"><i class="fas fa-gift me-1" aria-hidden="true"></i>{{ __('message.pricing_trial_col', { days: p.trial.value.days || '?' }) }}</span>
                            <span v-if="p.product.value.hidden" class="pp-tag amber"><i class="fas fa-eye-slash me-1" aria-hidden="true"></i>{{ __('message.hidden') }}</span>
                            <span v-if="p.dirty.value" class="pp-tag amber"><i class="fas fa-pen me-1" aria-hidden="true"></i>{{ __('message.pricing_unsaved') }}</span>
                        </div>
                    </div>
                    <div class="pp-meta">
                        <span v-if="p.product.value.group"><i class="fas fa-layer-group" aria-hidden="true"></i>{{ p.product.value.group }}</span>
                        <span><i class="fas fa-users" aria-hidden="true"></i>{{ __('message.pricing_licenses', { count: p.liveLicenses.value }) }}</span>
                        <span><i class="fas fa-coins" aria-hidden="true"></i>{{ p.currencies.value.length }} {{ __('message.pricing_currencies') }}</span>
                        <span><i class="fas fa-hourglass-half" aria-hidden="true"></i>{{ trialText }}</span>
                        <router-link :to="`/products/${p.product.value.id}/edit`">{{ __('message.edit_product') }}<i class="fas fa-arrow-up-right-from-square ms-1" aria-hidden="true"></i></router-link>
                    </div>
                </div>
                <div class="pp-row pp-hero-actions">
                    <!-- Preview first: Apply sends what is saved, and only with licenses to apply to -->
                    <action-button variant="light" class="border" icon="fas fa-eye" :label="__('message.pricing_customer_preview')" @click="modal = { kind: 'preview' }" />
                    <action-button variant="light" class="border" icon="fas fa-sync-alt" :label="__('message.pricing_apply_short')" :disabled="!canApply"
                                   :title="canApply ? __('message.pricing_apply_help') : applyBlocked" @click="showApply = true" />
                </div>
            </header>

            <div class="card-body px-0 pt-0 pb-0">
                <nav class="pp-tabs-wrap" :aria-label="__('message.pricing')">
                    <ul class="nav nav-tabs px-3 pt-2 pp-tabs" role="tablist">
                        <li v-for="t in TABS" :key="t.id" class="nav-item">
                            <button :id="`pp-tab-${t.id}`" type="button" class="nav-link" :class="{ active: t.id === tab }" role="tab" :aria-selected="t.id === tab" @click="tab = t.id">
                                <i :class="t.icon" class="me-1" aria-hidden="true"></i>{{ t.label }}
                                <span v-if="toFixIn(t.id)" class="pp-count" :class="{ bad: refused }" :title="__('message.pricing_blocking', { count: toFixIn(t.id) })">{{ toFixIn(t.id) }}</span>
                            </button>
                        </li>
                    </ul>
                </nav>

                <div :id="`pp-panel-${tab}`" class="pp-panel p-3 pb-0" role="tabpanel" :aria-labelledby="`pp-tab-${tab}`" tabindex="0">
                    <PriceTab v-if="tab === 'prices'" :p="p" :all="allCurrencies" v-model:view="view" :tried="tried" @open="d => (modal = d)" />
                    <FeatureTab v-else-if="tab === 'features'" :p="p" :tried="tried" @remove="removeFeature" />
                    <AddonTab v-else-if="tab === 'addons'" :p="p" :all="allCurrencies" :tried="tried" @open="d => (modal = d)" />
                    <TrialTab v-else :p="p" :tried="tried" @remove="removeFeature" @copy-trial="copyToTrial" />
                </div>
            </div>

            <!-- Always in reach: what's open, and Save -->
            <footer class="pp-savebar card-footer"><div class="pp-row">
                <output class="pp-save-status" :class="{ 'pp-has-issues': toFix.length, 'pp-dirty': !toFix.length && p.dirty.value, 'pp-clean': !toFix.length && !p.dirty.value }" aria-live="polite">
                    <i class="pp-status-dot" aria-hidden="true"></i>
                    <button v-if="toFix.length" type="button" class="btn btn-link btn-sm p-0" :class="refused ? 'text-danger' : 'pp-amber-text'" @click="modal = { kind: 'review' }">
                        {{ __('message.pricing_blocking', { count: toFix.length }) }}
                    </button>
                    <small v-else-if="p.dirty.value">{{ __('message.pricing_unsaved') }}</small>
                    <small v-else>{{ __('message.pricing_all_saved') }}</small>
                </output>
                <small class="pp-shortcut d-none d-md-inline">{{ __('message.pricing_save_shortcut') }}</small>
                <div class="pp-row ms-auto">
                    <button v-if="p.dirty.value" type="button" class="btn btn-link btn-sm text-secondary" @click="discard">{{ __('message.pricing_discard') }}</button>
                    <action-button variant="light" class="border" icon="fas fa-list-ul" :label="__('message.pricing_review')" :disabled="!p.dirty.value && !toFix.length" @click="modal = { kind: 'review' }" />
                    <action-button action="save" :loading="saving" :title="__('message.pricing_save_shortcut')" @click="save" />
                </div>
            </div></footer>
        </div>

        <AppModal v-if="modal?.kind === 'preview'" :showModal="true" :onClose="closeModal" modalBodyClass="pp-modal-body pp-preview-body">
            <template #title><h4>{{ __('message.pricing_customer_preview') }}</h4></template>
            <template #fields><PricingPreview :p="p" :all="allCurrencies" :currency="p.shown.value" @update:currency="c => (p.active.value = c)" /></template>
        </AppModal>
        <!-- What stops a save, each a way straight to its box; then what changed since the last one -->
        <AppModal v-else-if="modal?.kind === 'review'" :showModal="true" :onClose="closeModal" modalBodyClass="pp-modal-body">
            <template #title><h4>{{ __('message.pricing_review') }}</h4></template>
            <template #fields>
                <div class="pp-review-summary pp-row">
                    <span :class="{ 'text-danger': toFix.length }"><i class="fas fa-circle-exclamation me-1" aria-hidden="true"></i>{{ __('message.pricing_issues') }}: <b>{{ toFix.length }}</b></span>
                    <span><i class="fas fa-pen me-1" aria-hidden="true"></i>{{ __('message.pricing_changes', { count: p.changes.value.length }) }}</span>
                </div>
                <template v-if="toFix.length">
                    <h3>{{ refused ? __('message.pricing_save_refused') : __('message.pricing_to_fix_title', { count: toFix.length }) }}</h3>
                    <ul class="pp-fixes">
                        <li v-for="(w, i) in toFix" :key="i">
                            <button v-if="w.id" type="button" class="btn btn-link btn-sm p-0 text-start" @click="jump(w.id)">{{ w.text }}</button>
                            <span v-else>{{ w.text }}</span>
                        </li>
                    </ul>
                </template>
                <template v-if="p.changes.value.length">
                    <h3>{{ __('message.pricing_changes', { count: p.changes.value.length }) }}</h3>
                    <p>{{ __('message.pricing_changes_help') }}</p>
                    <table class="pp-table pp-diff">
                        <thead><tr><th scope="col">{{ __('message.pricing_setting') }}</th><th scope="col">{{ __('message.pricing_before') }}</th><th scope="col">{{ __('message.pricing_after') }}</th></tr></thead>
                        <tbody><tr v-for="c in p.changes.value" :key="c.id"><td>{{ c.label }}</td><td>{{ c.before || '—' }}</td><td><b>{{ c.after || '—' }}</b></td></tr></tbody>
                    </table>
                </template>
                <p v-else-if="!toFix.length">{{ __('message.pricing_no_changes') }}</p>
            </template>
            <template #controls>
                <action-button v-if="p.dirty.value && !toFix.length" action="save" :loading="saving" @click="save" />
            </template>
        </AppModal>
        <PriceModal v-else-if="modal" :key="`${modal.kind}-${modal.key ?? modal.cur ?? ''}`" :p="p" :all="allCurrencies" :addableOptions="addableOptions" :kind="modal.kind" :optionKey="modal.key" :cur="modal.cur" :tried="tried"
                     @close="closeModal" @open="d => (modal = d)" @add-option="addOption" @remove-option="removeOption"
                     @add-currency="addCurrency" @remove-currency="removeCurrency" @fill="fillFromBase" />

        <!-- What just happened, with Undo where it can be taken back -->
        <div class="position-fixed start-50 translate-middle-x" style="bottom: 74px; z-index: 1080" aria-live="polite">
            <div v-if="toast" class="pp-toast toast show align-items-center text-bg-dark border rounded-2 shadow-sm" role="status"
                 @mouseenter="holdToast" @mouseleave="releaseToast" @focusin="holdToast" @focusout="releaseToast">
                <div class="d-flex align-items-center">
                    <div class="toast-body small">{{ toast.text }}</div>
                    <button v-if="toast.undo" type="button" class="btn btn-link btn-sm text-info fw-semibold text-decoration-none me-2" @click="undo">{{ __('message.pricing_undo') }}</button>
                </div>
            </div>
        </div>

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
import { useRoute, onBeforeRouteLeave } from 'vue-router'
import { isEmpty } from '../plans/planFeatures'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { usePricing, isOnce } from './usePricing'
import PriceTab from './components/PriceTab.vue'
import PriceModal from './components/PriceModal.vue'
import FeatureTab from './components/FeatureTab.vue'
import AddonTab from './components/AddonTab.vue'
import TrialTab from './components/TrialTab.vue'
import PricingPreview from './components/PricingPreview.vue'

/** A product's pricing as one plan; the state and rules are in usePricing. */
const COMPONENT = 'product-pricing'
const route = useRoute()
const p = usePricing(route.params.id)

const loading = ref(true)
const saving = ref(false)
const showApply = ref(false)
const allCurrencies = ref([]) // every enabled currency: { id, symbol, label }

const TABS = [
    { id: 'prices', icon: 'fas fa-tag', label: __('message.pricing_tab_prices') },
    { id: 'features', icon: 'fas fa-th-large', label: __('message.pricing_matrix_title') },
    { id: 'addons', icon: 'fas fa-puzzle-piece', label: __('message.pricing_tab_addons') },
    { id: 'trial', icon: 'fas fa-gift', label: __('message.pricing_free_trial') },
]
const tab = ref('prices')
const view = ref('add_price') // the amounts the price table shows: add_price | offer_price | renew_price
// The pop-up that's open: { kind: option | currency | options | currencies | preview | review, key?, cur? }
const modal = ref(null)
const closeModal = () => { modal.value = null }
const trialText = computed(() => (p.trial.value?.status ? __('message.pricing_trial_col', { days: p.trial.value.days || '?' }) : __('message.pricing_trial_is_off')))

// What can be added: each unused term. "14 days" is left out: it reads as the free trial.
// By kind, each saying how it renews, for the picker
function kindOf(r) {
    if (isOnce(r)) return 'once'
    return Number(r.period?.days) >= 365 ? 'years' : 'months'
}
const addableOptions = computed(() => p.optionRows.value.filter(r => !r.term && r.kind !== 'trial').map(r => ({
    id: r.key, name: r.label, group: __(`message.pricing_group_${kindOf(r)}`),
    meta: kindOf(r) === 'once' ? __('message.pricing_meta_once') : __('message.pricing_meta_renews', { term: r.label.toLowerCase() }),
})))
const addOption = key => p.setOption(p.optionRows.value.find(r => r.key === key), true)

const canApply = computed(() => p.liveLicenses.value > 0 && !p.dirty.value)
const applyBlocked = computed(() => (p.liveLicenses.value ? __('message.plan_save_before_apply') : __('message.pricing_no_live')))

// Missing prices are marked once a save was tried, not while the admin is still typing.
const tried = ref(false)
// A confirmation in our own modal: { title, message, button, run }
const ask = ref(null)

// Everything to fix, live: nothing on sale, then each problem the page or the server found. All of it is
// listed at once; only the red mark on a box left empty waits for a save, so a new option isn't marked red
// before it's filled in.
const toFix = computed(() => [
    ...(p.pricedRows.value.length ? [] : [{ id: 'sec-prices', text: __('message.pricing_warn_not_for_sale') }]),
    ...p.issues.value,
])
// A save was refused: by the page's own checks, or by the server
const refused = computed(() => tried.value && toFix.value.length > 0)
// All fixed: what's edited next isn't marked until another save is tried
watch(() => toFix.value.length, n => { if (!n) tried.value = false })

// Where a box is: its tab and, for a price, the view that shows it
const PLACES = { price: ['prices', 'add_price'], offer: ['prices', 'offer_price'], renew: ['prices', 'renew_price'], addon: ['addons'], extra: ['addons'], amount: ['features'], every: ['features'], fixed: ['features'], trial: ['trial'] }
const placeOf = id => PLACES[(id ?? '').split(/[-_]/)[0]] ?? ['prices']
const toFixIn = tabId => toFix.value.filter(x => placeOf(x.id)[0] === tabId).length

// Opens the tab a box is on, scrolls to it and puts the cursor in it; no smooth scroll for those who asked for less motion
async function jump(id) {
    const [toTab, toView] = placeOf(id)
    tab.value = toTab
    if (toView) view.value = toView
    // A description is edited in its option's pop-up
    modal.value = id.startsWith('note-') ? { kind: 'option', key: id.slice(5) } : null
    await nextTick()
    const el = document.getElementById(id)
    if (!el) return
    const still = globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    el.scrollIntoView?.({ behavior: still ? 'auto' : 'smooth', block: 'center' })
    el.focus?.({ preventScroll: true })
}

// A short note at the bottom; `undo` puts back what was just removed
const toast = ref(null)
let toastTimer
function say(text, undo = null) {
    toast.value = { text, undo }
    releaseToast()
}
// Kept while pointed at or focused, so Undo can still be reached
const holdToast = () => clearTimeout(toastTimer)
function releaseToast() {
    clearTimeout(toastTimer)
    if (toast.value) toastTimer = setTimeout(() => (toast.value = null), toast.value.undo ? 6500 : 3200)
}
function undo() {
    toast.value?.undo?.()
    toast.value = null
}
onBeforeUnmount(() => clearTimeout(toastTimer))

function discard() {
    ask.value = {
        title: __('message.pricing_discard'), message: __('message.pricing_discard_confirm'), button: __('message.pricing_discard'),
        run: () => { p.discard(); tried.value = false; toast.value = null },
    }
}

function addCurrency(cur) {
    p.addCurrency(cur)
    p.active.value = cur
}

// Removing a currency drops its prices, so it asks when any were entered. The last one stays.
function removeCurrency(cur) {
    if (p.currencies.value.length < 2) return
    modal.value = null // the question opens on the page, not under this one
    const typed = p.terms.value.some(t => !isEmpty(t.prices[cur]?.add_price))
    if (!typed) return p.removeCurrency(cur)
    ask.value = {
        title: __('message.pricing_remove_currency', { currency: cur }), message: __('message.pricing_remove_currency_confirm', { currency: cur }),
        button: __('message.remove'), run: () => p.removeCurrency(cur),
    }
}

// Empty prices of one currency from the main one, at the rate typed; prices stay whole numbers.
function fillFromBase(to, rate) {
    modal.value = null
    const from = p.currencies.value[0]
    const conv = v => (isEmpty(v) ? '' : String(Math.round(Number(v) * rate)))
    let count = 0
    const put = (obj, field, v) => { if (isEmpty(obj[field]) && !isEmpty(v)) { obj[field] = conv(v); count++ } }
    p.pricedRows.value.forEach(r => {
        const src = p.priceOf(r.term, from)
        const dst = p.priceOf(r.term, to)
        put(dst, 'add_price', src.add_price)
        put(dst, 'renew_price', src.renew_price)
        if (isEmpty(dst.offer_price)) dst.offer_price = src.offer_price ?? ''
        p.listed.value.forEach(f => {
            const fs = f.prices[r.term.key]?.[from]
            if (!fs || isEmpty(fs.unit_price)) return
            const byCur = f.prices[r.term.key]
            byCur[to] ??= { unit_price: '', renew_price: '', offer_percent: '' }
            put(byCur[to], 'unit_price', fs.unit_price)
        })
    })
    say(count ? __('message.pricing_filled', { count, currency: to }) : __('message.pricing_filled_none', { currency: to }))
}

// The trial takes one option's features; what it had is kept, so Undo puts it back
function copyToTrial(row) {
    const key = p.trial.value.key
    const was = Object.fromEntries(p.listed.value.map(f => [f.id, { ...p.cellOf(f, p.trial.value) }]))
    p.copyToTrial(row.term)
    say(__('message.pricing_trial_copied', { term: row.label }), () => p.listed.value.forEach(f => { if (was[f.id]) f.cells[key] = was[f.id] }))
}

// A removed feature or date can be put back from the note
function removeFeature(f) {
    const was = { mode: f.mode, on: f.on }
    p.remove(f)
    say(__('message.pricing_removed', { feature: f.label }), () => Object.assign(f, was))
}
// A cycle orders use only goes off sale; an unused one is dropped with its prices. Discard brings either back.
function removeOption(row) {
    modal.value = null
    p.setOption(row, false)
}

// Ctrl/Cmd + S saves, as in an editor.
const saveKey = e => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        e.preventDefault()
        if (!saving.value) save()
    }
}
globalThis.addEventListener('keydown', saveKey)
onBeforeUnmount(() => globalThis.removeEventListener('keydown', saveKey))

const warnOnUnload = e => { if (p.dirty.value) e.preventDefault() }
onBeforeRouteLeave(() => !p.dirty.value || confirm(__('message.unsaved_changes_confirm')))
window.addEventListener('beforeunload', warnOnUnload)
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnOnUnload))

onMounted(async () => {
    try {
        // Every enabled one: the list is paged by default
        const res = await http.get('/dependency/currencies', { params: { limit: 'all' } })
        allCurrencies.value = res.data?.data?.currencies ?? []
        await p.load(allCurrencies.value[0]?.id)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

async function save() {
    tried.value = true
    if (p.problems.value.length) {
        // Listed before anything goes to the server, each a way to its box
        modal.value = { kind: 'review' }
        return
    }
    saving.value = true
    try {
        successHandler(await p.save(), COMPONENT)
        tried.value = false
        modal.value = null
    } catch (e) {
        // The server's field errors go on their boxes and in the list; anything else to the page's alert
        errorHandler(e, COMPONENT, { setErrors: map => p.setServerErrors(map) })
        modal.value = p.serverErrors.value.length ? { kind: 'review' } : null
    } finally {
        saving.value = false
    }
}

defineExpose({ p, save })
</script>

<style>
/* The pricing page's own look, in the admin theme's colours. Everything is under .pp; not scoped, as the tabs,
   pop-ups and the app's own fields inside them share it. */
.pp { --pp-accent: #3c8dbc; --pp-accent-dark: #2a6a90; --pp-accent-soft: #eaf3f8; --pp-line: #dfe5eb; --pp-muted: #5b6b7c; --pp-head: #f7f9fb; --pp-amber: #8a5a00; font-size: 14px; }
.pp h2 { font-size: 17px; font-weight: 600; margin: 0; }
.pp h3 { font-size: 14px; font-weight: 600; color: var(--pp-muted); margin: 20px 0 8px; }
.pp p, .pp small { color: var(--pp-muted); font-size: 13px; line-height: 1.5; }
.pp p { margin: 4px 0 0; }
.pp b { font-weight: 600; }
.pp .btn-link { color: var(--pp-accent-dark); font-weight: 500; }
.pp .pp-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.pp .pp-amber-text { color: var(--pp-amber); }

/* A calmer product header: what is being priced, its state, and the two page-wide actions */
.pp .pp-workspace { overflow: clip; border-radius: 8px; box-shadow: 0 1px 2px rgb(16 42 67 / .06); }
.pp .pp-hero { display: flex; align-items: flex-start; gap: 16px; padding: 18px 22px 16px; border-bottom: 1px solid var(--pp-line); background: linear-gradient(180deg, #fff 0%, var(--pp-head) 100%); border-start-start-radius: 8px; border-start-end-radius: 8px; }
.pp .pp-hero-main { flex: 1 1 auto; min-width: 0; }
.pp .pp-eyebrow { display: flex; align-items: center; gap: 6px; margin: 0 0 2px; color: var(--pp-accent-dark); font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
.pp .pp-title-row { gap: 10px 14px; }
.pp .pp-title { margin: 0; color: #212529; font-size: 1.45rem; font-weight: 600; line-height: 1.25; overflow-wrap: anywhere; }
.pp .pp-badges { gap: 6px; }
.pp .pp-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 5px 16px; margin-top: 9px; color: var(--pp-muted); font-size: 13px; }
.pp .pp-meta > span, .pp .pp-meta > a { display: inline-flex; align-items: center; gap: 6px; }
.pp .pp-meta i { width: 14px; color: var(--pp-accent); text-align: center; }
.pp .pp-meta a { color: var(--pp-accent-dark); font-weight: 600; }
.pp .pp-meta a:hover { text-decoration: underline; }
.pp .pp-hero-actions { flex: none; justify-content: flex-end; }
.pp .pp-hero-actions .btn { min-height: 36px; }
@media (max-width: 767.98px) {
    .pp .pp-hero { flex-direction: column; padding: 16px 14px; }
    .pp .pp-hero-actions { width: 100%; justify-content: flex-start; }
}

/* Tabs stay on one row and scroll when there isn't room; the selected one gets a shape, not just colour */
.pp .pp-tabs-wrap { overflow-x: auto; scrollbar-width: none; border-bottom: 1px solid var(--pp-line); }
.pp .pp-tabs-wrap::-webkit-scrollbar { display: none; }
.pp .nav-tabs.pp-tabs { flex-wrap: nowrap; border-bottom: 0; }
.pp .pp-tabs .nav-link { position: relative; margin: 0; padding: 11px 14px 13px; border: 0; border-radius: 0; background: transparent; color: var(--pp-muted); font-size: 13px; font-weight: 500; white-space: nowrap; }
.pp .pp-tabs .nav-link:hover, .pp .pp-tabs .nav-link:focus { border: 0; background: transparent; color: var(--pp-accent-dark); }
.pp .pp-tabs .nav-link.active { border: 0; background: transparent; color: var(--pp-accent-dark); font-weight: 600; }
.pp .pp-tabs .nav-link.active::after { content: ""; position: absolute; inset: auto 0 -1px; border-block-end: 3px solid var(--pp-accent); }
.pp .pp-tabs .nav-link:focus-visible { outline: 2px solid var(--pp-accent); outline-offset: -3px; }
.pp .pp-panel:focus { outline: 0; }
.pp .pp-panel:focus-visible { outline: 2px solid var(--pp-accent); outline-offset: -2px; }

.pp .pp-segment button:focus-visible, .pp .pp-snippet:focus-visible { outline: 2px solid var(--pp-accent); outline-offset: -2px; }

.pp .pp-card { border: 1px solid var(--pp-line); border-radius: 6px; margin-bottom: 1rem !important; outline: 0; box-shadow: none; }
.pp .pp-pad { padding: 16px 20px; }
/* AdminLTE clears floats with an ::after, which takes a place in a flex header; the rows under some bring their own line */
.pp .card-header.pp-row::after { content: none; }
.pp .card-header:has(+ :is(.pp-inactive, .pp-empty)) { border-bottom: 0; }
.pp .pp-toolbar { padding: 14px 20px 0; }
.pp .pp-view-help { max-width: 460px; color: var(--pp-muted); font-size: 12px; line-height: 1.4; text-align: end; }
@media (max-width: 991.98px) { .pp .pp-view-help { width: 100%; text-align: start; } }
.pp .pp-foot { padding: 0 20px 14px; color: var(--pp-muted); font-size: 13px; }
.pp .pp-empty { padding: 36px 20px; text-align: center; border-top: 1px solid var(--pp-line); }
.pp .pp-empty > i { display: block; margin: 0 auto 10px; color: var(--pp-accent); font-size: 26px; }
.pp .pp-empty > b { display: block; color: #212529; font-size: 14px; }
.pp .pp-empty > p { max-width: 420px; margin: 4px auto 0; }
.pp .pp-inactive { padding: 11px 20px; border-block: 1px solid var(--pp-line); margin-bottom: -1px; }
.pp .pp-inactive + .pp-foot { padding-top: 13px; }

.pp .pp-segment { display: inline-flex; }
.pp .pp-segment button { padding: 6px 13px; margin-inline-start: -1px; border: 1px solid #cfd7df; background: #fff; font-size: 13px; font-weight: 500; }
.pp .pp-segment button:first-child { margin: 0; border-start-start-radius: 4px; border-end-start-radius: 4px; }
.pp .pp-segment button:last-child { border-start-end-radius: 4px; border-end-end-radius: 4px; }
.pp .pp-segment .selected { position: relative; z-index: 1; background: var(--pp-accent-soft); border-color: var(--pp-accent); color: var(--pp-accent-dark); }

.pp .pp-tag, .pp .pp-note, .pp .pp-count { display: inline-block; padding: 2px 8px; border-radius: 12px; background: #e1f6eb; color: #15744a; font-size: 12px; font-weight: 600; white-space: nowrap; }
.pp .pp-tag.amber, .pp .pp-count { background: #fff2d8; color: var(--pp-amber); }
.pp .pp-tag.gray { background: #edf0f3; color: #526479; }
.pp .pp-note { border-radius: 4px; background: var(--pp-accent-soft); color: var(--pp-accent-dark); }
.pp .pp-count { padding: 0 7px; margin-inline-start: 6px; }
.pp .pp-segment .pp-count { background: #edf0f3; color: #526479; }
.pp .pp-count.bad { background: #fbe3e1; color: #a1302a; }

/* Tables: set in from the card with a line of their own, so their grey headings stay apart from the card's. A long or
   wide one scrolls in its box, its headings and first column staying in view. */
.pp .pp-scroll { container-type: inline-size; position: relative; overflow: auto; max-height: max(320px, calc(100vh - 290px)); margin: 16px 20px; border: 1px solid var(--pp-line); border-radius: 6px; }
/* Fixed columns: they keep their width whatever is picked or typed in them. --cols: how many between the first and Actions;
   --col: the least each needs, past which the table scrolls. */
.pp .pp-table { --first: 180px; --act: 80px; --col: 266px; table-layout: fixed; width: 100%; min-width: calc(var(--first) + var(--act) + var(--cols, 0) * var(--col)); border-collapse: separate; border-spacing: 0; }
.pp .pp-prices { --first: 200px; --act: 100px; --col: 150px; }
.pp .pp-compact { --col: 194px; }
.pp .pp-diff { min-width: 0; margin-top: 10px; }
.pp .pp-diff th:first-child { width: 60%; }
.pp .pp-table :is(th, td) { padding: 10px 12px; border-bottom: 1px solid var(--pp-line); background: #fff; vertical-align: middle; text-align: start; }
@media (min-width: 768px) { .pp .pp-table tr > :not(:last-child) { border-inline-end: 1px solid var(--pp-line); } }
.pp .pp-table tbody:last-child tr:last-child > * { border-bottom: 0; }
.pp .pp-table thead th { position: sticky; top: 0; z-index: 2; border-bottom-color: #cfd8e0; background: #f1f4f7; color: #212529; font-size: 13px; font-weight: 600; white-space: nowrap; }
.pp .pp-table thead .pp-note { background: #fff; }
.pp .pp-table tr > :first-child { position: sticky; inset-inline-start: 0; z-index: 1; width: var(--first); overflow-wrap: break-word; }
.pp .pp-table thead th:first-child { z-index: 3; }
.pp .pp-table tbody tr:not(.pp-group):hover > :is(td, th) { background: #f8fbfd; }
.pp .pp-table tbody tr:not(.pp-group) > th { font-weight: 400; }
.pp .pp-table .pp-group th { padding-block: 14px 6px; color: var(--pp-accent-dark); font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; position: static; }
/* Its name stays in view when the table scrolls sideways */
.pp .pp-group span { position: sticky; inset-inline-start: 12px; }
/* An add-on's name as it's written, and what its price is for */
.pp .pp-table .pp-addon th { padding-block: 12px 8px; background: var(--pp-accent-soft); font-size: 14px; text-transform: none; letter-spacing: 0; white-space: normal; }
.pp .pp-addon small { margin-inline-start: 10px; font-weight: 400; }
.pp .pp-table .pp-act { width: var(--act); text-align: end; white-space: nowrap; }
.pp .pp-prices th .pp-row { gap: 6px; max-width: 300px; }
.pp .pp-table .pp-trial { background: #f4f9fc; }
/* Many columns, or little room for them: the number above its select, so more of them fit */
.pp .pp-compact :is(th, td) { padding-inline: 10px; }
.pp .pp-compact .pp-cell { flex-wrap: wrap; width: 174px; }
.pp .pp-compact :is(.pp-amount, .pp-select, .pp-ends, .pp-unit) { width: 174px; }
@container (max-width: 980px) {
    .pp .pp-table:not(.pp-prices) { --col: 198px; }
    .pp .pp-cell { flex-wrap: wrap; width: 174px; }
    .pp .pp-cell :is(.pp-amount, .pp-select, .pp-ends, .pp-unit) { width: 174px; }
}
.pp .pp-diff :is(th, td) { padding: 9px 8px; font-size: 13px; overflow-wrap: break-word; }
.pp .pp-snippet { display: block; max-width: 100%; margin-top: 2px; padding: 0; overflow: hidden; border: 0; background: none; color: var(--pp-muted); font-size: 13px; text-align: start; text-overflow: ellipsis; white-space: nowrap; }
.pp .pp-snippet:hover { color: var(--pp-accent-dark); text-decoration: underline; }

/* An amount: the currency, then the number. Yellow: edited since the last save. Red: to fix. */
.pp .pp-money { display: flex; align-items: center; max-width: 300px; min-width: 0; padding-inline-start: 12px; border: 1px solid #cdcdcd; border-radius: 4px; background: #fff; color: var(--pp-muted); }
.pp .pp-money input { width: 100%; min-width: 0; padding: 6px 12px; border: 0; outline: 0; background: transparent; color: #212529; font-weight: 500; text-align: end; font-variant-numeric: tabular-nums; }
.pp .pp-money:focus-within { border-color: var(--pp-accent); box-shadow: 0 0 0 .2rem rgba(60, 141, 188, .25); }
.pp .pp-changed, .pp .pp-cell.pp-changed-cell :is(.form-control, .vs__dropdown-toggle) { background-color: #fff7dc; }
.pp .pp-bad { border-color: #d54343; background: #fff3f2; }
.pp .pp-reason { display: block; margin-top: 3px; color: #a1302a; font-size: 12px; }
.pp input[type="number"] { appearance: textfield; }
.pp input[type="number"]::-webkit-inner-spin-button { appearance: none; margin: 0; }
.pp .pp-cell { display: flex; align-items: flex-start; gap: 6px; }
.pp .pp-cell.pp-date { flex-wrap: wrap; max-width: 235px; }
.pp .pp-amount { width: 74px; flex: none; }
.pp .pp-select { width: 162px; flex: none; }
.pp .pp-ends { width: 235px; flex: none; }
.pp .pp-unit { width: 105px; flex: none; }
.pp .pp-trial .vs__dropdown-toggle { background-color: #fff; }
.pp .pp-off .vs__selected { color: var(--pp-muted); }

/* A sticky save bar with a state dot: amber while work is pending, green once it is on the server */
.pp .pp-savebar { position: sticky; bottom: 0; z-index: 5; padding: 10px 20px; border-top: 1px solid var(--pp-line); background: var(--pp-head); box-shadow: 0 -6px 18px rgb(16 42 67 / .07); }
.pp .pp-save-status { display: inline-flex; align-items: center; gap: 8px; min-width: 0; color: var(--pp-muted); font-weight: 500; }
.pp .pp-status-dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: #28a745; box-shadow: 0 0 0 3px rgb(40 167 69 / .13); }
.pp .pp-has-issues .pp-status-dot, .pp .pp-dirty .pp-status-dot { background: #e0a800; box-shadow: 0 0 0 3px rgb(224 168 0 / .16); }
.pp .pp-shortcut { margin-inline-start: 4px; color: var(--pp-muted); }
@media (max-width: 767.98px) {
    .pp .pp-savebar { padding: 9px 12px; }
    .pp .pp-save-status { font-size: 12px; }
}

.pp .pp-modal-body { max-height: 70vh; overflow: auto; }
.pp .pp-modal-body > :is(h3, p):first-child { margin-top: 0; }
.pp .pp-add { display: flex; align-items: flex-end; gap: 8px; margin-top: 12px; }
.pp .pp-add > :first-child { flex: 1; min-width: 0; }
.pp .pp-list { max-height: 45vh; overflow: auto; }
.pp .pp-savebar .ms-auto { justify-content: flex-end; }
.pp .pp-item { padding: 11px 0; border-top: 1px solid var(--pp-line); }
.pp .pp-item small { display: block; }
.pp .pp-opt { margin-top: 12px; flex-wrap: nowrap; }
.pp .pp-opt > div { flex: 1; }
.pp .pp-fixes { margin: 0; padding-inline-start: 18px; }
.pp .pp-fixes li { margin-bottom: 6px; }
.pp .pp-review-summary { gap: 10px 18px; margin-bottom: 14px; padding: 10px 12px; border: 1px solid var(--pp-line); border-radius: 6px; background: var(--pp-head); color: var(--pp-muted); font-size: 13px; }
.pp .pp-review-summary span { display: inline-flex; align-items: center; gap: 6px; }
.pp .pp-review-summary b { color: #212529; }
.pp .pp-trial-switch { gap: 8px 12px; }
.pp .pp-switch-label { padding: 0; border: 0; background: none; color: var(--pp-accent-dark); font-size: 13px; font-weight: 600; text-decoration: none; }
.pp .pp-switch-label:hover { text-decoration: underline; }
.pp .pp-switch-label:focus-visible { outline: 2px solid var(--pp-accent); outline-offset: 3px; }
.pp .pp-trial-fields { display: flex; align-items: flex-start; flex-wrap: wrap; gap: 8px 16px; }
.pp .pp-field-label { margin: 0; padding-top: 6px; font-weight: 600; }
.pp .pp-field-hint { color: var(--pp-muted); font-size: 12px; }

/* Customer preview: store-like cards, with the price as the clear focal point */
.pp .pp-preview-body { background: var(--pp-head); }
.pp .pp-preview-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
.pp .pp-preview-head .pp-segment button { padding: 5px 12px; }
.pp .pp-preview-head small { font-size: 12px; }
.pp .pp-preview-card { padding: 16px !important; border: 1px solid var(--pp-line) !important; border-radius: 8px !important; background: #fff !important; box-shadow: 0 1px 2px rgb(16 42 67 / .05); }
.pp .pp-preview-card-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
.pp .pp-preview-main { flex: 1 1 auto; min-width: 0; }
.pp .pp-preview-side { flex: none; text-align: end; }
.pp .pp-preview-name { font-size: 14px; font-weight: 600; color: #212529; }
.pp .pp-preview-desc { margin-top: 2px; color: var(--pp-muted); font-size: 12px; }
.pp .pp-preview-price { font-size: 1.25rem; font-weight: 700; color: #212529; font-variant-numeric: tabular-nums; line-height: 1.2; }
.pp .pp-preview-renew { color: var(--pp-muted); font-size: 12px; }
.pp .pp-preview-section { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--pp-line); }
.pp .pp-preview-section-title { display: flex; align-items: center; gap: 6px; margin-bottom: 6px; color: var(--pp-muted); font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
.pp .pp-preview-list { display: flex; flex-direction: column; gap: 5px; }
.pp .pp-preview-list li { color: #3d4b5a; font-size: 12px; }
.pp .pp-preview-list li i { color: #28a745; }
.pp .pp-preview-addon { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12px; }
.pp .pp-preview-empty { padding: 28px 16px; border: 1px dashed var(--pp-line); border-radius: 8px; background: #fff; color: var(--pp-muted); text-align: center; }
.pp .pp-preview-empty i { display: block; margin-bottom: 8px; color: var(--pp-accent); font-size: 24px; }
.pp .pp-preview-empty b { display: block; color: #212529; }
@media (max-width: 575.98px) {
    .pp .pp-preview-card-top { flex-direction: column; gap: 8px; }
    .pp .pp-preview-side { text-align: start; }
}

@media (max-width: 767.98px) {
    .pp .pp-pad, .pp .pp-foot, .pp .pp-inactive { padding-inline: 12px; }
    .pp .pp-toolbar { padding: 12px 12px 0; }
    .pp .pp-segment button { padding-inline: 9px; }
    /* Each row a block: its name, then one line per column, named by data-label. Nothing scrolls sideways. */
    .pp .pp-scroll { max-height: none; margin: 12px; }
    .pp .pp-scroll :is(table, tbody) { display: block; min-width: 0; }
    .pp .pp-scroll thead { display: none; }
    .pp .pp-scroll tr { display: block; position: relative; padding: 10px 12px; border-bottom: 1px solid var(--pp-line); }
    .pp .pp-scroll tbody:last-child tr:last-child { border-bottom: 0; }
    .pp .pp-scroll tr > :is(th, td) { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: auto; min-width: 0; padding: 4px 0; border: 0; background: none; }
    .pp .pp-scroll tbody tr:hover > td:not(.pp-trial) { background: none; }
    .pp .pp-scroll tr > :first-child { position: static; display: block; width: auto; border: 0; padding-inline-end: 75px; padding-bottom: 6px; }
    .pp .pp-scroll tr.pp-group { padding: 12px 12px 4px; background: var(--pp-head); }
    .pp .pp-scroll tr.pp-group th { padding: 0 0 4px; }
    .pp .pp-scroll tr.pp-addon { padding-block: 10px; background: var(--pp-accent-soft); }
    .pp .pp-table .pp-addon th { padding: 0; background: none; }
    .pp .pp-addon small { display: block; margin: 0; }
    .pp .pp-scroll td[data-label]::before { content: attr(data-label); flex: none; color: var(--pp-muted); font-size: 13px; }
    .pp .pp-scroll .pp-trial { margin-inline: -6px; padding-inline: 6px; border-radius: 4px; background: #f4f9fc; }
    .pp .pp-scroll td.pp-act { position: absolute; top: 8px; inset-inline-end: 8px; justify-content: flex-end; padding: 0; }
    .pp .pp-scroll td > div:not(.pp-cell) { width: 190px; }
    .pp .pp-scroll .pp-cell { flex-wrap: wrap; justify-content: flex-end; width: 205px; }
    .pp .pp-scroll .pp-cell :is(.pp-select, .pp-ends) { flex: 1 1 100px; width: auto; min-width: 0; }
    .pp .pp-scroll .pp-cell .pp-ends { flex-basis: 100%; }
    .pp .pp-scroll .pp-cell .pp-amount { width: 64px; }
    .pp .pp-scroll .pp-cell .pp-unit { flex: 1; width: auto; }
    .pp .pp-snippet { max-width: 100%; }
}
</style>
