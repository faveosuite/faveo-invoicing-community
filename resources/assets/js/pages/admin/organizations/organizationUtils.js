const SCHEME_RE = /^[a-z][a-z0-9+.-]*$/
const LABEL_CHARS_RE = /^[a-z0-9-]+$/
const DIGITS_RE = /^\d+$/
const MAX_LABEL = 63

// "https://acme.test" -> "acme.test"; anything else is returned unchanged.
function stripScheme(v) {
    const end = v.indexOf('://')
    return end > 0 && SCHEME_RE.test(v.slice(0, end)) ? v.slice(end + 3) : v
}

// Cuts at the first "/", "?" or "#" (path, query or fragment).
function stripPath(v) {
    const cut = [...v].findIndex(ch => ch === '/' || ch === '?' || ch === '#')
    return cut === -1 ? v : v.slice(0, cut)
}

// "acme.test:8443" -> "acme.test"
function stripPort(v) {
    const colon = v.lastIndexOf(':')
    return colon !== -1 && DIGITS_RE.test(v.slice(colon + 1)) ? v.slice(0, colon) : v
}

// 1-63 letters, digits or hyphens, not starting or ending with a hyphen.
function isHostLabel(label) {
    return label.length >= 1 && label.length <= MAX_LABEL && LABEL_CHARS_RE.test(label)
        && !label.startsWith('-') && !label.endsWith('-')
}

// The top-level label: 2-63 letters, digits or hyphens.
function isTopLabel(label) {
    return label.length >= 2 && label.length <= MAX_LABEL && LABEL_CHARS_RE.test(label)
}

function isDomain(v) {
    const labels = v.split('.')
    const top = labels.pop()
    return labels.length > 0 && labels.every(isHostLabel) && isTopLabel(top)
}

/**
 * Mirrors the server's domain normaliser (lower-case, no scheme, path, port or "www.").
 * Returns null when the value is not a domain. The server still validates.
 * Plain string steps rather than one big pattern, so no input can make it backtrack.
 */
export function normaliseDomain(value) {
    let v = String(value ?? '').trim().toLowerCase()
    if (v.includes('@')) v = v.slice(v.lastIndexOf('@') + 1)
    v = stripPort(stripPath(stripScheme(v)))
    if (v.startsWith('www.')) v = v.slice(4)
    if (v.endsWith('.')) v = v.slice(0, -1)
    return isDomain(v) ? v : null
}

export const ORGANIZATION_ROLES = ['member', 'owner', 'billing_contact', 'technical_contact']

export function roleLabel(role) {
    const key = `organizations.roles.${role}`
    const label = __(key)
    return label === key ? role : label
}

function humanise(value) {
    return String(value ?? '').replace(/[_-]+/g, ' ').trim().replace(/\b\w/g, c => c.toUpperCase())
}

/** "Faveo Helpdesk #42": the readable system name (server's system_label) and the external id. */
export function externalRefLabel(ref) {
    return `${ref?.system_label || humanise(ref?.system)} #${ref?.external_id ?? ''}`.trim()
}

/** "Faveo Helpdesk": the readable name of the system an organisation is linked to. */
export function systemName(ref) {
    return ref?.system_label || humanise(ref?.system)
}

/** "Linked to Faveo Helpdesk organisation #42": an external link in plain words. */
export function linkedLabel(ref) {
    return __('organizations.linked_to_system', { system: systemName(ref), id: ref?.external_id ?? '' })
}

/** How the organisation was created, in plain words ("manual" → "Added by staff"). */
export function sourceLabel(source) {
    if (!source) return '—'
    const key = `organizations.source_${source}`
    const label = __(key)
    return label === key ? humanise(source) : label
}

const STATUS_BADGES = {
    paid: 'bg-success', success: 'bg-success', executed: 'bg-success', active: 'bg-success',
    'partially paid': 'bg-info text-dark',
    pending: 'bg-warning text-dark', unpaid: 'bg-warning text-dark',
    failed: 'bg-danger', terminated: 'bg-danger', expired: 'bg-secondary',
}

/** An order, invoice or payment status in words, as the rest of the admin shows it ("success" → "Success"). */
export function statusLabel(status) {
    return status ? humanise(status) : '—'
}

export function statusBadgeClass(status) {
    return `badge ${STATUS_BADGES[String(status ?? '').toLowerCase().replace(/[_-]+/g, ' ')] ?? 'bg-secondary'}`
}

export function strengthBadge(strength) {
    return {
        strong: 'badge bg-success',
        medium: 'badge bg-info text-dark',
        weak: 'badge bg-secondary',
    }[strength] ?? 'badge bg-secondary'
}

/**
 * Money as the client profile and invoices show it: currency symbol and separators ("₹1,500.00").
 * An unknown currency code falls back to "XYZ 1500.00".
 */
export function formatAmount(value, currency) {
    const n = Number.parseFloat(value) || 0
    if (currency) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(n)
        } catch { /* not an ISO currency code */ }
    }
    return `${currency ?? ''} ${n.toFixed(2)}`.trim()
}
