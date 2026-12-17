<template>
    <!-- How this order renews: paid automatically from a saved method, or by the customer; next charge, problems, cancel. -->
    <div class="mt-4 border-0 border-t border-solid border-rule-soft pt-4">
        <alert componentName="renewal-card" />
        <div class="mb-1 flex items-center justify-between gap-3">
            <label class="text-[14px] font-semibold text-ink-1" for="auto-renew-switch">{{ __('message.auto_renewal') }}</label>
            <span v-if="renewal.can.enable_auto || renewal.can.disable_auto" class="relative inline-flex shrink-0">
                <input id="auto-renew-switch" type="checkbox" role="switch" class="peer absolute inset-0 m-0 cursor-pointer opacity-0 disabled:cursor-not-allowed"
                       :checked="renewal.collection === 'auto'" :disabled="busy" @click.prevent="toggle">
                <span class="pointer-events-none h-5 w-9 rounded-full bg-rule transition-colors peer-checked:bg-portal-header peer-focus-visible:ring-2 peer-focus-visible:ring-portal-header/40 peer-disabled:opacity-50"></span>
                <span class="pointer-events-none absolute start-0.5 top-0.5 size-4 rounded-full bg-white shadow transition-transform peer-checked:translate-x-4 rtl:peer-checked:-translate-x-4"></span>
            </span>
        </div>

        <!-- One sentence: what happens at the end of the paid period -->
        <p v-if="renewal.auto_paused" data-auto-paused class="m-0 text-[13px] text-ink-3">{{ __('message.billing_auto_paused_note') }}</p>
        <p v-else-if="renewal.collection === 'auto' && renewal.payment_method && renewal.next_charge" class="m-0 text-[13px] text-ink-3">
            {{ __('message.billing_next_charge_auto', { amount: renewal.next_charge.total, date: formatDate(renewal.next_charge.date), method: renewal.payment_method.label }) }}
        </p>
        <p v-else-if="endsOn" class="m-0 text-[13px] text-ink-3">{{ __('message.billing_off_note', { date: formatDate(endsOn) }) }}</p>

        <div v-if="renewal.open_invoice" class="mt-2 rounded-md bg-page px-3 py-2 text-[13px] text-ink-2">
            <p class="m-0">
                {{ renewal.open_invoice.last_attempt?.needs_approval
                    ? __('message.billing_needs_approval', { amount: renewal.open_invoice.total })
                    : __('message.billing_open_invoice', { amount: renewal.open_invoice.total, date: formatDate(renewal.open_invoice.due_date) }) }}
            </p>
            <p v-if="renewal.open_invoice.last_attempt?.next_retry_at" class="m-0 mt-1 text-ink-3">{{ __('message.billing_next_try', { date: formatDate(renewal.open_invoice.last_attempt.next_retry_at) }) }}</p>
            <p v-if="renewal.open_invoice.can_pay === false" class="m-0 mt-1 text-ink-3">{{ __('message.billing_charge_in_progress') }}</p>
            <a v-else :href="renewal.open_invoice.pay_url" class="client-btn client-btn-sm mt-2 no-underline">{{ renewal.open_invoice.last_attempt?.needs_approval ? __('message.billing_approve_payment') : __('message.pay_now') }}</a>
        </div>

        <div class="mt-3 flex flex-wrap gap-2">
            <button v-if="renewal.collection === 'auto'" type="button" class="client-btn-alt client-btn-sm" :disabled="busy" @click="openPicker">{{ __('message.billing_change_method') }}</button>
        </div>

        <!-- Pick the saved method to charge (or add one) -->
        <modal v-if="picking" :showModal="true" :onClose="() => (picking = false)" :showCloseBtn="false">
            <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.billing_choose_method') }}</h2></template>
            <template #fields>
                <p v-if="!usable.length" class="m-0 mb-3 text-sm text-ink-3">{{ __('message.billing_no_methods') }}</p>
                <label v-for="m in usable" :key="m.id" class="flex cursor-pointer items-center gap-3 rounded-lg border border-solid border-rule-soft px-3 py-2 text-[14px]">
                    <input v-model="chosen" type="radio" name="renewal-method" :value="m.id"> {{ m.label }} <span class="text-[12px] text-ink-3">{{ m.gateway }}</span>
                </label>
                <button type="button" class="client-btn-alt client-btn-sm mt-3" @click="picking = false; adding = true">{{ __('message.billing_add_method') }}</button>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="picking = false">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="!chosen || busy" @click="enable(chosen)">{{ __('message.billing_turn_on') }}</button>
            </template>
        </modal>

        <SaveMethodModal v-model:show="adding" :gateways="gateways" @saved="id => enable(id)" />

        <modal v-if="confirm" :showModal="true" :onClose="() => (confirm = false)" :showCloseBtn="false">
            <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.disable_auto_renewal') }}</h2></template>
            <template #fields>
                <p class="m-0 text-sm text-ink-2">{{ __('message.billing_off_note', { date: formatDate(endsOn) }) }}</p>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="confirm = false">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="busy"
                        @click="call('delete', 'auto-renew')">{{ __('message.billing_turn_off') }}</button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import SaveMethodModal from '@/pages/client/billing/SaveMethodModal.vue'

const props = defineProps({
    orderId: { type: [Number, String], required: true },
    /** The billing summary from client/orders/{id}/billing */
    renewal: { type: Object, required: true },
})
const emit = defineEmits(['update:renewal'])

const { formatDate } = useDateTime()
const busy = ref(false)
const picking = ref(false)
const adding = ref(false)
const confirm = ref(false) // asking before turning auto-renewal off
const chosen = ref(null)
const methods = ref([])
const gateways = ref([])
// The day it renews or, when off, expires: the same date the order page shows.
const endsOn = computed(() => props.renewal.next_charge?.date ?? props.renewal.current_period_end)
const usable = computed(() => methods.value.filter(m => m.status === 'active' && m.auto_charge))

async function loadMethods() {
    const { data } = await http.get('/client/payment-methods')
    methods.value = data.data.methods
    gateways.value = data.data.gateways
    chosen.value = usable.value.find(m => m.is_default)?.id ?? usable.value[0]?.id ?? null
}

async function openPicker() {
    busy.value = true
    try {
        await loadMethods()
        if (usable.value.length) picking.value = true
        else adding.value = true
    } catch (e) {
        errorHandler(e, 'renewal-card')
    } finally {
        busy.value = false
    }
}

function toggle() {
    if (props.renewal.collection === 'auto') confirm.value = true
    else openPicker()
}

function enable(methodId) {
    picking.value = false
    return call('post', 'auto-renew', { payment_method_id: methodId })
}

async function call(method, path, body = {}) {
    busy.value = true
    confirm.value = false
    try {
        const res = await http[method](`/client/orders/${props.orderId}/${path}`, method === 'delete' ? undefined : body)
        emit('update:renewal', res.data.data)
        successHandler(res, 'renewal-card')
    } catch (e) {
        errorHandler(e, 'renewal-card')
    } finally {
        busy.value = false
    }
}
</script>
