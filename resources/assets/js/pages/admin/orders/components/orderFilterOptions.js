// The fixed choices of the order filters: the filter panel shows them, the list names its chips with them.
export const OPTIONS = {
    kind: [
        { id: 'self_hosted', name: __('message.order_type_self_hosted') },
        { id: 'cloud',       name: __('message.order_type_cloud') },
        { id: 'service',     name: __('message.order_type_service') },
    ],
    state: [
        { id: 'active',     name: __('message.order_state_active') },
        { id: 'past_due',   name: __('message.billing_status_past_due') },
        { id: 'suspended',  name: __('message.billing_status_suspended') },
        { id: 'cancelled',  name: __('message.billing_status_cancelled') },
        { id: 'expired',    name: __('message.order_state_expired') },
        { id: 'terminated', name: __('message.order_state_terminated') },
    ],
    auto_renewal: [
        { id: 'auto',   name: __('message.order_renewal_auto') },
        { id: 'paused', name: __('message.order_renewal_paused') },
        { id: 'manual', name: __('message.order_renewal_manual') },
    ],
    auto_renewal_gateway: [{ id: 'stripe', name: 'Stripe' }, { id: 'razorpay', name: 'Razorpay' }],
    act_ins: [
        { id: 'installed',         name: __('message.installed_at_least_once') },
        { id: 'not_installed',     name: __('message.order_not_installed') },
        { id: 'paid_ins',          name: __('message.active_installation') },
        { id: 'paid_inactive_ins', name: __('message.inactive_installation') },
        { id: 'all_used',          name: __('message.order_installs_all_used') },
    ],
        license_mode: [
        { id: 'online', name: __('message.order_license_mode_online') },
        { id: 'file',   name: __('message.order_license_mode_file') },
    ],
}
