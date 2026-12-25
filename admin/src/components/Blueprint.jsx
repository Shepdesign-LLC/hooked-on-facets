import { useState } from 'react';
import { IconArrowUpRight, IconCheck, IconCloudUpload, IconX } from '@tabler/icons-react';
import { displayLabel } from '../lib/facets.js';
import { twin } from '../lib/useFacetList.js';
import FacetsNotice, { notSaved } from './ui/FacetsNotice.jsx';
import Tip from './ui/Tip.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import { Seg } from './editor/TypeSettings.jsx';

const DEPLOY_TIP =
    "Two ways to save. Save to facet writes the facet you're editing. Publish all saves every facet you've changed " +
    'here in one go, so they go live together. Switching facets or screens keeps your changes; until you save or ' +
    'publish, nothing on your site changes.';

const VARIANTS    = ['Card', 'Grid', 'Swipe'];
const CARD_SIZES  = ['Small', 'Medium', 'Large'];
const ANIMATIONS  = ['Spring', 'Linear'];

const DEFAULTS = {
    variant:   'Card',
    cardSize:  'Medium',
    deckDepth: 3,
    animation: 'Spring',
};

// Card dimensions per cardSize. The CSS reads them as variables, so the cards
// behind the top one scale with it.
const CARD_DIM = {
    Small:  { w: 132, h: 168 },
    Medium: { w: 160, h: 190 },
    Large:  { w: 196, h: 230 },
};

// The playground's knobs as stored on a facet, with defaults filled in.
const knobsOf = (facet) => {
    const s = facet?.settings || {};
    return {
        variant:   s.variant   ?? DEFAULTS.variant,
        cardSize:  s.cardSize  ?? DEFAULTS.cardSize,
        deckDepth: typeof s.deckDepth === 'number' ? s.deckDepth : DEFAULTS.deckDepth,
        animation: s.animation ?? DEFAULTS.animation,
    };
};

const sameKnobs = (a, b) => Object.keys(DEFAULTS).every((k) => a[k] === b[k]);

const nameOf = (facet) => facet.label || facet.name;
const asOptions = (values) => values.map((value) => ({ value, label: value }));

/**
 * @param {{ facets: object[], drafts: Record<string, object>,
 *           onDrafts: React.Dispatch<React.SetStateAction<Record<string, object>>>,
 *           onSaveSettings: (patches: Record<string, object>) => Promise<object[]> }} props
 *   facets are the Swipe deck facets on the site: nothing else reads these
 *   settings. drafts holds the unsaved ones per facet name; App keeps them, so
 *   they survive a visit to another screen. onSaveSettings merges each facet's
 *   knobs into its settings in one save, and resolves with the facets on the site.
 */
