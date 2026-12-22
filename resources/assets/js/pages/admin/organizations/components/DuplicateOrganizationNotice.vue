<template>
    <output v-if="matches.length" class="d-block alert alert-warning py-2 px-3 small mb-2" data-test="duplicate-organization">
        <i class="fas fa-exclamation-triangle me-1" aria-hidden="true"></i>
        <span>{{ matches.length === 1 ? __('organizations.name_exists') : __('organizations.names_exist') }}</span>
        <ul class="list-unstyled mb-0 mt-1">
            <li v-for="org in matches" :key="org.id" class="d-flex flex-wrap align-items-center gap-2 mt-1">
                <RouterLink :to="`/organizations/${org.id}`" data-test="duplicate-organization-link">{{ org.name }}</RouterLink>
                <button
                    v-if="useLabel"
                    type="button"
                    class="btn btn-xs btn-outline-secondary"
                    data-test="duplicate-organization-use"
                    @click="$emit('use', org)"
                >{{ __(useLabel, { name: org.name }) }}</button>
            </li>
        </ul>
    </output>
</template>

<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { ORGANIZATION_NAME_MIN } from '../organizationUtils.js'

/**
 * Warns, while staff type a new organisation's name, that an organisation with the same name
 * (ignoring case, punctuation and suffixes such as "Ltd") already exists, so they can use it
 * instead of creating a duplicate. Uses the server's name matching (organizations/lookup?name=).
 */
const props = defineProps({
    name: { type: String, default: '' },
    // The organisation being edited, which is not a duplicate of itself.
    excludeId: { type: [Number, String], default: null },
    // Offers a button per match (e.g. "Add to :name instead"), emitted as "use".
    useLabel: { type: String, default: '' },
    debounce: { type: Number, default: 350 },
})

defineEmits(['use'])

const matches = ref([])
let timer = null
let latest = 0

async function check(name) {
    const request = ++latest
    try {
        const res = await http.get('/organizations/lookup', { params: { name } })
        if (request !== latest) return
        matches.value = (res.data?.data?.matches ?? [])
            .map(m => m.organization)
            .filter(org => org && String(org.id) !== String(props.excludeId ?? ''))
    } catch {
        // A failed check only means no warning; the form still works.
        if (request === latest) matches.value = []
    }
}

watch(() => props.name, (value) => {
    clearTimeout(timer)
    const name = String(value ?? '').trim()
    if (name.length < ORGANIZATION_NAME_MIN) {
        latest++
        matches.value = []
        return
    }
    timer = setTimeout(() => check(name), props.debounce)
}, { immediate: true })

onBeforeUnmount(() => clearTimeout(timer))
</script>
