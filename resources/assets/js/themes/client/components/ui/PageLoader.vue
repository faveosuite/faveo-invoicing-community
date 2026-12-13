<template>

        <!-- delegates to the app-standard reuse-loader (HalfCircleSpinner) so
             'custom-loader' renders identically to every other spinner; legacy
             caller durations (tuned for the old bouncing-circle spinner) are
             ignored — the shared component's 1000ms default drives the speed.
             left/translate centering stays PHYSICAL (RTL rule: transform
             centering is never converted to logical). -->
        <div class="fixed left-1/2 top-1/2 z-[1070] -translate-x-1/2 -translate-y-1/2">
            <reuse-loader :size="60" :color="color" />
        </div>

</template>

<script>
    import ReuseLoader from "./Spinner.vue";

    export default {
        components:{
            'reuse-loader': ReuseLoader
        },
        props:{
            duration:{type:Number, default: 4000},
            color : { type : String, default : '#3c8dbc'}
        }
    };
</script>
