<template>
    <button type="button" class="group relative block shrink-0 cursor-pointer overflow-hidden rounded-full border-0 bg-transparent p-0" :class="small ? 'size-[72px]' : 'mx-auto size-[110px]'"
            @click="fileInput.click()" :title="__('message.change_profile_picture')" :aria-label="__('message.change_profile_picture')">
        <span class="block size-full overflow-hidden rounded-full border-[3px] border-solid border-rule-soft bg-surface p-[3px]">
            <img v-if="currentPreview" :src="currentPreview" :alt="alt" class="size-full rounded-full object-cover" width="98" height="98">
            <span v-else class="flex size-full items-center justify-center rounded-full bg-portal-chip font-bold text-ink-3" :class="small ? 'text-xl' : 'text-[2rem]'">{{ initials }}</span>
        </span>
        <span class="absolute inset-x-0 bottom-0 flex h-9 items-center justify-center bg-black/40 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100 motion-reduce:transition-none">
            <mat-icon icon="fas fa-camera text-white" />
        </span>
    </button>
    <div v-if="fileError" class="mt-2 text-center text-xs text-[#b91c1c]" role="alert">{{ fileError }}</div>
    <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/jpg" class="hidden" @change="onFileSelected">

    <modal v-if="showModal" :showModal="showModal" :onClose="closeModal" :showCloseBtn="false">
        <template #title>
            <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.crop_profile_picture') }}</h2>
        </template>
        <template #fields>
            <vue-cropper
                ref="cropper"
                :guides="true"
                :view-mode="2"
                drag-mode="crop"
                :auto-crop="true"
                :background="true"
                :rotatable="true"
                :min-container-height="300"
                :src="imageSrc"
                :aspect-ratio="aspectRatio"
                @crop="onCrop"
            />
            <div class="mt-3 flex flex-wrap justify-center gap-1.5">
                <button type="button" class="client-btn-alt client-btn-sm" @click="rotateImage">
                    <mat-icon icon="fas fa-sync-alt" />{{ __('message.rotate') }}
                </button>
                <button v-for="r in ratios" :key="r.label" type="button" class="client-btn-alt client-btn-sm"
                        :class="{ 'border-portal-header text-portal-header': aspectRatio === r.value }"
                        :aria-pressed="aspectRatio === r.value ? 'true' : 'false'" @click="changeRatio(r.value)">
                    {{ r.label }}
                </button>
            </div>
        </template>
        <template #controls>
            <button type="button" class="client-btn-alt" @click="closeModal">{{ __('message.cancel') }}</button>
            <button type="button" class="client-btn" @click="onSubmit">{{ __('message.apply') }}</button>
        </template>
    </modal>
</template>

<script setup>
import { ref, nextTick } from 'vue'
import { b64toBlob } from '@/helpers/imageUtils'
import VueCropperImport from 'vue-cropperjs'
import 'cropperjs/dist/cropper.css'

// vue-cropperjs ships as a Babel-transpiled CJS module (exports.default = {...}),
// which Vite doesn't always unwrap — import can resolve to the raw
// { default, __esModule } wrapper instead of the component itself.
const VueCropper = VueCropperImport?.default ?? VueCropperImport

const props = defineProps({
    src:      { type: String, default: '' },
    initials: { type: String, default: '?' },
    alt:      { type: String, default: () => __('message.avatar') },
    small:    { type: Boolean, default: false },
})

const emit = defineEmits(['change'])

// lets a page's own "Change photo" button open the file picker
defineExpose({ pick: () => fileInput.value?.click() })

const fileInput      = ref(null)
const cropper        = ref(null)
const showModal      = ref(false)
const imageSrc       = ref('')
const cropImg        = ref('')
const currentPreview = ref(props.src)
const aspectRatio    = ref(1)
const fileError      = ref('')
const ratios = [
    { value: 0, label: __('message.no_ratio') },
    { value: 1, label: __('message.ratio_1_1') },
    { value: 16 / 9, label: __('message.ratio_16_9') },
]

async function onFileSelected(event) {
    const file = event.target.files[0]
    if (!file) return
    fileError.value = ''

    if (!['image/png', 'image/jpg', 'image/jpeg'].includes(file.type)) {
        fileError.value = __('message.only_png_jpeg_allowed')
        return
    }
    if (file.size > 2097152) {
        fileError.value = __('message.image_max_2mb')
        return
    }

    event.target.value = ''

    const reader = new FileReader()
    reader.onload = async (e) => {
        imageSrc.value  = e.target.result
        showModal.value = true
        await nextTick()
        cropper.value?.replace(e.target.result)
    }
    reader.readAsDataURL(file)
}

function onCrop() {
    if (cropper.value) {
        cropImg.value = cropper.value.getCroppedCanvas().toDataURL()
    }
}

function rotateImage() {
    cropper.value?.rotate(90)
}

function changeRatio(value) {
    aspectRatio.value = value
    cropper.value?.setAspectRatio(value)
}

function closeModal() {
    showModal.value = false
}

function onSubmit() {
    if (cropper.value) {
        cropImg.value = cropper.value.getCroppedCanvas()?.toDataURL() ?? ''
    }
    if (!cropImg.value) { closeModal(); return }

    const block       = cropImg.value.split(';')
    const contentType = block[0].split(':')[1]
    const realData    = block[1].split(',')[1]
    const blob        = b64toBlob(realData, contentType)

    currentPreview.value = cropImg.value
    emit('change', { file: blob, previewUrl: cropImg.value })
    closeModal()
}

</script>
