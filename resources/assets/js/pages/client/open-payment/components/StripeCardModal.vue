<template>
    <modal :showModal="show" :onClose="() => $emit('close')" :showCloseBtn="false" :showControls="false" classname="modal-md">
        <template #title>
            <div class="flex w-full items-center justify-between gap-3">
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.enter_card_details') }}</h2>
                <div class="flex gap-1">
                    <img :src="`${baseUrl}/images/logo/cards/visa.svg`" alt="Visa" height="20" width="30">
                    <img :src="`${baseUrl}/images/logo/cards/mastercard.svg`" alt="Mastercard" height="20" width="30">
                    <img :src="`${baseUrl}/images/logo/cards/amex.svg`" alt="American Express" height="20" width="30">
                </div>
            </div>
        </template>
        <template #fields>
            <div class="pb-2">
                <alert componentName="open-payment-stripe" />

                <p v-if="loading" class="m-0 flex items-center justify-center gap-2 py-6 text-[13px] text-ink-3">
                    <mat-icon icon="fas fa-circle-notch fa-spin" />{{ __('message.op_loading_secure_form') }}
                </p>

                <template v-else>
                    <!-- Stripe mounts its card inputs into #card-number / #card-expiry / #card-cvc -->
                    <div class="mb-4">
                        <label for="card-number" class="client-auth-label" @click="$emit('focus', 'number')">{{ __('message.card_number') }}</label>
                        <div id="card-number" :class="box(errors.number)"></div>
                        <span class="mt-1 block text-xs text-[#b91c1c]" aria-live="polite">{{ errors.number }}</span>
                    </div>

                    <div class="mb-4 grid grid-cols-2 gap-3">
                        <div>
                            <label for="card-expiry" class="client-auth-label" @click="$emit('focus', 'expiry')">{{ __('message.expiry_date') }}</label>
                            <div id="card-expiry" :class="box(errors.expiry)"></div>
                            <span class="mt-1 block text-xs text-[#b91c1c]" aria-live="polite">{{ errors.expiry }}</span>
                        </div>
                        <div>
                            <label for="card-cvc" class="client-auth-label" @click="$emit('focus', 'cvc')">{{ __('message.cvc') }}</label>
                            <div id="card-cvc" :class="box(errors.cvc)"></div>
                            <span class="mt-1 block text-xs text-[#b91c1c]" aria-live="polite">{{ errors.cvc }}</span>
                        </div>
                    </div>

                    <div class="mb-4 flex items-center justify-between gap-3 rounded-lg border border-solid border-rule-soft bg-page px-3 py-2.5 text-[14px] font-semibold text-ink-1">
                        <span>{{ __('message.total') }}</span>
                        <span>{{ total }}</span>
                    </div>

                    <button type="button" class="client-auth-btn" :disabled="submitting" @click="$emit('pay')">
                        <mat-icon v-if="submitting" icon="fas fa-circle-notch fa-spin" />
                        {{ submitting ? __('message.please_wait') : __('message.pay_now') }}
                    </button>
                </template>
            </div>
        </template>
    </modal>
</template>

<script setup>
import { __ } from '@/plugins/i18n'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

defineProps({
    show: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
    submitting: { type: Boolean, default: false },
    errors: { type: Object, required: true },
    // amount with its currency symbol, as the server sent it
    total: { type: String, default: '' },
})
defineEmits(['close', 'pay', 'focus'])

const baseUrl = useBaseUrl()
const box = err => ['rounded-[4px] border border-solid bg-white px-3 py-3', err ? 'field-danger' : 'border-[#d1d5dc]']
</script>
