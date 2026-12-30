import { h } from 'vue'
import { lang } from '@/helpers/extraLogics'
import Tooltip from '@/components/Reusable/Tooltip.vue'

export const RELEASE_TYPES = ['official', 'pre_release', 'beta']

export const releaseType = (type) => RELEASE_TYPES.includes(type) ? __('message.' + type) : '—'

export const visibility = (isPrivate) => lang(isPrivate ? 'visibility_private' : 'visibility_public')

export const sites = (count) => count === 1 ? lang('installed_on_site') : lang('installed_on_sites').replace(':count', count || 0)

/** A heading with its (?) explanation. */
export const headingWithTip = (label, tip) => () => h('span', [label, ' ', h(Tooltip, { message: tip, size: 'small' })])
