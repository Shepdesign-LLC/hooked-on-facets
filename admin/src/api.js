// Thin fetch wrapper around the HOF REST API.
// Reads window.hofAdmin set by the PHP bootstrap (see MenuRegistrar).

const bootstrap = typeof window !== 'undefined' ? window.hofAdmin || {} : {};

// WordPress no longer takes the nonce this page has: it was open for a day, or
// its user logged out.
export const SESSION_EXPIRED = 'rest_cookie_invalid_nonce';

// fetch() rejects with a TypeError when there was no answer at all, and in words
// like "Failed to fetch". A request that was called off on purpose stays as it is.
const noAnswer = (e) => {
    throw e instanceof TypeError ? new Error('Could not reach your site. Check your connection and try again.') : e;
};

/**
 * Get a fresh nonce, for this request and all that follow. False when there is
 * none to get, because nobody is logged in.
 */
async function renewNonce() {
    const res = await fetch(`${window.ajaxurl}?action=rest-nonce`, { credentials: 'same-origin' }).catch(() => null);
    const nonce = res?.ok ? (await res.text()).trim() : '';
    // Some sites answer a logged-out visitor with a login page.
    if (!/^\w+$/.test(nonce)) return false;
    bootstrap.nonce = nonce;
    return true;
}

// On a 4xx/5xx this throws an Error with the server's own message, and its
// `status` and `code`. `acceptErrorBody`: resolve with the JSON body plus its
// `httpStatus` instead of throwing, for routes whose error body carries a
// message meant for the admin (the license routes).
export async function request(path, { acceptErrorBody = false, ...options } = {}) {
    const base = bootstrap.restUrl || '/wp-json/hof/v1/';
    const rel = String(path).replace(/^\//, '');
    // With plain permalinks the base is `…/index.php?rest_route=/hof/v1/`, which
    // already owns the `?`, so a path's own query string has to join with `&`.
    const url = base.includes('?') ? base + rel.replace('?', '&') : base + rel;

    const send = () => {
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...(options.headers || {}),
        };
        if (bootstrap.nonce) {
            headers['X-WP-Nonce'] = bootstrap.nonce;
        }
        return fetch(url, { credentials: 'same-origin', ...options, headers }).catch(noAnswer);
    };
    const refusal = (res) => (res.ok ? null : res.json().catch(() => null));

    let res = await send();
    let body = await refusal(res);
    // WordPress checks the nonce before the route runs, so nothing happens twice.
    if (body?.code === SESSION_EXPIRED && await renewNonce()) {
        res = await send();
        body = await refusal(res);
    }

    if (!res.ok) {
        if (body?.code === SESSION_EXPIRED) {
            // Said on every screen, also where there is nothing to save.
            body.message = 'Your WordPress session has expired. Log in again in another tab, then try again.';
        } else if (body?.code === 'internal_server_error') {
            // WordPress sends its error page, in HTML.
            body.message = 'Your site stopped with a critical error. Its PHP error log says why.';
        }
        if (acceptErrorBody && body && typeof body === 'object') {
            return { ...body, httpStatus: res.status };
        }
        const status = `${res.status} ${res.statusText}`.trim();
        throw Object.assign(new Error(body?.message || `The server answered ${status}.`), {
            status: res.status,
            code: body?.code,
        });
    }

    return res.json();
}

export const listFacets = () => request('facets');

// `revision` is the one that came with the facets this list started from. If
// somebody saved since then, the server refuses with code `hof_facets_changed`.
export const saveFacets = (facets, revision) =>
    request('facets', {
        method: 'PUT',
        body: JSON.stringify({ facets, revision }),
    });

export const reindex = () => request('reindex', { method: 'POST' });

export const getReindexStatus = () => request('reindex/status');

export const getTelemetry = () => request('telemetry');

export const resetTelemetry = () => request('telemetry', { method: 'DELETE' });

export const applyFilter = (filters, page = 1, perPage = 20) =>
    request('filter', {
        method: 'POST',
        body: JSON.stringify({ filters, page, per_page: perPage }),
    });

export const getIndexerStats = () => request('indexer/stats');

// Net-new facet suggestions from one source integration
// (woocommerce | acf | metabox | pods).
export const getSuggestions = (integration) =>
    request(`integrations/${integration}/suggest`);

// What a facet can read from on one post type: taxonomies, integration
// fields and title search, with real counts.
export const getSources = (postType, options = {}) =>
    request(`sources?post_type=${encodeURIComponent(postType)}`, options);

// Run an unsaved facet against live content. `selection` is what the shopper
// has picked in the preview: { values, match, min, max, q }.
export const previewFacet = (facet, selection = {}, options = {}) =>
    request('facets/preview', {
        method: 'POST',
        body: JSON.stringify({ facet, selection }),
        ...options,
    });

// Every public post type with its item count and whether indexing is on.
export const getPostTypes = () => request('post-types');

// Switch indexing on or off. `indexed` is the full list of slugs to index;
// turning one on queues a background index for that type alone.
export const savePostTypes = (indexed) =>
    request('post-types', {
        method: 'PUT',
        body: JSON.stringify({ indexed }),
    });

// Design tokens: values, site CSS and its scope, stored in the hof_tokens option.
export const saveTokens = ({ tokens, custom_css, scope, facet }) =>
    request('tokens', {
        method: 'PUT',
        body: JSON.stringify({ tokens, custom_css, scope, facet }),
    });

// The Pro add-on's license state. Pro 1.4+ reports `provider: 'creem'` with
// { status, expires, key_hint, activations, activation_limit, urls: { buy } }
// and takes the key here. `refresh` asks Pro to re-check with the license
// server first.
export const getLicense = (refresh = false) => request(refresh ? 'license?refresh=1' : 'license');

// Creem only. Both resolve with { ok, error?, message?, ...state }, also on a
// rejected key, so the screen can show the server's explanation.
export const activateLicense = (licenseKey) =>
    request('license', { method: 'POST', body: JSON.stringify({ license_key: licenseKey }), acceptErrorBody: true });

export const deactivateLicense = () => request('license', { method: 'DELETE', acceptErrorBody: true });
