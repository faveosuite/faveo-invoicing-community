<template>
    <div v-if="show" class="card card-light mb-3">
        <div class="card-header">
            <h4 class="card-title">{{ __('message.filter') }}</h4>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-3">
                    <TextField
                        name="order_no"
                        :label="__('message.order_no')"
                        :value="form.order_no"
                        :onChange="(val) => form.order_no = val"
                        :placehold="__('message.exact_order_number')"
                    />
                </div>
                <div class="col-md-3">
                    <TreeSelect
                        name="product_id"
                        :label="__('message.product')"
                        :apiEndpoint="`${baseUrl}/dependency/products`"
                        dataKey="products"
                        :value="form.product_id"
                        :onChange="onProduct"
                    />
                </div>
                <!-- Plans belong to a product, so this shows once one is chosen -->
                <div v-if="productId" class="col-md-3">
                    <DynamicSelect
                        :key="productId"
                        name="plan_id"
                        :label="__('message.plan')"
                        :apiEndpoint="`${baseUrl}/dependency/product-plans?product_id=${productId}`"
                        dataKey="plans"
                        :value="form.plan_id"
                        :onChange="(val) => form.plan_id = val"
                    />
                </div>
                <div class="col-md-3">
                    <DynamicSelect name="kind" :label="__('message.order_col_kind')" :elements="OPTIONS.kind" :searchable="false" :value="form.kind" :onChange="(val) => form.kind = val" />
                </div>
                <div class="col-md-3">
                    <DynamicSelect name="state" :label="__('message.order_col_state')" :elements="OPTIONS.state" :searchable="false" :value="form.state" :onChange="(val) => form.state = val" />
                </div>
                <div class="col-md-3">
                    <DynamicSelect name="only" :label="__('message.order_filter_only')" :elements="ONLY" :searchable="false" :value="form.only" :onChange="(val) => form.only = val" />
                </div>
                <div class="col-md-3">
                    <DynamicSelect name="auto_renewal" :label="__('message.order_col_renewal')" :elements="OPTIONS.auto_renewal" :searchable="false" :value="form.auto_renewal" :onChange="(val) => form.auto_renewal = val" />
                </div>
                <div class="col-md-3">
                    <DynamicSelect name="auto_renewal_gateway" :label="__('message.auto_renewal_gateway')" :elements="OPTIONS.auto_renewal_gateway" :searchable="false" :value="form.auto_renewal_gateway" :onChange="(val) => form.auto_renewal_gateway = val" />
                </div>
                <div class="col-md-3">
                    <DynamicSelect
                        name="country"
                        :label="__('message.country')"
                        :apiEndpoint="`${baseUrl}/dependency/countries`"
                        dataKey="countries"
                        :value="form.country"
                        :onChange="(val) => form.country = val"
                    />
                </div>
                <div class="col-md-3">
                    <DatePicker name="from" :label="__('message.order_filter_ordered_from')" :value="form.from" :onChange="(val) => form.from = val" :placeholder="__('message.select_date')" />
                </div>
                <div class="col-md-3">
                    <DatePicker name="till" :label="__('message.order_filter_ordered_till')" :value="form.till" :onChange="(val) => form.till = val" :placeholder="__('message.select_date')" />
                </div>
                <div class="col-md-3">
                    <DatePicker name="ends_from" :label="__('message.order_filter_ends_from')" :value="form.ends_from" :onChange="(val) => form.ends_from = val" :placeholder="__('message.select_date')" />
                </div>
                <div class="col-md-3">
                    <DatePicker name="ends_till" :label="__('message.order_filter_ends_till')" :value="form.ends_till" :onChange="(val) => form.ends_till = val" :placeholder="__('message.select_date')" />
                </div>
                <!-- License filters only mean something for self-hosted orders -->
                <template v-if="licenseFilters">
                    <div class="col-md-3">
                        <DynamicSelect name="act_ins" :label="__('message.installations')" :elements="OPTIONS.act_ins" :value="form.act_ins" :onChange="(val) => form.act_ins = val" />
                    </div>
                    <div class="col-md-3">
                        <!-- Latest / Outdated always; version numbers once a product is picked -->
                        <DynamicSelect
                            :key="`version-${productId}`"
                            name="version"
                            :label="__('message.version')"
                            :apiEndpoint="`${baseUrl}/dependency/order-versions${productId ? `?product_id=${productId}` : ''}`"
                            dataKey="versions"
                            :value="form.version"
                            :onChange="(val) => form.version = val"
                        />
                    </div>
                    <div class="col-md-3">
                        <DynamicSelect name="license_mode" :label="__('message.order_col_license_mode')" :elements="OPTIONS.license_mode" :searchable="false" :value="form.license_mode" :onChange="(val) => form.license_mode = val" />
                    </div>
                    <div class="col-md-3">
                        <TextField name="domain" :label="__('message.domain')" :value="form.domain" :onChange="(val) => form.domain = val" :placeholder="__('message.search_by_domain')" />
                    </div>
                </template>
                <div class="col-md-3">
                    <FeatureFilterField v-model="form.features" :items="features" />
                </div>
            </div>

        </div>
        <div class="card-footer d-flex gap-2">
            <action-button action="apply" type="button" @click="apply" />
            <action-button action="reset" type="button" @click="reset" />
            <action-button action="cancel" type="button" @click="$emit('close')" />
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue'
import http from '@/plugins/axios'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import FeatureFilterField from './FeatureFilterField.vue'
import { OPTIONS } from './orderFilterOptions.js'

