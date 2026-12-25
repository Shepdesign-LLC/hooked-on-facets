import { SOURCE_GROUPS, TYPES, VIEW_TYPES, explainer, sourceId, sourceOptionLabel } from '../../lib/sources.js';
import Notice from '../ui/Notice.jsx';

const KINDS = [
    { value: 'taxonomy', label: 'Taxonomy', hint: 'e.g. product_cat, category, product_tag' },
    { value: 'meta',     label: 'Post meta', hint: 'e.g. _price, _stock_status' },
    { value: 'field',    label: 'Post field', hint: 'e.g. post_title, post_author' },
];

/**
 * The Source step: what the site has to offer for this post type, what the
 * chosen one means, and a way to name one the list doesn't have.
 *
 * `source` is the catalog entry of the facet's source, null for one the catalog
 * doesn't know. `waiting` until the catalog can be shown, `error` when it could
 * not be loaded.
 */
export default function SourceFields({
    facet, postType, noun, sources, source, waiting, error, issue, onRetry, onChoose, onChange,
}) {
    if (VIEW_TYPES.has(facet.display)) {
        return (
            <p className="hof-field-help">
                {TYPES.find((t) => t.value === facet.display)?.label} doesn&apos;t read a source. Pick another type
                below to choose one.
            </p>
        );
    }

    const kindDef = KINDS.find((k) => k.value === facet.kind) || KINDS[0];
    const currentId = facet.source ? sourceId(facet.kind, facet.source) : '';
    const described = issue && !waiting ? 'hof-ed-source-error' : undefined;
    const groups = SOURCE_GROUPS
        .map((g) => ({ ...g, items: (sources || []).filter((s) => s.group === g.key) }))
        .filter((g) => g.items.length > 0);

    return (
        <>
            <select
                className="hof-input"
                aria-label="Source"
                aria-invalid={issue ? 'true' : 'false'}
                aria-describedby={described}
                value={waiting ? '' : currentId}
                disabled={!postType || waiting}
                onChange={(e) => onChoose(e.target.value)}
            >
                <option value="" disabled>
                    {waiting ? 'Loading sources…' : !postType ? 'Pick what this facet applies to' : 'Pick a source'}
                </option>
                {facet.source && !source && !waiting && (
                    <option value={currentId}>{kindDef.label}: {facet.source}</option>
                )}
                {groups.map((g) => (
                    <optgroup key={g.key} label={g.label}>
                        {g.items.map((s) => (
                            <option key={s.id} value={s.id}>{sourceOptionLabel(s)}</option>
                        ))}
                    </optgroup>
                ))}
            </select>
            {error && (
                <Notice
                    type="error"
                    action={<button type="button" className="hof-btn hof-btn-sm" onClick={onRetry}>Try again</button>}
                >
                    Could not load the list of sources: {error}
                </Notice>
            )}
            {issue && !waiting && <p id="hof-ed-source-error" className="hof-field-error">{issue}</p>}
            <div className="hof-explain" aria-live="polite">
                {explainer(source, { noun }).map((p, i) =>
                    p.b ? <b key={i}>{p.t}</b> : <span key={i}>{p.t}</span>
                )}
            </div>

            <details className="hof-adv">
                <summary>Enter a source by hand</summary>
                <label className="hof-field">
                    <span className="hof-field-label">Source kind</span>
                    <select
                        className="hof-input"
                        value={facet.kind === 'view' ? 'taxonomy' : facet.kind}
                        onChange={(e) => onChange({ kind: e.target.value })}
                    >
                        {KINDS.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}
                    </select>
                </label>
                <label className="hof-field">
                    <span className="hof-field-label">Source</span>
                    <input
                        className="hof-input"
                        type="text"
                        value={facet.source || ''}
                        onChange={(e) => onChange({ source: e.target.value })}
                        placeholder={kindDef.hint}
                        aria-describedby={described}
                    />
                    <span className="hof-field-help">
                        For a taxonomy, meta key or post field the list above doesn&apos;t offer.
                    </span>
                </label>
            </details>
        </>
    );
}
