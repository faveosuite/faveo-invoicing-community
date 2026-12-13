<template>
    <!-- The invoice number with a quick-view card beside it: who/when header, what was billed,
         the money, and the invoice's actions in the footer. The list itself has no actions column. -->
    <span class="inline-flex items-center gap-1.5">
        <RouterLink :to="viewLink" :class="link" translate="no">{{ row.number || '—' }}</RouterLink>
        <VDropdown placement="right-start" :distance="8" class="inline-flex">
            <button type="button" class="inline-flex cursor-pointer items-center border-0 bg-transparent p-0 text-portal-header hover:text-ink-1"
                    v-tooltip="__('message.invoice_quick_view')" :aria-label="`${__('message.invoice_quick_view')} – ${title}`">
                <mat-icon icon="fas fa-circle-info" class="text-[13px]" />
            </button>
            <template #popper="{ hide }">
                <div class="w-[380px] max-w-[calc(100vw-2rem)] overflow-hidden rounded-md text-start" role="dialog" :aria-label="title">
                    <!-- header: the invoice, its date, its status -->
                    <div class="flex items-start gap-2.5 border-0 border-b border-solid border-rule-soft p-3">
                        <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-portal-tint text-portal-header" aria-hidden="true">
                            <mat-icon icon="fas fa-file-invoice" />
                        </span>
                        <div class="flex min-w-0 flex-col gap-0.5">
                            <!-- the title opens the invoice (the list's number does too), so the footer has no View -->
                            <RouterLink :to="viewLink" class="truncate text-[14px] leading-tight font-bold text-ink-1 no-underline hover:text-portal-header hover:underline" translate="no" @click="hide()">{{ title }}</RouterLink>
                            <span class="text-[12px] text-ink-3">{{ date }}</span>
                        </div>
                        <span class="ms-auto shrink-0 rounded-full px-2.5 py-0.5 text-[12px] font-semibold" :class="status.cls">{{ status.label }}</span>
                    </div>

                    <!-- what was billed, each with its order -->
                    <ul v-if="row.items?.length" class="m-0 flex max-h-40 list-none flex-col gap-2 overflow-y-auto border-0 border-b border-solid border-rule-soft p-4">
                        <li v-for="(item, n) in row.items" :key="n" class="flex items-start gap-2.5 text-[13px]">
                            <mat-icon icon="fas fa-box" class="mt-0.5 w-4 shrink-0 text-center text-[12px] text-ink-4" />
                            <span class="flex min-w-0 flex-col">
                                <span class="break-words text-ink-1">{{ item.name }}</span>
                                <RouterLink v-if="item.order" :to="orderLink(item)" :class="['text-xs', link]" translate="no" @click="hide()">{{ __('message.order') }} #{{ item.order }}</RouterLink>
                                <span v-else class="text-xs text-ink-4">{{ __('message.invoice_no_order_yet') }}</span>
                            </span>
                        </li>
                    </ul>

                    <!-- the money: label / value rows with a leading icon -->
                    <dl class="m-0 flex flex-col gap-3 p-4 text-[13px] leading-5">
                        <div v-for="d in details" :key="d.label" class="flex items-start gap-2.5">
                            <mat-icon :icon="d.icon" class="mt-0.5 w-4 shrink-0 text-center text-[12px] text-ink-3" />
                            <dt class="w-28 shrink-0 text-ink-3">{{ d.label }}</dt>
                            <dd class="m-0 min-w-0 font-medium break-words text-ink-1 tabular-nums">{{ d.value }}</dd>
                        </div>
                    </dl>

                    <!-- actions: what can be done with it, Pay Now last as the main one -->
                    <div class="flex flex-wrap items-center justify-end gap-2 border-0 border-t border-solid border-rule-soft bg-page px-3 py-2">
                        <!-- delete: an icon at the far side, away from Pay Now -->
                        <button v-if="row.show_delete" type="button" class="client-btn-alt client-btn-sm me-auto !px-2.5 !text-state-bad hover:!bg-state-bad-bg"
                                v-tooltip="__('message.delete')" :aria-label="`${__('message.delete')} – ${title}`" @click="hide(); emit('delete', row)">
                            <mat-icon icon="fas fa-trash" class="text-[11px]" />
                        </button>
                        <button type="button" class="client-btn-alt client-btn-sm" @click="hide(); emit('download', row)">
                            <mat-icon icon="fas fa-download" class="text-[11px]" />{{ __('message.download_pdf') }}
                        </button>
                        <RouterLink v-if="row.show_pay" :to="{ path: '/checkout', query: { invoice: row.id } }" class="client-btn client-btn-sm no-underline" @click="hide()">
                            <mat-icon icon="fas fa-credit-card" class="text-[11px]" />{{ __('message.pay_now') }}
                        </RouterLink>
                    </div>
                </div>
            </template>
        </VDropdown>
    </span>
</template>

<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { Dropdown as VDropdown, vTooltip } from 'floating-vue'
import { __ } from '@/plugins/i18n'

// row: one invoice of get-my-invoices; status: { cls, label } (the list's pill); date: shown as the list shows it
const props = defineProps({
    row:    { type: Object, required: true },
    status: { type: Object, required: true },
    date:   { type: String, default: '' },
})
const emit = defineEmits(['download', 'delete'])

const link = 'text-portal-header font-medium no-underline hover:underline'
const title = computed(() => `${__('message.invoice')} #${props.row.number ?? ''}`)
const viewLink = computed(() => '/my-invoice/' + props.row.id)

// The order page for a product (matched by order number)
const orderLink = item => {
    const order = props.row.orders?.find(o => String(o.number) === String(item.order))
    return order ? '/my-order/' + order.id : '/my-orders'
}

// Paid / balance only say something while money is still owed
const details = computed(() => [
    props.row.type && { icon: 'fas fa-tag', label: __('message.type'), value: __(`message.invoice_type_${props.row.type}`) },
    { icon: 'fas fa-receipt', label: __('message.amount'), value: props.row.grand_total },
    props.row.status !== 'Paid' && props.row.is_partly_paid && { icon: 'fas fa-check', label: __('message.paid'), value: props.row.paid },
    props.row.status !== 'Paid' && { icon: 'fas fa-hourglass-half', label: __('message.balance'), value: props.row.balance },
].filter(Boolean))
</script>
