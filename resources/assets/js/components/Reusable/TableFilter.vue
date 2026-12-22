<template>
    <!-- The filter panel above a list: the fields go in the slot, three to a row -->
    <div class="card card-light mb-3">
        <div class="card-body pb-0">
            <div class="row"><slot /></div>
        </div>
        <div class="card-footer d-flex gap-2">
            <action-button action="apply" type="button" @click="$emit('apply')" />
            <action-button action="reset" type="button" @click="$emit('reset')" />
        </div>
    </div>
</template>

<script setup>
defineEmits(['apply', 'reset'])
</script>