const props = defineProps({
    show:          { type: Boolean, default: false },
    baseUrl:       { type: String, default: '' },
    initialValues: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['apply', 'reset', 'close'])

// "Show only" picks one of these; each is sent as its own flag (trial=1, cancelling=1).
const ONLY = [
    { id: 'trial',      name: __('message.order_filter_trial') },
    { id: 'cancelling', name: __('message.order_filter_cancelling') },
]

// How a feature may be narrowed down, by its type.
const CONDITIONS = { number: ['min', 'max'], select: ['in'], text: ['contains'], date: ['from', 'till'] }

/** Applied feature filter ({ code: 'yes' | 'no' | { min, max, in, contains, from, till } }) as editable rows. */
function featureRows(filter) {
    return Object.entries(filter ?? {}).map(([code, match]) => {
        const c = typeof match === 'object' && match ? match : {}
        return {
            code,
            has: match === 'no' ? 'no' : 'yes',
            min: c.min ?? '', max: c.max ?? '', in: [].concat(c.in ?? []), contains: c.contains ?? '', from: c.from ?? '', till: c.till ?? '',
        }
    })
}

const empty = () => ({
    order_no: '', product_id: null, plan_id: null, kind: null, from: null, till: null,
    country: null,
    state: null, ends_from: null, ends_till: null, only: null,
    auto_renewal: null, auto_renewal_gateway: null,
    act_ins: null, version: null, license_mode: null, domain: '',
    features: [],
})

// API-loaded selects only send back their id/code, which can't be turned back into a
// labelled option here, so keep the option already picked when it still matches.
const keep = (current, value, key = 'id') =>
    current && value != null && String(current[key]) === String(value) ? current : null
const option = (key, value) => OPTIONS[key].find(o => o.id === value) ?? null

function resolveForm(values, current = {}) {
    return {
        ...empty(),
        order_no:   values.order_no ?? '',
        domain:     values.domain ?? '',
        from:       values.from ?? null,
        till:       values.till ?? null,
        ends_from:  values.ends_from ?? null,
        ends_till:  values.ends_till ?? null,
        only:       ONLY.find(o => values[o.id]) ?? null,
        product_id: keep(current.product_id, values.product_id),
        plan_id:    keep(current.plan_id, values.plan_id),
        country:    keep(current.country, values.country, 'code'),
        version:    keep(current.version, values.version),
        features:   featureRows(values.feature_filter),
        ...Object.fromEntries(Object.keys(OPTIONS).map(key => [key, option(key, values[key])])),
    }
}

const form = reactive(resolveForm(props.initialValues))

// Every feature, read once when the panel first opens (names, types and categories for the rows).
const features = ref([])
watch(() => props.show, async (shown) => {
    if (!shown || features.value.length) return
    try {
        features.value = (await http.get('/entitlements')).data.data?.entitlements ?? []
    } catch {
        // The other filters still work.
    }
}, { immediate: true })

const info = (row) => features.value.find(f => f.code === row.code) ?? { label: row.code }

/** What one row asks for: 'no', its type's conditions (has it, and…), or plain 'yes'. */
function featureMatch(row) {
    if (row.has === 'no') return 'no'
    const conditions = Object.fromEntries((CONDITIONS[info(row).type] ?? [])
        .map(key => [key, row[key]])
        .filter(([, v]) => (Array.isArray(v) ? v.length : v !== '' && v !== null && v !== undefined)))
    return Object.keys(conditions).length ? conditions : 'yes'
}

// A link (dashboard) changes the filters from outside: show what is applied.
watch(() => props.initialValues, (values) => Object.assign(form, resolveForm(values, form)))

// Only a real product has plans (not the paid / unpaid choices)
const productId = computed(() => {
    const id = form.product_id?.id ?? form.product_id
    return /^\d+$/.test(String(id ?? '')) ? id : null
})

// Plans and version numbers belong to a product: a new product drops them (Latest / Outdated fit any).
function onProduct(val) {
    form.product_id = val
    form.plan_id = null
    if (!['Latest', 'Outdated'].includes(form.version?.id)) form.version = null
}

// License filters only mean something for self-hosted orders.
const licenseFilters = computed(() => !form.kind || form.kind.id === 'self_hosted')

/** The filters as request values. */
function apply() {
    const params = {}
    Object.entries(form).forEach(([k, v]) => {
        if (v === '' || v === null || v === false) return
        if (!licenseFilters.value && ['act_ins', 'version', 'license_mode', 'domain'].includes(k)) return
        if (k === 'features') {
            if (v.length) params.feature_filter = Object.fromEntries(v.map(row => [row.code, featureMatch(row)]))
        } else if (k === 'only') {
            params[v.id] = 1
        } else if (typeof v === 'object') {
            params[k] = k === 'country' ? v.code : v.id
        } else {
            params[k] = v
        }
    })
    emit('apply', params)
}

function reset() {
    Object.assign(form, empty())
    emit('reset')
}
</script>
