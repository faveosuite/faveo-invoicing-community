// Small helpers shared by the plan's Features table, its picker and its editor.

export const isEmpty = value => value === '' || value === null || value === undefined

// The table's and the picker's grouping: dates on their own, the rest by category.
export const categoryOf = item => (item.type === 'date' ? __('message.order_dates') : (item.category || __('message.order_features')))

// A date feature's value is how the plan ends it: { ends, every?, unit?, date? }.
export function endsText(value) {
    const rule = value ?? { ends: 'subscription' }
    if (rule.ends === 'custom') {
        const unit = __(`message.plan_date_unit_${rule.unit ?? 'day'}`)
        return `${rule.every ?? '?'} ${unit}`
    }
    if (rule.ends === 'fixed') return rule.date ?? '—'
    return __(`message.plan_date_ends_${rule.ends}`)
}

// Only on/off and number features can be add-ons (not Agents: a plan sold by agents needs a count on the license).
export const canBeAddon = item => item.sellable && item.code !== 'agents'
