// Billing adapter: only the helpers the theme components import, same names and behaviour.
// lang() reads billing's translations (lang/<locale>/message.php) instead of a flat key table.
import { __ } from '@/plugins/i18n'

export const lang = (string) => {
	const key = `message.${string}`
	const value = __(key)
	return value === key ? string : value
}

export const getSubStringValue = (name, count) => {
	if (name) {
		const txt = document.createElement('textarea')
		txt.innerHTML = name
		return txt.value.length > count ? txt.value.substring(0, count) + '...' : txt.value
	}
}

export const decodeHtml = (html) => {
	if (!html) return null
	const txt = document.createElement('textarea')
	txt.innerHTML = html
	return txt.value
}

export const boolean = (value) => {
	if (Array.isArray(value) && value.length === 0) return false
	switch (value) {
		case 0: case '0': case null: case '': case undefined: case false:
			return false
		default:
			return true
	}
}

// Billing labels have no emoji shortcodes.
export const renderLabelWithEmoji = (content) => content

export const carbonToMomentFormatter = (carbonFormat) => {
	if (!carbonFormat) return 'LLL'
	return carbonFormat.replace('m', 'MM')
		.replace('d', 'DD').replace('i', 'mm')
		.replace('s', 'ss').replace('H', 'HH')
		.replace('F', 'MMMM').replace('g', 'hh')
		.replace('j', 'DD').replace('S', '')
}

export const findObjectByKey = (array, key, value) => {
	for (const item of array) {
		if (item[key] == value) return item
	}
	return null
}

