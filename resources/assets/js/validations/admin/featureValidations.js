import * as yup from 'yup'

export const splitOptions = s => [...new Set((s || '').split(',').map(o => o.trim()).filter(Boolean))]

// Validated against the editor's form; a duplicate code is caught by the server.
export const featureSchema = yup.object({
    label:       yup.string().trim().required(() => __('message.entitlement_name_required')),
    description: yup.string().nullable().trim().max(150, () => __('message.entitlement_description_max')),
    code:        yup.string().matches(/^[a-z][a-z0-9_]*$/, () => __('message.entitlement_code_invalid')),
    optionsText: yup.string().nullable().test('options', () => __('message.entitlement_options_required'),
        function (v) { return this.parent.type !== 'select' || splitOptions(v).length > 0 }),
    default_value: yup.mixed().nullable().test('default', '', function (v) { // NOSONAR - a yup test returns true or its error
        const { type, system, unlimited } = this.parent
        const empty = v === '' || v === null || v === undefined
        const needed = ['select', 'text'].includes(type) || (type === 'number' && !system && !unlimited)
        if (needed && empty) {
            return this.createError({ message: type === 'number' ? __('message.entitlement_limit_required') : __('message.entitlement_default_required') })
        }
        if (type === 'number' && !empty && !(Number.isInteger(Number(v)) && Number(v) >= 0)) {
            return this.createError({ message: __('message.entitlement_number_invalid') })
        }
        return true
    }),
})
