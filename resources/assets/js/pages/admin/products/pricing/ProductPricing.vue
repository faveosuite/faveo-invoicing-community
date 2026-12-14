<template>
    <div class="pp">
        <AppAlert :componentName="COMPONENT" />
        <div v-if="loading" class="text-center py-5"><loader /></div>

        <div v-else-if="p.product.value" class="card card-light">
            <!-- The product, and what applies to all of it -->
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h4 class="card-title d-flex flex-wrap align-items-center gap-2">
                    {{ p.product.value.name }}
                    <span class="badge bg-body border text-secondary fw-normal tabular-nums py-1 px-2" style="font-size: .75rem">{{ __('message.pricing_licenses', { count: p.liveLicenses.value }) }}</span>
                    <router-link :to="`/products/${p.product.value.id}/edit`" class="btn btn-link btn-sm text-decoration-none p-0 d-inline-flex align-items-center gap-1">
                        <span>{{ __('message.edit_product') }}</span><i class="fas fa-arrow-up-right-from-square" style="font-size: .72rem" aria-hidden="true"></i>
                    </router-link>
                </h4>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span v-if="!canApply" class="text-muted small">{{ applyBlocked }}</span>
                    <!-- Apply sends what is saved: unsaved edits first, and only with licenses to apply to -->
                    <action-button variant="light" size="sm" class="border" icon="fas fa-sync-alt" :label="__('message.pricing_apply_short')" :disabled="!canApply"
                                   :title="canApply ? __('message.pricing_apply_help') : applyBlocked" @click="showApply = true" />
                    <action-button v-if="mobile" variant="light" size="sm" class="border" icon="fas fa-eye" :label="__('message.pricing_preview_short')" @click="openSheet" />
                    <action-button v-else-if="!showPreview" variant="light" size="sm" class="border" icon="fas fa-table-columns" :label="__('message.pricing_show_preview')" @click="showPreview = true" />
                </div>
            </div>

            <div class="card-body px-2 px-sm-3">
                <!-- What still needs doing, each a way straight to its box. Amber while editing; red once a save
                     was refused (by the page or the server), with what the server said in the list too. -->
                <div v-if="toFix.length" class="pp-warnbar alert border py-2 px-3 mb-3 small rounded-2" :class="refused ? 'alert-danger' : 'alert-warning'">
                    <div class="fw-semibold mb-1" role="status">
                        <i class="fas me-1" :class="refused ? 'fa-circle-exclamation' : 'fa-triangle-exclamation'" aria-hidden="true"></i>
                        {{ refused ? __('message.pricing_save_refused') : __('message.pricing_to_fix_title', { count: toFix.length }) }}
                    </div>
                    <ul class="mb-0 ps-3">
                        <li v-for="(w, i) in toFix.slice(0, shownWarnings)" :key="i">
                            <button v-if="w.id" type="button" class="btn btn-link btn-sm p-0 text-start fw-semibold" :class="refused ? 'link-danger' : 'text-warning-emphasis'" @click="jump(w.id)">{{ w.text }}</button>
                            <span v-else>{{ w.text }}</span>
                        </li>
                    </ul>
                    <button v-if="toFix.length > shownWarnings" type="button" class="btn btn-link btn-sm p-0 mt-1 fw-semibold" @click="showAll = !showAll">
                        {{ showAll ? __('message.pricing_show_less') : __('message.pricing_more', { count: toFix.length - shownWarnings }) }}
                    </button>
                </div>

                <div class="row g-3 align-items-start">
                    <div :class="showPreview && !mobile ? 'col-12 col-lg-8' : 'col-12'">
                        <PriceSection :p="p" :all="allCurrencies" :addableOptions="addableOptions" :tried="tried" :mobile="mobile"
                                      @add-currency="addCurrency" @remove-currency="removeCurrency" @add-option="addOption" @remove-option="removeOption" @fill="fillFromBase" />
                        <FeatureSection :p="p" :all="allCurrencies" :tried="tried" :mobile="mobile" @remove="removeFeature" @copy-trial="copyToTrial" />
                        <DateSection :p="p" :tried="tried" :mobile="mobile" @remove="removeFeature" />
                    </div>
                    <!-- Beside the sections on wide screens; 70px clears the fixed admin top bar -->
                    <div v-if="showPreview && !mobile" class="col-12 col-lg-4 position-sticky" style="top: 70px; z-index: 4">
                        <PricingPreview :p="p" :all="allCurrencies" :currency="p.shown.value" collapsible @update:currency="c => (p.active.value = c)" @collapse="showPreview = false" />
                    </div>
                </div>
            </div>

            <!-- Save, as on the other pages; then what's still open -->
            <div class="pp-savebar card-footer d-flex flex-wrap align-items-center gap-3">
                <action-button action="save" :loading="saving" :title="__('message.pricing_save_shortcut')" @click="save" />
                <action-button v-if="p.dirty.value" variant="secondary" icon="fas fa-rotate-left" :label="__('message.pricing_discard')" @click="discard" />
                <span class="small" aria-live="polite">
                    <template v-if="refused">
                        <span class="badge text-bg-danger me-1">{{ __('message.pricing_blocking', { count: toFix.length }) }}</span>
                        <button v-if="toFix[0].id" type="button" class="btn btn-link btn-sm p-0 text-danger fw-semibold" @click="jump(toFix[0].id)">{{ toFix[0].text }}</button>
                        <span v-else class="text-danger fw-semibold">{{ toFix[0].text }}</span>
                    </template>
                    <span v-else-if="p.dirty.value" class="text-warning">{{ __('message.pricing_unsaved') }}</span>
                </span>
            </div>
        </div>

        <!-- Phones: the preview as a sheet from the bottom -->
        <template v-if="sheet">
            <!-- A dialog: focus moves in and stays in, Escape closes it, focus goes back to the Preview button -->
            <div ref="sheetEl" class="offcanvas offcanvas-bottom show border-top rounded-top-3 shadow" tabindex="-1" style="height: 85vh; visibility: visible; z-index: 1085" role="dialog" aria-modal="true"
                 :aria-label="__('message.pricing_store_preview')" @keydown="onSheetKey">
                <div class="offcanvas-header bg-light border-bottom py-2 px-3">
                    <h5 class="offcanvas-title fs-6 fw-semibold">{{ __('message.pricing_store_preview') }}</h5>
                    <button ref="sheetClose" type="button" class="btn-close" :aria-label="__('message.close')" @click="closeSheet"></button>
                </div>
                <div class="offcanvas-body bg-body-tertiary p-3" style="overscroll-behavior: contain">
                    <PricingPreview :p="p" :all="allCurrencies" :currency="p.shown.value" @update:currency="c => (p.active.value = c)" />
                </div>
            </div>
            <div class="offcanvas-backdrop fade show" style="z-index: 1080" @click="closeSheet"></div>
        </template>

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
import { ref, computed, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, onBeforeRouteLeave } from 'vue-router'
import { isEmpty } from '../plans/planFeatures'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { usePricing } from './usePricing'
import PriceSection from './components/PriceSection.vue'
import FeatureSection from './components/FeatureSection.vue'
import DateSection from './components/DateSection.vue'
import PricingPreview from './components/PricingPreview.vue'

