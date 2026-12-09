import * as yup from 'yup'

export function buildEmailSettingsSchema(driverId) {
    const shape = {}
    if (driverId === 'smtp') {
        shape.host = yup.string().required(() => __('message.field_required'))
        shape.port = yup.string().required(() => __('message.field_required'))
    }
    if (['mailgun', 'ses'].includes(driverId)) {
        shape.secret = yup.string().required(() => __('message.field_required'))
    }
    if (driverId === 'mailgun') {
        shape.domain = yup.string().required(() => __('message.field_required'))
    }
    if (driverId === 'ses') {
        shape.key    = yup.string().required(() => __('message.field_required'))
        shape.region = yup.string().required(() => __('message.field_required'))
    }
    return yup.object(shape)
}

export const templateEditSchema = yup.object({
    subject: yup.string().required(() => __('message.field_required')),
    content: yup.string().required(() => __('message.field_required')),
})

export const emailLayoutSchema = yup.object({
    email_brand_color: yup.string().matches(/^#[0-9a-fA-F]{6}$/, () => __('message.email_color_invalid')),
    // the custom design needs {{body}}, or every customer email would lose its message
    email_custom_layout: yup.string().when('email_style', {
        is: 'custom',
        then: s => s.test('body', () => __('message.email_custom_layout_needs_body'), v => (v ?? '').includes('{{body}}')),
    }),
})
