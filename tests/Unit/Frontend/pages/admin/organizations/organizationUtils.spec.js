import { normaliseDomain, roleLabel, strengthBadge, formatAmount } from '@/pages/admin/organizations/organizationUtils.js'

describe('organizationUtils', () => {
    it('normalises domains like the server', () => {
        expect(normaliseDomain('https://www.Acme.test/about?x=1')).toBe('acme.test')
        expect(normaliseDomain('jane@Acme.test')).toBe('acme.test')
        expect(normaliseDomain('acme.test:8443')).toBe('acme.test')
        expect(normaliseDomain('not a domain')).toBeNull()
        expect(normaliseDomain('')).toBeNull()
    })

    it('labels roles and strengths', () => {
        expect(roleLabel('billing_contact')).toBeTruthy()
        expect(strengthBadge('strong')).toContain('bg-success')
        expect(strengthBadge('unknown')).toContain('bg-secondary')
        expect(formatAmount('12.5', 'USD')).toBe('USD 12.50')
    })
})
