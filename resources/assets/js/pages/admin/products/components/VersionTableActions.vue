<template>
    <div class="d-flex gap-1">
        <router-link
            :to="`/products/${productId}/versions/${versionId}/edit`"
            class="btn btn-light table_btn"
            v-tooltip="__('message.edit')"
        >
            <i class="fas fa-edit"></i>
        </router-link>
        <button
            class="btn btn-light table_btn"
            v-tooltip="__('message.Delete')"
            @click="showModal = true"
        >
            <i class="fas fa-trash"></i>
        </button>

        <VersionDeleteModal
            v-if="showModal"
            :ids="[versionId]"
            :url="baseUrl"
            :onClose="() => showModal = false"
            componentName="products-edit"
            @deleted="emit('deleted')"
        />
    </div>
</template>

<script setup>
import { ref } from 'vue'
import VersionDeleteModal from '@/components/Reusable/VersionDeleteModal.vue'

defineProps({
    productId: { type: [Number, String], required: true },
    versionId: { type: [Number, String], required: true },
    baseUrl:   { type: String, default: '' },
})

const emit = defineEmits(['deleted'])
const showModal = ref(false)
</script>
