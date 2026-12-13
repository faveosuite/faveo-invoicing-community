<template>

	<!-- tabindex + role: the icon is reachable with Tab, and floating-vue's focus trigger opens the hint there (the tooltip directive gives
	     it its aria-label), so a keyboard or screen-reader user gets what a mouse user gets on hover -->
	<span tabindex="0" role="button" class="relative ms-0.5 rounded-sm text-[#337ab7] focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-sky-300" v-tooltip="{ content : message, html : true, placement: placement }">

		<!-- size is consumer-supplied ('12px', 'medium', …) — genuinely dynamic, so it stays a binding -->
		<mat-icon icon="fas fa-question-circle cursor-help" :style="{ fontSize: size }" />
	</span>
</template>

<script>

    export default {

        name:"tool-tip",

        description : "It handles tooltip message on hover",

        props:{

           placement: { type: String, default: "top" },
            /**
             * message that needs to be displayed
             * @type {String}
             */
            message: { type:String, required: true },

            /**
             * Size of the question mark that needs to be displayed as tooltip hint
             * @type {String}
             */
            size: { type:String, default:'medium' },
        },
    };

</script>

