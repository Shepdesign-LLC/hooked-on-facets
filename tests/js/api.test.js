import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const load = async (restUrl) => {
    vi.resetModules();
    window.hofAdmin = { restUrl, nonce: 'n' };
    return import('../../admin/src/api.js');
};

describe('api request URLs', () => {
    let fetchMock;

    beforeEach(() => {
        fetchMock = vi.fn(async () => ({ ok: true, json: async () => ({}) }));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.hofAdmin;
    });

    it('appends the query string with ? on pretty permalinks', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        await api.getSources('product');
        expect(fetchMock.mock.calls[0][0]).toBe('https://site.test/wp-json/hof/v1/sources?post_type=product');
    });

    it('joins the query string with & on plain permalinks', async () => {
        const api = await load('https://site.test/index.php?rest_route=/hof/v1/');
        await api.getSources('post');
        expect(fetchMock.mock.calls[0][0]).toBe(
            'https://site.test/index.php?rest_route=/hof/v1/sources&post_type=post'
        );
    });

    it('leaves paths without a query string alone on plain permalinks', async () => {
        const api = await load('https://site.test/index.php?rest_route=/hof/v1/');
        await api.getPostTypes();
        expect(fetchMock.mock.calls[0][0]).toBe('https://site.test/index.php?rest_route=/hof/v1/post-types');
    });
});

describe('api answers', () => {
    const answer = (status, body, statusText = '') => vi.stubGlobal('fetch', vi.fn(async () => ({
        ok: status < 400,
        status,
        statusText,
        json: async () => {
            if (body === undefined) throw new SyntaxError('not JSON');
            return body;
        },
    })));
    const failure = (promise) => promise.then(() => { throw new Error('should have failed'); }, (e) => e);

    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.hofAdmin;
    });

    it("says what went wrong in the server's own words, and says which kind of problem it is", async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(409, { code: 'hof_facets_changed', message: 'These facets were changed in another tab.' }, 'Conflict');

        const e = await failure(api.saveFacets([], 'r1'));
        expect(e.message).toBe('These facets were changed in another tab.');
        expect([e.status, e.code]).toEqual([409, 'hof_facets_changed']);
    });

    it('says in plain words that the site did not answer, and leaves a request that was called off alone', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch'); }));
        expect((await failure(api.getIndexerStats())).message)
            .toBe('Could not reach your site. Check your connection and try again.');

        vi.stubGlobal('fetch', vi.fn(async () => { throw new DOMException('The operation was aborted.', 'AbortError'); }));
        expect((await failure(api.previewFacet({}, {}))).name).toBe('AbortError');
    });

    it('names the status when the server gives no reason', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(502, undefined, 'Bad Gateway');
        expect((await failure(api.getIndexerStats())).message).toBe('The server answered 502 Bad Gateway.');

        answer(500, undefined);
        expect((await failure(api.getIndexerStats())).message).toBe('The server answered 500.');
    });

    it('sends the revision with the facets, so the server can tell who saved last', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(200, { facets: [], revision: 'r2' });
        await api.saveFacets([{ name: 'brand' }], 'r1');

        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ facets: [{ name: 'brand' }], revision: 'r1' });
    });

    it('says that the site crashed in a sentence, not in the HTML of the error page', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(500, { code: 'internal_server_error', message: '<p>There has been a critical error on this website.</p><p><a href="https://wordpress.org/documentation/article/faq-troubleshooting/">Learn more about troubleshooting WordPress.</a></p>' });

        await expect(api.listFacets()).rejects.toThrow(/^Your site stopped with a critical error\. Its PHP error log says why\.$/);
    });

    it('lets the license screen read a refusal instead of catching it', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(422, { ok: false, message: 'That key is not valid.' });

        expect(await api.activateLicense('x')).toEqual({ ok: false, message: 'That key is not valid.', httpStatus: 422 });
    });

    it('offers request() to the screens that have a route of their own', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        answer(200, { settings: {} });

        expect(await api.request('seo-settings')).toEqual({ settings: {} });
        expect(fetch.mock.calls[0][1].headers['X-WP-Nonce']).toBe('n');
    });
});

