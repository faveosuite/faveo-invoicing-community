/**
 * Money with its currency symbol and separators ("₹1,500.00"), in the visitor's locale unless one is given.
 * An unknown currency code falls back to "XYZ 1500.00", no currency to "1500.00".
 */
export function formatMoney(value, currency, locale) {
    const amount = Number.parseFloat(value) || 0
    if (currency) {
        try {
            return new Intl.NumberFormat(locale, { style: 'currency', currency }).format(amount)
        } catch { /* not an ISO currency code */ }
    }
    return `${currency ?? ''} ${amount.toFixed(2)}`.trim()
}
