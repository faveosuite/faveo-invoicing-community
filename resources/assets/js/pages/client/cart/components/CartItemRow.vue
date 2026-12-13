<template>
  <!-- One plan, as its own card: what it is, the period (switchable), its price, then its add-ons -->
  <li class="client-panel-card list-none">
    <div class="flex items-start gap-3">
      <ProductThumb :src="item.image" />
      <div class="min-w-0 flex-1">
        <h3 data-item-name class="m-0 text-[15px] leading-5 font-semibold break-words text-ink-1">{{ item.name }}</h3>
        <p v-if="item.description" class="m-0 mt-0.5 line-clamp-2 text-xs text-ink-3">{{ item.description }}</p>
        <span v-if="item.quantity > 1" data-item-qty class="mt-1 inline-flex rounded-full bg-page px-2 py-0.5 text-[12px] font-semibold text-ink-2">{{ __('message.cart_qty', { count: item.quantity }) }}</span>
      </div>
      <button type="button" data-item-remove class="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent text-ink-3 hover:bg-state-bad-bg hover:text-state-bad focus-visible:outline-2 focus-visible:outline-portal-header"
              :aria-label="`${__('message.remove')} ${item.name}`" @click="emit('remove', item.id)">
        <mat-icon icon="far fa-trash-alt" />
      </button>
    </div>

    <!-- The period: same three columns as the option rows below (label | control | price) -->
    <div :class="[row, 'mt-4']">
      <span class="min-w-0">
        <label :for="`plan-${item.id}`" :id="`plan-${item.id}-l`" class="block text-[13px] font-semibold text-ink-1">{{ __('message.cart_period') }}</label>
        <span v-if="!canSwitch && item.period" class="mt-1 block text-xs text-ink-3">{{ __('message.cart_only_term', { term: item.period }) }}</span>
        <span v-else-if="offer?.renew" class="mt-1 block text-xs text-ink-3">{{ __('message.store_renews_at', { amount: item.currency_symbol + offer.renew }) }}</span>
      </span>
      <span :class="ctl">
        <span class="min-w-0 flex-1 sm:flex-none">
          <dynamic-select v-if="canSwitch" :id="`plan-${item.id}`" :name="`plan-${item.id}`" :label="__('message.cart_period')" hideLabel class="!mb-0"
                          :elements="periodOptions" :value="periodOptions.find(o => o.id === item.plan_id)"
                          :clearable="false" :searchable="false" :onChange="o => o && emit('plan', { id: item.id, plan_id: o.id })" />
          <!-- Only one term on sale: shown in the same box as the picker, greyed -->
          <span v-else-if="item.period" data-item-fixed class="block rounded-[4px] border border-solid border-portal-input bg-page px-3 py-2 text-[13px] text-ink-3"
                role="textbox" aria-readonly="true" :aria-labelledby="`plan-${item.id}-l`">{{ item.period }}</span>
        </span>
        <!-- price, then the price before the offer with what it saves -->
        <span class="text-end">
          <span data-item-price class="block text-[16px] leading-6 font-bold text-ink-1 tabular-nums">
            <template v-if="!offer">{{ item.currency_symbol }}{{ item.plan_price }}</template>
            <template v-else-if="offer.free">{{ __('message.free') }}</template>
            <template v-else>{{ item.currency_symbol }}{{ offer.per_month || offer.price }}<small v-if="perMonth" class="text-xs font-normal text-ink-3">{{ __('message.store_per_mo') }}</small></template>
          </span>
          <span v-if="offer?.offer_pct || offer?.original_per_month || offer?.original" class="mt-0.5 flex items-center justify-end gap-1.5">
            <span v-if="offer?.offer_pct" data-item-save class="rounded-full bg-state-ok-bg px-1.5 py-px text-[11px] font-semibold text-state-ok-ink">{{ __('message.store_save', { pct: offer.offer_pct }) }}</span>
            <s v-if="offer?.original_per_month || offer?.original" data-item-was class="text-xs text-ink-4 tabular-nums">{{ item.currency_symbol }}{{ offer.original_per_month || offer.original }}<template v-if="perMonth">{{ __('message.store_per_mo') }}</template></s>
          </span>
        </span>
      </span>
    </div>

    <!-- What else this plan takes (agents, add-ons): changed right here, priced by the server -->
    <CartItemOptions v-if="customizable" :item="item" :busy="busy" @update="emit('update', $event)" />
  </li>
</template>

<script setup>
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'
import CartItemOptions from './CartItemOptions.vue'
import ProductThumb from './ProductThumb.vue'
import { useCartLine, CART_ROW } from './useCartLine'

const props = defineProps({
  item: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'update', 'plan'])

// The period dropdown's options: one per plan the line can switch to
const periodOptions = computed(() => (props.item.plans ?? []).map(p => ({ id: p.id, name: p.term })))

const { customizable } = useCartLine(() => props.item)
const { row, ctl } = CART_ROW

const canSwitch = computed(() => props.item.plans?.length > 1)
const offer = computed(() => props.item.plan_offer)
// Shown a month at a time: longer terms (the server's per_month) and monthly plans
const perMonth = computed(() => !!offer.value?.per_month || /^1 month$/i.test(offer.value?.term ?? ''))
</script>