/** A product's pricing as one plan; the state and rules are in usePricing. */
const COMPONENT = 'product-pricing'
const route = useRoute()
const p = usePricing(route.params.id)

const loading = ref(true)
const saving = ref(false)
const showApply = ref(false)
const allCurrencies = ref([]) // every enabled currency: { id, symbol, label }

// Phones get cards instead of tables, and the preview as a sheet
const media = globalThis.matchMedia?.('(max-width: 767.98px)')
const mobile = ref(media?.matches ?? false)
const onMedia = e => { mobile.value = e.matches }
media?.addEventListener('change', onMedia)
onBeforeUnmount(() => media?.removeEventListener('change', onMedia))
const showPreview = ref(true)
const sheet = ref(false)

// What can be added: each unused term. "14 days" is left out: it reads as the free trial.
// By kind, each saying how it renews, for the picker
const kindOf = r => (r.label === 'One Time' ? 'once' : Number(r.period?.days) >= 365 ? 'years' : 'months')
const addableOptions = computed(() => p.optionRows.value.filter(r => !r.term && r.label !== '14 days').map(r => ({
    id: r.key, name: r.label, group: __(`message.pricing_group_${kindOf(r)}`),
    meta: kindOf(r) === 'once' ? __('message.pricing_meta_once') : __('message.pricing_meta_renews', { term: r.label.toLowerCase() }),
})))
const addOption = key => p.setOption(p.optionRows.value.find(r => r.key === key), true)

const canApply = computed(() => p.liveLicenses.value > 0 && !p.dirty.value)
const applyBlocked = computed(() => (!p.liveLicenses.value ? __('message.pricing_no_live') : __('message.plan_save_before_apply')))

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
const showAll = ref(false)
const shownWarnings = computed(() => (showAll.value ? Infinity : mobile.value ? 2 : 5))

// Scrolls a box into view and puts the cursor in it; no smooth scroll for those who asked for less motion
async function jump(id) {
    await nextTick()
    const el = document.getElementById(id)
    if (!el) return
    const still = globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    el.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'center' })
    el.focus?.({ preventScroll: true })
}

