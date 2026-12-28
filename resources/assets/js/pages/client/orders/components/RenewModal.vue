<template>
    <modal v-if="show" :showModal="show" :onClose="close" :showCloseBtn="false">
        <template #title>
            <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.renew_your_order') }}</h2>
        </template>
        <template #fields>
            <!-- In-modal so errors aren't hidden behind the backdrop. -->
            <alert componentName="renew-modal" />
            <Skeleton v-if="loading" class="py-2" :lines="4" />
            <template v-else>
                <p v-if="order?.product_name" class="m-0 mb-4 text-[14px] font-semibold text-ink-1">
                    {{ order.product_name }}<span v-if="order.number" class="font-normal text-ink-4"> #{{ order.number }}</span>
                </p>

                <!-- Period: a choice when there is one, else the one plan in a read-only box (as in the cart) -->
                <!-- Nothing to offer (no plan priced to renew in this currency): say so, not a blank window -->
                <output v-if="!plans.length" class="m-0 block text-[14px] text-ink-2">
                    {{ __('message.renew_no_plans') }} <RouterLink to="/contact-us" class="font-medium text-portal-header no-underline hover:underline">{{ __('message.contact_us') }}</RouterLink>
                </output>

                <div v-else>
                    <dynamic-select v-if="plans.length > 1" name="renew-plan" :label="__('message.cart_period')" panel="client"
                                    :elements="plans" :value="selectedPlan" :disabled="pricing"
                                    :clearable="false" :searchable="false" :onChange="p => p && onPlanChange(p)" />
                    <template v-else-if="selectedPlan">
                        <span id="renew-plan-label" class="client-auth-label">{{ __('message.cart_period') }}</span>
                        <span class="block rounded-[4px] border border-solid border-[#d1d5dc] bg-page px-3 py-2 text-[13px] text-ink-1" role="textbox" aria-readonly="true" aria-labelledby="renew-plan-label">{{ selectedPlan.name }}</span>
                    </template>
                </div>

                <!-- What the price is made of; live, so a plan change is read out -->
                <div aria-live="polite">
                    <p v-if="pricing" class="m-0 mt-3 text-[13px] text-ink-3"><i class="fas fa-circle-notch fa-spin me-1" aria-hidden="true"></i>{{ __('message.calculating_price') }}</p>
                    <template v-else-if="price">
                        <ul class="m-0 mt-5 list-none p-0">
                            <li v-for="(line, i) in lines" :key="i" class="flex justify-between gap-4 py-1.5 text-[14px] text-ink-2">
                                <span class="min-w-0">{{ line.label }}<template v-if="line.quantity > 1"> × {{ line.quantity }}</template></span>
                                <span class="whitespace-nowrap text-ink-1 tabular-nums">{{ line.amount }}</span>
                            </li>
                        </ul>
                        <div class="mt-2 flex justify-between gap-4 border-0 border-t border-solid border-rule-soft pt-3 font-bold text-ink-1">
                            <span>{{ __('message.total') }}</span>
                            <span class="text-lg whitespace-nowrap tabular-nums">{{ price }}</span>
                        </div>
                        <p class="m-0 mt-2 text-[13px] text-ink-4">{{ __('message.renew_taxes_note') }}</p>
                        <p v-if="lines.length > 1" class="m-0 mt-2 text-[13px] text-ink-4">{{ __('message.renew_change_addons') }}</p>
                        <p v-if="renews" class="m-0 mt-2 text-[13px] text-ink-4">{{ __('message.co_auto_renew_off_any_time') }}</p>
                    </template>
                </div>
            </template>
        </template>
        <template #controls>
            <button type="button" class="client-btn-alt" @click="close">{{ __('message.cancel') }}</button>
            <button type="button" class="client-btn" :disabled="submitting || !selectedPlan || pricing || !price" @click="submit">
                <mat-icon :icon="submitting ? 'fas fa-circle-notch fa-spin' : 'fas fa-lock'" />{{ __('message.co_continue_to_payment') }}
            </button>
        </template>
    </modal>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, computed, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'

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
    // Cleared first: a price that fails to load must not leave the last plan's on screen
    price.value = ''
    lines.value = []
    if (!selectedPlan.value) return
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
    if (!selectedPlan.value || !price.value || submitting.value) return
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
