<template>
    <DeleteModal
        :showModal="true"
        :onClose="onClose"
        :deleteUrl="`${url}/product/upload`"
        :deleteData="{ select: ids }"
        :title="__('message.Delete')"
        :message="__('message.delete_selected_versions_confirm', { count: ids.length })"
        :componentName="componentName"
        @deleted="emit('deleted')"
    >
        <ul v-if="info" class="mt-3 mb-0 ps-3">
            <li v-if="info.sites" class="text-danger">{{ __('message.version_delete_sites', { count: info.sites }) }}</li>
            <li v-if="info.files_deleted">{{ __('message.version_delete_files', { count: info.files_deleted }) }}</li>
            <li v-if="info.shared_with.length">{{ __('message.version_delete_shared', { products: info.shared_with.join(', ') }) }}</li>
        </ul>
    </DeleteModal>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import http from '@/plugins/axios'
import DeleteModal from './DeleteModal.vue'

const props = defineProps({
    ids:           { type: Array, required: true },
    onClose:       { type: Function, required: true },
    componentName: { type: String, required: true },
    url:           { type: String, default: '' },
})
const emit = defineEmits(['deleted'])

const info = ref(null)

onMounted(async () => {
    try {
        info.value = (await http.post(`${props.url}/product/upload-delete-info`, { select: props.ids })).data.data
    } catch { /* the question itself still stands without the details */ }
})
</script>
