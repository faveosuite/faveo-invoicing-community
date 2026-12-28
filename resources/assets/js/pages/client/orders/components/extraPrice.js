import { __ } from '@/plugins/i18n'

// What an add-on costs each billing period ("INR 12 each billing period", "INR 1 per unit…"); '' when unpriced.
export const extraPrice = item => {
    if (item.unit_price === null) return ''
    return __(item.type === 'boolean' ? 'message.extra_price_feature' : 'message.extra_price_unit', { price: `${item.currency} ${item.unit_price}` })
}