export default function Blueprint({ facets, drafts, onDrafts, onSaveSettings }) {
    const [chosen, setChosen] = useState(facets[0]);
    const [busy, setBusy] = useState(null); // 'save' | 'publish' | null
    const [note, setNote] = useState(null); // { kind, type, text, reload }: kind is the button it answers

    // Not by its slug: a save that is still running can give it a new one.
    const editing = (chosen && twin(chosen, facets)) || facets[0];

    if (!editing) {
        return (
            <>
                <ViewHeader title="Playground" lede="Tune how your Swipe deck facets look and move before shoppers see them." />
                <p className="hof-dash-empty">
                    Your site has no Swipe deck facet yet. Create one on the Facets screen and save it, then it
                    shows up here.
                </p>
            </>
        );
    }

    const knobs = drafts[editing.name] || knobsOf(editing);
    const changed = facets.filter((f) => drafts[f.name] && !sameKnobs(drafts[f.name], knobsOf(f)));
    const dirty = changed.includes(editing);

    // An error stays until the next save; "Saved" would be wrong next to an edit.
    const dropSuccess = () => setNote((n) => (n?.type === 'error' ? n : null));

    const select = (name) => {
        setChosen(facets.find((f) => f.name === name));
        dropSuccess();
    };

    // A setting put back to its saved value is no longer a draft. While a save
    // runs it still is, because what counts as saved is about to change.
    const setKnob = (key) => (value) => {
        const next = { ...drafts, [editing.name]: { ...knobs, [key]: value } };
        if (busy === null && sameKnobs(next[editing.name], knobsOf(editing))) delete next[editing.name];
        onDrafts(next);
        dropSuccess();
    };

    // Once a save has ended, a draft that says what is stored is no draft: not
    // what was just sent, nor an edit that was undone in the meantime. It goes by
    // what App holds then, since you may have left this screen and come back.
    const dropStored = (site) => onDrafts((now) => Object.fromEntries(Object.entries(now).filter(([name, draft]) => {
        const stored = site.find((f) => f.name === name);
        return !stored || !sameKnobs(draft, knobsOf(stored));
    })));

    const save = async (targets, kind) => {
        if (busy !== null || targets.length === 0) return;
        const sent = Object.fromEntries(targets.map((f) => [f.name, drafts[f.name]]));
        const answer = (said) => setNote({ kind, ...said });
        setBusy(kind);
        setNote(null);
        try {
            const site = await onSaveSettings(sent);
            dropStored(site);
            // A save that ran before this one can have deleted a facet, or given it another type.
            const live = targets.filter((f) => twin(f, site)?.display === 'swiper').length;
            const one = live === 1;
            answer(live === 0 ? {
                type: 'error',
                text: 'Not saved. The facet you tuned is no longer a Swipe deck on your site.',
            } : {
                type: 'success',
                text: `${kind === 'publish' ? `Published ${live} facet${one ? '' : 's'}` : `Saved "${nameOf(targets[0])}"`}. `
                    + `${one ? 'It is' : 'They are'} live on your site.`,
            });
        } catch (e) {
            dropStored(facets);
            answer(notSaved(e));
        } finally {
            setBusy(null);
        }
    };

    return (
        <>
            <ViewHeader
                title="Playground"
                lede={'Tune how your Swipe deck facets look and move. Save one facet, or publish every change at once. '
                    + 'Until then nothing on your site changes.'}
                actions={(
                    <>
                        <button
                            type="button"
                            className="hof-btn"
                            onClick={() => save(changed, 'publish')}
                            aria-disabled={changed.length === 0 || busy !== null}
                            aria-label={busy === 'publish' ? undefined : changed.length > 0
                                ? `Publish all (${changed.length} changed facet${changed.length === 1 ? '' : 's'})`
                                : 'Publish all (nothing to publish)'}
                        >
                            <IconCloudUpload size={14} stroke={1.75} aria-hidden="true" />
                            <span>{busy === 'publish' ? 'Publishing…' : 'Publish all'}</span>
                            {changed.length > 0 && busy !== 'publish' && (
                                <span className="hof-bp-count" aria-hidden="true">{changed.length}</span>
                            )}
                        </button>
                        <Tip text={DEPLOY_TIP} />
                    </>
                )}
            />

            {note?.kind === 'publish' && <FacetsNotice {...note} />}

            <div className="hof-bp">
                <div className="hof-bp-grid">
                    <section className="hof-bp-canvas" aria-label="Preview">
                        <Stage label={nameOf(editing)} knobs={knobs} />
                        <p className="hof-note">Sample cards. On your site each card is one of this facet&apos;s values.</p>
                    </section>

                    <aside className="hof-bp-inspector" aria-label="Settings">
                        <p className="hof-eyebrow">Facet</p>

                        {facets.length > 1 && (
                            <div className="hof-bp-facet-picker">
                                <Seg
                                    label="Facet"
                                    value={editing.name}
                                    onChange={select}
                                    options={facets.map((f) => ({
                                        value: f.name,
                                        label: changed.includes(f) ? `${nameOf(f)} (unsaved)` : nameOf(f),
                                    }))}
                                />
                            </div>
                        )}

                        <h3 className="hof-bp-inspector-title">{nameOf(editing)}</h3>
                        <p className="hof-bp-inspector-subtitle">{displayLabel(editing.display)} facet</p>

                        <Field label="Variant">
                            <Seg label="Variant" options={asOptions(VARIANTS)} value={knobs.variant} onChange={setKnob('variant')} />
                        </Field>

                        <Field label="Card size">
                            <Seg label="Card size" options={asOptions(CARD_SIZES)} value={knobs.cardSize} onChange={setKnob('cardSize')} />
                        </Field>

                        {/* A grid shows every card at once: no deck, nothing to swipe. */}
                        {knobs.variant !== 'Grid' && (
                            <>
                                <Field label="Deck depth">
                                    <div className="hof-bp-slider">
                                        <input
                                            type="range"
                                            min="1"
                                            max="10"
                                            value={knobs.deckDepth}
                                            onChange={(e) => setKnob('deckDepth')(Number(e.target.value))}
                                            className="hof-bp-slider-input"
                                            aria-label="Deck depth"
                                        />
                                        <span className="hof-bp-slider-value">{knobs.deckDepth}</span>
                                    </div>
                                </Field>

                                <Field label="Animation">
                                    <Seg label="Animation" options={asOptions(ANIMATIONS)} value={knobs.animation} onChange={setKnob('animation')} />
                                </Field>
                            </>
                        )}

                        {note?.kind === 'save' && <FacetsNotice {...note} />}

                        <div className="hof-bp-inspector-cta">
                            <button
                                type="button"
                                className="hof-btn hof-btn-primary hof-bp-sync"
                                onClick={() => save(changed.filter((f) => f === editing), 'save')}
                                aria-disabled={!dirty || busy !== null}
                            >
                                <IconArrowUpRight size={14} stroke={1.75} aria-hidden="true" />
                                <span>{busy === 'save' ? 'Saving…' : 'Save to facet'}</span>
                            </button>
                        </div>
                    </aside>
                </div>
            </div>
        </>
    );
}

