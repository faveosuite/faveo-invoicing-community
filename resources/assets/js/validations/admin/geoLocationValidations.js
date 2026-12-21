import * as yup from 'yup'

export const maxmindKeySchema = yup.object({
    license_key: yup.string().trim().required(() => __('message.maxmind_key_placeholder')),
})
