<template>
  <!-- A cart plan's options, in its card: quantity, the limits it sells more of (Agents), add-ons.
       Every change saves at once and is re-priced by the server. -->
  <fieldset :disabled="busy" :aria-busy="busy" class="m-0 min-w-0 border-0 p-0">
    <legend class="sr-only">{{ __('message.cart_customize_title') }}: {{ item.name }}</legend>
    <!-- Quantity -->
    <div v-if="item.can_modify_quantity" :class="row">
      <span class="text-[13px] font-semibold text-ink-1">{{ __('message.quantity') }}</span>
      <span :class="ctl">
        <CartQtyStepper :value="item.quantity" :label="__('message.quantity')" @change="n => n >= 1 && update({ quantity: n })" />
        <span :class="amt"></span>
      </span>
    </div>

    <!-- Limits the plan includes and sells more of (Storage: 10 included, Agents): start at the
         plan's amount; the customer can add, never go below it (or below 1 paid agent when
         the plan includes 0) -->
    <div v-for="extra in topUps" :key="extra.entitlement_id" :class="row">
      <span class="min-w-0">
        <span class="block text-[13px] font-semibold text-ink-1">{{ extra.label }}</span>
        <span class="mt-1 block text-xs leading-4 text-ink-3">
          {{ __('message.cart_agents_included', { count: extra.included }) }} · {{ __('message.cart_per_extra_unit', { price: item.currency_symbol + extra.unit_price }) }}
        </span>
      </span>
      <span :class="ctl">
        <CartQtyStepper :value="extra.included + extra.quantity" :min="extra.included + (extra.min ?? 0)" :max="extra.included + (extra.max ?? 9999)" :label="extra.label"
                        @change="n => n >= extra.included + (extra.min ?? 0) && setExtra(extra, n - extra.included)" />
        <span data-extra-amount :class="amt">{{ extra.quantity > 0 ? `+${item.currency_symbol}${extra.line_total}` : '' }}</span>
      </span>
    </div>

    <!-- Add-ons -->
    <p v-if="!authStore.isAuthenticated" class="m-0 flex items-start gap-2 border-0 border-t border-solid border-rule-soft pt-3.5 text-xs text-ink-3">
      <mat-icon icon="fas fa-info-circle" class="mt-0.5 shrink-0" />
      <span><router-link to="/login" class="font-semibold text-portal-header no-underline hover:underline">{{ __('message.cart_log_in') }}</router-link> {{ __('message.cart_login_for_addons') }}</span>
    </p>
    <template v-else-if="addons.length">
      <!-- heading, then its rows: no divider between the two -->
      <div class="border-0 border-t border-solid border-rule-soft pt-4">
        <p class="m-0 text-[13px] font-semibold text-ink-1">{{ __('message.addons') }}</p>
        <p class="m-0 mt-1 text-xs text-ink-3">{{ __('message.cart_addons_billed') }}</p>
      </div>
      <div>
        <div v-for="extra in addons" :key="extra.entitlement_id" :class="row">
          <ClientCheckbox class="!mb-0 min-w-0" :name="tickId(extra)" :modelValue="extra.quantity > 0" @update:modelValue="on => setExtra(extra, on ? 1 : 0)">
            <span class="font-semibold text-ink-1">{{ extra.label }}</span>
            <span class="mt-1 block text-xs text-ink-3">
              {{ extra.type === 'number'
                ? __('message.extra_price_unit', { price: item.currency_symbol + extra.unit_price })
                : __('message.extra_price_feature', { price: item.currency_symbol + extra.unit_price }) }}
            </span>
          </ClientCheckbox>
          <span :class="ctl">
            <CartQtyStepper v-if="extra.type === 'number' && extra.quantity > 0" :value="extra.quantity" :max="extra.max ?? 9999" :label="extra.label" @change="n => n >= 1 && setExtra(extra, n)" />
            <span v-else></span>
            <span data-extra-amount :class="amt">{{ extra.quantity > 0 ? `+${item.currency_symbol}${extra.line_total}` : '' }}</span>
          </span>
        </div>
      </div>
    </template>
  </fieldset>
</template>

<script setup>
import { computed, nextTick, watch } from 'vue'
import { __ } from '@/plugins/i18n'
import { useAuthStore } from '@/core/stores/auth'
import CartQtyStepper from './CartQtyStepper.vue'
import ClientCheckbox from '@/themes/client/components/form/ClientCheckbox.vue'
import { useCartLine, CART_ROW } from './useCartLine'

// item: the live cart line. Every change is saved and re-priced by the server at once.
const props = defineProps({
  item: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})

// Disabling the fieldset while a change saves drops keyboard focus to <body>;
// put it back on the same control once the save is done
let focusedId = null
watch(() => props.busy, (busy) => {
  if (busy) { focusedId = document.activeElement?.id || null; return }
  if (focusedId) nextTick(() => document.getElementById(focusedId)?.focus())
})
const emit = defineEmits(['update'])

const { isTopUp } = useCartLine(() => props.item)

// Limits the plan already includes (and sells more of) get a stepper; the rest are add-ons.
const topUps = computed(() => (props.item?.extras ?? []).filter(isTopUp))
// Unit add-ons first (they carry a stepper), then on/off ones.
const addons = computed(() => (props.item?.extras ?? []).filter(e => !isTopUp(e)).sort((a, b) => (b.type === 'number') - (a.type === 'number')))

// Guests can change quantity only; extras (Agents among them) need an account.
const authStore = useAuthStore()

// Row layout: label at the start, control and its price at the end (stacked on a phone)
const { row, ctl, amt } = CART_ROW

const tickId = extra => `extra-${props.item.id}-${extra.entitlement_id}`

function update(payload) {
  emit('update', { id: props.item.id, ...payload })
}

// 0 removes the add-on.
function setExtra(extra, quantity) {
  update({ extras: { [extra.entitlement_id]: quantity } })
}
</script>
