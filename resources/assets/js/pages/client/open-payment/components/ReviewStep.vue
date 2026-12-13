<template>
    <section class="client-panel-card overflow-hidden p-0!">
        <header class="border-0 border-b border-solid border-rule-soft px-5 py-4">
            <h2 class="client-card-title outline-none" tabindex="-1">{{ __('message.op_review_order') }}</h2>
            <p class="m-0 mt-0.5 text-[13px] text-ink-3">{{ __('message.op_confirm_details') }}</p>
        </header>

        <div class="grid md:grid-cols-[7fr_5fr]">
            <!-- Payer -->
            <div class="min-w-0 border-0 border-b border-solid border-rule-soft p-5 md:border-e md:border-b-0 md:p-6">
                <div class="mb-5 flex items-center gap-3">
                    <span class="inline-flex size-[52px] shrink-0 items-center justify-center rounded-full bg-portal-header text-[17px] font-bold text-white" aria-hidden="true">{{ initials }}</span>
                    <div class="min-w-0">
                        <p class="m-0 text-[17px] leading-6 font-semibold break-words text-ink-1">{{ form.name }}</p>
                        <p class="m-0 text-[14px] break-all text-ink-3">{{ form.email }}</p>
                    </div>
                </div>

                <dl class="m-0 grid grid-cols-2 gap-x-4 gap-y-4">
                    <div v-for="item in contact" :key="item.label" class="min-w-0">
                        <dt :class="label">{{ item.label }}</dt>
                        <dd :class="value" :dir="item.ltr ? 'ltr' : undefined">{{ item.value }}</dd>
                    </div>
                </dl>

                <!-- Address: label above value, so a long street wraps on its own full-width line -->
                <h3 class="m-0 mt-5 border-0 border-t border-solid border-rule-soft pt-5 text-[14px] font-semibold text-ink-1">{{ __('message.billing_address') }}</h3>
                <dl class="m-0 mt-3 grid grid-cols-2 gap-x-4 gap-y-4">
                    <div v-for="item in address" :key="item.label" class="min-w-0" :class="{ 'col-span-2': item.wide }">
                        <dt :class="label">{{ item.label }}</dt>
                        <dd :class="value">{{ item.value }}</dd>
                    </div>
                </dl>
            </div>

            <!-- Payment summary -->
            <div class="flex min-w-0 flex-col bg-page p-5 md:p-6">
                <h3 class="m-0 mb-3 text-[16px] font-semibold text-ink-1">{{ __('message.op_payment_summary') }}</h3>

                <dl class="m-0 text-[14px]">
                    <div :class="row">
                        <dt class="shrink-0 font-semibold text-ink-1">{{ __('message.op_gateway') }}</dt>
                        <dd class="m-0 text-end text-ink-2">{{ form.gateway }}</dd>
                    </div>
                    <div :class="row">
                        <dt class="shrink-0 font-semibold text-ink-1">{{ __('message.currency') }}</dt>
                        <dd class="m-0 text-end text-ink-2">{{ currencyName }}</dd>
                    </div>
                    <div v-if="form.description" class="border-0 border-b border-solid border-rule-soft py-2.5">
                        <dt class="mb-1 font-semibold text-ink-1">{{ __('message.op_note') }}</dt>
                        <dd class="m-0 leading-normal whitespace-pre-wrap text-ink-2 [overflow-wrap:anywhere]">{{ form.description }}</dd>
                    </div>
                </dl>

                <!-- Totals: calculated by the server -->
                <div class="mt-4 rounded-lg border border-solid border-rule-soft bg-surface px-4 py-2 text-[14px]" aria-live="polite">
                    <p v-if="calcLoading" class="m-0 flex items-center justify-center gap-2 py-2 text-ink-3">
                        <mat-icon icon="fas fa-circle-notch fa-spin" />{{ __('message.op_calculating') }}
                    </p>
                    <dl v-else class="m-0">
                        <div class="flex justify-between gap-3 py-2">
                            <dt class="font-semibold text-ink-1">{{ __('message.amount') }}</dt>
                            <dd class="m-0 text-ink-2">{{ symbol }}{{ calculation.base_amount }}</dd>
                        </div>
                        <div v-if="calculation.processing_fee_rate > 0" class="flex justify-between gap-3 py-2">
                            <dt class="font-semibold text-ink-1">{{ __('message.processing_fee') }} ({{ calculation.processing_fee_rate }}%)</dt>
                            <dd class="m-0 text-ink-2">{{ symbol }}{{ calculation.processing_fee }}</dd>
                        </div>
                        <div class="mt-1 flex justify-between gap-3 border-0 border-t border-solid border-rule-soft py-2 text-[16px] font-bold text-ink-1">
                            <dt>{{ __('message.op_total_due') }}</dt>
                            <dd class="m-0">{{ symbol }}{{ calculation.total }}</dd>
                        </div>
                    </dl>
                </div>

                <!-- captcha + pay / back buttons, owned by the page -->
                <div class="mt-auto pt-5">
                    <slot />
                </div>
            </div>
        </div>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'

const props = defineProps({
    form: { type: Object, required: true },
    countryName: { type: String, default: '' },
    currencyName: { type: String, default: '' },
    calculation: { type: Object, required: true },
    calcLoading: { type: Boolean, default: false },
    symbol: { type: String, default: '' },
})

const label = 'm-0 mb-1 text-[12px] font-semibold tracking-wide text-ink-3 uppercase'
const value = 'm-0 text-[14px] break-words text-ink-1'
const row = 'flex items-center justify-between gap-3 border-0 border-b border-solid border-rule-soft py-2.5'

const initials = computed(() => {
    const parts = (props.form.name ?? '').trim().split(/\s+/)
    return parts.length >= 2
        ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
        : (parts[0]?.[0] ?? '?').toUpperCase()
})

const contact = computed(() => [
    { label: __('message.mobile'), value: props.form.mobile_code ? `+${props.form.mobile_code} ${props.form.mobile}` : props.form.mobile, ltr: true },
    { label: __('message.company'), value: props.form.company },
])

const address = computed(() => [
    { label: __('message.op_street_address'), value: props.form.address, wide: true },
    { label: __('message.city'), value: props.form.city },
    props.form.state && { label: __('message.state'), value: props.form.state },
    { label: __('message.op_zip_code'), value: props.form.zip },
    { label: __('message.country'), value: props.countryName },
].filter(Boolean))
</script>
