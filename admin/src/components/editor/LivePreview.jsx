import { useEffect, useMemo, useRef, useState } from 'react';
import { previewFacet } from '../../api.js';
import { facetStatus } from '../../lib/facets.js';
import { fmt } from '../../lib/format.js';
import useTries from '../../lib/useTries.js';
import Notice from '../ui/Notice.jsx';
import PreviewFacet, { toIso } from './PreviewFacet.jsx';
import StaticPreview from './StaticPreviews.jsx';

// Displays we can run against live data in the admin. The rest (signature
// Pro displays and view-only types) keep an illustrative static preview.
export const LIVE_DISPLAYS = new Set([
    'checkbox', 'radio', 'dropdown', 'hierarchy', 'swatch', 'range', 'date_range', 'search', 'toggle',
]);

// Under an illustration of a type that this site can't show.
const NOT_SHOWN = {
    pro: "Shoppers don't see this facet without the Pro add-on.",
    unavailable: "Shoppers don't see this facet. Its type isn't available on your site.",
};

const DEBOUNCE_MS = 150;
const EMPTY = { values: [], min: null, max: null, q: '' };

/**
 * Real facet + real results for the facet as it is right now, saved or not.
 * Each change to the config or the preview selection re-queries after a
 * 150 ms pause; stale responses are dropped. `off`: the name of its post type
 * when that is switched off, because shoppers get no values then.
 */
