<template>
  <!-- A cart plan's options, in its card: quantity, the limits it sells more of (Agents), add-ons.
       Every change saves at once and is re-priced by the server. -->
  <fieldset :disabled="busy" :aria-busy="busy" class="cart-opts">
    <legend class="visually-hidden">{{ __('message.cart_customize_title') }}: {{ item.name }}</legend>
    <!-- Quantity -->
    <div v-if="item.can_modify_quantity" class="opt-row">
      <span class="fw-semibold text-color-dark">{{ __('message.quantity') }}</span>
      <CartQtyStepper :value="item.quantity" :label="__('message.quantity')" @change="n => n >= 1 && update({ quantity: n })" />
    </div>

    <!-- Limits the plan includes and sells more of (Storage: 10 included, Agents): start at the
         plan's amount; the customer can add, never go below it (or below 1 paid agent when
         the plan includes 0) -->
    <div v-for="extra in topUps" :key="extra.entitlement_id" class="opt-row">
      <span>
        <span class="d-block fw-semibold text-color-dark">{{ extra.label }}</span>
        <span class="co-note">
          {{ __('message.cart_agents_included', { count: extra.included }) }} · {{ __('message.cart_per_extra_unit', { price: item.currency_symbol + extra.unit_price }) }}
        </span>
      </span>
      <span class="opt-ctl">
        <CartQtyStepper :value="extra.included + extra.quantity" :min="extra.included + (extra.min ?? 0)" :max="extra.included + (extra.max ?? 9999)" :label="extra.label"
                        @change="n => n >= extra.included + (extra.min ?? 0) && setExtra(extra, n - extra.included)" />
        <span class="opt-amt">{{ extra.quantity > 0 ? `+${item.currency_symbol}${extra.line_total}` : '' }}</span>
      </span>
    </div>

    <!-- Add-ons -->
    <p v-if="!authStore.isAuthenticated" class="co-note d-flex gap-2 align-items-start mt-3 mb-0">
      <i class="fas fa-info-circle mt-1" aria-hidden="true"></i>
      <span><router-link to="/login" class="fw-semibold">{{ __('message.cart_log_in') }}</router-link> {{ __('message.cart_login_for_addons') }}</span>
    </p>
    <template v-else-if="addons.length">
      <p class="fw-semibold text-color-dark mt-3 mb-0">{{ __('message.addons') }}</p>
      <p class="co-note mb-1">{{ __('message.cart_addons_billed') }}</p>
      <div v-for="extra in addons" :key="extra.entitlement_id" class="opt-row">
        <ClientCheckbox class="opt-check" :name="tickId(extra)" :modelValue="extra.quantity > 0" @update:modelValue="on => setExtra(extra, on ? 1 : 0)">
          <span class="fw-semibold text-color-dark">{{ extra.label }}</span>
          <span class="co-note d-block fw-normal">
            {{ extra.type === 'number'
              ? __('message.extra_price_unit', { price: item.currency_symbol + extra.unit_price })
              : __('message.extra_price_feature', { price: item.currency_symbol + extra.unit_price }) }}
          </span>
        </ClientCheckbox>
        <span class="opt-ctl">
          <CartQtyStepper v-if="extra.type === 'number' && extra.quantity > 0" :value="extra.quantity" :max="extra.max ?? 9999" :label="extra.label" @change="n => n >= 1 && setExtra(extra, n)" />
          <span class="opt-amt">{{ extra.quantity > 0 ? `+${item.currency_symbol}${extra.line_total}` : '' }}</span>
        </span>
      </div>
    </template>
  </fieldset>
</template>

<script setup>
import { computed, nextTick, watch } from 'vue'
import { __ } from '@/plugins/i18n'
import { useAuthStore } from '@/core/stores/auth'
import CartQtyStepper from './CartQtyStepper.vue'
import ClientCheckbox from '../forms/ClientCheckbox.vue'
import { useCartLine } from './useCartLine'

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

const tickId = extra => `extra-${props.item.id}-${extra.entitlement_id}`

function update(payload) {
  emit('update', { id: props.item.id, ...payload })
}

// 0 removes the add-on.
function setExtra(extra, quantity) {
  update({ extras: { [extra.entitlement_id]: quantity } })
}
</script>

<style scoped>
.cart-opts { margin: 1rem 0 0; padding: .25rem 0 0; border: 0; border-top: 1px solid var(--c-line); }
.opt-row { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .75rem 0; }
.opt-row + .opt-row { border-top: 1px dashed var(--c-line); }
.opt-ctl { display: flex; align-items: center; justify-content: flex-end; gap: .75rem; flex-shrink: 0; }
.opt-amt { min-width: 6.5rem; text-align: end; font-size: .875rem; font-weight: 600; color: var(--c-ink); font-variant-numeric: tabular-nums; }
.form-check-input { cursor: pointer; }
.form-check-input:checked { background-color: var(--c-primary); border-color: var(--c-primary); }
.form-check-label { cursor: pointer; }
@media (max-width: 575.98px) { .opt-row { flex-wrap: wrap; } .opt-ctl { width: 100%; } }
</style>
