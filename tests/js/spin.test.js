import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// initSpinWheel attaches listeners to `document`. resetModules per test keeps
// the module pristine and avoids cross-test listener leaks.
async function loadFreshSpin() {
    vi.resetModules();
    return import('../../public/src/spin.js');
}

function buildWheel({ values = ['acme', 'globex', 'initech'], selected = '', empty = [] } = {}) {
    const options = values.map((value) => {
        const checked = value === selected ? 'checked' : '';
        const sel = value === selected ? ' data-hof-selected="1"' : '';
        return `
            <li class="hof-wheel-option-item">
                <label class="hof-wheel-option"${sel}>
                    <input type="radio" class="hof-wheel-input" name="hof[brand]" value="${value}"
                           data-hof-wheel-value="${value}" ${checked}>
                    <span class="hof-wheel-option-name">${value}</span>
                    <span class="hof-facet-count" data-hof-count="${value}">${empty.includes(value) ? 0 : 12}</span>
                </label>
            </li>`;
    }).join('');

    return `
        <div class="hof-facet hof-facet-wheel"
             data-hof-facet="brand"
             data-hof-display="spin_the_wheel"
             style="--hof-wheel-n: ${values.length};">
            <div class="hof-wheel">
                <span class="hof-wheel-pointer"></span>
                <div class="hof-wheel-dial" data-hof-wheel-dial></div>
                <button type="button" class="hof-wheel-spin" data-hof-wheel-spin>Spin</button>
            </div>
            <ul class="hof-wheel-options" role="radiogroup">${options}</ul>
            <button type="button" class="hof-wheel-clear" data-hof-wheel-clear ${selected ? '' : 'hidden'}>Clear</button>
        </div>`;
}

const facet = () => document.querySelector('[data-hof-facet="brand"]');
const radios = () => Array.from(document.querySelectorAll('input[type="radio"]'));
const dial = () => document.querySelector('[data-hof-wheel-dial]');
const clearBtn = () => document.querySelector('[data-hof-wheel-clear]');

// The dial finalizes the spin on transitionend (or a 4.5s fallback).
function flushTransition() {
    dial().dispatchEvent(new Event('transitionend'));
}

let controller;

beforeEach(() => {
    document.body.innerHTML = '';
    controller = new AbortController();
});

afterEach(() => {
    controller.abort();
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('spin', () => {
    it('lands on a radio, checks it, and dispatches change after the dial settles', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        // Force the random landing onto index 1 (globex).
        vi.spyOn(Math, 'random').mockReturnValue(0.5); // floor(0.5 * 3) = 1
        const onChange = vi.fn();
        document.addEventListener('change', onChange);

        document.querySelector('[data-hof-wheel-spin]').click();
        // Mid-spin: locked, not yet committed.
        expect(facet().hasAttribute('data-hof-wheel-spinning')).toBe(true);
        expect(radios().some((r) => r.checked)).toBe(false);

        flushTransition();

        expect(facet().hasAttribute('data-hof-wheel-spinning')).toBe(false);
        expect(radios()[1].checked).toBe(true);
        expect(onChange).toHaveBeenCalled();
    });

    it('lands on nothing that the other filters leave without products', async () => {
        document.body.innerHTML = buildWheel({ selected: 'initech', empty: ['acme', 'initech'] });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        for (const random of [0, 0.5, 0.99]) {
            radios()[2].checked = true;
            vi.spyOn(Math, 'random').mockReturnValue(random);
            document.querySelector('[data-hof-wheel-spin]').click();
            flushTransition();
            expect(radios().find((r) => r.checked).value, `random ${random}`).toBe('globex');
        }
    });

    it('still turns when no option has a product, or nobody has counted them', async () => {
        document.body.innerHTML = buildWheel({ values: ['acme'], empty: ['acme'] });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        document.querySelector('[data-hof-wheel-spin]').click();
        flushTransition();
        expect(radios()[0].checked).toBe(true);

        document.body.innerHTML = buildWheel();
        document.querySelectorAll('[data-hof-count]').forEach((count) => count.replaceChildren());
        initSpinWheel(document.body, { signal: controller.signal });
        vi.spyOn(Math, 'random').mockReturnValue(0.99);
        document.querySelector('[data-hof-wheel-spin]').click();
        flushTransition();
        expect(radios()[2].checked).toBe(true);
    });

    it('ignores a second spin while one is in flight', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });
        vi.spyOn(Math, 'random').mockReturnValue(0);

        const spin = document.querySelector('[data-hof-wheel-spin]');
        spin.click();
        const angleAfterFirst = facet().getAttribute('data-hof-wheel-angle');
        spin.click(); // should be a no-op — still spinning

        expect(facet().getAttribute('data-hof-wheel-angle')).toBe(angleAfterFirst);
    });

    it('advances the dial angle forward on each spin', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });
        vi.spyOn(Math, 'random').mockReturnValue(0);

        document.querySelector('[data-hof-wheel-spin]').click();
        const first = parseFloat(facet().getAttribute('data-hof-wheel-angle'));
        flushTransition();
        document.querySelector('[data-hof-wheel-spin]').click();
        const second = parseFloat(facet().getAttribute('data-hof-wheel-angle'));

        expect(second).toBeGreaterThan(first);
    });
});

