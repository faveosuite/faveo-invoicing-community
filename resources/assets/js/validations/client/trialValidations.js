import * as yup from 'yup'
import { reqSelect } from '../shared/helpers'
import { __ } from '@/plugins/i18n'

const DOMAIN_RE = /^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/i

// The free trial window. A product is always chosen; a cloud one also needs its site's name, and a
// data center when the API returned any (no list renders no select, so none can be required).
export function buildTrialSchema({ isCloud, hasDataCenters }) {
    return yup.object({
        selectedProduct: reqSelect(() => __('message.select_product_required')),
        ...(isCloud && {
            domain: yup.string().trim()
                       .required(() => __('message.domain_required'))
                       .matches(DOMAIN_RE, () => __('message.domain_invalid')),
        }),
        ...(isCloud && hasDataCenters && { selectedDataCenter: reqSelect(() => __('message.select_data_center_required')) }),
    })
}
