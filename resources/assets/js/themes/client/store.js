// Billing adapter for the store the client theme components read (getters / commit / dispatch),
// backed by billing's Pinia stores. Components import { mapGetters, useStore } from here.
import { reactive } from 'vue'
import { useAlertStore } from '@/core/stores/alert.js'
import { useAuthStore } from '@/core/stores/auth'

let validationIsolated = false
// Field errors for fields that read them from the store (the phone field); pages put them here.
const validationErrors = reactive({})
const setErrors = (errors = {}) => {
	for (const k of Object.keys(validationErrors)) delete validationErrors[k]
	Object.assign(validationErrors, errors)
}

const getters = {
	get getAlertType()          { return useAlertStore().type },
	get getAlertMessage()       { return useAlertStore().message },
	get getAlertComponentName() { return useAlertStore().component_name },
	get getAlertDuration()      { return useAlertStore().duration },
	get getUserData()           { return useAuthStore().user ?? {} },
	get getValidationErrors()   { return validationErrors },
	get isValidationIsolated()  { return validationIsolated },
	get formattedTime()         { return {} },
}

const actions = {
	unsetAlert: () => useAlertStore().unsetAlert(),
	unsetValidationError: () => setErrors(),
	setValidationError: (errors) => setErrors(errors),
}

export const store = {
	getters,
	dispatch: (name, payload) => actions[name]?.(payload),
	commit: (name, payload) => { if (name === 'validationIsolated') validationIsolated = !!payload },
}

export const useStore = () => store

export const mapGetters = (names) =>
	Object.fromEntries(names.map(n => [n, () => store.getters[n]]))
