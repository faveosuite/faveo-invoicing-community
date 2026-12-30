<template>
    <!-- Saves a card or mandate for automatic renewals: the customer picks a provider, approves once, nothing is charged now. -->
    <modal :showModal="show" :onClose="close" :showCloseBtn="false" :showControls="false" classname="modal-md">
        <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.billing_add_method') }}</h2></template>
        <template #fields>
            <alert componentName="save-method-modal" />
            <div v-if="!session" class="flex flex-col gap-2">
                <p v-if="!gateways.length" class="m-0 text-sm text-ink-3">{{ __('message.billing_no_gateway') }}</p>
                <button v-for="g in gateways" :key="g.name" type="button" class="client-btn-alt justify-start" :disabled="busy" @click="start(g)">
                    <i :class="g.flow === 'card_element' ? 'far fa-credit-card' : 'fas fa-building-columns'" aria-hidden="true"></i>
                    {{ g.flow === 'card_element' ? __('message.billing_add_card_with', { gateway: g.name }) : __('message.billing_add_mandate_with', { gateway: g.name }) }}
                </button>
            </div>
            <div v-else-if="session.flow === 'card_element'" class="pb-2">
                <div class="mb-4">
                    <label for="save-card-number" class="client-auth-label" @click="card.focus('number')">{{ __('message.card_number') }}</label>
                    <div id="save-card-number" :class="[cardInput, errors.number ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                    <span v-if="errors.number" class="mt-1 block text-xs text-[#b91c1c]">{{ errors.number }}</span>
                </div>
                <div class="mb-4 grid grid-cols-2 gap-3">
                    <div>
                        <label for="save-card-expiry" class="client-auth-label" @click="card.focus('expiry')">{{ __('message.expiry_date') }}</label>
                        <div id="save-card-expiry" :class="[cardInput, errors.expiry ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                        <span v-if="errors.expiry" class="mt-1 block text-xs text-[#b91c1c]">{{ errors.expiry }}</span>
                    </div>
                    <div>
                        <label for="save-card-cvc" class="client-auth-label" @click="card.focus('cvc')">{{ __('message.cvc') }}</label>
                        <div id="save-card-cvc" :class="[cardInput, errors.cvc ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                        <span v-if="errors.cvc" class="mt-1 block text-xs text-[#b91c1c]">{{ errors.cvc }}</span>
                    </div>
                </div>
                <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.billing_card_consent') }}</p>
                <button type="button" class="client-auth-btn" :disabled="busy" @click="saveCard">
                    <i v-if="busy" class="fas fa-circle-notch fa-spin" aria-hidden="true"></i>
                    {{ busy ? __('message.please_wait') : __('message.billing_save_card') }}
                </button>
            </div>
            <p v-else class="m-0 text-sm text-ink-3">{{ __('message.billing_mandate_opening') }}</p>
        </template>
    </modal>
</template>

<script setup>
import { ref, nextTick } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useAlertStore } from '@/core/stores/alert'
import { useStripeCard, loadScript } from '@/core/composables/useStripeCard'

defineProps({
    show: { type: Boolean, default: false },
    /** [{ name, flow }] gateways that can keep a method for this customer */
    gateways: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:show', 'saved'])

const cardInput = 'rounded-[4px] border border-solid bg-white px-3 py-3'
const alertStore = useAlertStore()
const card = useStripeCard()
const errors = card.errors
const busy = ref(false)
const session = ref(null) // the setup started with the gateway: its gateway, reference, client and flow

function close() {
    alertStore.unsetAlert()
    session.value = null
    busy.value = false
    emit('update:show', false)
}

async function start(gateway) {
    busy.value = true
    alertStore.unsetAlert()
    try {
        const { data } = await http.post('/client/payment-methods/setup', { gateway: gateway.name })
        session.value = data.data
        if (session.value.flow === 'card_element') {
            await card.load(session.value.client.publishable_key)
            await nextTick()
            card.mount('save-card')
        } else {
            await openMandateCheckout()
        }
    } catch (e) {
        errorHandler(e, 'save-method-modal')
        session.value = null
    } finally {
        busy.value = false
    }
}

const succeededId = intent => (intent?.status === 'succeeded' ? intent.id : null)

async function saveCard() {
    if (card.validate()) return
    busy.value = true
    try {
        const { setupIntent, error } = await card.confirmSetup(session.value.client.client_secret, {})
        const id = succeededId(setupIntent) ?? succeededId(error?.setup_intent)
        if (!id) {
            alertStore.setAlert({ message: error?.message ?? __('message.err_msg'), type: 'danger', component_name: 'save-method-modal' })
            return
        }
        await complete(id)
    } catch (e) {
        errorHandler(e, 'save-method-modal')
    } finally {
        busy.value = false
    }
}

/** A recurring mandate: the gateway's own checkout takes the customer's one-time approval. */
async function openMandateCheckout() {
    await loadScript('https://checkout.razorpay.com/v1/checkout.js')
    const c = session.value.client
    new globalThis.Razorpay({
        key: c.key, order_id: c.order_id, customer_id: c.customer_id, recurring: c.recurring, name: c.name,
        handler: (response) => complete(response.razorpay_payment_id).catch((e) => {
            errorHandler(e, 'save-method-modal')
            session.value = null
        }),
        modal: { ondismiss: () => { session.value = null } },
    }).open()
}

async function complete(reference) {
    const { data } = await http.post('/client/payment-methods/complete', { gateway: session.value.gateway, reference })
    emit('saved', data.data?.id)
    close()
}
</script>
