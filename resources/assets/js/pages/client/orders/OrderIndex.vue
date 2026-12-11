<template>
    <div>
        <!-- Outside the delete modal, so the result survives the modal closing. -->
        <Alert componentName="client-orders" />
        <AppCard :title="__('message.my_orders')">
            <div v-if="renewalOnly" class="mb-2">
                <RouterLink to="/my-orders">{{ __('message.view_all') }}</RouterLink>
            </div>
            <DataTable :key="apiUrl" :url="apiUrl" :dataColumns="columns" :option="tableOptions">
                <template #number="{ row }">
                    <div class="d-flex flex-column align-items-start">
                        <RouterLink :to="'/my-order/' + row.id" class="fw-semibold">{{ row.number || '—' }}</RouterLink>
                        <span v-if="row.is_terminated" class="badge bg-danger mt-1 w-auto">{{ __('message.terminated') }}</span>
                        <!-- Otherwise Renew just vanishes with no explanation. -->
                        <span v-else-if="row.is_cloud_deleted" class="badge bg-secondary mt-1 w-auto">{{ __('message.instance_deleted') }}</span>
                    </div>
                </template>
                <template #order_date="{ row }">{{ formatDate(row.order_date) }}</template>
                <!-- 0 agents is "unlimited"; null = no license yet, so nothing to show. -->
                <template #agents="{ row }">{{ row.agents == null ? '' : (row.agents || __('message.unlimited')) }}</template>
                <template #license_ends_at="{ row }">
                    <div class="d-flex flex-column align-items-start">
                        <span :class="row.expiry_status ? 'text-danger' : ''">{{ formatDate(row.license_ends_at) }}</span>
                        <span v-if="row.expiry_status" class="badge bg-danger mt-1 w-auto">{{ row.expiry_status }}</span>
                    </div>
                </template>
                <template #action="{ row }">
                    <div class="d-flex align-items-center gap-1 flex-nowrap">
                        <action-button action="view" :to="'/my-order/' + row.id"
                                       :label="__('message.view')" :icon-only="true"
                                       v-tooltip="__('message.view')" />

                        <action-button v-if="row.can_renew"
                                       icon="fas fa-sync-alt" class="table_btn"
                                       v-tooltip="__('message.click_renew')"
                                       :label="__('message.click_renew')" :icon-only="true"
                                       @click="openRenewModal(row)" />

                        <action-button v-if="row.can_download"
                                       icon="fas fa-download" class="table_btn"
                                       v-tooltip="__('message.click_to_download')"
                                       :label="__('message.click_to_download')" :icon-only="true"
                                       @click="openDownloadModal(row)" />

                        <action-button v-if="row.can_delete_cloud"
                                       icon="fas fa-trash" class="table_btn"
                                       v-tooltip="__('message.click_cloud')"
                                       :label="__('message.click_cloud')" :icon-only="true"
                                       @click="openDeleteModal(row)" />
                    </div>
                </template>
            </DataTable>
        </AppCard>

        <DownloadModal :order="downloadRow" @close="downloadRow = null" @renew="openRenewModal" />

        <!-- Renew Modal (shared with the order view page) -->
        <RenewModal v-model:show="showRenewModal" :order="renewRow" />

        <!-- Delete Cloud Confirmation Modal -->
        <AppModal
            :showModal="showDeleteModal"
            :onClose="closeDeleteModal"
            :showCloseBtn="false"
        >
            <template #title>
                <h5 class="modal-title fw-bold">{{ __('message.delete_confirm') }}</h5>
            </template>
            <template #fields>
                <Alert componentName="order-delete" />
                <p class="mb-0">{{ __('message.delete_cloud') }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeDeleteModal" />
                <action-button action="delete" :loading="deleteLoading" @click="confirmDelete" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import RenewModal from './components/RenewModal.vue'
import DownloadModal from './components/DownloadModal.vue'
import Alert from '@/components/Reusable/Alert.vue'
import { useDateTime } from '@/core/composables/useDateTime'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'

const { formatDate }  = useDateTime()

const route   = useRoute()
// Dashboard's "Order Renewals" widget links here with ?renewal=1
const renewalOnly = computed(() => !!route.query.renewal)
const apiUrl      = computed(() => renewalOnly.value ? `/get-my-orders?renewal=1` : `/get-my-orders`)

const columns = ['product_name', 'order_date', 'number', 'agents', 'license_ends_at', 'action']

const tableOptions = reactive({
    headings: {
        product_name:   () => __('message.product_name'),
        order_date:     () => __('message.purchase_date'),
        number:         () => __('message.order_no'),
        agents:         () => __('message.agents'),
        license_ends_at: () => __('message.license_expiry'),
        action:         () => __('message.actions'),
    },
    columnsClasses: {
        product_name:   'dt-product-col',
        order_date:     'dt-date-col',
        number:         'dt-number-col',
        agents:         'dt-agents-col',
        license_ends_at: 'dt-expiry-col',
        action:         'dt-action-col',
    },
    sortable:   ['product_name', 'number', 'order_date', 'license_ends_at'],
    filterable: true,
})


// ─── Download Modal ──────────────────────────────────────────
const downloadRow = ref(null)
function openDownloadModal(row) {
    downloadRow.value = row
}

// ─── Renew Modal ─────────────────────────────────────────────
const showRenewModal = ref(false)
const renewRow       = ref(null)

function openRenewModal(row) {
    renewRow.value       = row
    showRenewModal.value = true
}

// ─── Delete Cloud Modal ──────────────────────────────────────
const showDeleteModal = ref(false)
const deleteRow       = ref(null)
const deleteLoading   = ref(false)

function openDeleteModal(row) {
    deleteRow.value      = row
    showDeleteModal.value = true
}

function closeDeleteModal() {
    showDeleteModal.value = false
}

async function confirmDelete() {
    if (!deleteRow.value?.number) return
    deleteLoading.value = true
    try {
        const res = await http.delete(`/delete/domain/${deleteRow.value.number}/1`)
        successHandler(res, 'client-orders')
        closeDeleteModal()
        globalThis.emitter?.emit('refreshData')
    } catch (e) { errorHandler(e, 'order-delete') }
    finally { deleteLoading.value = false }
}
</script>
