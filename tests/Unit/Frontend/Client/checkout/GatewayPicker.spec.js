import { mount } from '@vue/test-utils'
import GatewayPicker from '@/pages/client/checkout/components/GatewayPicker.vue'

const GATEWAYS = [{ name: 'Stripe', processing_fee: 2 }, { name: 'Razorpay', processing_fee: 0 }]

function mountPicker(props = {}) {
    return mount(GatewayPicker, { props: { gateways: GATEWAYS, modelValue: 'Stripe', ...props } })
}

describe('GatewayPicker.vue', () => {
    it('checks the chosen gateway and reports another choice', async () => {
        const wrapper = mountPicker()
        expect(wrapper.find('#gw_Stripe').element.checked).toBe(true)

        await wrapper.find('#gw_Razorpay').setValue()

        expect(wrapper.emitted('update:modelValue')).toEqual([['Razorpay']])
    })

    it('shows the fee of the chosen gateway only, and none when it is free', async () => {
        const wrapper = mountPicker({ feeClass: 'text-muted small' })
        expect(wrapper.findAll('p')).toHaveLength(1)
        expect(wrapper.find('p').classes()).toContain('text-muted')

        await wrapper.setProps({ modelValue: 'Razorpay' })
        expect(wrapper.find('p').exists()).toBe(false)
    })

    it('shows the name of a gateway whose logo is missing', async () => {
        const wrapper = mountPicker({ nameClass: 'fw-semibold' })

        await wrapper.find('img[alt="Razorpay"]').trigger('error')

        expect(wrapper.find('img[alt="Razorpay"]').exists()).toBe(false)
        expect(wrapper.find('label[for="gw_Razorpay"] span.fw-semibold').text()).toBe('Razorpay')
        expect(wrapper.find('img[alt="Stripe"]').exists()).toBe(true)
    })
})
