<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ group ? __('message.pricing_group_title', { group: group.name }) : __('message.pricing_compare') }}</h4>
                <div v-if="currencies.length" class="card-tools d-flex flex-wrap gap-2">
                    <DynamicSelect name="compare_term" classname="mb-0" :elements="termChoices" :value="termChoices.find(t => t.id === term) ?? null"
                                   :clearable="false" :searchable="false" :ariaLabel="__('message.pricing_option')" :onChange="o => o && (term = o.id)" />
                    <DynamicSelect name="compare_currency" classname="mb-0" :elements="currencies.map(c => ({ id: c, name: c }))" :value="{ id: currency, name: currency }"
                                   :clearable="false" :searchable="false" :ariaLabel="__('message.currency')" :onChange="o => o && (currency = o.id)" />
                </div>
            </div>
            <div class="card-body">
                <div v-if="loading" class="text-center py-4"><loader /></div>
                <p v-else-if="!products.length" class="text-muted text-center py-4 mb-0">{{ __('message.no_records_found') }}</p>
                <div v-else class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead>
                            <tr>
                                <th scope="col" class="position-sticky start-0 bg-body" style="min-width: 140px"></th>
                                <th v-for="p in products" :key="p.product.id" scope="col" style="min-width: 170px">
                                    {{ p.product.name }}
                                    <div class="fw-normal small">
                                        <span class="badge" :class="onSale(p) ? 'bg-success' : 'bg-secondary'">{{ onSale(p) ? __('message.pricing_on_sale') : __('message.pricing_not_on_sale') }}</span>
                                        <span v-if="p.hidden" class="badge bg-light text-dark border ms-1">{{ __('message.hidden') }}</span>
                                    </div>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="table-light"><th :colspan="products.length + 1" scope="colgroup" class="small text-uppercase">{{ __('message.pricing_plan_price') }}</th></tr>
                            <tr v-for="t in shownTerms" :key="t">
                                <th scope="row" class="fw-normal position-sticky start-0 bg-body">{{ t }}</th>
                                <td v-for="p in products" :key="p.product.id">
                                    <template v-if="termOf(p, t)">
                                        <span v-if="!termOf(p, t).status" class="text-muted small">{{ __('message.pricing_off') }}</span>
                                        <template v-else-if="termOf(p, t).prices?.[currency]">
                                            <span class="fw-bold">{{ termOf(p, t).prices[currency].add_price }}</span>
                                            <span v-if="Number(termOf(p, t).prices[currency].offer_price) > 0" class="badge bg-info ms-1">-{{ termOf(p, t).prices[currency].offer_price }}%</span>
                                            <div class="small text-muted">{{ __('message.plan_summary_renews', { price: termOf(p, t).prices[currency].renew_price }) }}</div>
                                        </template>
                                        <span v-else class="text-danger small"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> {{ __('message.pricing_missing') }}</span>
                                    </template>
                                    <span v-else class="text-muted">—</span>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row" class="fw-normal">{{ __('message.pricing_free_trial') }}</th>
                                <td v-for="p in products" :key="p.product.id">
                                    <template v-if="trialOf(p)?.status">{{ __('message.pricing_days', { days: trialOf(p).days }) }}</template>
                                    <span v-else class="text-muted">{{ __('message.pricing_off') }}</span>
                                </td>
                            </tr>

                            <tr class="table-light"><th :colspan="products.length + 1" scope="colgroup" class="small text-uppercase">{{ __('message.features') }}</th></tr>
                            <tr v-for="f in featureRows" :key="f.id">
                                <th scope="row" class="fw-normal position-sticky start-0 bg-body">{{ f.label }}</th>
                                <td v-for="p in products" :key="p.product.id">{{ cellText(p, f.id) }}</td>
                            </tr>

                            <tr class="table-light">
                                <th scope="row" class="fw-normal">{{ __('message.pricing_live_licenses') }}</th>
                                <td v-for="p in products" :key="p.product.id">{{ p.terms.reduce((n, t) => n + t.live_licenses, 0) }}</td>
                            </tr>
                            <tr>
                                <th scope="row"></th>
                                <td v-for="p in products" :key="p.product.id">
                                    <router-link :to="`/products/${p.product.id}/pricing`" class="btn btn-sm btn-primary">
                                        <i class="fas fa-edit me-1" aria-hidden="true"></i>{{ __('message.edit') }}
                                    </router-link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="allWarnings.length" class="alert alert-warning mb-0">
                    <div class="fw-bold mb-1"><i class="fas fa-triangle-exclamation me-1" aria-hidden="true"></i>{{ __('message.pricing_to_fix', { count: allWarnings.length }) }}</div>
                    <ul class="mb-0 ps-3"><li v-for="w in allWarnings" :key="w">{{ w }}</li></ul>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

/** A product group's products side by side, as the store shows them: prices, trial, features. */
const COMPONENT = 'group-pricing'
const route = useRoute()

const loading = ref(true)
const group = ref(null)
const products = ref([])
const currency = ref('')
const term = ref('')

const paid = p => p.terms.filter(t => !t.is_trial)
const onSale = p => paid(p).some(t => t.status)
const trialOf = p => p.terms.find(t => t.is_trial)
const termOf = (p, name) => paid(p).find(t => t.name === name)

const currencies = computed(() => [...new Set(products.value.flatMap(p => p.currencies))])
// Options in the order the products list them (shortest first)
const termNames = computed(() => [...new Set(products.value.flatMap(p => paid(p).map(t => t.name)))])
const termChoices = computed(() => [{ id: '', name: __('message.pricing_all_options') }, ...termNames.value.map(t => ({ id: t, name: t }))])
const shownTerms = computed(() => (term.value ? [term.value] : termNames.value))

// Every feature any product includes or sells, once
const featureRows = computed(() => {
    const seen = new Map()
    products.value.forEach(p => p.features.filter(f => f.mode !== 'none').forEach(f => seen.set(f.id, f)))
    return [...seen.values()]
})

function cellText(p, id) {
    const f = p.features.find(x => x.id === id)
    if (!f || f.mode === 'none') return '—'
    if (f.mode === 'optional') {
        const first = paid(p).findIndex(t => t.status)
        const price = f.prices?.[p.terms.indexOf(paid(p)[first])]?.[currency.value]?.unit_price
        return price === undefined ? __('message.plan_mode_addon') : `${__('message.plan_mode_addon')} · ${currency.value} ${price}`
    }
    if (f.type === 'number') return f.value === null ? __('message.unlimited') : String(f.value)
    if (f.type === 'boolean') return '✓'
    return String(f.value ?? '—')
}

const allWarnings = computed(() => products.value.flatMap(p => (p.warnings ?? []).map(w => `${p.product.name}: ${w}`)))

onMounted(async () => {
    try {
        const res = await http.get(`/pricing/group/${route.params.id}`)
        group.value = res.data?.data?.group ?? null
        products.value = res.data?.data?.products ?? []
        currency.value = currencies.value[0] ?? ''
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})
</script>
