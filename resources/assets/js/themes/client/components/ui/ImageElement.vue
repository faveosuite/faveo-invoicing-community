<template>
  <img
    :id="id"
    :src="sourceUrl"
    :class="classes"
    :alt="alternativeText"
    :width="imgWidth"
    :height="imgHeight"
    :style="styleObject"
  />
</template>

<script setup>

defineOptions({ name: 'image-element' })

defineProps({
    /**
     * Unique id of the image
     */
    id: {
        type: String,
        required: true
    },

    /**
     * src atrribute value
     */
    sourceUrl: {
        type: String,
        required: true
    },

    /**
     * Used to style the image
     */
    styleObject: {
        type: Object,
        default: () => ({})
    },

    /**
     * Class names (bootstrap/admineLTE)
     */
    classes: {
        type: Array,
        default: () => []
    },

    /**alt attribute text */
    alternativeText: {
        type: String,
        default: ''
    },

    /**Image width */
    imgWidth: {
        type: [Number, String],
        default: 'auto'
    },

    /** Image height */
    imgHeight: {
        type: [Number, String],
        default: 'auto'
    }
})

</script>

<!-- KEPT as a compat shim: these class names are passed in via the `classes`
     prop by many still-unconverted content pages (profile, teams, departments,
     dashboards, comments). Convert those callers to utilities during Phase 3/4,
     then delete this block. -->
<style scoped>

.profile-user-img {
  border: 3px solid #adb5bd;
  margin: 0 auto;
  padding: 3px;
  width: 100px;
}

.img-rounder{
  border-radius: 50% !important;
}

.img-bordered-sm {
  border: 2px solid #adb5bd;
  padding: 2px;
}
</style>