describe('a spin and what the shopper does meanwhile', () => {
    beforeEach(async () => {
        vi.useFakeTimers();
        document.body.innerHTML = buildWheel();
        (await loadFreshSpin()).initSpinWheel(document.body, { signal: controller.signal });
        vi.spyOn(Math, 'random').mockReturnValue(0); // acme
    });
    afterEach(() => vi.useRealTimers());

    const spin = () => document.querySelector('[data-hof-wheel-spin]').click();
    const chosen = () => radios().find((r) => r.checked)?.value;

    it('leaves the choice to the shopper who picks one before the dial stops', () => {
        spin();
        vi.advanceTimersByTime(700);
        radios()[2].click();
        expect(facet().hasAttribute('data-hof-wheel-spinning')).toBe(false); // The button works again.

        flushTransition();
        vi.advanceTimersByTime(10000);
        expect(chosen()).toBe('initech');
    });

    it('is over once: what is cleared right after the result stays cleared', () => {
        spin();
        vi.advanceTimersByTime(4000);
        flushTransition();
        expect(chosen()).toBe('acme');

        clearBtn().click();
        vi.advanceTimersByTime(10000);
        expect(chosen()).toBeUndefined();
    });

    it('does not end the next one early', () => {
        spin();
        vi.advanceTimersByTime(4000);
        flushTransition();
        vi.spyOn(Math, 'random').mockReturnValue(0.5); // globex
        spin();

        vi.advanceTimersByTime(1000);
        expect(facet().hasAttribute('data-hof-wheel-spinning')).toBe(true);
        vi.advanceTimersByTime(10000);
        expect(chosen()).toBe('globex');
    });

    it('turns the dial once', () => {
        spin();
        const turned = dial().style.getPropertyValue('--hof-wheel-rotation');
        flushTransition();

        expect(chosen()).toBe('acme');
        expect(dial().style.getPropertyValue('--hof-wheel-rotation')).toBe(turned);
    });
});

describe('direct selection', () => {
    it('turns the dial to the option, and the new products do not cut that short', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        radios()[1].click();
        const turning = dial().style.getPropertyValue('--hof-wheel-rotation');
        expect(parseFloat(turning) % 360).toBe(180);
        document.dispatchEvent(new CustomEvent('hof:refresh', { detail: { phase: 'end' } }));

        expect(dial().style.getPropertyValue('--hof-wheel-rotation')).toBe(turning);
    });

    it('clicking an option marks it selected and reveals Clear', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        const r = radios()[2];
        r.checked = true;
        r.dispatchEvent(new Event('change', { bubbles: true }));

        expect(r.closest('.hof-wheel-option').getAttribute('data-hof-selected')).toBe('1');
        expect(clearBtn().hidden).toBe(false);
    });
});

describe('clear', () => {
    it('unchecks the selection, fires one change, and hides Clear', async () => {
        document.body.innerHTML = buildWheel({ selected: 'acme' });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        expect(radios()[0].checked).toBe(true);
        const onChange = vi.fn();
        document.addEventListener('change', onChange);

        clearBtn().click();

        expect(radios().some((r) => r.checked)).toBe(false);
        expect(onChange).toHaveBeenCalledTimes(1);
        expect(clearBtn().hidden).toBe(true);
    });

    it('puts the dial back to the start: with nothing chosen it points at nothing', async () => {
        document.body.innerHTML = buildWheel({ selected: 'globex' });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        clearBtn().click();

        expect(dial().style.getPropertyValue('--hof-wheel-rotation')).toBe('0deg');
        expect(dial().style.transition).toBe(''); // The next spin turns again.
    });

    it('leaves the keyboard on the wheel, where the button is gone', async () => {
        document.body.innerHTML = buildWheel({ selected: 'acme' });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        clearBtn().focus();
        clearBtn().click();

        expect(document.activeElement).toBe(document.querySelector('[data-hof-wheel-spin]'));
    });
});

describe('empty facet', () => {
    it('spin is a no-op when there are no options', async () => {
        document.body.innerHTML = `
            <div class="hof-facet hof-facet-wheel" data-hof-facet="brand" data-hof-display="spin_the_wheel">
                <div class="hof-wheel">
                    <div class="hof-wheel-dial" data-hof-wheel-dial></div>
                    <button type="button" data-hof-wheel-spin>Spin</button>
                </div>
            </div>`;
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        document.querySelector('[data-hof-wheel-spin]').click();

        expect(facet().hasAttribute('data-hof-wheel-spinning')).toBe(false);
    });
});

describe('a wheel that has been spun before', () => {
    const angle = () => parseFloat(dial().style.getPropertyValue('--hof-wheel-rotation')) % 360;

    it('points at the choice when the page is opened with it', async () => {
        document.body.innerHTML = buildWheel({ selected: 'globex' });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });

        // The second of three segments is centered at 180 degrees.
        expect(angle()).toBe(180);
        expect(dial().style.transition).toBe(''); // The next spin turns again.
    });

    it('points at it again after a refresh has swapped the markup', async () => {
        document.body.innerHTML = buildWheel();
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });
        expect(dial().style.getPropertyValue('--hof-wheel-rotation')).toBe('');

        document.body.innerHTML = buildWheel({ selected: 'initech' });
        document.dispatchEvent(new CustomEvent('hof:refresh', { detail: { phase: 'end' } }));

        expect(angle()).toBe(60);
        expect(clearBtn().hidden).toBe(false);
    });

    it('is left alone while it is turning', async () => {
        document.body.innerHTML = buildWheel({ selected: 'acme' });
        const { initSpinWheel } = await loadFreshSpin();
        initSpinWheel(document.body, { signal: controller.signal });
        vi.spyOn(Math, 'random').mockReturnValue(0.5);
        document.querySelector('[data-hof-wheel-spin]').click();
        const turning = dial().style.getPropertyValue('--hof-wheel-rotation');

        document.dispatchEvent(new CustomEvent('hof:refresh', { detail: { phase: 'end' } }));

        expect(dial().style.getPropertyValue('--hof-wheel-rotation')).toBe(turning);
    });
});
