/**
 * Mirrors the server's domain normaliser (lower-case, no scheme, path, port or "www.").
 * Returns null when the value is not a domain. The server still validates.
 */
export function normaliseDomain(value) {
    let v = String(value ?? '').trim().toLowerCase()
    if (v.includes('@')) v = v.slice(v.lastIndexOf('@') + 1)
    v = v.replace(/^[a-z][a-z0-9+.-]*:\/\//, '')
        .replace(/[/?#].*$/, '')
        .replace(/:\d+$/, '')
        .replace(/^www\./, '')
        .replace(/\.$/, '')
    return /^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/.test(v) ? v : null
}

export const ORGANIZATION_ROLES = ['member', 'owner', 'billing_contact', 'technical_contact']

export function roleLabel(role) {
    const key = `organizations.roles.${role}`
    const label = __(key)
    return label === key ? role : label
}

export function strengthBadge(strength) {
    return {
        strong: 'badge bg-success',
        medium: 'badge bg-info text-dark',
        weak: 'badge bg-secondary',
    }[strength] ?? 'badge bg-secondary'
}

export function formatAmount(value, currency) {
    const n = Number(value ?? 0)
    return `${currency ?? ''} ${n.toFixed(2)}`.trim()
}
