<template>
    <ul v-if="visible.length" class="list-unstyled d-flex flex-wrap gap-1 mb-0 org-chips" data-test="org-chips">
        <li v-for="org in visible" :key="org.id">
            <RouterLink
                :to="`/organizations/${org.id}`"
                class="badge rounded-pill text-bg-light border text-decoration-none fw-normal org-chip"
                :class="{ 'border-warning': markPrimary && org.is_primary }"
                :aria-label="chipLabel(org)"
                :title="chipLabel(org)"
                :data-test="`org-chip-${org.id}`"
            >
                <i class="fas fa-building me-1 text-muted" aria-hidden="true"></i>
                <span class="org-chip-name">{{ org.name }}</span>
                <i v-if="markPrimary && org.is_primary" class="fas fa-star text-warning ms-1" aria-hidden="true" data-test="org-chip-primary"></i>
            </RouterLink>
        </li>
        <li v-if="hidden > 0" class="small text-muted align-self-center" data-test="org-chips-more">{{ __('organizations.more_organizations', { count: hidden }) }}</li>
    </ul>
    <span v-else-if="showEmpty" class="text-muted">—</span>
</template>

<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

/**
 * A client's organisations as links to their pages. The primary one carries a star (and says so to
 * screen readers) only when there is more than one to tell apart.
 */
const props = defineProps({
    organizations: { type: Array, default: () => [] },
    max: { type: Number, default: 0 },
    showEmpty: { type: Boolean, default: false },
})

const visible = computed(() => props.max > 0 ? props.organizations.slice(0, props.max) : props.organizations)
const hidden = computed(() => props.organizations.length - visible.value.length)
const markPrimary = computed(() => props.organizations.length > 1)

function chipLabel(org) {
    const label = __('organizations.view_named', { name: org.name })
    return markPrimary.value && org.is_primary ? `${label} ${__('organizations.primary_marker')}` : label
}
</script>

<style scoped>
/* Chips never spill out of a narrow table cell: long names shorten with an ellipsis. */
.org-chips,
.org-chips > li {
    max-width: 100%;
    min-width: 0;
}
.org-chip {
    max-width: min(16rem, 100%);
    display: inline-flex;
    align-items: center;
    color: var(--bs-body-color);
}
.org-chip:hover,
.org-chip:focus-visible {
    background-color: var(--bs-secondary-bg) !important;
}
.org-chip-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
</style>
