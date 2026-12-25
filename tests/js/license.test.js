import { afterEach, describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react-dom/test-utils';

vi.mock('../../admin/src/api.js', () => ({ getLicense: vi.fn(), activateLicense: vi.fn(), deactivateLicense: vi.fn() }));

import { activateLicense, deactivateLicense, getLicense } from '../../admin/src/api.js';
import LicenseSettings from '../../admin/src/components/LicenseSettings.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let root;
let host;

const mount = async (state) => {
    getLicense.mockResolvedValue(state);
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    await act(async () => { root.render(createElement(LicenseSettings)); });
};

afterEach(async () => {
    await act(async () => root?.unmount());
    host?.remove();
    vi.clearAllMocks();
});

const label = () => host.querySelector('.hof-ai-settings-row-line').textContent;
const alert = () => host.querySelector('[role="alert"]');
const button = (text) => [...host.querySelectorAll('button')].find((b) => b.textContent === text);

describe('License screen (older Pro)', () => {
    it('asks a site on a Freemius-era Pro to update Pro, with no dead buttons or key field', async () => {
        await mount({ provider: 'freemius', configured: true, status: 'active', plan: 'Pro', expires: null, urls: { account: '/x' } });

        expect(label()).toBe('Update Hooked on Facets Pro');
        expect(host.querySelector('input')).toBeNull();
        expect(host.querySelectorAll('a, button')).toHaveLength(0);
    });

    it('treats a state with no provider the same way', async () => {
        await mount({ configured: false, status: 'unconfigured' });

        expect(label()).toBe('Update Hooked on Facets Pro');
    });
});

describe('License screen: loading', () => {
    it('shows why loading failed, and Try again loads the license without losing the focus', async () => {
        getLicense.mockRejectedValueOnce(new Error('403 Cookie check failed'));
        await mount({ provider: 'creem', status: 'active', key_hint: '…1234' });
        expect(alert().textContent).toContain('Could not load the license: 403 Cookie check failed');
        expect(host.textContent).not.toContain('Loading…');

        button('Try again').focus();
        await act(async () => button('Try again').click());

        expect(alert()).toBeNull();
        expect(label()).toBe('Active');
        expect(host.contains(document.activeElement)).toBe(true);
    });

    it('has the same header as the other screens', async () => {
        await mount({ provider: 'creem', status: 'not_activated' });

        expect(host.querySelector('.hof-view-title').textContent).toBe('License');
        expect(host.querySelector('.hof-lede')).toBeTruthy();
    });
});

describe('License screen (Creem)', () => {
    const base = { provider: 'creem', configured: true, plan: null, urls: { buy: 'https://hookedonfacets.com' } };
    const fresh = { ...base, status: 'not_activated', expires: null, key_hint: null, activations: null, activation_limit: null };
    const active = { ...base, status: 'active', expires: '2027-11-25', key_hint: '…1234', activations: 1, activation_limit: 3 };

    const input = () => host.querySelector('#hof-license-key');
    const type = async (value) => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
        await act(async () => {
            setter.call(input(), value);
            input().dispatchEvent(new Event('input', { bubbles: true }));
        });
    };
    const submit = async () => {
        const e = new Event('submit', { bubbles: true, cancelable: true });
        await act(async () => { host.querySelector('form').dispatchEvent(e); });
        expect(e.defaultPrevented, 'or the browser loads the page again').toBe(true);
    };
    const click = async (text) => {
        const btn = [...host.querySelectorAll('button')].find((b) => b.textContent === text);
        await act(async () => { btn.click(); });
    };

    it('never shows the internal shorthand for the plugin', async () => {
        for (const status of ['active', 'expired', 'disabled', 'invalid', 'not_activated', 'unconfigured']) {
            await mount({ ...active, status });
            expect(host.textContent).not.toMatch(/\bHOF\b/);
            await act(async () => root.unmount());
            host.remove();
        }
        await mount(active);
    });

    it('asks a fresh site for its key, with a Buy link', async () => {
        await mount(fresh);

        expect(label()).toBe('Not activated');
        expect(input()).not.toBeNull();
        expect(host.querySelector('button[type="submit"]').getAttribute('aria-disabled')).toBe('true');
        await submit();
        expect(activateLicense).not.toHaveBeenCalled();
        expect(host.querySelector('a[href="https://hookedonfacets.com"]').textContent).toBe('Buy a license');
        expect(host.textContent).not.toContain('Deactivate on this site');
    });

    it('activates the trimmed key and shows the new state', async () => {
        activateLicense.mockResolvedValue({ ok: true, ...active });
        await mount(fresh);

        await type('  ABCD-1234  ');
        await submit();

        expect(activateLicense).toHaveBeenCalledWith('ABCD-1234');
        expect(label()).toBe('Active');
        expect(host.querySelector('.hof-license-meta').textContent).toMatch(/^Key …1234 · 1 of 3 sites · Renews .*2027/);
        expect(host.querySelector('[role="status"]').textContent).toBe('License activated.');
        expect(input()).toBeNull();
    });

    it("shows the server's reason when a key is rejected and keeps the field", async () => {
        activateLicense.mockResolvedValue({ ok: false, error: 'limit_reached', message: 'This key is already active on as many sites as it allows.', ...fresh, httpStatus: 400 });
        await mount(fresh);

        await type('ABCD-1234');
        await submit();

        expect(host.querySelector('[role="alert"]').textContent)
            .toBe('Could not activate the license: This key is already active on as many sites as it allows.');
        expect(label()).toBe('Not activated');
        expect(input().value).toBe('ABCD-1234');
    });

    it('reports a network failure without losing the screen', async () => {
        activateLicense.mockRejectedValue(new Error('Could not reach your site. Check your connection and try again.'));
        await mount(fresh);

        await type('ABCD-1234');
        await submit();

        expect(host.querySelector('[role="alert"]').textContent).toMatch(/Could not reach your site/);
        expect(label()).toBe('Not activated');
    });

    it('never calls a refused request a success: an expired session says so and keeps the key', async () => {
        // WordPress's own error body: no `ok`, and no license state either.
        activateLicense.mockResolvedValue({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed', data: { status: 403 }, httpStatus: 403 });
        await mount(fresh);

        await type('ABCD-1234');
        await submit();

        expect(alert().textContent).toBe('Could not activate the license: Cookie check failed');
        expect(host.querySelector('[role="status"]')).toBeNull();
        expect(label()).toBe('Not activated');
        expect(input().value).toBe('ABCD-1234');
    });

    it('shows the reason when a check fails', async () => {
        await mount(active);
        getLicense.mockRejectedValueOnce(new Error('502 The license server did not answer.'));
        await click('Check again');
        expect(alert().textContent).toBe('Could not check the license: 502 The license server did not answer.');
    });

    it('says that deactivating failed, also when the server gives no reason', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await mount(active);
        deactivateLicense.mockResolvedValueOnce({ ok: false, message: 'The license server did not answer.', ...active });
        await click('Deactivate on this site');
        expect(alert().textContent).toBe('Could not deactivate the license: The license server did not answer.');

        deactivateLicense.mockResolvedValueOnce({ ok: false, ...active });
        await click('Deactivate on this site');
        expect(alert().textContent).toBe("That didn't work. Try again.");
    });

    it('keeps the focus on the button while checking, sends one request and asks nothing', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(true);
        await mount(active);
        let finish;
        getLicense.mockClear();
        getLicense.mockImplementationOnce(() => new Promise((r) => { finish = r; }));
        const check = button('Check again');
        check.focus();
        await click('Check again');
        await click('Checking…');
        await click('Deactivate on this site');
        expect(ask).not.toHaveBeenCalled();
        expect(check.disabled).toBe(false);
        await act(async () => finish(active));

        expect(getLicense).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(check);
    });

    it('keeps the focus on the screen when the pressed button goes away', async () => {
        activateLicense.mockResolvedValue({ ok: true, ...active });
        deactivateLicense.mockResolvedValue({ ok: true, ...fresh });
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await mount(fresh);

        await type('ABCD-1234');
        host.querySelector('button[type="submit"]').focus();
        await submit();
        expect(document.activeElement).toBe(host.querySelector('#license'));

        button('Deactivate on this site').focus();
        await click('Deactivate on this site');
        expect(document.activeElement).toBe(host.querySelector('#license'));
    });

    it('lets an active site deactivate once you agree, freeing the slot', async () => {
        deactivateLicense.mockResolvedValue({ ok: true, ...fresh });
        const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await mount(active);

        expect(input()).toBeNull();
        await click('Deactivate on this site');
        expect(ask.mock.calls[0][0]).toMatch(/^Deactivate the license on this site\? .* gets no updates here until you activate it again\.$/);
        expect(deactivateLicense).not.toHaveBeenCalled();
        expect(label()).toBe('Active');

        ask.mockReturnValue(true);
        await click('Deactivate on this site');

        expect(deactivateLicense).toHaveBeenCalled();
        expect(label()).toBe('Not activated');
        expect(host.querySelector('[role="status"]').textContent)
            .toBe('License deactivated on this site. Its slot is free for another site.');
    });

    it('re-checks with the server on Check again', async () => {
        getLicense.mockResolvedValueOnce({ ...active, status: 'expired', expires: '2026-11-01' });
        await mount({ ...active, status: 'expired', expires: '2026-11-01' });
        getLicense.mockResolvedValueOnce(active);

        await click('Check again');

        expect(getLicense).toHaveBeenLastCalledWith(true);
        expect(label()).toBe('Active');
    });

    it('lets an expired site enter a different key', async () => {
        await mount({ ...active, status: 'expired', expires: '2026-11-01' });

        expect(label()).toBe('Expired');
        expect(host.querySelector('label[for="hof-license-key"]').textContent).toBe('Enter a different license key');
        expect(host.querySelector('.hof-license-meta').textContent).toMatch(/Expired /);
    });

    it('shows no form when the build has no license server', async () => {
        await mount({ ...fresh, configured: false, status: 'unconfigured', urls: {} });

        expect(label()).toBe('Licensing isn\'t set up');
        expect(input()).toBeNull();
    });
});