// A picture of the facet with sample cards. Nothing in it can be pressed, so
// assistive tech gets one label instead of buttons that do nothing.
function Stage({ label, knobs }) {
    const { variant, cardSize, deckDepth, animation } = knobs;
    const dim = CARD_DIM[cardSize] || CARD_DIM.Medium;
    const size = cardSize.toLowerCase();
    const style = {
        '--hof-bp-card-w': `${dim.w}px`,
        '--hof-bp-card-h': `${dim.h}px`,
    };

    if (variant === 'Grid') {
        // A 2×3 mini-grid that scales the same card visual repeated.
        return (
            <div className="hof-bp-stage" style={style} role="img" aria-label={`A grid of ${size} sample cards`}>
                <div className="hof-bp-grid-stage" style={{ maxWidth: `${Math.round(dim.w * 2.25)}px` }}>
                    {[1, 2, 3, 4, 5, 6].map((n) => (
                        <div key={n} className="hof-bp-grid-card">
                            <div className="hof-bp-card-visual"></div>
                            <p className="hof-bp-card-meta">{label}</p>
                            <p className="hof-bp-card-title">Sample {n}</p>
                        </div>
                    ))}
                </div>
            </div>
        );
    }

    // Card and Swipe both render a stacked deck: only the depth count and
    // wobble differ. depth = how many cards behind the front (0..9).
    const backs = Array.from({ length: Math.max(0, Math.min(9, deckDepth - 1)) }, (_, i) => i);

    return (
        <div className="hof-bp-stage" style={style} role="img" aria-label={`A deck of ${size} sample cards, ${deckDepth} deep`}>
            <span className="hof-bp-action hof-bp-action-skip" aria-hidden="true">
                <IconX size={18} stroke={1.75} />
            </span>

            <div className={`hof-bp-deck ${variant === 'Swipe' ? 'is-swipe' : ''}`}>
                {backs.map((i) => (
                    <div
                        key={i}
                        className="hof-bp-deck-card hof-bp-deck-back"
                        style={{
                            transform: `translate(${(i + 1) * 4}px, ${(i + 1) * 4}px)`,
                            opacity:   Math.max(0.25, 1 - (i + 1) * 0.18),
                            zIndex:    backs.length - i,
                        }}
                    />
                ))}
                {/* A new element per animation, so the card shows the movement again. */}
                <div
                    key={animation}
                    className="hof-bp-deck-card hof-bp-deck-top"
                    data-anim={animation}
                    style={{ zIndex: backs.length + 1 }}
                >
                    <span className="hof-bp-badge">Sample</span>
                    <div className="hof-bp-card-visual"></div>
                    <p className="hof-bp-card-meta">{label}</p>
                    <p className="hof-bp-card-title">Sample value</p>
                </div>
            </div>

            <span className="hof-bp-action hof-bp-action-include" aria-hidden="true">
                <IconCheck size={18} stroke={1.75} />
            </span>
        </div>
    );
}

function Field({ label, children }) {
    return (
        <div className="hof-bp-field">
            <p className="hof-bp-field-label">{label}</p>
            {children}
        </div>
    );
}
