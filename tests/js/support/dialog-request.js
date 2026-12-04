/**
 * The address a dialog request stands for, as a GET would name it, from one `htmx.ajax` call.
 *
 * A dialog opened on a selection posts the selection as its values to the dialog's `/open`
 * address, as app/context-menus `loadCtxDialog` does, so a test that asks which files a dialog
 * opened on reads the posted values back into the query a GET would have carried. Any other
 * call answers its own address.
 *
 * @param {unknown[]} call  `[method, url, options]`
 * @returns {string}
 */
export function dialogAddress(call) {
    const [method, url, options] = /** @type {[string, string, {values?: Record<string, string | string[]>}]} */ (call);
    const address = String(url);
    if (method !== "POST" || !address.endsWith("/open")) {
        return address;
    }
    const params = new URLSearchParams();
    for (const [name, values] of Object.entries(options?.values ?? {})) {
        (Array.isArray(values) ? values : [values]).forEach((value) => params.append(name, String(value)));
    }
    const query = params.toString();
    return address.slice(0, -"/open".length) + (query === "" ? "" : "?" + query);
}
