import { h } from 'vue'
import { lang } from '@/helpers/extraLogics'

const CLASSES = { active: 'badge bg-success', inactive: 'badge bg-secondary', blocked: 'badge bg-danger' }

/** The server decides active / inactive / blocked (Installation::activity). */
export const activityBadge = (activity) => h('span', { class: CLASSES[activity] ?? CLASSES.inactive }, lang(activity ?? 'inactive'))
