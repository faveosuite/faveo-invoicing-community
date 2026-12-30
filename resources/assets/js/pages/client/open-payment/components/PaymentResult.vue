<template>
    <div class="mx-auto w-full max-w-[720px]">
        <!-- Paid -->
        <template v-if="result.success">
            <div class="flex items-center justify-center gap-2 rounded-lg border-2 border-solid border-state-ok-rule bg-state-ok-bg px-4 py-4 text-center">
                <mat-icon icon="fas fa-check" class="text-state-ok" />
                <h2 class="m-0 text-[17px] font-semibold text-state-ok-ink outline-none" tabindex="-1">{{ __('message.op_payment_successful') }}</h2>
            </div>

            <dl class="m-0 my-5 grid grid-cols-2 gap-4 px-2 text-center md:grid-cols-4">
                <div v-for="item in facts" :key="item.label" class="min-w-0">
                    <dt class="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{{ item.label }}</dt>
                    <dd class="m-0 mt-1 text-[14px] break-all text-ink-1">{{ item.value }}</dd>
                </div>
            </dl>

            <section class="client-panel-card mb-5">
                <h3 class="client-card-title">{{ __('message.op_payment_details') }}</h3>
                <dl class="m-0 text-[14px]">
                    <div>
                        <dt class="mb-1 font-semibold text-ink-1">{{ __('message.description') }}</dt>
                        <dd class="m-0 leading-normal whitespace-pre-wrap text-ink-2 [overflow-wrap:anywhere]">{{ result.description || '—' }}</dd>
                    </div>
                    <div class="mt-4 flex items-center justify-between gap-3 border-0 border-t border-solid border-rule-soft pt-3">
                        <dt class="font-semibold text-ink-1">{{ __('message.op_amount_paid') }}</dt>
                        <dd class="m-0 text-[18px] font-bold text-ink-1">{{ symbol }}{{ result.amount }}</dd>
                    </div>
                </dl>
            </section>

            <div class="flex justify-center">
                <button type="button" class="client-btn" @click="$emit('reset')">{{ __('message.op_make_another') }}</button>
            </div>
        </template>

        <!-- Failed -->
        <section v-else class="flex flex-col items-center rounded-lg border-2 border-solid border-state-bad-rule bg-surface px-5 py-10 text-center">
            <mat-icon icon="fas fa-times-circle" class="mb-3 text-[40px] text-state-bad" />
            <h2 class="m-0 mb-2 text-[18px] font-semibold text-ink-1 outline-none" tabindex="-1">{{ __('message.op_payment_failed') }}</h2>
            <p class="m-0 mb-5 text-[14px] text-ink-3">{{ result.message || __('message.op_something_went_wrong') }}</p>
            <button type="button" class="client-btn" @click="$emit('reset')">{{ __('message.op_try_again') }}</button>
        </section>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'

const props = defineProps({
    result: { type: Object, required: true },
    symbol: { type: String, default: '' },
})
defineEmits(['reset'])

const facts = computed(() => [
    { label: __('message.op_transaction_id'), value: props.result.transactionId || '—' },
    { label: __('message.status'), value: __('message.success') },
    { label: __('message.payment-method'), value: props.result.gateway },
    { label: __('message.total'), value: `${props.symbol}${props.result.amount}` },
])
</script>
