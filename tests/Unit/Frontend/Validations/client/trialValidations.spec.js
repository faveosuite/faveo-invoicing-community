import { buildTrialSchema } from '@/validations/client/trialValidations'

describe('buildTrialSchema — a cloud trial', () => {
    const schema = buildTrialSchema({ isCloud: true, hasDataCenters: true })

    const valid = {
        domain:             'my-cloud',
        selectedProduct:    { id: 1, name: 'Product A' },
        selectedDataCenter: { id: 2, name: 'US East' },
    }

    it('passes with valid data', async () => {
        await expect(schema.validate(valid)).resolves.toBeTruthy()
    })

    it.each(['', '-invalid', 'invalid-', 'my domain'])('fails when the domain is %p', async (domain) => {
        await expect(schema.validate({ ...valid, domain })).rejects.toThrow()
    })

    it('passes when domain is alphanumeric with internal hyphens', async () => {
        await expect(schema.validate({ ...valid, domain: 'my-cloud-app' })).resolves.toBeTruthy()
    })

    it.each([null, ''])('fails when selectedProduct is %p', async (selectedProduct) => {
        await expect(schema.validate({ ...valid, selectedProduct })).rejects.toThrow()
    })

    it('fails when selectedDataCenter is missing', async () => {
        await expect(schema.validate({ ...valid, selectedDataCenter: { id: null } })).rejects.toThrow()
    })

    it('does not require a data center when there is none to pick', async () => {
        const { selectedDataCenter: _dc, ...rest } = valid // NOSONAR
        await expect(buildTrialSchema({ isCloud: true, hasDataCenters: false }).validate(rest)).resolves.toBeTruthy()
    })
})

describe('buildTrialSchema — a self-hosted trial', () => {
    const schema = buildTrialSchema({ isCloud: false, hasDataCenters: true })

    it('needs only the product', async () => {
        await expect(schema.validate({ selectedProduct: { id: 1 } })).resolves.toBeTruthy()
        await expect(schema.validate({ selectedProduct: null })).rejects.toThrow()
    })
})
