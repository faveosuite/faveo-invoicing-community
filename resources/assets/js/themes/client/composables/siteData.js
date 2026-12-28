import { SOCIAL_PLATFORMS, findPlatformByClass } from '@/pages/admin/settings/widgets/socialMedia/platforms'
// Everything the blade puts on #app-client, read once.
const el = document.getElementById('app-client')
const data = el?.dataset ?? {}
const parse = (value, fallback) => {
    try { return JSON.parse(value ?? '') } catch { return fallback }
}

export const siteData = {
    company: data.company ?? '',
    website: data.website ?? '',
    companyEmail: data.companyEmail ?? '',
    phone: data.phone ?? '',
    phoneCode: data.phoneCode ?? '',
    social: parse(data.social, []),
    widgets: parse(data.widgets, []),
    // Store groups and published CMS pages
    productGroups: Object.entries(parse(data.productGroups, {})).map(([id, g]) => ({ id: Number.parseInt(id, 10), ...g })),
    pages: parse(data.publishedPages, []),
    trialEnabled: data.trial === 'true', // some product offers a free trial
    demoEnabled: data.demo === 'true',
}

// Admin-entered Font Awesome classes are old-style ("fa fa-twitter"); map them to FA6 brands.
export function socialIcon(media) {
    let fa = media?.fa_class
    if (fa) {
        if (fa.startsWith('fa fa-')) fa = fa.replace(/^fa fa-/, 'fab fa-')
        else if (fa.startsWith('fa-')) fa = `fab ${fa}`
        return fa === 'fab fa-twitter' ? 'fab fa-x-twitter' : fa
    }
    const name = (media?.name || '').toLowerCase()
    if (name === 'twitter' || name === 'x') return 'fab fa-x-twitter'
    if (name === 'facebook') return 'fab fa-facebook-f'
    if (name === 'linkedin') return 'fab fa-linkedin-in'
    return `fab fa-${name}`
}

// Each network's colour comes from the admin's platform list: the saved link's class (or its icon)
// names the platform. A custom platform has no colour there and gets the site colour.
export function socialColor(media) {
    return SOCIAL_PLATFORMS[findPlatformByClass(media?.class, media?.fa_class)]?.color ?? 'var(--color-portal-header)'
}
