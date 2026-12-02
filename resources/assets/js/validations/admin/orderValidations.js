import * as yup from 'yup'

export const licenseDetailsSchema = yup.object({
    limit: yup
        .number()
        .typeError(() => __('message.limit_number'))
        .required(() => __('message.limit_number'))
        .min(1, () => __('message.limit_number')),
    update_end:       yup.string().nullable(),
    subscription_end: yup.string().nullable(),
    support_end:      yup.string().nullable(),
})

// Order feature override editor: a number needs a limit unless it is set to Unlimited.
export const entitlementOverrideSchema = yup.object({
    value: yup.string().nullable().when(['type', 'unlimited'], {
        is: (type, unlimited) => type === 'number' && !unlimited,
        then: s => s.trim().required(() => __('message.entitlement_limit_required')),
    }),
})
