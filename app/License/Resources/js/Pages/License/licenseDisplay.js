import { h } from 'vue'
import { lang } from '@/helpers/extraLogics'

/** Status badge: a license past its end date is Expired, even while it is switched on. */
export function licenseStatus(license) {
    if (!license.license_status) return { label: lang('inactive'), class: 'badge bg-danger' }
    if (license.license_expired) return { label: lang('expired'), class: 'badge bg-warning text-dark' }
    return { label: lang('active'), class: 'badge bg-success' }
}

/** A limit of 0 means no limit. */
export const licenseLimit = (limit) => Number(limit) === 0 ? lang('unlimited') : limit

/** "1 of 2", "1 of Unlimited" */
export const installsUsed = (used, limit) => lang('installs_used').replace(':used', used || 0).replace(':limit', licenseLimit(limit))

/** What deleting a license takes with it. */
export const deleteMessage = (installs) => lang('license_delete_confirm').replace(':count', installs || 0)

/** The allowed domains are saved as "a.com,b.com/help". */
export const licenseDomains = (domains) => (domains || '').split(',').map(domain => domain.trim()).filter(Boolean)

export const domainLinks = (domains) => licenseDomains(domains)
    .map(domain => h('div', [h('a', { href: 'https://' + domain, target: '_blank' }, [domain])]))
