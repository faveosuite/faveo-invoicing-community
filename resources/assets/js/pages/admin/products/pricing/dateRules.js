import { useDateTime } from '@/core/composables/useDateTime'

// Short enough for a table cell
const endsName = k => __(k === 'subscription' ? 'message.pricing_date_period' : `message.plan_date_ends_${k}`)

/**
 * How long a date feature (updates, support…) lasts on a billing option: the choices, and the rule in words.
 * Built on call, not at import, so the translations are loaded by then.
 */
export const endsChoices = () => [
    { id: '', name: __('message.pricing_date_not_given') },
    ...['subscription', 'custom', 'fixed', 'never'].map(k => ({ id: k, name: endsName(k) })),
]

export const unitChoices = () => ['day', 'month', 'year'].map(u => ({ id: u, name: __(`message.plan_date_unit_${u}`) }))

// "365 days", "Fixed date 2027-01-01", "Billing period", "Not given"
export function describeRule(rule) {
    if (!rule?.ends) return __('message.pricing_date_not_given')
    if (rule.ends === 'custom') {
        const unit = __(`message.plan_date_unit_${rule.unit ?? 'day'}`)
        return `${rule.every ?? ''} ${unit}`
    }
    if (rule.ends === 'fixed') return rule.date ? shownDate(rule.date) : __('message.plan_date_ends_fixed')
    return endsName(rule.ends)
}

// A fixed end date in the settings' date format (as picked, when the date settings aren't loaded)
function shownDate(date) {
    try {
        return useDateTime().formatDate(date)
    } catch {
        return date
    }
}
