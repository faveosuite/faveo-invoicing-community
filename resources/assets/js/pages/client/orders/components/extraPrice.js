import { __ } from '@/plugins/i18n'

// What an add-on costs each billing period ("INR 12 each billing period", "INR 1 per unit…"); '' when unpriced.
export const extraPrice = item => (item.unit_price === null
    ? ''
    : __(item.type === 'boolean' ? 'message.extra_price_feature' : 'message.extra_price_unit', { price: `${item.currency} ${item.unit_price}` }))
