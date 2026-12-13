<template>

	<div class="flex justify-center">

		<half-circle-spinner :size="Number(size)" :color="color"/>
	</div>
</template>

<script>
    import { HalfCircleSpinner } from 'epic-spinners';
    export default{

        props:{
            /* note: callers pass :animation-duration, which is NOT this prop —
               this default is what actually drives the spinner's speed */
            duration:{type:Number, default: 1000},

            size : { type : [Number, String], default : 60},

            color : { type : String , default : '#3c8dbc'},
        },

    	components: {
            'half-circle-spinner':HalfCircleSpinner,
        }
    };
</script>


