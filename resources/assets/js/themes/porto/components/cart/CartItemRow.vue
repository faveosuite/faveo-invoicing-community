<template>
  <!-- One plan, as its own card: what it is, the period (switchable), its price, then its add-ons -->
  <li class="cart-item">
    <div class="cart-item-head">
      <span class="co-thumb" aria-hidden="true">
        <img v-if="item.image" :src="item.image" alt="" width="56" height="56" />
        <i v-else class="fas fa-box"></i>
      </span>
      <div class="flex-grow-1 min-w-0">
        <h3 class="co-name text-break">{{ item.name }}</h3>
        <p v-if="item.description" class="co-note mb-0 line-clamp-2">{{ item.description }}</p>
        <span v-if="item.quantity > 1" class="co-chip mt-1">{{ __('message.cart_qty', { count: item.quantity }) }}</span>
      </div>
      <button type="button" class="cart-item-remove" :aria-label="`${__('message.remove')} ${item.name}`" @click="emit('remove', item.id)">
        <i class="far fa-trash-alt" aria-hidden="true"></i>
      </button>
    </div>

    <div class="cart-item-period">
      <div class="min-w-0">
        <DynamicSelect v-if="canSwitch" class="cart-item-field" :name="`plan-${item.id}`" :label="__('message.cart_period')"
                       :elements="periodOptions" :value="periodOptions.find(o => o.id === item.plan_id)"
                       :clearable="false" :searchable="false" :onChange="o => o && emit('plan', { id: item.id, plan_id: o.id })" />
        <!-- Only one term on sale: shown in the same box as the picker, greyed, with why -->
        <template v-else-if="item.period">
          <span :id="`plan-${item.id}-l`" class="cart-item-label">{{ __('message.cart_period') }}</span>
          <span class="form-control cart-item-select cart-item-fixed" role="textbox" aria-readonly="true" :aria-labelledby="`plan-${item.id}-l`">{{ item.period }}</span>
          <span class="co-note d-block mt-1">{{ __('message.cart_only_term', { term: item.period }) }}</span>
        </template>
      </div>
      <div class="cart-item-pricing">
        <span v-if="offer?.offer_pct" class="co-save">{{ __('message.store_save', { pct: offer.offer_pct }) }}</span>
        <span class="text-end">
          <span class="cart-item-price">
            <template v-if="!offer">{{ item.currency_symbol }}{{ item.plan_price }}</template>
            <template v-else-if="offer.free">{{ __('message.free') }}</template>
            <template v-else>{{ item.currency_symbol }}{{ offer.per_month || offer.price }}<small v-if="perMonth">{{ __('message.store_per_mo') }}</small></template>
          </span>
          <s v-if="offer?.original_per_month || offer?.original" class="cart-item-was">{{ item.currency_symbol }}{{ offer.original_per_month || offer.original }}<template v-if="perMonth">{{ __('message.store_per_mo') }}</template></s>
        </span>
      </div>
    </div>
    <p v-if="offer?.renew" class="co-note mt-2 mb-0">{{ __('message.store_renews_at', { amount: item.currency_symbol + offer.renew }) }}</p>

    <!-- What else this plan takes (agents, add-ons): changed right here, priced by the server -->
    <CartItemOptions v-if="customizable" :item="item" :busy="busy" @update="emit('update', $event)" />
  </li>
</template>

<script setup>
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'
import CartItemOptions from './CartItemOptions.vue'
import { useCartLine } from './useCartLine'

const props = defineProps({
  item: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'update', 'plan'])

// The period dropdown's options: one per plan the line can switch to
const periodOptions = computed(() => (props.item.plans ?? []).map(p => ({ id: p.id, name: p.term })))

const { customizable } = useCartLine(() => props.item)

const canSwitch = computed(() => props.item.plans?.length > 1)
const offer = computed(() => props.item.plan_offer)
// Shown a month at a time: longer terms (the server's per_month) and monthly plans
const perMonth = computed(() => !!offer.value?.per_month || /^1 month$/i.test(offer.value?.term ?? ''))
</script>

<style scoped>
.min-w-0 { min-width: 0; }
</style>
