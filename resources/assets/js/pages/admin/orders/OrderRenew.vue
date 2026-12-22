<template>
    <div>
        <AppAlert componentName="orders-renew" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.renew_order') }}</h4>
            </div>

            <div class="card-body">
                <div v-if="renewBlocked" class="alert alert-warning">{{ renewBlocked }}</div>
                <form @submit.prevent="submit">
                    <div class="row">
                        <!-- Plan -->
                        <div class="col-md-4">
                            <DynamicSelect
                                name="plan"
                                :label="__('message.plan')"
                                :required="true"
                                :apiEndpoint="planEndpoint"
                                dataKey="plans"
                                :value="form.plan"
                                :onChange="onPlanChange"
                                :error="errors.plan"
                            />
                        </div>

                        <!-- Cost -->
                        <div class="col-md-4">
                            <label class="form-label fw-bold" for="renew-price">
                                {{ __('message.renew-price') }}<span class="text-danger ms-1">*</span>
                            </label>
                            <div class="input-group" :class="{ 'is-invalid': errors.cost }">
                                <span v-if="currencySymbol" class="input-group-text">{{ currencySymbol }}</span>
                                <input
                                    id="renew-price"
                                    type="number"
                                    step="0.01"
                                    class="form-control"
                                    :class="{ 'is-invalid': errors.cost }"
                                    :value="form.cost"
                                    @input="onChange($event.target.value, 'cost')"
                                />
                            </div>
                            <div v-if="errors.cost" class="invalid-feedback d-block">{{ errors.cost }}</div>
                        </div>

                        <!-- Payment Method -->
                        <div class="col-md-4">
                            <DynamicSelect
                                name="payment_method"
                                :label="__('message.payment_method')"
                                :required="true"
                                :elements="paymentMethods"
                                :value="selectedMethod"
                                :onChange="(val) => onChange(val?.value ?? '', 'payment_method')"
                                :error="errors.payment_method"
                            />
                        </div>

                    </div>
                </form>
            </div>

            <div class="card-footer">
                <action-button action="create" type="button" :loading="saving" :disabled="!!renewBlocked" :label="__('message.renew')" @click="submit" />
            </div>
        </div>

        <AppModal :showModal="!!renewAgain" :onClose="() => (renewAgain = '')" classname="modal-md">
            <template #title><h4>{{ __('message.renew_again_title') }}</h4></template>
            <template #fields><p class="mb-0">{{ renewAgain }}</p></template>
            <template #controls>
                <action-button action="create" type="button" :loading="saving" :label="__('message.renew_again')" @click="submit(true)" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { extractId } from '@/helpers/formUtils.js'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useFormKey } from '@/core/composables/useFormKey'

const COMPONENT = 'orders-renew'
const baseUrl = useBaseUrl()
const once = useFormKey()

const router = useRouter()
const route  = useRoute()
const { errors, setErrors, setFieldError } = useForm()

const orderId = route.params.id
const saving = ref(false)
const productId = ref(null)
const currencySymbol = ref('')
// Why this order can't be renewed now (OrderPolicy::adminRenew via /order/{id}); the server refuses too.
const renewBlocked = ref('')
// Renewed in the last 24 hours: the server's message, shown for the admin to confirm.
const renewAgain = ref('')

const form = reactive({
    plan:           null,
    cost:           '',
    payment_method: '',
})

const paymentMethods = [
    { name: __('message.cash'),           value: 'cash' },
    { name: __('message.check'),          value: 'check' },
    { name: __('message.online_payment'), value: 'online payment' },
    { name: 'Razorpay',       value: 'razorpay' },
    { name: 'Stripe',         value: 'stripe' },
    { name: __('message.credit_balance'), value: 'Credit Balance' },
]

const selectedMethod = computed(() =>
    paymentMethods.find(m => m.value === form.payment_method) ?? null
)

const planEndpoint = computed(() =>
    productId.value ? `${baseUrl}/dependency/product-plans?product_id=${productId.value}` : ''
)

onMounted(async () => {
    try {
        const res = await http.get(`/order/${orderId}`)
        const data = res.data?.data
        renewBlocked.value = data?.renew_blocked_reason || (data?.can_renew === false ? __('message.no_permission_for_action') : '')
        const order = data?.order
        if (order) {
            productId.value = order.product
            const planId = order.subscription?.plan?.id
            const planName = order.subscription?.plan?.name
            if (planId) {
                form.plan = { id: planId, name: planName }
                fetchCost(planId)
            }
        }
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    }
})

function onChange(val, name) {
    setFieldError(name, undefined)
    form[name] = val
}

function onPlanChange(val) {
    setFieldError('plan', undefined)
    form.plan = val
    form.cost = ''
    currencySymbol.value = ''
    if (val) fetchCost(extractId(val))
}

async function fetchCost(planId) {
    try {
        const res = await http.get(`/get-renew-cost`, {
            params: { plan: planId, order: orderId },
        })
        const data = res.data?.data
        form.cost = data?.renewalPrice ? data.renewalPrice.replace(/[^0-9.]/g, '') : ''
        const match = data?.formatted_price?.match(/^[^\d]+/)
        currencySymbol.value = match ? match[0].trim() : ''
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    }
}

async function submit(again = false) {
    const planId = extractId(form.plan)

    const errs = {}
    if (!planId) errs.plan = __('message.renew_plan')
    if (!form.cost) errs.cost = __('message.renew_price')
    if (!form.payment_method) errs.payment_method = __('message.payment_method')
    if (Object.keys(errs).length) { setErrors(errs); return }

    saving.value = true
    try {
        const res = await http.post(`/admin/renew/${orderId}`, {
            plan:           planId,
            payment_method: form.payment_method,
            cost:           form.cost,
            ...(again === true && { renew_again: true }),
        }, once)
        renewAgain.value = ''
        successHandler(res, COMPONENT)
        setTimeout(() => router.push('/orders'), 2000) // the button stays off until then: it is renewed
    } catch (e) {
        saving.value = false
        renewAgain.value = ''
        if (e.response?.data?.data?.confirm_renew_again) renewAgain.value = e.response.data.message
        else errorHandler(e, COMPONENT, { setErrors })
    }
}
</script>
