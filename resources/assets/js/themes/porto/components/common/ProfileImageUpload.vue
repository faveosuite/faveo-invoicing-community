<template>
    <button type="button" class="client-avatar-wrapper" @click="fileInput.click()"
            :title="__('message.change_profile_picture')" :aria-label="__('message.change_profile_picture')">
        <div class="client-avatar-circle">
            <img v-if="currentPreview" :src="currentPreview" :alt="alt" class="client-avatar-img" width="98" height="98">
            <span v-else class="client-avatar-initials">{{ initials }}</span>
        </div>
        <div class="client-avatar-overlay">
            <i class="fas fa-camera text-white" aria-hidden="true"></i>
        </div>
    </button>
    <div v-if="fileError" class="text-danger small text-center mt-2" role="alert">{{ fileError }}</div>
    <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/jpg" class="hidden-input" @change="onFileSelected">

    <AppModal :showModal="showModal" :onClose="closeModal" :showCloseBtn="false" classname="modal-lg">
        <template #title>
            <h2 class="modal-title h5 fw-bold">{{ __('message.crop_profile_picture') }}</h2>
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
            <div class="text-center mt-2 d-flex justify-content-center gap-1 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="rotateImage">
                    <i class="fas fa-sync-alt me-1" aria-hidden="true"></i>{{ __('message.rotate') }}
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :class="{ active: aspectRatio === 0 }" :aria-pressed="aspectRatio === 0 ? 'true' : 'false'" @click="changeRatio(0)">
                    {{ __('message.no_ratio') }}
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :class="{ active: aspectRatio === 1 }" :aria-pressed="aspectRatio === 1 ? 'true' : 'false'" @click="changeRatio(1)">
                    {{ __('message.ratio_1_1') }}
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :class="{ active: aspectRatio === 16/9 }" :aria-pressed="aspectRatio === 16/9 ? 'true' : 'false'" @click="changeRatio(16/9)">
                    {{ __('message.ratio_16_9') }}
                </button>
            </div>
        </template>
        <template #controls>
            <action-button action="cancel" @click="closeModal" />
            <action-button action="apply" @click="onSubmit" />
        </template>
    </AppModal>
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
})

const emit = defineEmits(['change'])

const fileInput      = ref(null)
const cropper        = ref(null)
const showModal      = ref(false)
const imageSrc       = ref('')
const cropImg        = ref('')
const currentPreview = ref(props.src)
const aspectRatio    = ref(1)
const fileError      = ref('')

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

<style scoped>
.hidden-input { display: none; }
.client-avatar-wrapper {
    position: relative;
    width: 110px;
    height: 110px;
    margin: 0 auto;
    display: block;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
    border-radius: 50%;
    overflow: hidden;
}

.client-avatar-circle {
    width: 110px;
    height: 110px;
    border-radius: 50%;
    overflow: hidden;
    border: 3px solid var(--c-subtle);
    padding: 3px;
    background: #fff;
}

.client-avatar-img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: 50%;
}

.client-avatar-initials {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    background: var(--c-line);
    border-radius: 50%;
    color: var(--c-muted);
    font-weight: bold;
    font-size: 2rem;
}

.client-avatar-overlay {
    position: absolute;
    bottom: 0;
    left: 0;
    right: 0;
    height: 36px;
    background: rgba(0, 0, 0, .4);
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    transition: opacity .2s ease-in-out;
}

.client-avatar-wrapper:hover .client-avatar-overlay,
.client-avatar-wrapper:focus-visible .client-avatar-overlay {
    opacity: 1;
}
@media (prefers-reduced-motion: reduce) {
    .client-avatar-overlay { transition: none; }
}
</style>