export default function LivePreview({
    facet, postType, sourceName, waiting = false, off = '', saved = null, available = null,
}) {
    const live = LIVE_DISPLAYS.has(facet.display);
    const ready = live && !!facet.source && !!postType && !off;

    // What the shopper has picked in the preview, scoped to the config it was
    // picked against so changing source or type starts clean without an effect.
    const scope = `${postType}|${facet.kind}|${facet.source}|${facet.display}`;
    const [picked, setPicked] = useState({ scope, sel: EMPTY });
    const selection = picked.scope === scope ? picked.sel : EMPTY;
    const setSelection = (patch) => setPicked({ scope, sel: { ...selection, ...patch } });

    const [state, setState] = useState({ data: null, scope: '', sel: EMPTY, error: null, loading: false });
    const [tries, again] = useTries(state.error, saved);
    const seq = useRef(0);
    const heading = useRef(null);

    // The button goes away when the next answer is good, so the heading takes the focus.
    const tryAgain = () => {
        heading.current.focus();
        again();
    };

    const request = useMemo(() => ({
        facet: {
            name: facet.name || 'preview',
            label: facet.label,
            kind: facet.kind,
            source: facet.source,
            display: facet.display,
            settings: facet.settings || {},
            post_type: postType,
        },
        selection: { ...selection, match: facet.settings?.match || 'any' },
    }), [facet.name, facet.label, facet.kind, facet.source, facet.display, facet.settings, postType, selection]);

    const key = JSON.stringify(request);
    useEffect(() => {
        if (!ready) return undefined;
        const id = ++seq.current;
        const controller = new AbortController();
        setState((s) => ({ ...s, loading: true }));
        const timer = setTimeout(() => {
            previewFacet(request.facet, request.selection, { signal: controller.signal })
                .then((data) => {
                    if (id === seq.current) setState({ data, scope, sel: request.selection, error: null, loading: false });
                })
                .catch((e) => {
                    if (e?.name === 'AbortError' || id !== seq.current) return;
                    // The last good results stay, unless they are about another source or type.
                    setState((s) => ({ ...s, data: s.scope === scope ? s.data : null, error: e.message, loading: false }));
                });
        }, DEBOUNCE_MS);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
        // `key` captures every input of the request.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, ready, tries]);

    if (!live) {
        return (
            <div className="hof-lp">
                <div className="hof-lp-head"><h2>Preview</h2></div>
                <StaticPreview facet={facet} />
                <p className="hof-preview-note">
                    {NOT_SHOWN[facetStatus(facet, null, null, available)]
                        || 'This type has no live preview. On your site it runs against your content.'}
                </p>
            </div>
        );
    }

    if (!ready) {
        return (
            <div className="hof-lp">
                <div className="hof-lp-head"><h2>Preview</h2></div>
                <div className="hof-empty-state">
                    {off && `${off} is off, so shoppers see no values here.`}
                    {waiting && 'Loading…'}
                    {!off && !waiting && (postType ? 'Pick a source and the preview runs against your content.' : 'Pick what this facet applies to.')}
                </div>
            </div>
        );
    }

    const { data, error, loading, sel: answered } = state;
    const noun = data?.post_type?.label || 'items';
    // The last answer stays up while the next one loads, but only an answer about
    // this source and type can tell that there are no values.
    const noValues = data && state.scope === scope && (facet.display === 'range' || facet.display === 'date_range'
        ? data.bounds.min === null
        : data.values.length === 0 && facet.display !== 'search' && facet.display !== 'toggle');

    // Summarise the selection the data answers, not the one being typed, so the
    // count and the words never disagree while a request is in flight.
    const summary = selectionSummary(facet, answered, data);

    const [tone, word] = (loading && ['hof-pill-busy', 'Updating']) || (error && ['', 'Not updated']) || ['hof-pill-good', 'Live'];

    return (
        <div className="hof-lp">
            <div className="hof-lp-head">
                <h2 ref={heading} tabIndex={-1}>Preview</h2>
                <span className="hof-lp-stats">
                    {data && `${fmt(data.total)} ${noun} · ${sourceName || facet.source} · ${data.ms.toFixed(1)} ms`}
                    {!data && (loading || !error) && 'Loading…'}
                </span>
                <span className={`hof-pill ${tone}`}><i aria-hidden="true" />{word}</span>
            </div>

            {error && (
                <Notice
                    type="error"
                    action={<button type="button" className="hof-btn hof-btn-sm" onClick={tryAgain}>Try again</button>}
                >
                    Could not update the preview: {error}
                </Notice>
            )}

            {data && (
                <div className="hof-lp-store">
                    {noValues ? (
                        <div className="hof-pv-facet">
                            <h3 className="hof-pv-title">{facet.label || facet.name || 'Untitled facet'}</h3>
                            <div className="hof-empty-state">
                                No values yet. Tag some {noun} with a {sourceName || facet.source} and they appear here.
                            </div>
                        </div>
                    ) : (
                        <PreviewFacet
                            facet={facet}
                            values={data.values}
                            bounds={data.bounds}
                            selection={selection}
                            onChange={setSelection}
                        />
                    )}
                    <div className="hof-lp-results" aria-live="polite">
                        <div className="hof-lp-count">
                            {fmt(data.count)} of {fmt(data.total)} {noun}{summary}
                        </div>
                        {data.sampled && (
                            <p className="hof-lp-sampled">Preview reads the newest {fmt(5000)} items.</p>
                        )}
                        {data.items.length === 0 ? (
                            <div className="hof-empty-state">Nothing matches. Try a different pick.</div>
                        ) : (
                            <div className="hof-lp-grid">
                                {data.items.map((item) => (
                                    <div key={item.id} className="hof-lp-card">
                                        <div
                                            className="hof-lp-thumb"
                                            style={item.image ? { backgroundImage: `url("${item.image}")` } : undefined}
                                        />
                                        <div className="hof-lp-card-text">
                                            <b>{item.title || `#${item.id}`}</b>
                                            {item.meta && <span>{item.meta}</span>}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

function selectionSummary(facet, sel, data) {
    if (!data) return '';
    if (facet.display === 'search' && sel.q) return ` matching "${sel.q}"`;
    if (sel.min != null || sel.max != null) {
        const show = facet.display === 'date_range' ? toIso : fmt;
        if (sel.max == null) return ` · from ${show(sel.min)}`;
        return sel.min == null ? ` · up to ${show(sel.max)}` : ` · from ${show(sel.min)} to ${show(sel.max)}`;
    }
    if (sel.values.length) {
        const names = sel.values.map((v) => data.values.find((x) => x.value === v)?.label || v);
        return ` · ${names.join(facet.settings?.match === 'all' ? ' and ' : ', ')}`;
    }
    return '';
}
