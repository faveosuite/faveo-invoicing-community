/**
 * How long a date feature (updates, support…) lasts on a billing option: the choices, and the rule in words.
 * Built on call, not at import, so the translations are loaded by then.
 */
export const endsChoices = () => [
    { id: '', name: __('message.pricing_date_not_given') },
    ...['subscription', 'custom', 'fixed', 'never'].map(k => ({ id: k, name: __(`message.plan_date_ends_${k}`) })),
]

export const unitChoices = () => ['day', 'month', 'year'].map(u => ({ id: u, name: __(`message.plan_date_unit_${u}`) }))

// "365 days", "Fixed date 2027-01-01", "Same as subscription", "Not given"
export function describeRule(rule) {
    if (!rule?.ends) return __('message.pricing_date_not_given')
    if (rule.ends === 'custom') return `${rule.every ?? ''} ${__(`message.plan_date_unit_${rule.unit ?? 'day'}`)}`
    if (rule.ends === 'fixed') return rule.date || __('message.plan_date_ends_fixed')
    return __(`message.plan_date_ends_${rule.ends}`)
}
