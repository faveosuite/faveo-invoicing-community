<template>
    <div class="card card-light card-outline" data-test="user-organizations">
        <div class="card-header">
            <h5 class="card-title mb-0">{{ __('organizations.organizations') }}</h5>
        </div>
        <div class="card-body">
            <div v-if="loading" class="row justify-content-center py-2"><loader /></div>
            <template v-else>
                <p v-if="!organizations.length" class="text-muted small mb-2">—</p>
                <ul v-else class="list-unstyled mb-2">
                    <li v-for="org in organizations" :key="org.id" class="d-flex justify-content-between align-items-center mb-1">
                        <span>
                            <i v-if="org.is_primary" class="fas fa-star text-warning me-1" :title="__('organizations.primary')"></i>
                            <RouterLink :to="`/organizations/${org.id}`">{{ org.name }}</RouterLink>
                        </span>
                        <span class="badge bg-light text-dark">{{ roleLabel(org.role) }}</span>
                    </li>
                </ul>
                <div class="d-flex gap-2 align-items-end">
                    <div class="flex-grow-1">
                        <DynamicSelect
                            name="add_to_organization"
                            :label="__('organizations.add_to_organization')"
                            apiEndpoint="/organizations"
                            optionLabel="name"
                            :value="target"
                            :onChange="(val) => target = val"
                        />
                    </div>
                    <div class="mb-3">
                        <action-button action="save" :iconOnly="true" :label="__('organizations.add_to_organization')" :disabled="!target" :loading="saving" @click="add" />
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { roleLabel } from '../organizationUtils.js'

const props = defineProps({
    userId: { type: [Number, String], required: true },
    componentName: { type: String, default: 'user-show' },
})

const loading = ref(true)
const saving = ref(false)
const organizations = ref([])
const target = ref(null)

async function load() {
    try {
        const res = await http.get(`/users/${props.userId}/organizations`)
        organizations.value = res.data?.data ?? []
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        loading.value = false
    }
}

async function add() {
    if (!target.value) return
    saving.value = true
    try {
        const res = await http.post(`/organizations/${target.value.id}/members`, { user_ids: [Number(props.userId)] })
        successHandler(res, props.componentName)
        target.value = null
        await load()
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        saving.value = false
    }
}

onMounted(load)
</script>
