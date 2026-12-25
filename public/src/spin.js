// Spin-the-wheel runtime.
//
// The dial is cosmetic; selection is real radio inputs. Spin picks a random
// option, rotates the dial so that segment lands under the top pointer, and on
// the rotation's transitionend checks the radio + dispatches `change` — so the
// same main.js delegated handler that radio uses picks up the selection.
// Clicking an option directly is a native radio change; we only sync the
// dial + clear-button visuals for it. With JS off, the radiogroup still works.

const TURNS = 5; // full rotations per spin, for the spin feel

export function initSpinWheel(root = document, { signal } = {}) {
    const opts = signal ? { signal } : undefined;
    document.addEventListener('click', onClick, opts);
    document.addEventListener('change', onChange, opts);
    // A refresh swaps the facet markup, and a new dial stands at zero.
    document.addEventListener('hof:refresh', (e) => {
        if (e.detail?.phase === 'end') restoreWheels(document);
    }, opts);
    restoreWheels(root);
}

// A wheel with a choice, in a page that was opened or refreshed with it: the
// pointer is on that choice already, without a spin.
function restoreWheels(root) {
    root.querySelectorAll('[data-hof-display="spin_the_wheel"]').forEach((facet) => {
        syncClear(facet);
        const idx = radios(facet).findIndex((r) => r.checked);
        if (idx < 0 || facet.hasAttribute('data-hof-wheel-spinning') || pointsAt(facet, idx)) return;
        placeDial(facet, angleAt(facet, idx));
    });
}

function onClick(e) {
    const spin = e.target.closest('[data-hof-wheel-spin]');
    if (spin) {
        const facet = spin.closest('[data-hof-display="spin_the_wheel"]');
        if (facet) spinWheel(facet);
        return;
    }
    const clear = e.target.closest('[data-hof-wheel-clear]');
    if (clear) {
        e.preventDefault();
        const facet = clear.closest('[data-hof-display="spin_the_wheel"]');
        if (facet) clearWheel(facet);
    }
}

function onChange(e) {
    const facet = e.target.closest?.('[data-hof-display="spin_the_wheel"]');
    if (!facet) return;
    if (!e.target.matches('input[type="radio"]')) return;
    // A direct click on an option: sync the visual to match. It also ends a
    // spin, because what the shopper picks counts, not where the dial would stop.
    facet.removeAttribute('data-hof-wheel-spinning');
    syncSelectedState(facet);
    syncClear(facet);
    const idx = radios(facet).indexOf(e.target);
    if (e.target.checked && !pointsAt(facet, idx)) rotateToIndex(facet, idx);
}

let spins = 0;

function spinWheel(facet) {
    if (facet.hasAttribute('data-hof-wheel-spinning')) return;
    const list = radios(facet);
    if (list.length === 0) return;

    // What is chosen stays on the wheel with a 0 when nothing is left of it.
    const left = list.filter((radio) => countOf(radio) !== '0');
    const from = left.length > 0 ? left : list;
    const target = list.indexOf(from[Math.floor(Math.random() * from.length)]);
    const spin = String(++spins);
    facet.setAttribute('data-hof-wheel-spinning', spin);
    rotateToIndex(facet, target);

    const dial = facet.querySelector('[data-hof-wheel-dial]');
    const finalize = () => {
        dial?.removeEventListener('transitionend', finalize);
        if (facet.getAttribute('data-hof-wheel-spinning') !== spin) return; // Over already.
        facet.removeAttribute('data-hof-wheel-spinning');
        const radio = list[target];
        if (radio && !radio.checked) {
            radio.checked = true;
            radio.dispatchEvent(new Event('change', { bubbles: true }));
        }
    };
    dial?.addEventListener('transitionend', finalize);
    // Fallback when no transition fires (reduced-motion / no layout in tests).
    setTimeout(finalize, 4500);
}

function countOf(radio) {
    return radio.closest('.hof-wheel-option')?.querySelector('[data-hof-count]')?.textContent.trim();
}

function clearWheel(facet) {
    // The button is about to go, and the focus would go with it.
    if (facet.contains(document.activeElement)) facet.querySelector('[data-hof-wheel-spin]')?.focus({ preventScroll: true });
    let changed = false;
    radios(facet).forEach((r) => {
        if (r.checked) {
            r.checked = false;
            changed = true;
        }
    });
    syncSelectedState(facet);
    syncClear(facet);
    placeDial(facet, 0);
    if (changed) {
        // One change drives a single refresh; main.js reads no checked radio
        // as an empty selection and clears the facet from the URL.
        radios(facet)[0]?.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

// Rotate the dial so segment `idx` (of n) lands centered under the top
// pointer, always spinning forward by at least TURNS full rotations.
function rotateToIndex(facet, idx) {
    const dial = facet.querySelector('[data-hof-wheel-dial]');
    if (!dial) return;
    const prev = parseFloat(facet.getAttribute('data-hof-wheel-angle') || '0');
    const base = Math.ceil(prev / 360) * 360;
    turnTo(facet, dial, base + TURNS * 360 + angleAt(facet, idx));
}

// Turn the dial there without a spin.
function placeDial(facet, angle) {
    const dial = facet.querySelector('[data-hof-wheel-dial]');
    if (!dial) return;
    dial.style.transition = 'none';
    turnTo(facet, dial, angle);
    void dial.offsetWidth; // Applied right now, so the next spin turns again.
    dial.style.transition = '';
}

// Whether the dial stands at segment `idx`, or is on its way there.
function pointsAt(facet, idx) {
    const dial = facet.querySelector('[data-hof-wheel-dial]');
    const turned = parseFloat(dial?.style.getPropertyValue('--hof-wheel-rotation'));
    return Math.round(turned - angleAt(facet, idx)) % 360 === 0;
}

// Where in one turn segment `idx` is centered under the top pointer.
function angleAt(facet, idx) {
    const seg = 360 / (radios(facet).length || 1);
    return 360 - (idx * seg + seg / 2);
}

function turnTo(facet, dial, angle) {
    facet.setAttribute('data-hof-wheel-angle', String(angle));
    dial.style.setProperty('--hof-wheel-rotation', `${angle}deg`);
}

function syncSelectedState(facet) {
    facet.querySelectorAll('.hof-wheel-option').forEach((label) => {
        const r = label.querySelector('input[type="radio"]');
        if (r?.checked) label.setAttribute('data-hof-selected', '1');
        else label.removeAttribute('data-hof-selected');
    });
}

function syncClear(facet) {
    const clear = facet.querySelector('[data-hof-wheel-clear]');
    if (!clear) return;
    clear.hidden = !radios(facet).some((r) => r.checked);
}

function radios(facet) {
    return Array.from(facet.querySelectorAll('input[type="radio"]'));
}
