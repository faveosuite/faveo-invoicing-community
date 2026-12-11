<template>
    <!-- The table's "Loading / No results" row. While loading: placeholder rows, one bar per column. -->
    <template v-if="props.loading">
        <tr v-for="r in 5" :key="r" class="skel-row" aria-hidden="true">
            <td v-for="c in props.colspan" :key="c"><span class="skel" :style="{ width: widths[(r + c) % widths.length] }"></span></td>
        </tr>
        <tr class="visually-hidden"><td :colspan="props.colspan" role="status">{{ props.message }}</td></tr>
    </template>
    <tr v-else :class="props.class">
        <td class="text-center" :class="props.tdClass" :colspan="props.colspan">{{ props.message }}</td>
    </tr>
</template>

<script setup>
// Handed to the table library in client.js; it passes everything in one `props` object.
defineProps({ props: { type: Object, required: true } })
const widths = ['70%', '55%', '85%', '45%', '65%']
</script>
