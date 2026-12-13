<template>
  <!-- One label / amount line of an order summary or receipt -->
  <div class="flex items-baseline justify-between gap-3 py-1 text-[13px]" :class="KINDS[kind]">
    <span class="min-w-0 break-words"><slot /></span>
    <span class="shrink-0 whitespace-nowrap tabular-nums" :class="{ 'font-medium text-ink-1': !kind }"><slot name="amount">{{ amount }}</slot></span>
  </div>
</template>

<script setup>
// kind: '' (plain), 'discount' (green, takes money off) or 'total' (the bold last line).
defineProps({
  amount: { type: [String, Number], default: '' },
  kind:   { type: String, default: '' },
})

const KINDS = {
  '':       'text-ink-2',
  discount: 'text-state-ok-ink',
  // its own line only under other totals rows: first in the block, the summary's line is already above it
  total:    'border-0 border-solid border-rule-soft text-[16px] font-bold text-ink-1 not-first:mt-2 not-first:border-t not-first:pt-3',
}
</script>
