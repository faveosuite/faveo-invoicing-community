<template>

	<div class="flex justify-center">

		<half-circle-spinner :size="Number(size)" :color="color"/>
	</div>
</template>

<script setup>
import { HalfCircleSpinner } from 'epic-spinners'

defineProps({
    size: { type: [Number, String], default: 60 },

    color: { type: String, default: '#3c8dbc' },
})
</script>


