<template>
    <div>
        <AppAlert componentName="invoices-create" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.create-invoice') }}</h4>
            </div>

            <div class="card-body">
                <form @submit.prevent="submit">
                    <div class="row">
                        <!-- User -->
                        <div class="col-md-4">
                            <DynamicSelect
                                name="user"
                                :label="__('message.client')"
                                :required="true"
                                :apiEndpoint="`${baseUrl}/dependency/users`"
                                dataKey="managers"
                                :disabled="!!route.query.clientid"
                                :value="form.user"
                                :onChange="onChange"
                                :error="errors.user"
                            >
                                <template #option="option">
                                    {{ option.name }} &lt;{{ option.email }}&gt;
                                </template>
                                <template #selected-option="option">
                                    {{ option.name }} &lt;{{ option.email }}&gt;
                                </template>
                            </DynamicSelect>
                        </div>

                        <!-- Date -->
                        <div class="col-md-4">
                            <DatePicker
                                name="date"
                                :label="__('message.invoice_date')"
                                :required="true"
                                :value="form.date"
                                :disabledDate="(d) => d > new Date()"
                                :onChange="onChange"
                                :error="errors.date"
                            />
                        </div>

                        <!-- Product -->
                        <div class="col-md-4">
                            <TreeSelect
                                name="product"
                                :label="__('message.product')"
                                :required="true"
                                :apiEndpoint="`${baseUrl}/dependency/products`"
                                dataKey="products"
                                :value="form.product"
                                :onChange="onProductChange"
                                :placeholder="__('message.select_product')"
                                :error="errors.product"
                            />
                        </div>

                        <!-- Plan (shows when product selected): required, the order's license comes from it -->
                        <div v-if="form.product" class="col-md-4">
                            <DynamicSelect
                                name="plan"
                                :label="__('message.plan')"
                                :required="true"
                                :apiEndpoint="`${baseUrl}/dependency/product-plans?product_id=${productId}`"
                                dataKey="plans"
                                :value="form.plan"
                                :onChange="onPlanChange"
                                :error="errors.plan"
                            />
                        </div>

                        <!-- Price -->
                        <div class="col-md-4">
                            <TextField
                                name="price"
                                :label="__('message.price')"
                                :required="true"
                                :value="form.price"
                                :onChange="onChange"
                                placehold="0.00"
                                :error="errors.price"
                            />
                        </div>

                        <!-- Coupon Code -->
                        <div class="col-md-4">
                            <TextField
                                name="code"
                                :label="__('message.coupon-code')"
                                :value="form.code"
                                :onChange="onChange"
                            />
                        </div>

                        <!-- Domain (conditional: product requires it) -->
                        <div v-if="dynamic.required_domain" class="col-md-4">
                            <TextField
                                name="domain"
                                :label="__('message.domain')"
                                :required="true"
                                :value="form.domain"
                                :onChange="onChange"
                                :error="errors.domain"
                            />
                        </div>

                        <!-- Cloud Domain (conditional: cloud product) -->
                        <div v-if="dynamic.is_cloud_product" class="col-md-4">
                            <TextField
                                name="cloud_domain"
                                :label="__('message.cloud_domain_label')"
                                :required="true"
                                :value="form.cloud_domain"
                                :onChange="onChange"
                                :error="errors.cloud_domain"
                                :suffix="dynamic.cloud_domain_suffix ? `.${dynamic.cloud_domain_suffix}` : ''"
                            />
                        </div>

                        <!-- Quantity (conditional: product allows qty modification) -->
                        <div v-if="dynamic.show_quantity" class="col-md-4">
                            <NumberField
                                name="quantity"
                                :label="__('message.quantity')"
                                :value="form.quantity"
                                :onChange="onChange"
                            />
                        </div>

                        <!-- Extras the plan sells (Agents, Storage…): how many on top of what it includes -->
                        <div v-for="extra in dynamic.extras" :key="extra.entitlement_id" class="col-md-4">
                            <NumberField
                                :name="`extras.${extra.entitlement_id}`"
                                :label="extra.label"
                                :hint="extra.included !== null ? __('message.plan_summary_included', { count: extra.included }) : ''"
                                :max="extra.type === 'boolean' ? 1 : ''"
                                :value="form.extras[extra.entitlement_id]"
                                :onChange="v => (form.extras[extra.entitlement_id] = v)"
                            />
                        </div>

                    </div>
                </form>
            </div>

            <div class="card-footer">
                <action-button action="create" type="button" :loading="saving" :label="__('message.generate-invoice')" @click="submit" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { validateForm, extractId } from '@/helpers/formUtils.js'
