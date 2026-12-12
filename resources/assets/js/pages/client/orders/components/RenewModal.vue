<template>
    <AppModal
        :showModal="show"
        :onClose="close"
        :showCloseBtn="false"
    >
        <template #title>
            <h2 class="modal-title h5 fw-bold mb-0">{{ __('message.renew_your_order') }}</h2>
        </template>
        <template #fields>
            <!-- In-modal so errors aren't hidden behind the backdrop. -->
            <Alert componentName="renew-modal" />
            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
            <template v-else>
                <p v-if="order?.product_name" class="renew-product">
                    {{ order.product_name }}<span v-if="order.number" class="renew-number"> #{{ order.number }}</span>
                </p>

                <!-- Period: a choice when there is one, else the one plan in a read-only box (as in the cart) -->
                <!-- Nothing to offer (no plan priced to renew in this currency): say so, not a blank window -->
                <p v-if="!plans.length" class="renew-empty mb-0" role="status">
                    {{ __('message.renew_no_plans') }} <RouterLink to="/contact-us" class="co-link">{{ __('message.contact_us') }}</RouterLink>
                </p>

                <div v-else class="renew-period">
                    <DynamicSelect v-if="plans.length > 1" name="renew-plan" :label="__('message.cart_period')"
                                   :elements="plans" :value="selectedPlan" :disabled="pricing"
                                   :clearable="false" :searchable="false" :onChange="p => p && onPlanChange(p)" />
                    <template v-else-if="selectedPlan">
                        <span id="renew-plan-label" class="form-label fw-semibold text-dark d-block">{{ __('message.cart_period') }}</span>
                        <span class="form-control renew-fixed" role="textbox" aria-readonly="true" aria-labelledby="renew-plan-label">{{ selectedPlan.name }}</span>
                    </template>
                </div>

                <!-- What the price is made of; live, so a plan change is read out -->
                <div aria-live="polite">
                    <p v-if="pricing" class="small text-muted mb-0 mt-3"><i class="fas fa-circle-notch fa-spin me-1" aria-hidden="true"></i>{{ __('message.calculating_price') }}</p>
                    <template v-else-if="price">
                        <ul class="renew-lines list-unstyled">
                            <li v-for="(line, i) in lines" :key="i">
                                <span class="min-w-0">{{ line.label }}<template v-if="line.quantity > 1"> × {{ line.quantity }}</template></span>
                                <span class="renew-amt">{{ line.amount }}</span>
                            </li>
                        </ul>
                        <div class="renew-total">
                            <span>{{ __('message.total') }}</span>
                            <span class="renew-amt">{{ price }}</span>
                        </div>
                        <p class="renew-note">{{ __('message.renew_taxes_note') }}</p>
                        <p v-if="lines.length > 1" class="renew-note">{{ __('message.renew_change_addons') }}</p>
                        <p v-if="renews" class="renew-note">{{ __('message.co_renews_note') }}</p>
                    </template>
                </div>
            </template>
        </template>
        <template #controls>
            <action-button action="cancel" @click="close" />
            <action-button
                action="confirm"
                icon="fas fa-lock"
                :label="__('message.co_continue_to_payment')"
                :loading="submitting"
                :disabled="!selectedPlan || pricing"
                @click="submit"
            />
        </template>
    </AppModal>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import Alert from '@/components/Reusable/Alert.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const props = defineProps({
    show:  { type: Boolean, default: false },
    // Order/row info: { product_id, id, sub_id, client_id, current_plan, agents }
    order: { type: Object, default: null },
    // Ticked when the customer came here because auto-renewal can't start this close to expiry.
    autoRenewOptIn: { type: Boolean, default: false },
})
const emit = defineEmits(['update:show'])

const router  = useRouter()

const loading      = ref(false)
const submitting   = ref(false)
const plans        = ref([])
const selectedPlan = ref(null)
const price        = ref('')
const pricing      = ref(false)
// The total line by line (plan, then each add-on that renews), from the server
const lines        = ref([])
// Renewal turns auto-renew on whenever the order can auto-renew (as checkout does); the note says so
const renews       = computed(() => !!props.order?.autorenewal_enabled || props.autoRenewOptIn)

// Load renewal plans whenever the modal opens.
watch(() => props.show, async (open) => {
    if (!open) return
    plans.value        = []
    selectedPlan.value = null
    price.value        = ''
    lines.value        = []
    if (!props.order?.product_id) return

    loading.value = true
    try {
        const res = await http.get(`/renew-popup-details/${props.order.product_id}`, {
            params: { order: props.order.id },
        })
        plans.value = res.data?.data?.plans ?? []
        if (plans.value.length) await onPlanChange(plans.value[0])
    } catch (e) { errorHandler(e, 'renew-modal') }
    finally { loading.value = false }
})

function close() {
    emit('update:show', false)
}

async function onPlanChange(plan) {
    selectedPlan.value = plan
    await fetchCost()
}

async function fetchCost() {
    if (!selectedPlan.value) { price.value = ''; return }
    pricing.value = true
    try {
        const res = await http.get(`/get-renew-cost`, {
            params: { plan: selectedPlan.value.id, order: props.order?.id },
        })
        price.value = res.data?.data?.formatted_price ?? ''
        lines.value = res.data?.data?.lines ?? []
    } catch (e) { errorHandler(e, 'renew-modal') } finally { pricing.value = false }
}

async function submit() {
    if (!selectedPlan.value || submitting.value) return
    submitting.value = true
    try {
        const res = await http.post(`/client/renew/${props.order?.sub_id}`, {
            plan: selectedPlan.value.id,
            user: props.order?.client_id,
            auto_renew_opt_in: renews.value,
        })
        const invoiceId = res.data?.data?.invoice_id
        if (invoiceId) router.push({ path: '/checkout', query: { invoice: invoiceId } })
        else close()
    } catch (e) {
        errorHandler(e, 'renew-modal')
    } finally {
        submitting.value = false
    }
}
</script>

<style scoped>
.renew-product { margin: 0 0 1rem; font-weight: 600; color: var(--c-ink); }
.renew-number { font-weight: 400; color: var(--c-muted); }
:is(#app-client, .modal) .renew-fixed.form-control:not(.form-control-lg) { background: var(--c-bg); color: var(--c-ink); cursor: default; }
.renew-lines { margin: 1.25rem 0 0; padding: 0; }
.renew-lines li { display: flex; justify-content: space-between; gap: 1rem; padding: .375rem 0; font-size: .875rem; color: var(--c-text); }
.renew-amt { white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--c-ink); }
.renew-total { display: flex; justify-content: space-between; gap: 1rem; margin-top: .5rem; padding-top: .75rem; border-top: 1px solid var(--c-line); font-weight: 700; color: var(--c-ink); }
.renew-total .renew-amt { font-size: 1.125rem; }
.renew-empty { color: var(--c-text); }
.renew-note { margin: .5rem 0 0; font-size: .8125rem; color: var(--c-muted); }
.min-w-0 { min-width: 0; }
</style>
