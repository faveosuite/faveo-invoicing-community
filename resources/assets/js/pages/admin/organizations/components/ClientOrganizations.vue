<template>
    <!-- The page's label, worded for how many organisations the client has ("Organisation" / "Organisations"). -->
    <slot name="label" :count="organizations.length" :label="organizations.length > 1 ? __('organizations.client_organizations') : __('organizations.client_organization')" />
    <span v-if="loading" class="text-muted small" data-test="client-orgs-loading">…</span>
    <OrganizationChips v-else-if="organizations.length" :organizations="organizations" />
    <span v-else class="text-muted" data-test="client-orgs-none">
        —
        <RouterLink v-if="clientId" :to="`/users/${clientId}`" class="small ms-1">{{ __('organizations.add_to_organization') }}</RouterLink>
    </span>
</template>

<script setup>
import { ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import OrganizationChips from './OrganizationChips.vue'

/**
 * The organisations an order's or invoice's client belongs to (staff pages only). A failure stays
 * quiet: the organisation is extra context, not something the page depends on.
 */
const props = defineProps({
    clientId: { type: [Number, String], default: null },
})

const loading = ref(false)
const organizations = ref([])

async function load(id) {
    organizations.value = []
    if (!id) return
    loading.value = true
    try {
        const res = await http.get(`/users/${id}/organizations`)
        organizations.value = res.data?.data ?? []
    } catch {
        organizations.value = []
    } finally {
        loading.value = false
    }
}

watch(() => props.clientId, load, { immediate: true })
</script>