import { buildInvoiceCreateSchema } from '@/validations/admin/invoiceValidations'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import NumberField from '@/components/Reusable/FormField/NumberField.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const COMPONENT = 'invoices-create'
const baseUrl = useBaseUrl()

const router = useRouter()
const route  = useRoute()
const { errors, setErrors, setFieldError } = useForm()

const saving = ref(false)

const form = reactive({
    user:         null,
    date:         null,
    product:      null,
    plan:         null,
    price:        '',
    code:         '',
    domain:       '',
    cloud_domain: '',
    quantity:     1,
    extras:       {}, // { <entitlement id>: quantity }
})

const dynamic = reactive({
    required_domain: false,
    is_cloud_product: false,
    cloud_domain_suffix: '',
    show_quantity: false,
    extras: [],
})

const productId = computed(() => {
    if (!form.product) return ''
    return extractId(form.product)
})

onMounted(async () => {
    const clientid = route.query.clientid
    if (clientid) {
        try {
            const res = await http.get(`/user/${clientid}`)
            const u = res.data?.data
            if (u) {
                form.user = {
                    id:    u.id,
                    name:  `${u.first_name ?? ''} ${u.last_name ?? ''}`.trim(),
                    email: u.email,
                }
            }
        } catch { /* leave user field empty if fetch fails */ }
    }
})

function onChange(val, name) {
    setFieldError(name, undefined)
    form[name] = val
    // price is user-specific, so switching the client must re-price the
    // already-picked plan instead of keeping the previous client's price.
    if (name === 'user' && form.plan) fetchPrice()
}

function onProductChange(val) {
    setFieldError('product', undefined)
    form.product = val
    form.plan = null
    setPrice('')
    resetDynamicFields()
}

function onPlanChange(val, _name) {
    setFieldError('plan', undefined)
    form.plan = val
    if (val) {
        fetchPrice()
    } else {
        setPrice('')
        resetDynamicFields()
    }
}

// price is set programmatically (product/plan change, fetchPrice) rather
// than typed by the user, so it bypasses onChange's error-clearing — without
// this, a stale "required" error from an earlier failed submit keeps showing
// under the field even once a real price has loaded in.
function setPrice(value) {
    setFieldError('price', undefined)
    form.price = value
}

function resetDynamicFields() {
    dynamic.required_domain = false
    dynamic.is_cloud_product = false
    dynamic.cloud_domain_suffix = ''
    dynamic.show_quantity = false
    dynamic.extras = []
    form.domain = ''
    form.cloud_domain = ''
    form.quantity = 1
    form.extras = {}
}

async function fetchPrice() {
    const pid = productId.value
    const planId = extractId(form.plan)
    const userId = extractId(form.user)
    if (!pid || !planId) return

    try {
        const res = await http.post(`/get-price`, {
            product: pid,
            plan:    String(planId),
            user:    userId || null,
        })
        const data = res.data?.data ?? res.data
        setPrice(data.price ?? '')

        const fields = data.fields ?? {}
        dynamic.required_domain  = !!fields.required_domain
        // is_cloud_product is `{ domain: '<suffix>' }` when true, `false`
        // otherwise — same cloudSubDomain() suffix the client panel appends
        // after the subdomain the customer types (PlanCard.vue).
        dynamic.is_cloud_product    = !!fields.is_cloud_product
        dynamic.cloud_domain_suffix = fields.is_cloud_product?.domain || ''

        const qty = data.product_quantity ?? {}
        dynamic.show_quantity = !!qty.can_modify
        if (qty.can_modify) form.quantity = qty.quantity ?? 1

        dynamic.extras = data.extras ?? []
        form.extras = Object.fromEntries(dynamic.extras.map(e => [e.entitlement_id, e.quantity]))
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    }
}

async function submit() {
    if (!await validateForm(buildInvoiceCreateSchema(dynamic), form, setErrors)) return

    const planId = extractId(form.plan)

    const payload = {
        user:         extractId(form.user),
        date:         form.date,
        product:      productId.value,
        plan:         planId,
        price:        form.price,
        code:         form.code,
        domain:       dynamic.required_domain  ? form.domain       : null,
        cloud_domain: dynamic.is_cloud_product ? form.cloud_domain : null,
        quantity:     dynamic.show_quantity    ? form.quantity      : null,
        extras:       form.extras,
    }

    saving.value = true
    try {
        const res = await http.post(`/generate/invoice`, payload)
        successHandler(res, COMPONENT)
        // came in from a contact -> go back to that contact's invoices tab,
        // not the global list where the new invoice is a needle in a haystack.
        const clientid = route.query.clientid
        setTimeout(() => router.push(clientid ? `/users/${clientid}?tab=invoices` : '/invoices'), 2000)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}
</script>
