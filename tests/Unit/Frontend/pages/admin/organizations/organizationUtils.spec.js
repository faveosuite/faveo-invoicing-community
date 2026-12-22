import { normaliseDomain, roleLabel, strengthBadge, formatAmount, externalRefLabel, sourceLabel, statusLabel, statusBadgeClass } from '@/pages/admin/organizations/organizationUtils.js'

describe('organizationUtils', () => {
    it('normalises domains like the server', () => {
        expect(normaliseDomain('https://www.Acme.test/about?x=1')).toBe('acme.test')
        expect(normaliseDomain('jane@Acme.test')).toBe('acme.test')
        expect(normaliseDomain('acme.test:8443')).toBe('acme.test')
        expect(normaliseDomain('not a domain')).toBeNull()
        expect(normaliseDomain('')).toBeNull()
    })

    it('applies the server\'s domain rules step by step', () => {
        expect(normaliseDomain('ftp://files.acme.test:21/pub#top')).toBe('files.acme.test')
        expect(normaliseDomain('acme.test.')).toBe('acme.test')
        expect(normaliseDomain('1http://acme.test')).toBeNull() // not a scheme: must start with a letter
        expect(normaliseDomain('acme.test:12:34')).toBeNull()
        expect(normaliseDomain('-acme.test')).toBeNull()
        expect(normaliseDomain('acme-.test')).toBeNull()
        expect(normaliseDomain('acme..test')).toBeNull()
        expect(normaliseDomain('acme.t')).toBeNull()
        expect(normaliseDomain('acme.te-st')).toBe('acme.te-st')
        expect(normaliseDomain(`${'a'.repeat(63)}.test`)).toBe(`${'a'.repeat(63)}.test`)
        expect(normaliseDomain(`${'a'.repeat(64)}.test`)).toBeNull()
        expect(normaliseDomain(`acme.${'t'.repeat(64)}`)).toBeNull()
        expect(normaliseDomain('localhost')).toBeNull()
    })

    it('stays fast on long hostile input', () => {
        const started = Date.now()
        expect(normaliseDomain(`${'a-'.repeat(20000)}!`)).toBeNull()
        expect(normaliseDomain(`${'a.'.repeat(20000)}-`)).toBeNull()
        expect(Date.now() - started).toBeLessThan(1000)
    })

    it('labels roles and strengths', () => {
        expect(roleLabel('billing_contact')).toBeTruthy()
        expect(strengthBadge('strong')).toContain('bg-success')
        expect(strengthBadge('unknown')).toContain('bg-secondary')
    })

    it('formats money as the client profile does: symbol and separators', () => {
        const profile = (n, currency) => new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(n)
        expect(formatAmount('12.5', 'USD')).toBe(profile(12.5, 'USD'))
        expect(formatAmount('1500.00', 'INR')).toBe(profile(1500, 'INR'))
        expect(formatAmount(null, 'USD')).toBe(profile(0, 'USD'))
        if (Intl.NumberFormat().resolvedOptions().locale === 'en-US') {
            expect(formatAmount('20516.00', 'USD')).toBe('$20,516.00')
            expect(formatAmount('1500.00', 'INR')).toBe('₹1,500.00')
        }
        // No currency, or a code Intl does not know: the plain amount.
        expect(formatAmount('12.5', '')).toBe('12.50')
        expect(formatAmount('12.5', 'NOT-A-CODE')).toBe('NOT-A-CODE 12.50')
    })

    it('labels external references and sources in plain words', () => {
        expect(externalRefLabel({ system: 'faveo_helpdesk', system_label: 'Faveo Helpdesk', external_id: '42' })).toBe('Faveo Helpdesk #42')
        expect(externalRefLabel({ system: 'zendesk_eu', external_id: 7 })).toBe('Zendesk Eu #7')
        expect(sourceLabel(null)).toBe('—')
        // An unknown source (no translation) is still shown in words, never as a raw key.
        expect(sourceLabel('import_job')).toBe('Import Job')

        const original = globalThis.__
        globalThis.__ = (key) => ({ 'organizations.source_api': 'Created through the API' })[key] ?? key
        try {
            expect(sourceLabel('api')).toBe('Created through the API')
        } finally {
            globalThis.__ = original
        }
    })

    it('shows order, invoice and payment statuses in words with a matching badge', () => {
        expect(statusLabel('pending')).toBe('Pending')
        expect(statusLabel('success')).toBe('Success')
        expect(statusLabel('partially_paid')).toBe('Partially Paid')
        expect(statusLabel(null)).toBe('—')
        expect(statusBadgeClass('success')).toBe('badge bg-success')
        expect(statusBadgeClass('Partially Paid')).toBe('badge bg-info text-dark')
        expect(statusBadgeClass('pending')).toBe('badge bg-warning text-dark')
        expect(statusBadgeClass('something')).toBe('badge bg-secondary')
    })
})
