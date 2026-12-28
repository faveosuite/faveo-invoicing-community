<template>
    <!-- Buy an add-on: how many (for a limit), today's price, then checkout -->
    <modal v-if="item" :showModal="!!item" :onClose="close" :showCloseBtn="false">
        <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ item?.label }}</h2></template>
        <template #fields>
            <alert :componentName="MODAL" />
            <template v-if="item">
                <text-field v-if="item.type === 'number'" name="quantity" type="number" from="buy-extra" :label="__('message.extra_how_many')"
                            :required="true" :value="String(qty)" :onChange="onQty" />
                <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.extra_buy_help') }}</p>
                <!-- Live: the price is read out when it arrives, and "Calculating…" while it loads -->
                <div aria-live="polite">
                <p v-if="quoting" class="m-0 text-[13px] text-ink-3"><i class="fas fa-circle-notch fa-spin me-1" aria-hidden="true"></i>{{ __('message.calculating_price') }}</p>
                <div v-if="quote" class="flex items-center justify-between border-0 border-t border-solid border-rule-soft pt-3">
                    <span class="font-bold text-ink-1">{{ __('message.price_to_be_paid') }}</span>
                    <span class="text-lg font-bold text-ink-1 tabular-nums">{{ quote.currency }} {{ quote.amount }}</span>
                </div>
                <p v-if="quote" class="m-0 text-[13px] text-ink-4">{{ __('message.extra_quote_detail', { days: quote.days_left, period: quote.plan_days }) }}</p>
                <!-- Why Pay is off: nothing to pay, or the quantity isn't valid yet -->
                <p v-if="quote && quote.amount <= 0" class="m-0 mt-2 text-[13px] text-state-warn-ink">{{ __('message.extra_nothing_to_pay') }}</p>
                <p v-else-if="!quote && !quoting" class="m-0 mt-2 text-[13px] text-ink-4">{{ __('message.extra_enter_quantity') }}</p>
                </div>
            </template>
        </template>
        <template #controls>
            <button type="button" class="client-btn-alt" @click="close">{{ __('message.cancel') }}</button>
            <button type="button" class="client-btn" :disabled="submitting || !quote || quote.amount <= 0" @click="buy">
                <mat-icon v-if="submitting" icon="fas fa-circle-notch fa-spin" />{{ __('message.extra_pay') }}
            </button>
        </template>
    </modal>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'

const props = defineProps({
    orderId: { type: [String, Number], required: true },
    item: { type: Object, default: null }, // the add-on to buy; null = closed
})
const emit = defineEmits(['close'])

const MODAL = 'order-extras-buy'

const router     = useRouter()
const qty        = ref(1)
const quote      = ref(null)
const quoting    = ref(false)
const submitting = ref(false)

// One quote per pause in typing; a reply for an older quantity is ignored.
let timer = null
let seq = 0
function fetchQuote() {
    const mine = ++seq
    quote.value = null
    clearTimeout(timer)
    const enough = qty.value >= 1 // false for an empty box too
    if (!props.item || !enough) {
        quoting.value = false
        return
    }
    quoting.value = true
    timer = setTimeout(async () => {
        try {
            const res = await http.post(`/my-order/${props.orderId}/extras/quote`, { entitlement_id: props.item.id, quantity: qty.value })
            if (mine === seq) quote.value = res.data?.data ?? null
        } catch (e) {
            if (mine === seq) errorHandler(e, MODAL)
        } finally {
            if (mine === seq) quoting.value = false
        }
    }, 300)
}

watch(() => props.item, item => {
    if (!item) return
    qty.value = 1
    fetchQuote()
}, { immediate: true })

function onQty(value) {
    qty.value = Number(value)
    fetchQuote()
}

function close() {
    clearTimeout(timer)
    seq++ // ignore any reply still on its way
    quoting.value = false
    emit('close')
}

async function buy() {
    submitting.value = true
    try {
        const res = await http.post(`/my-order/${props.orderId}/extras`, { entitlement_id: props.item.id, quantity: qty.value })
        const invoiceId = res.data?.data?.invoice_id
        if (invoiceId) router.push({ path: '/checkout', query: { invoice: invoiceId } })
    } catch (e) {
        errorHandler(e, MODAL)
    } finally {
        submitting.value = false
    }
}

defineExpose({ qty, quote, fetchQuote, buy })
</script>
