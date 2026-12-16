<template>
    <div>
        <AppAlert :componentName="ALERT" />
        <p class="text-muted">{{ __('message.entitlement_categories_intro') }}</p>

        <!-- Type a name and press Enter (or Add) -->
        <label for="new-category" class="form-label fw-bold">{{ __('message.entitlement_category_add') }}</label>
        <div class="input-group mb-1">
            <input id="new-category" ref="addInput" v-model="newName" type="text" maxlength="50" autocomplete="off" class="form-control"
                   :class="{ 'is-invalid': addError }" :placeholder="__('message.entitlement_category_add_hint')"
                   :aria-invalid="!!addError" aria-describedby="new-category-error" @keyup.enter="add" />
            <action-button action="add" :loading="adding" @click="add" />
        </div>
        <div id="new-category-error" class="invalid-feedback d-block mb-2">{{ addError }}</div>

        <p v-if="!categories.length" class="text-muted">{{ __('message.entitlement_categories_empty') }}</p>
        <ul class="todo-list" @dragover.prevent>
            <li v-for="(c, index) in rows" :key="c.id" class="d-flex align-items-center gap-2" :class="{ 'opacity-50': dragIndex === index }"
                :draggable="renaming !== c.id" @dragstart="dragIndex = index" @dragenter.prevent="dragOver(index)" @dragend="dragEnd">
                <span class="handle text-muted" role="button" tabindex="0" style="cursor: move"
                      :title="__('message.entitlement_category_move', { name: c.name })" :aria-label="__('message.entitlement_category_move', { name: c.name })"
                      @keydown.up.prevent="move(index, -1)" @keydown.down.prevent="move(index, 1)">
                    <i class="fas fa-grip-vertical" aria-hidden="true"></i>
                </span>

                <template v-if="renaming === c.id">
                    <input ref="renameInput" v-model="renameValue" type="text" maxlength="50" class="form-control form-control-sm flex-grow-1"
                           :aria-label="__('message.entitlement_category_name')" @keyup.enter="rename(c)" @keyup.esc="renaming = null" />
                    <button type="button" class="btn btn-light table_btn" :title="__('message.save')" :aria-label="__('message.save')" @click="rename(c)">
                        <i class="fas fa-check" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-light table_btn" :title="__('message.cancel')" :aria-label="__('message.cancel')" @click="renaming = null">
                        <i class="fas fa-times" aria-hidden="true"></i>
                    </button>
                </template>
                <template v-else>
                    <span class="flex-grow-1" @dblclick="startRename(c)">{{ c.name }}</span>
                    <small class="text-muted text-nowrap">{{ __('message.entitlement_category_features', { count: c.features }) }}</small>
                    <button type="button" class="btn btn-light table_btn" :title="__('message.edit')" :aria-label="`${__('message.edit')} ${c.name}`" @click="startRename(c)">
                        <i class="fas fa-edit" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-light table_btn" :title="__('message.delete')" :aria-label="`${__('message.delete')} ${c.name}`" @click="removing = c">
                        <i class="fas fa-trash" aria-hidden="true"></i>
                    </button>
                </template>
            </li>
        </ul>

        <DeleteModal
            v-if="removing"
            :showModal="true"
            :onClose="() => (removing = null)"
            :deleteUrl="`/entitlement-categories/${removing.id}`"
            :componentName="ALERT"
            :title="__('message.entitlement_category_delete_title', { name: removing.name })"
            :message="__('message.entitlement_category_delete_body')"
            @deleted="emit('changed')"
        />
    </div>
</template>

<script setup>
import { ref, watch, nextTick, onMounted } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'

const props = defineProps({
    categories: { type: Array, default: () => [] }, // [{ id, name, features }], in order
    focusAdd:   { type: Boolean, default: false },  // opened to add one: the name box gets the focus
})
const emit = defineEmits(['saved', 'changed'])

const ALERT = 'entitlement-categories'
const rows = ref([...props.categories])
watch(() => props.categories, (list) => { rows.value = [...list] })

const addInput = ref(null)
const newName  = ref('')
const addError = ref('')
const adding   = ref(false)
onMounted(() => { if (props.focusAdd) addInput.value?.focus() })

// Each change is saved at once and the server sends the list back
async function send(request, added = null) {
    try {
        const res = await request
        if (res.data?.message) successHandler(res, ALERT) // a reorder needs no message
        emit('saved', res.data?.data?.categories ?? [], added)
        return true
    } catch (err) {
        errorHandler(err, ALERT)
        return false
    }
}

async function add() {
    const name = newName.value.trim()
    addError.value = name ? '' : __('message.entitlement_category_required')
    if (!name || adding.value) return
    if (props.categories.some(c => c.name.toLowerCase() === name.toLowerCase())) {
        addError.value = __('message.entitlement_category_duplicate', { name })
        return
    }
    adding.value = true
    if (await send(http.post('/entitlement-categories', { name }), name)) newName.value = ''
    adding.value = false
}

const renaming    = ref(null)
const renameValue = ref('')
const renameInput = ref(null)

function startRename(c) {
    renaming.value = c.id
    renameValue.value = c.name
    nextTick(() => [renameInput.value].flat()[0]?.focus())
}

async function rename(c) {
    const name = renameValue.value.trim()
    if (!name || name === c.name) {
        renaming.value = null
        return
    }
    if (await send(http.patch(`/entitlement-categories/${c.id}`, { name }))) renaming.value = null
}

const removing  = ref(null)
const dragIndex = ref(null)

function dragOver(index) {
    if (dragIndex.value === null || dragIndex.value === index) return
    const [row] = rows.value.splice(dragIndex.value, 1)
    rows.value.splice(index, 0, row)
    dragIndex.value = index
}

function saveOrder() {
    const ids = rows.value.map(c => c.id)
    if (ids.join() !== props.categories.map(c => c.id).join()) send(http.put('/entitlement-categories/order', { ids }))
}

function dragEnd() {
    dragIndex.value = null
    saveOrder()
}

// Keyboard: arrow keys on a row's handle move it one step
function move(index, by) {
    const to = index + by
    if (to < 0 || to >= rows.value.length) return
    const [row] = rows.value.splice(index, 1)
    rows.value.splice(to, 0, row)
    saveOrder()
    nextTick(() => document.querySelectorAll('.todo-list .handle')[to]?.focus())
}

defineExpose({ rows, newName, add, startRename, renameValue, rename, move, dragOver, dragEnd })
</script>
