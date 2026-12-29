const DAY = 24 * 60 * 60 * 1000

/**
 * The countdown shown beside an end date ({ ends_at: 'YYYY-MM-DD' }): "Ended" (bad), "Today" or "in N days"
 * (a warning within 30 days, muted within a year), or null when it is further off.
 */
export function dateHint(d) {
    if (!d.ends_at) return null
    // whole calendar days; rounded, as a day is 23 or 25 hours when the clocks change
    const days = Math.round((new Date(`${d.ends_at}T00:00:00`) - new Date().setHours(0, 0, 0, 0)) / DAY)
    if (days < 0) return { text: __('message.order_date_ended'), class: 'text-danger fw-semibold' }
    if (days === 0) return { text: __('message.today'), class: 'text-warning-emphasis' }
    const text = days === 1 ? __('message.order_date_in_one_day') : __('message.order_date_in_days', { days })
    if (days <= 30) return { text, class: 'text-warning-emphasis' }
    return days <= 365 ? { text, class: 'text-muted' } : null
}
