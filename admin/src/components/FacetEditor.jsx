import { useEffect, useRef, useState } from 'react';
import { fitSlug, validateFacet } from '../validation.js';
import { getSources } from '../api.js';
import { docUrl } from '../lib/help.js';
import { orderPostTypes, postTypeLabel, postTypeOf, switchedOff } from '../lib/facets.js';
import { TYPES, VIEW_TYPES, findSource, fitReason, sourcePatch, typeState } from '../lib/sources.js';
import useTries from '../lib/useTries.js';
import Tip from './ui/Tip.jsx';
import LivePreview from './editor/LivePreview.jsx';
import PlaceIt from './editor/PlaceIt.jsx';
import SourceFields from './editor/SourceFields.jsx';
import { BehaviorFields, COLOR_TARGETS, DisplayFields, MULTI_VALUE, Seg } from './editor/TypeSettings.jsx';

const TIPS = {
    appliesTo:
        'The post type this facet filters. Products is WooCommerce. Custom post types work exactly the same way. ' +
        'Search and Ask span every post type you index.',
    source: 'The data the facet reads. Pick it before the type, because the source decides which types make sense.',
    type: "How the facet looks and behaves on the page. Greyed types don't fit this source; the reason is written on each one.",
};

const slugify = (raw) =>
    fitSlug(String(raw || '').toLowerCase().replace(/[^a-z0-9_-]+/g, '_').replace(/^_+/, '')).replace(/_+$/, '');

const sanitizeSlug = (raw) => String(raw || '').toLowerCase().replace(/[^a-z0-9_-]/g, '');

const isObject = (v) => v && typeof v === 'object' && !Array.isArray(v);

// Last catalog seen per post type. Shown instantly on the next open while a
// fresh one loads, so counts never go stale but the picker never flashes empty.
const catalogCache = new Map();

function useSources(postType, saved) {
    const [state, setState] = useState(() => ({
        sources: catalogCache.get(postType) || null,
        loading: !!postType && !catalogCache.has(postType),
        error: null,
    }));
    const [tries, again] = useTries(state.error, saved);

    useEffect(() => {
        if (!postType) {
            setState({ sources: null, loading: false, error: null });
            return undefined;
        }
        let live = true;
        const cached = catalogCache.get(postType) || null;
        setState({ sources: cached, loading: !cached, error: null });
        getSources(postType)
            .then((res) => {
                const sources = Array.isArray(res.sources) ? res.sources : [];
                catalogCache.set(postType, sources);
                if (live) setState({ sources, loading: false, error: null });
            })
            .catch((e) => {
                if (live) setState({ sources: cached, loading: false, error: e.message });
            });
        return () => { live = false; };
    }, [postType, tries]);

    return { ...state, again };
}

/**
 * One facet's editor. It remembers things about the facet it opened with, such
 * as the source before Pagination, so another facet starts anew.
 *
 * `postTypes`: the indexed ones, null until the index stats have loaded.
 * `saved`: the facets on the site, a new list after every save.
 * `savedSlug`: the slug this facet has there right now, '' while it is new.
 */
export default function FacetEditor(props) {
    return <Editor key={(props.allFacets || []).indexOf(props.facet)} {...props} />;
}