// The phone's preview sheet
const sheetEl = ref(null)
const sheetClose = ref(null)
let sheetOpener = null
function openSheet() {
    sheetOpener = document.activeElement
    sheet.value = true
    nextTick(() => sheetClose.value?.focus())
}
function closeSheet() {
    sheet.value = false
    nextTick(() => sheetOpener?.focus?.())
}
// Escape closes; Tab stays inside the sheet
function onSheetKey(e) {
    if (e.key === 'Escape') return closeSheet()
    if (e.key !== 'Tab') return
    const items = [...(sheetEl.value?.querySelectorAll('button, [href], input, select, [tabindex]:not([tabindex="-1"])') ?? [])].filter(el => !el.disabled)
    if (!items.length) return
    const [first, last] = [items[0], items.at(-1)]
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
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
    const typed = p.terms.value.some(t => !isEmpty(t.prices[cur]?.add_price))
    if (!typed) return p.removeCurrency(cur)
    ask.value = {
        title: __('message.pricing_remove_currency', { currency: cur }), message: __('message.pricing_remove_currency_confirm', { currency: cur }),
        button: __('message.remove'), run: () => p.removeCurrency(cur),
    }
}

// Empty prices of one currency from the main one, at the rate typed; prices stay whole numbers.
function fillFromBase(to, rate) {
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
            put(((f.prices[r.term.key] ??= {})[to] ??= { unit_price: '', renew_price: '', offer_percent: '' }), 'unit_price', fs.unit_price)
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

// A removed feature or date, or an unused billing option, can be put back from the note
function removeFeature(f) {
    const was = { mode: f.mode, on: f.on }
    p.remove(f)
    say(__('message.pricing_removed', { feature: f.label }), () => Object.assign(f, was))
}
// A cycle orders use only goes off sale; an unused one is dropped with its prices.
function removeOption(row) {
    const term = row.term
    const at = p.terms.value.indexOf(term)
    p.setOption(row, false)
    if (p.terms.value.includes(term)) say(__('message.pricing_taken_off', { term: row.label, count: term.live_licenses || 0 }))
    else say(__('message.pricing_removed', { feature: row.label }), () => p.terms.value.splice(at, 0, term))
}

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
        // Said where it is, before anything goes to the server
        return jump(p.problems.value[0].id)
    }
    saving.value = true
    try {
        successHandler(await p.save(), COMPONENT)
        tried.value = false
    } catch (e) {
        // The server's field errors go on their boxes and in the list; anything else to the page's alert
        errorHandler(e, COMPONENT, { setErrors: map => p.setServerErrors(map) })
        const first = p.serverErrors.value.find(x => x.id)
        if (first) jump(first.id)
    } finally {
        saving.value = false
    }
}

defineExpose({ p, save })
</script>

<style>
/* The few helpers Bootstrap and AdminLTE don't have. Not scoped: the sections draw cells with render functions. */
.pp .tabular-nums { font-variant-numeric: tabular-nums; }
.pp input[type="number"]::-webkit-inner-spin-button, .pp input[type="number"]::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
.pp input[type="number"] { -moz-appearance: textfield; }
/* AdminLTE clears floats with an ::after, which breaks justify-content-between in flex headers */
.pp .card-header.d-flex::after, .pp .card-footer.d-flex::after { content: none !important; display: none !important; }
.pp .card-header .card-title { float: none; margin: 0; }
/* The pricing tables read like the other lists (DataTable): 14px text, .75rem cells, centred rows.
   Features and dates stack boxes in a cell, so those rows start at the top. */
.pp .pp-dt { font-size: 14px; }
.pp .pp-dt > :not(caption) > * > * { padding: .75rem; vertical-align: middle; }
.pp .pp-dt.align-top > tbody > tr > td { vertical-align: top; }
.pp .pp-dt th { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
/* Included / Add-on / —: the app's DynamicSelect, its box coloured by what's chosen */
.pp .pp-mode .vs__dropdown-toggle { font-weight: 600; }
.pp .pp-mode-included .vs__dropdown-toggle { background-color: var(--bs-success-bg-subtle); border-color: var(--bs-success-border-subtle); }
.pp .pp-mode-included .vs__selected { color: var(--bs-success-text-emphasis); }
.pp .pp-mode-optional .vs__dropdown-toggle { background-color: var(--bs-primary-bg-subtle); border-color: var(--bs-primary-border-subtle); }
.pp .pp-mode-optional .vs__selected { color: var(--bs-primary-text-emphasis); }
.pp .pp-mode-none .vs__selected { color: var(--bs-secondary-color); }
</style>
