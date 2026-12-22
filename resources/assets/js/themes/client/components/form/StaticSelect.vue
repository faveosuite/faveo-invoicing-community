<template>

    <form-field-template :label="label" :name="name" :labelFor="String(id)" :classname="classname" :hint="hint" :required="required" :labelStyle="labelStyle"
        :isInlineForm="isInlineForm" :marginBottom="marginBottom">

	    <ValidationProvider :name="name" :rules="rules" v-model="selectedValue">

		    <template v-slot="{ errorMessage, classes }">

			    <!-- h-[37px] is the house control height, and a native <select> does NOT reach
			         it from padding alone: Chrome enforces its own minimum content height for
			         the control, so `px-3 py-2 text-[13px]` rendered ~2-3px TALLER than the
			         37px min-height on `.vs__dropdown-toggle` beside it — visible the moment a
			         static select shares a grid row with a dynamic-select, which is what the
			         service item's visibility fields showed. Pinned for the same reason
			         `.mx-input` is pinned to 37px in components.css, and like that rule the
			         padding stays. -->
			    <select
				    :class="['app-select h-[37px] w-full cursor-pointer rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors focus:border-sky-400 disabled:cursor-not-allowed disabled:bg-[#f1f5f9]', classes, errorMessage ? 'field-danger' : '']"
				    v-model="selectedValue"
				    v-bind:name="name"
				    v-on:change="onChange(selectedValue, name)"
				    :id="id"
				    :style="inputStyle"
				    :disabled="disabled"
			    >
				    <!--if selectedValue is empty then this else not-->
				    <option value="" v-if="!hideEmptySelect">Select</option>
				    <option v-for="element in elements" v-bind:value="element[bindValueKey]" :key="element[bindValueKey]">
					    {{subString(element[bindNameKey])}}
				    </option>

			    </select>

			    <span v-show="errorMessage" class="error-block is-danger mt-1 block text-xs text-[#b91c1c]">{{errorMessage}}</span>
		    </template>
	    </ValidationProvider>

    </form-field-template>

</template>

<script type="text/javascript">

import { useId } from 'vue';
import { getSubStringValue } from '../../helpers/common';
import FormFieldTemplate from "./FieldTemplate.vue";

export default {
  name: "static-select",

  description:
    "select field with static options and only single select feature",

  props: {

	  rules: { type: String, default: '' },

    /**
     * label that has to be displayed above the field
     * @type {String}
     */
    label: { type: String, required: true },

    /**
     * list of the elements that has to be displayed
     * it must be an array of objects with fields as 'id' and 'name'
     * for eg. [{id:'', name:''},{id:'', name:''}]
     * @type {Array}
     */
    elements: { type: Array, required: true },

    /**
     * the name of the state in parent class, for looking into the vuex store for errors
     * @type {String | Number}
     */
    name: { type: [String, Number], required: true }, //the name of the state in parent class

    /**
     * selected value of the field.
     * list of already selected element ids that has to be displayed
     * @type {Number|Boolean}
     */
    value: { type: [String, Number, Boolean], required: true },

    /**
     * name of the class (for css, not really required)
     * @type {String}
     */
    classname: { type: String, default: "" }, //class name (optional)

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
    onChange: { type: Function, Required: true },

    /**
     * Hint regarding what the field is about (it will be shown as tooltip message)
     * @type {String}
     */
    hint: { type: String, default: "" },

    /**
     * Whether the given field is required or not.
     * If passed yes, an asterik will be displayed after the label
     * @type {Boolean}
     */
    required: { type: Boolean, default: false },

    /**
     *if you want to hide the empty select,
     *if passed true then the empty select would be hidden , orelse default is set to false
     */
    hideEmptySelect: {type: Boolean, default: false},

    /**
     * Id of the text field
     * @type {String|Number}
     */
    id : {type: [String,Number], default: () => `static-select-${useId()}`},

    inputStyle : { type : Object, default : () => ({})},

    /**
     * For showing Field label.
     * If passed display as none, the label will not be displayed
     * @type {Object}
     */
    labelStyle:{type:Object, default: function () { return { }}},

    strlength : {type : [String,Number], default : 100},

    disabled: {type: Boolean, required: false, default: false},

     isInlineForm: { type: Boolean, default: false },

	  bindValueKey : { type: String, default: 'id'},

	  bindNameKey : { type: String, default: 'name'},

	  marginBottom: { type: Boolean, default: true }
  },

  data: () => ({
    /**
     * Value that has been selected
     * @type {String}
     */
    // this.value === "" ? null : this.value
    selectedValue: ""
  }),

  watch: {
    value(newvalue) {
      this.selectedValue = newvalue;
    }
  },

  mounted() {
    //initialising input state with prop data
    this.selectedValue = this.value;
  },

  methods : {

    subString(value){

        return getSubStringValue(value,parseInt(this.strlength))
    },
  },

  components: {
    "form-field-template": FormFieldTemplate
  }
};
</script>

<style type="text/css">
</style>
