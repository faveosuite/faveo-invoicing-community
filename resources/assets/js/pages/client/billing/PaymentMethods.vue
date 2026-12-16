<template>
    <div class="flex flex-col gap-4">
        <PageHeader :title="__('message.billing_payment_methods')" :subtitle="__('message.billing_payment_methods_intro')">
            <button type="button" class="client-btn" :disabled="!gateways.length" @click="showAdd = true">
                <i class="fas fa-plus" aria-hidden="true"></i>{{ __('message.billing_add_method') }}
            </button>
        </PageHeader>
        <alert componentName="payment-methods" />

        <section class="client-panel-card">
            <Skeleton v-if="loading" :lines="3" />
            <p v-else-if="!methods.length" class="m-0 text-[14px] text-ink-3">{{ __('message.billing_no_methods') }}</p>
            <ul v-else class="m-0 list-none divide-y divide-rule-soft p-0">
                <li v-for="m in methods" :key="m.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <i :class="m.type === 'card' ? 'far fa-credit-card' : 'fas fa-building-columns'" class="text-ink-3" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <p class="m-0 text-[14px] font-semibold text-ink-1">
                                {{ m.label }}
                                <span v-if="m.is_default" class="ms-2 inline-flex rounded-full bg-portal-chip px-2 py-0.5 text-[12px] font-semibold text-ink-2">{{ __('message.billing_default') }}</span>
                                <span v-if="m.status !== 'active'" class="ms-2 inline-flex rounded-full bg-red-50 px-2 py-0.5 text-[12px] font-semibold text-red-700">{{ __('message.billing_method_invalid') }}</span>
                            </p>
                            <p class="m-0 text-[13px] text-ink-3">
                                {{ m.gateway }}<template v-if="m.expires"> · {{ __('message.billing_expires', { date: m.expires }) }}</template>
                                <template v-if="m.mandate_max"> · {{ __('message.billing_mandate_max', { amount: m.mandate_max }) }}</template>
                                <template v-if="!m.auto_charge"> · {{ __('message.billing_no_auto_charge') }}</template>
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <button v-if="!m.is_default && m.status === 'active'" type="button" class="client-btn-alt client-btn-sm" :disabled="busy" @click="makeDefault(m)">{{ __('message.billing_make_default') }}</button>
                        <button type="button" class="client-btn-alt client-btn-sm" :disabled="busy" @click="removing = m">{{ __('message.remove') }}</button>
                    </div>
                </li>
            </ul>
        </section>

        <SaveMethodModal v-model:show="showAdd" :gateways="gateways" @saved="load" />

        <modal v-if="removing" :showModal="true" :onClose="() => (removing = null)" :showCloseBtn="false">
            <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.billing_remove_title') }}</h2></template>
            <template #fields><p class="m-0 text-sm text-ink-2">{{ __('message.billing_remove_body', { method: removing.label }) }}</p></template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="removing = null">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="busy" @click="remove">{{ __('message.remove') }}</button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import SaveMethodModal from './SaveMethodModal.vue'

const methods = ref([])
const gateways = ref([])
const loading = ref(true)
const busy = ref(false)
const showAdd = ref(false)
const removing = ref(null)

async function load() {
    try {
        const { data } = await http.get('/client/payment-methods')
        methods.value = data.data.methods
        gateways.value = data.data.gateways
    } catch (e) {
        errorHandler(e, 'payment-methods')
    } finally {
        loading.value = false
    }
}

async function makeDefault(m) {
    busy.value = true
    try {
        successHandler(await http.post(`/client/payment-methods/${m.id}/default`), 'payment-methods')
        await load()
    } catch (e) {
        errorHandler(e, 'payment-methods')
    } finally {
        busy.value = false
    }
}

async function remove() {
    busy.value = true
    try {
        successHandler(await http.delete(`/client/payment-methods/${removing.value.id}`), 'payment-methods')
        removing.value = null
        await load()
    } catch (e) {
        errorHandler(e, 'payment-methods')
    } finally {
        busy.value = false
    }
}

onMounted(load)
defineExpose({ load })
</script>
