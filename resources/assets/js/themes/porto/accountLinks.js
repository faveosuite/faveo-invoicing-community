// The customer account pages, in menu order. The navbar account menu and the account
// page menu both read this, so the two never drift apart. Profile settings are not
// here: they live on their own page, opened from the navbar profile menu.
export const ACCOUNT_LINKS = [
    { to: '/client-dashboard', icon: 'fas fa-gauge-high', label: 'message.dashboard' },
    { to: '/my-orders', icon: 'fas fa-box', label: 'message.my_orders', countKey: 'total_orders_count' },
    { to: '/my-invoices', icon: 'fas fa-file-invoice', label: 'message.my_invoices', countKey: 'unpaid_invoices_count' },
]
