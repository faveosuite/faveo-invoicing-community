<template>
    <div>
        <AppAlert componentName="auto-renewals-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.auto_renewals') }}</h4>
                <div class="card-tools">
                    <select v-model="state" class="form-control form-control-sm" @change="load(1)">
                        <option value="">{{ __('message.auto_renewal_all_states') }}</option>
                        <option v-for="(label, key) in states" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>
            </div>
            <div class="card-body table-responsive p-0">
                <table class="table table-hover table-sm mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('message.order') }}</th>
                            <th>{{ __('message.customer') }}</th>
                            <th>{{ __('message.auto_renewal_gateway') }}</th>
                            <th>{{ __('message.auto_renewal_state') }}</th>
                            <th>{{ __('message.auto_renewal_next_charge') }}</th>
                            <th>{{ __('message.amount') }}</th>
                            <th>{{ __('message.auto_renewal_method') }}</th>
                            <th>{{ __('message.auto_renewal_last_failure') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!loading && !rows.length"><td colspan="8" class="text-center text-muted">{{ __('message.auto_renewal_none') }}</td></tr>
                        <tr v-for="row in rows" :key="row.order_id + row.gateway + row.state">
                            <td><RouterLink :to="`/orders/${row.order_id}`">{{ row.order_number }}</RouterLink></td>
                            <td>{{ row.customer.name }}<br><small class="text-muted">{{ row.customer.email }}</small></td>
                            <td class="text-capitalize">{{ row.gateway }}</td>
                            <td>{{ row.state_label }}</td>
                            <td>{{ row.next_charge_at }}</td>
                            <td>{{ row.amount }}</td>
                            <td>{{ row.payment_method_label }}</td>
                            <td>{{ row.last_failure }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="lastPage > 1" class="card-footer d-flex justify-content-between">
                <button class="btn btn-sm btn-default" :disabled="page <= 1" @click="load(page - 1)">&laquo;</button>
                <span>{{ page }} / {{ lastPage }}</span>
                <button class="btn btn-sm btn-default" :disabled="page >= lastPage" @click="load(page + 1)">&raquo;</button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'

const states = {
    setting_up: 'Waiting for customer approval',
    active: 'On',
    action_required: 'Customer must approve a payment',
    past_due: 'Payment failed, gateway retrying',
    cancelled: 'Off',
}
const state = ref('')
const rows = ref([])
const page = ref(1)
const lastPage = ref(1)
const loading = ref(false)

async function load(p) {
    loading.value = true
    try {
        const res = await http.get('/auto-renewals', { params: { page: p, state: state.value || undefined } })
        const data = res.data.data
        rows.value = data.data
        page.value = data.current_page
        lastPage.value = data.last_page
    } catch (e) {
        errorHandler(e, 'auto-renewals-index')
    } finally {
        loading.value = false
    }
}

onMounted(() => load(1))
</script>
