import { computed, toValue } from 'vue'
import { __ } from '@/plugins/i18n'

// One layout for every row of a cart card (period, quantity, agents, add-ons), so their
// controls and prices line up in columns: label | control (12rem) | price (9rem).
// On a phone the row stacks: label above, control and price side by side.
// The control+price wrapper turns into two grid cells from sm (sm:contents).
export const CART_ROW = {
  row: 'grid items-center gap-x-5 gap-y-2 border-0 border-t border-solid border-rule-soft py-4 first:border-t-0 sm:grid-cols-[minmax(0,1fr)_12rem_9rem]',
  ctl: 'flex items-center justify-between gap-3 sm:contents',
  amt: 'text-end text-[14px] font-semibold text-ink-1 tabular-nums',
}

// What a cart line offers: used by the cart card and its options.
export function useCartLine(source) {
  const item = computed(() => toValue(source) ?? {})

  // A number the plan already gives some of (Storage: 10 included) and sells more of.
  const isTopUp = extra => extra.type === 'number' && extra.included != null

  const customizable = computed(() => !!(item.value.can_modify_quantity || item.value.extras?.length))

  return { customizable, isTopUp }
}

// How many add-ons a plan holds, in words: "Plan only" / "Plan + 1 add-on" / "Plan + 3 add-ons".
export function addonText(item) {
  const n = (item.extras ?? []).filter(e => e.quantity > 0).length
  if (n === 0) return __('message.cart_plan_only')
  return n === 1 ? __('message.cart_plan_with_addon') : __('message.cart_plan_with_addons', { count: n })
}

// A cart line as the order summary shows it (cart and checkout): name, period line with
// the price before the offer, then one line for its add-ons when it has any.
export function cartSummaryLine(item) {
  const hasAddons = (item.extras ?? []).some(e => e.quantity > 0)
  return {
    id: item.id,
    name: item.name,
    quantity: item.quantity,
    line: item.period ? __('message.cart_period_line', { term: item.period }) : __('message.cart_base_plan'),
    amount: item.plan_total,
    was: item.plan_original_total,
    extras: hasAddons ? [{ label: addonText(item), amount: item.extras_total }] : [],
  }
}
