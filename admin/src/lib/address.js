// Where you are in the admin, kept in the URL's hash: "#tokens" is a screen,
// "#facets/brand" one facet. A refresh stays put and the browser's Back button
// works inside the admin.

/** The address of a screen, or of one facet. A facet without a slug yet is "#facets/". */
export const addressOf = (view, slug = null) =>
    (slug === null ? `#${view}` : `#${view}/${encodeURIComponent(slug)}`);

/** The screen an address names, or null when this site has no such screen. */
export function viewAt(address, views) {
    const id = address.slice(1).split('/')[0];
    return views.some((v) => v.id === id) ? id : null;
}

/** Show `address` in the address bar. `push` makes it a step the Back button can undo. */
export function setAddress(address, { push = false } = {}) {
    if (window.location.hash === address) return;
    try {
        window.history[push ? 'pushState' : 'replaceState'](null, '', address);
    } catch {
        // Safari refuses more than 100 changes in 30 seconds. The next one catches up.
    }
}
