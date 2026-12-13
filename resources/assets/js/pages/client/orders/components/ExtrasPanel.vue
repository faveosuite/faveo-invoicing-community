<template>
    <div>
        <alert :componentName="COMPONENT" />
        <Skeleton v-if="loading" class="grid gap-4 py-2 md:grid-cols-2"><span v-for="n in 4" :key="n" class="skel skel-box"></span></Skeleton>
        <p v-else-if="!owned.length && !available.length && !locked.length" class="m-0 text-[14px] text-ink-3">{{ __('message.extra_none') }}</p>

        <template v-else>
            <!-- What the order has: one table row each; Buy more as a button, renewal settings as an icon -->
            <template v-if="owned.length">
                <h3 :class="HEADING">{{ __('message.extras_yours') }}</h3>
                <div class="mb-5 overflow-x-auto rounded-lg border border-solid border-rule-soft">
                    <table class="w-full border-collapse text-[13px]">
                        <thead class="bg-page">
                            <tr>
                                <th scope="col" :class="TH">{{ __('message.extra_col_name') }}</th>
                                <th scope="col" :class="TH">{{ __('message.extra_col_qty') }}</th>
                                <th scope="col" :class="TH">{{ __('message.extra_col_next') }}</th>
                                <th scope="col" :class="[TH, 'hidden md:table-cell']">{{ __('message.extra_col_price') }}</th>
                                <th scope="col" :class="TH"><span class="sr-only">{{ __('message.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in owned" :key="item.id" class="border-0 border-t border-solid border-rule-soft">
                                <td :class="TD">
                                    <span class="font-semibold text-ink-1">{{ item.label }}</span>
                                    <!-- Why more can't be bought (not for sale on the plan any more, unlimited…) -->
                                    <div v-if="!item.can_buy && item.reason && item.type !== 'boolean' && item.reason !== locked[0]?.reason" class="text-xs text-ink-4">{{ item.reason }}</div>
                                </td>
                                <td :class="[TD, 'tabular-nums']">{{ item.type === 'boolean' ? __('message.yes') : `+${item.quantity}` }}</td>
                                <td :class="TD"><span class="inline-flex rounded-full px-2.5 py-0.5 text-[12px] font-semibold" :class="status(item).cls">{{ status(item).text }}</span></td>
                                <td :class="[TD, 'hidden text-ink-3 md:table-cell']">{{ priceText(item) }}</td>
                                <td :class="[TD, 'text-end']">
                                    <RowActions :name="item.label"
                                                :primary="item.can_buy ? { label: __('message.extra_buy_more'), onClick: () => emit('buy', item) } : null"
                                                :items="[{ label: __('message.extra_renewal'), icon: 'fas fa-sliders', onClick: () => openRenewal(item) }]" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <!-- What can still be added: a few cards, the rest behind Show all; a filter once the list is long -->
            <template v-if="available.length">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h3 :class="[HEADING, 'mb-0']">{{ __('message.extras_available') }}</h3>
                    <SearchField v-if="available.length > SHOWN" v-model="search" name="extra_search" :placeholder="__('message.extra_search')" />
                </div>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <div v-for="item in availableShown" :key="item.id" :class="CARD">
                        <div :class="ICON" aria-hidden="true"><i :class="item.type === 'number' ? 'fas fa-layer-group' : 'fas fa-puzzle-piece'"></i></div>
                        <div class="text-[14px] font-semibold text-ink-1">{{ item.label }}</div>
                        <div class="mb-3 text-xs text-ink-4">{{ priceText(item) }}</div>
                        <button type="button" class="client-btn client-btn-sm mt-auto self-start" @click="emit('buy', item)">
                            <i class="fas fa-plus" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="sr-only">: {{ item.label }}</span>
                        </button>
                    </div>
                </div>
                <p v-if="search && !availableFiltered.length" class="m-0 mt-3 text-center text-[13px] text-ink-3">{{ __('message.entitlement_no_match') }}</p>
                <div v-if="availableFiltered.length > SHOWN && !search" class="mt-3 text-center">
                    <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline" :aria-expanded="showAll" @click="showAll = !showAll">
                        {{ showAll ? __('message.show_less') : __('message.show_all_count', { count: availableFiltered.length }) }}
                    </button>
                </div>
            </template>

            <!-- Not buyable right now (e.g. the order must be renewed first): shown greyed, with the reason, so they still know -->
            <template v-if="!available.length && locked.length">
                <h3 :class="HEADING">{{ __('message.extras_available') }}</h3>
                <p class="m-0 mb-3 text-[13px] text-ink-3">{{ locked[0].reason }}</p>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <div v-for="item in locked" :key="item.id" :class="[CARD, 'opacity-60']">
                        <div :class="ICON" aria-hidden="true"><i class="fas fa-lock"></i></div>
                        <div class="text-[14px] font-semibold text-ink-1">{{ item.label }}</div>
                        <div class="text-xs text-ink-4">{{ priceText(item) }}</div>
                    </div>
                </div>
            </template>
        </template>

        <!-- Change how many renew -->
        <modal v-if="changing" :showModal="!!changing" :onClose="() => (changing = null)" :showCloseBtn="false">
            <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ changing?.label }}</h2></template>
            <template #fields>
                <alert :componentName="MODAL" />
                <template v-if="changing">
                    <dynamic-select v-if="changing.type === 'boolean'" name="renew" :label="__('message.extra_next_period')" :elements="KEEP_OPTIONS"
                                    panel="client" :searchable="false" :clearable="false"
                                    :value="pick(KEEP_OPTIONS, renewQty)" :onChange="o => (renewQty = Number(o?.id ?? 1))" />
                    <text-field v-else name="renew" type="number" :label="__('message.extra_next_period_units', { max: changing.quantity })"
                                :value="String(renewQty)" :onChange="v => (renewQty = Number(v))" />
                    <p v-if="renewError" class="m-0 mb-2 text-xs text-[#b91c1c]">{{ renewError }}</p>
                    <p class="m-0 text-[13px] text-ink-3">{{ __('message.extra_renewal_help') }}</p>
                </template>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="changing = null">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="submitting" @click="saveRenewal">
                    <mat-icon v-if="submitting" icon="fas fa-circle-notch fa-spin" />{{ __('message.extra_save_renewal') }}
                </button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import { pick } from '@/pages/client/components/useListFilters'
import SearchField from '@/themes/client/components/form/SearchField.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import RowActions from '@/themes/client/components/table/RowActions.vue'
import { ref, computed, nextTick } from 'vue'
import { __ } from '@/plugins/i18n'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { extraPrice } from './extraPrice.js'

const KEEP_OPTIONS = [{ id: '1', name: __('message.extra_keep') }, { id: '0', name: __('message.extra_cancel') }]
// Add-on cards shown before "Show all"; the filter appears past this many.
const SHOWN = 6

// The order page loads the list (it also feeds the overview); buying opens its popup.
const props = defineProps({
    orderId: { type: [String, Number], required: true },
    extras: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
})
const emit = defineEmits(['buy', 'reload'])

const COMPONENT = 'order-extras'
const MODAL     = 'order-extras-modal'

const submitting = ref(false)
const changing   = ref(null)
const renewQty   = ref(0)
const renewError = ref('')
const search     = ref('')
const showAll    = ref(false)
// Each owned extra's ⋯ menu
// Tailwind recipes repeated in the template
const HEADING = 'm-0 mb-2 text-[12px] font-semibold tracking-wide text-ink-3 uppercase'
const TH = 'px-3 py-2 text-start text-[12px] font-semibold text-ink-4'
const TD = 'px-3 py-2.5 align-middle text-ink-2'
const CARD = 'flex h-full flex-col rounded-lg border border-solid border-rule-soft p-4'
const ICON = 'mb-2 flex size-9 items-center justify-center rounded-lg bg-portal-tint text-portal-header'

const priceText = item => extraPrice(item)

// Owned extras first, then what can still be bought; ones neither owned nor for sale are left out.
const owned     = computed(() => props.extras.filter(e => e.quantity > 0))
const available = computed(() => props.extras.filter(e => !e.quantity && e.can_buy))
// Blocked only for now (renew first…): shown greyed; ones that can never be bought stay hidden.
const locked    = computed(() => props.extras.filter(e => !e.quantity && e.can_buy_later))
const availableFiltered = computed(() => {
    const q = search.value.trim().toLowerCase()
    return q ? available.value.filter(e => e.label.toLowerCase().includes(q)) : available.value
})
const availableShown = computed(() => (search.value || showAll.value ? availableFiltered.value : availableFiltered.value.slice(0, SHOWN)))

// What happens to an owned extra at the next renewal.
function status(item) {
    if (!item.renew_quantity) return { text: __('message.extra_ends_at_renewal'), cls: 'bg-portal-chip text-ink-3' }
    if (item.renew_quantity < item.quantity) return { text: __('message.extra_partly_renews', { renews: item.renew_quantity, count: item.quantity }), cls: 'bg-amber-50 text-amber-700' }
    return { text: __('message.extra_renews'), cls: 'bg-state-ok-bg text-state-ok-ink' }
}

function openRenewal(item) {
    changing.value = item
    renewQty.value = item.renew_quantity
    renewError.value = ''
}

async function saveRenewal() {
    // 0 cancels it; never more than the order has
    const max = changing.value.quantity
    renewError.value = Number.isInteger(renewQty.value) && renewQty.value >= 0 && renewQty.value <= max ? '' : __('message.extra_reduce_range', { min: 0, max })
    if (renewError.value) {
        nextTick(() => document.querySelector('.modal.show .is-invalid, .modal.show [aria-invalid="true"]')?.focus())
        return
    }
    submitting.value = true
    try {
        const res = await http.post(`/my-order/${props.orderId}/extras/${changing.value.id}/renewal`, { quantity: renewQty.value })
        successHandler(res, COMPONENT)
        changing.value = null
        emit('reload')
    } catch (e) {
        errorHandler(e, MODAL)
    } finally {
        submitting.value = false
    }
}
</script>