describe('an expired session', () => {
    const EXPIRED = 'Your WordPress session has expired. Log in again in another tab, then try again.';
    let session; // the nonce WordPress takes right now, '' when nobody is logged in

    // WordPress as far as it matters here: it turns down every other nonce
    // before a route runs, and hands out the right one to who is logged in.
    const wordpress = vi.fn(async (url, { headers = {} } = {}) => {
        const answer = (status, body) => ({
            ok: status < 400, status, statusText: '', json: async () => JSON.parse(body), text: async () => body,
        });
        if (String(url).startsWith('/wp-admin/admin-ajax.php')) return session ? answer(200, session) : answer(400, '0');
        if (headers['X-WP-Nonce'] === session) return answer(200, '{"saved":true}');
        return answer(403, '{"code":"rest_cookie_invalid_nonce","message":"Cookie check failed","data":{"status":403}}');
    });
    const calls = () => wordpress.mock.calls.map(([url, options]) => [String(url).replace(/^.*\/hof\/v1\//, ''), options.headers?.['X-WP-Nonce']]);

    beforeEach(() => {
        wordpress.mockClear();
        vi.stubGlobal('fetch', wordpress);
        window.ajaxurl = '/wp-admin/admin-ajax.php';
    });
    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.hofAdmin;
        delete window.ajaxurl;
    });

    it('fetches a fresh nonce, repeats the request once, and keeps the nonce', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        session = 'c0ffee1234';

        expect(await api.saveFacets([{ name: 'brand' }], 'r1')).toEqual({ saved: true });
        expect(calls()).toEqual([['facets', 'n'], ['/wp-admin/admin-ajax.php?action=rest-nonce', undefined], ['facets', 'c0ffee1234']]);
        const [first, , again] = wordpress.mock.calls;
        expect([again[1].method, again[1].body]).toEqual([first[1].method, first[1].body]);

        await api.getTelemetry();
        expect(calls().slice(3)).toEqual([['telemetry', 'c0ffee1234']]);
    });

    it('says to log in again when nobody is logged in, and works once somebody is', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        session = '';
        await expect(api.saveFacets([], 'r1')).rejects.toMatchObject({ message: EXPIRED, status: 403, code: 'rest_cookie_invalid_nonce' });
        expect(calls().map(([path]) => path)).toEqual(['facets', '/wp-admin/admin-ajax.php?action=rest-nonce']);

        session = 'c0ffee1234';
        expect(await api.saveFacets([], 'r1')).toEqual({ saved: true });
    });

    it('does not take a login page for a nonce', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        session = '<!DOCTYPE html><title>Log in</title>';

        await expect(api.getTelemetry()).rejects.toThrow(EXPIRED);
        expect(calls()).toHaveLength(2);
    });

    it('gives up after one repeat', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        session = 'c0ffee1234';
        wordpress.mockImplementation(async (url) => ({
            ok: String(url).includes('admin-ajax'),
            status: 403,
            statusText: '',
            json: async () => ({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }),
            text: async () => 'c0ffee1234',
        }));

        await expect(api.getTelemetry()).rejects.toThrow(EXPIRED);
        expect(calls()).toHaveLength(3);
    });

    it('is told to the license screen in the same words', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        wordpress.mockImplementation(async (url) => ({
            ok: false,
            status: String(url).includes('admin-ajax') ? 400 : 403,
            statusText: '',
            json: async () => ({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }),
            text: async () => '0',
        }));

        expect(await api.activateLicense('x')).toMatchObject({ message: EXPIRED, httpStatus: 403 });
    });

    it('is the only refusal that repeats a request', async () => {
        const api = await load('https://site.test/wp-json/hof/v1/');
        wordpress.mockImplementation(async () => ({
            ok: false, status: 403, statusText: '', json: async () => ({ code: 'rest_forbidden', message: 'Sorry, you are not allowed to do that.' }),
        }));

        await expect(api.saveFacets([], 'r1')).rejects.toThrow('Sorry, you are not allowed to do that.');
        expect(calls()).toHaveLength(1);
    });
});
