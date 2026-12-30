<template>
    <!-- One image: the usual image picker (click to choose, crop in the pop-up) with its name, size and default.
         Side by side in a row, or stacked and centred (stacked) when several images share a line. -->
    <div class="d-flex gap-3" :class="stacked ? 'flex-column align-items-center text-center h-100 border rounded p-3' : ['align-items-center py-3', { 'border-bottom': !last }]" :data-asset="name">
        <ImageUpload :label="label" :name="name" :value="url" :onChange="pick" :componentName="componentName" :allowedTypes="types"
                     :labelStyle="{ display: 'none' }" :labelCss="{ display: 'none !important' }" classname="mb-0 flex-shrink-0" />
        <div class="small">
            <div class="fw-bold">{{ label }}</div>
            <div class="text-muted">{{ size }}</div>
            <!-- Ticked = the built-in default. Unticking brings back the image used before; with none, upload one by clicking the picture. -->
            <Checkbox :name="name + '_use_default'" :value="!custom" :label="__('message.use_default')" :disabled="!custom && !canRestore"
                      :classname="stacked ? 'd-inline-block mt-1 mb-0' : 'mt-1 mb-0'" :onChange="val => val === !custom || emit(val ? 'reset' : 'restore')" />
        </div>
    </div>
</template>

<script setup>
import { __ } from '@/plugins/i18n'
import ImageUpload from '@/components/Reusable/FormField/ImageUpload.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'

defineProps({
    name:          { type: String, required: true },
    label:         { type: String, required: true },
    size:          { type: String, default: '' },      // recommended size, e.g. "240 × 64 px"
    url:           { type: String, default: '' },      // what shows now: picked, saved or the default
    custom:        { type: Boolean, default: false },  // an uploaded image (not the default)
    types:         { type: Array, default: () => ['image/png', 'image/jpeg'] },  // what the server accepts
    componentName: { type: String, required: true },
    last:          { type: Boolean, default: false },  // no line under the last row
    stacked:       { type: Boolean, default: false },  // picker above its text, centred in a box
    canRestore:    { type: Boolean, default: false },  // an own image to go back to when "Use default" is unticked
})
const emit = defineEmits(['pick', 'reset', 'restore'])

// The picker hands back the cropped image: { image: data URL, file: Blob, name }
const pick = ({ image, file, name }) => emit('pick', { url: image, file, name })
</script>
