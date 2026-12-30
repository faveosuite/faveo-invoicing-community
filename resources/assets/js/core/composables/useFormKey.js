/**
 * An id for this opened form, sent with its save. The server saves one id once (SaveFormOnce), so a
 * second click or a retry can't create a second invoice or payment. Opening the page again gives a new one.
 */
export function useFormKey() {
    // getRandomValues, not randomUUID: that one is missing on plain-http sites
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('')
    return { headers: { 'X-Form-Key': id } }
}