function Editor({
    facet,
    onChange,
    onDelete,
    allFacets = [],
    availableDisplays = null,
    postTypes = [],
    saved = null,
    savedSlug = '',
    stats = null,
    onOpenTokens = null,
}) {
    const settings = isObject(facet.settings) ? facet.settings : {};
    const update = (patch) => onChange({ settings: { ...settings, ...patch } });
    const issues = validateFacet(facet, allFacets);
    // A facet stored with a source that its type doesn't read. No field shows it.
    const typeIssue = VIEW_TYPES.has(facet.display) && issues.kind;

    const postType = postTypeOf(facet, stats);
    const { sources, loading, error, again } = useSources(postType, saved);
    const source = findSource(sources, facet);
    const typeLabel = postTypes?.find((p) => p.slug === postType)?.label || '';
    // The post type of an older facet is only known once the index stats are.
    const unknownType = postTypes === null && !postType;

    const colorTargetFacets = allFacets.filter((f) => COLOR_TARGETS.has(f.display) && f.name !== facet.name);

    // Applies to: an indexed post type, plus the facet's own if it isn't one
    // (a saved facet for a type since switched off must stay visible).
    const ptOptions = orderPostTypes(
        !postTypes || !postType || typeLabel
            ? postTypes
            : [...postTypes, { slug: postType, label: postTypeLabel(postType, stats) || postType }]
    );

    // The index knows an older facet's post type only by its slug, so write the
    // post type down before the slug changes.
    const slugPatch = (name) => (facet.post_type || !postType ? { name } : { name, post_type: postType });

    const setName = (value) => {
        // Pages, blocks and shared links ask for the slug, so it only follows the
        // name of a new facet, until someone edits it by hand.
        const follows = !savedSlug && (!facet.name || facet.name === slugify(facet.label));
        onChange({ label: value, ...(follows && slugPatch(slugify(value))) });
    };

    // What the facet read before a type that reads nothing, so that looking at
    // Pagination costs nothing.
    const earlier = useRef(null);
    // Any or All, as it was with the last type that has that choice. A matrix has
    // its own: it starts with All, and nothing in here can set it to Any.
    const lastMatch = useRef({});
    const opened = useRef(facet);

    const choosePostType = (slug) => {
        if (slug === postType) return;
        // A facet from an older version, or a suggestion, may have none yet.
        if (!postType) {
            onChange({ post_type: slug });
            return;
        }
        // A source belongs to one post type, so changing it starts the source over.
        earlier.current = null;
        lastMatch.current = {};
        onChange({ post_type: slug, kind: 'taxonomy', source: '', display: 'checkbox', settings: {} });
    };

    // The button goes away when it is pressed, so the heading takes the focus.
    const sourceHeading = useRef(null);
    const loadSources = () => {
        sourceHeading.current.focus();
        again();
    };

    const chooseSource = (id) => {
        const src = (sources || []).find((s) => s.id === id);
        if (!src) return;
        lastMatch.current = {};
        onChange(sourcePatch(src, facet, availableDisplays, allFacets.map((f) => f.name)));
    };

    /**
     * A source entered by hand. `resolve` says what the IDs in a relationship
     * field point at, and leaves the facet empty on any other source. So it goes
     * with the old one, unless the new one is known to need it.
     */
    const nameSource = (patch) => {
        const next = { kind: facet.kind, source: facet.source, ...patch };
        const known = findSource(sources, next)?.template || findSource([opened.current], next);
        const { resolve: old, ...rest } = settings;
        const resolve = known?.settings?.resolve;
        onChange({ ...patch, settings: resolve ? { ...rest, resolve } : rest });
    };

    const chooseType = (value) => {
        if (MULTI_VALUE.has(facet.display)) lastMatch.current.choice = settings.match;
        if (facet.display === 'matrix') lastMatch.current.matrix = settings.match;
        const patch = { display: value };
        if (VIEW_TYPES.has(value)) {
            if (facet.source) earlier.current = { kind: facet.kind, source: facet.source, settings };
            Object.assign(patch, { kind: 'view', source: '' });
        } else if (facet.kind === 'view') {
            // The earlier source comes back, unless this type can't read it.
            const known = findSource(sources, earlier.current);
            const back = known && fitReason(value, known) ? null : earlier.current;
            Object.assign(patch, { kind: 'taxonomy', ...back });
        }
        // The filters read Match for every type, so one that doesn't show the
        // choice must not hold one. It comes back with a type that does.
        const { match = lastMatch.current.choice, ...rest } = patch.settings || settings;
        const next = value === 'matrix' ? lastMatch.current.matrix : MULTI_VALUE.has(value) && match;
        onChange({ ...patch, settings: next ? { ...rest, match: next } : rest });
    };

    return (
        <div className="hof-ed">
            <div className="hof-ed-head">
                <input
                    className="hof-ed-name"
                    type="text"
                    value={facet.label || ''}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Facet name"
                    aria-label="Facet name"
                    aria-invalid={issues.label ? 'true' : 'false'}
                    aria-describedby={issues.label ? 'hof-ed-name-error' : undefined}
                />
                <p className="hof-lede">
                    Every change updates the preview. Save writes it to your site; new sources are added to the
                    index the next time you reindex.
                </p>
                {issues.label && <span id="hof-ed-name-error" className="hof-field-error">{issues.label}</span>}
            </div>

            <div className="hof-ed-grid">
                <div className="hof-panel hof-steps">
                    <div className="hof-step">
                        <div className="hof-step-head">
                            <h2>Applies to</h2><Tip text={TIPS.appliesTo} />
                            <a href={docUrl('post-types')} target="_blank" rel="noopener noreferrer">Docs</a>
                        </div>
                        {postTypes === null && <p className="hof-field-help">Loading post types…</p>}
                        {postTypes !== null && ptOptions.length === 0 && (
                            <p className="hof-field-help">
                                No post types are indexed yet. Turn one on under Settings → Post types.
                            </p>
                        )}
                        {ptOptions.length > 0 && (
                            <Seg
                                label="Applies to"
                                value={postType}
                                onChange={choosePostType}
                                options={ptOptions.map((p) => ({ value: p.slug, label: p.label }))}
                            />
                        )}
                    </div>

                    <div className="hof-step">
                        <div className="hof-step-head">
                            <h2 ref={sourceHeading} tabIndex={-1}>Source</h2><Tip text={TIPS.source} />
                            <a href={docUrl('sources')} target="_blank" rel="noopener noreferrer">Docs</a>
                        </div>
                        <SourceFields
                            facet={facet}
                            postType={postType}
                            noun={typeLabel.toLowerCase() || 'items'}
                            sources={sources}
                            source={source}
                            waiting={loading || unknownType}
                            error={error}
                            onRetry={loadSources}
                            issue={issues.source}
                            onChoose={chooseSource}
                            onChange={nameSource}
                        />
                    </div>

                    <div className="hof-step">
                        <div className="hof-step-head">
                            <h2>Type</h2><Tip text={TIPS.type} />
                            <a href={docUrl('facet-types')} target="_blank" rel="noopener noreferrer">Docs</a>
                        </div>
                        <div className="hof-types">
                            {TYPES.map((def) => {
                                const st = typeState(def, { facet, source, available: availableDisplays, current: facet.display });
                                const pressed = facet.display === def.value;
                                return (
                                    <button
                                        key={def.value}
                                        type="button"
                                        className="hof-type"
                                        aria-pressed={pressed}
                                        aria-invalid={pressed && typeIssue ? 'true' : undefined}
                                        aria-describedby={pressed && typeIssue ? 'hof-ed-type-error' : undefined}
                                        disabled={st.disabled}
                                        onClick={() => chooseType(def.value)}
                                    >
                                        <b>{def.label}</b>
                                        <small>{st.subtitle}</small>
                                        {def.pro && <span className="hof-tag">Pro</span>}
                                    </button>
                                );
                            })}
                        </div>
                        {typeIssue && <p id="hof-ed-type-error" className="hof-field-error">{typeIssue}</p>}
                    </div>

                    <div className="hof-step">
                        <div className="hof-step-head"><h2>Behavior</h2></div>
                        <BehaviorFields
                            facet={facet}
                            settings={settings}
                            update={update}
                            issues={issues}
                            colorTargetFacets={colorTargetFacets}
                            available={availableDisplays}
                        />
                        {!hasBehavior(facet.display) && (
                            <p className="hof-field-help">Nothing to tune for this type.</p>
                        )}
                    </div>

                    <div className="hof-step">
                        <div className="hof-step-head"><h2>Display</h2></div>
                        <label className={`hof-field ${issues.name ? 'is-invalid' : ''}`}>
                            <span className="hof-field-label">Slug</span>
                            <input
                                className="hof-input"
                                type="text"
                                value={facet.name}
                                onChange={(e) => onChange(slugPatch(sanitizeSlug(e.target.value)))}
                                placeholder="brand"
                                aria-label="Slug"
                                aria-invalid={issues.name ? 'true' : 'false'}
                                aria-describedby="hof-ed-slug-note hof-ed-slug-warning"
                            />
                            {issues.name
                                ? <span id="hof-ed-slug-note" className="hof-field-error">{issues.name}</span>
                                : (
                                    <span id="hof-ed-slug-note" className="hof-field-help">
                                        The facet&apos;s name in shortcodes, blocks and filter links. Lowercase letters,
                                        numbers, hyphens and underscores.
                                    </span>
                                )}
                            <span id="hof-ed-slug-warning" className="hof-field-help hof-field-warn" role="status">
                                {savedSlug && !issues.name && facet.name !== savedSlug && (
                                    <>
                                        Pages, blocks and links that use the old slug <code>{savedSlug}</code> stop
                                        finding this facet once you save.
                                    </>
                                )}
                            </span>
                        </label>
                        <DisplayFields
                            facet={facet}
                            settings={settings}
                            update={update}
                            source={source}
                            typeLabel={typeLabel}
                            onOpenTokens={onOpenTokens}
                        />
                    </div>

                    <div className="hof-step">
                        <button className="hof-btn hof-btn-danger" onClick={onDelete} type="button">
                            Delete facet
                        </button>
                    </div>
                </div>

                <div className="hof-panel hof-preview-panel">
                    <LivePreview
                        facet={facet}
                        postType={postType}
                        sourceName={source?.title}
                        waiting={unknownType}
                        off={postTypeLabel(switchedOff(facet, stats), stats)}
                        saved={saved}
                        available={availableDisplays}
                    />
                </div>
            </div>

            <PlaceIt slug={facet.name} postType={postType} />
        </div>
    );
}

// Whether a display has anything under Behavior.
function hasBehavior(display) {
    return ['checkbox', 'swatch', 'swiper', 'toggle', 'date_range', 'visual_dna', 'pagination'].includes(display);
}
