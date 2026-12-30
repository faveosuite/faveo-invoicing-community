<template>
  <!-- The order summary beside the cart and checkout: each plan with its period and add-ons
       (a dashed line BETWEEN plans only), then the totals (default slot), the saving and whatever closes the card (footer slot). -->
  <aside class="client-panel-card lg:sticky lg:top-4" aria-labelledby="sum-h">
    <div class="mb-3 flex items-center justify-between gap-3 border-0 border-b border-solid border-rule-soft pb-3">
      <h2 id="sum-h" class="client-card-title !mb-0">{{ __('message.cart_totals') }}</h2>
      <slot name="action" />
    </div>
    <div :class="{ 'pointer-events-none opacity-60 transition-opacity': busy }" :aria-busy="busy">
      <div v-for="item in items" :key="item.id" data-summary-item class="border-0 border-dashed border-rule-soft not-first:mt-2 not-first:border-t not-first:pt-2">
        <div class="text-[13px] font-semibold break-words text-ink-1">{{ item.name }}<template v-if="item.quantity > 1"> × {{ item.quantity }}</template></div>
        <SummaryRow>
          {{ item.line }}
          <template #amount><s v-if="item.was" class="me-1.5 font-normal text-ink-4">{{ symbol }}{{ item.was }}</s>{{ symbol }}{{ item.amount }}</template>
        </SummaryRow>
        <SummaryRow v-for="(extra, i) in item.extras" :key="i" :amount="extra.amount ? `+${symbol}${extra.amount}` : ''">{{ extra.label }}</SummaryRow>
      </div>

      <!-- one line between the plans and the totals -->
      <div class="mt-2 border-0 border-t border-solid border-rule-soft pt-2"><slot /></div>

      <p v-if="savings" class="m-0 mt-3 flex items-center gap-2 rounded-md bg-state-ok-bg px-3 py-2 text-[13px] font-medium text-state-ok-ink">
        <mat-icon icon="fas fa-tag" />{{ __('message.cart_you_save', { amount: symbol + savings }) }}
      </p>
      <slot name="footer" />
    </div>
  </aside>
</template>

<script setup>
import SummaryRow from './SummaryRow.vue'

// items: { id, name, quantity, line, amount, was, extras: [{ label, amount }] }, see cartSummaryLine().
defineProps({
  items:   { type: Array, default: () => [] },
  symbol:  { type: String, default: '' },
  savings: { type: [String, Number], default: null },
  busy:    { type: Boolean, default: false },
})
</script>
