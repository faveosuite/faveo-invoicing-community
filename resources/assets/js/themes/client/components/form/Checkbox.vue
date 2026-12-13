<template>
    <div :class="defaultClass">
        <div :class="classname">

          <!-- The input was a bare native checkbox and the text had no size of its own,
               so the label rendered at the page's 16px while every field label beside it
               is 13px. Same recipe the agent panel already uses for a checkbox + its
               label (TicketLabel.vue, SelectAllTickets.vue, UserColumnList.vue):
               accent-coloured 14px box, 13px label, aligned by flex. -->
          <span :title="trans(title)" :class="labelClass"
                class="inline-flex cursor-pointer items-center gap-1.5 text-[13px] font-normal text-[#333]">

            <input :id="id" :name="name" v-model="checked" type="checkbox" :disabled="disabled"
                   class="h-3.5 w-3.5 shrink-0 cursor-pointer accent-[#3da6d7]" />

                {{lang(label)}}
                <tool-tip v-if="hint !=''" :message="hint" size="small"></tool-tip>
            </span>
        </div>
    </div>
</template>

<script>
    import ToolTip from '../ui/Tooltip.vue'
    export default {
        name : "checkbox",

        description : "Checkbox with default css class and other required props to be used throughout the project",

        props : {

            /**
             * value of the field. (either true/false or 0/1)
             * @type {Number|Boolean}
             */
            value: { type:[Boolean,Number], default: false },

            /**
             * the name of the state in parent class
             * @type {String}
             */
            name: { type:[String,Number], required: true },

            /**
             * the label that needs to be displayed
             * @type {String}
             */
            label: { type:String, required: true },

            /**
             * Hint regarding what that checkbox is about (it will be shown as tooltip message)
             * @type {String}
             */
            hint: { type:String, default: '' },

            /**
             * Title on label
             * @type {String}
             */
            title: {
              type: String,
              default: ""
            },

            /**
             * classname of the form field. It can be used to give this component any bootstrap class or a custom class
             * whose css will be defined in parent class
             * @type {String}
             */
            classname : {type: String, default: ''},

            /**
             * The function which will be called as soon as value of the field changes
             * It should have two arguments `value` and `name`
             *     `value` will be the updated value of the field
             *     `name` will be thw name of the state in the parent class
             *
             * An example function :
             *         onChange(value, name){
             *             this[name]= selectedValue
             *         }
             *
             * @type {Function}
             */
            onChange:{type: Function, Required: true},

            disabled:{type: Boolean, default: false},

            /**
             * Id of the field
             * @type {String|Number}
             */
			id : {type: [String,Number], default:'checkbox'},

            defaultClass : { type : String, default : 'form-group' },

            labelClass : { type : String, default : '' }

        },

        data(){
            return {

                /**
                 * value of the checkbox field
                 * @type {Boolean}
                 */
                checked: (this.value == "" || this.value == null || this.value == "0") ? false : true
            }
        },

        watch:{

          value(newVal) {

            this.checked = (newVal == "" || newVal == null || newVal == "0") ? false : true

            return newVal
          },
            checked(newVal){

              //calls onChange method of parent component to update values
              this.onChange(newVal, this.name)
            }
        },

        components:{
            'tool-tip': ToolTip
        }

    };

</script>

<style scoped>
    .absolute {
        position: absolute;
        margin-left: 5px;
    }

    .fw-400 { font-weight: 400 !important; }
</style>
