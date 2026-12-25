// The facet itself, rendered from real values. Interacting with it calls
// onChange with the next selection, which re-queries the preview.

import { fmt } from '../../lib/format.js';

// Depth-first, so children sit under their parent. Within a branch the order
// stays as it is in the shop: most products first. Terms whose parent isn't in
// the list are roots.
export function treeOrder(values) {
    const byId = new Map(values.filter((v) => v.term_id != null).map((v) => [v.term_id, v]));
    const kids = new Map();
    const roots = [];
    values.forEach((v) => {
        if (v.parent_id != null && byId.has(v.parent_id)) {
            if (!kids.has(v.parent_id)) kids.set(v.parent_id, []);
            kids.get(v.parent_id).push(v);
        } else {
            roots.push(v);
        }
    });
    const out = [];
    const walk = (node, depth) => {
        out.push({ ...node, depth });
        (kids.get(node.term_id) || []).forEach((k) => walk(k, depth + 1));
    };
    roots.forEach((r) => walk(r, 0));
    return out;
}

// The picks that stay when `value` is ticked in a hierarchy. A parent matches
// everything below it, so within one branch the latest pick wins, as it does in
// the shop (public/src/hierarchy.js).
function outsideBranch(picked, value, values) {
    const byId = new Map(values.filter((v) => v.term_id != null).map((v) => [v.term_id, v]));
    const above = (v) => {
        const parent = byId.get(values.find((x) => x.value === v)?.parent_id);
        return parent ? [parent.value, ...above(parent.value)] : [];
    };
    const parents = above(value);
    return picked.filter((v) => !parents.includes(v) && !above(v).includes(value));
}

// As in the shop (public/src/main.js): the last day counts in full, and a year
// of five digits, which a date field lets you type, is no date.
const toEpoch = (iso, time = '00:00:00') => {
    const ms = Date.parse(`${iso}T${time}Z`);
    return Number.isFinite(ms) ? ms / 1000 : null;
};
export const toIso = (epoch) => (epoch == null ? '' : new Date(epoch * 1000).toISOString().slice(0, 10));

export default function PreviewFacet({ facet, values, bounds, selection, onChange }) {
    const label = facet.label || facet.name || 'Untitled facet';
    const display = facet.display;
    const picked = selection.values || [];

    const pick = (value, single) => {
        const on = picked.includes(value);
        if (single) return onChange({ values: on ? [] : [value] });
        if (on) return onChange({ values: picked.filter((v) => v !== value) });
        const kept = display === 'hierarchy' ? outsideBranch(picked, value, values) : picked;
        return onChange({ values: [...kept, value] });
    };

    let body = null;

    if (display === 'range') {
        const box = (end, name) => (
            <input
                className="hof-input"
                type="number"
                min={bounds.min ?? undefined}
                max={bounds.max ?? undefined}
                placeholder={bounds[end] ?? undefined}
                aria-label={`${label}, ${name}`}
                value={selection[end] ?? ''}
                onChange={(e) => onChange({ [end]: e.target.value === '' ? null : Number(e.target.value) })}
            />
        );
        body = (
            <>
                <div className="hof-pv-numbers">
                    {box('min', 'minimum')}
                    <span aria-hidden="true">&ndash;</span>
                    {box('max', 'maximum')}
                </div>
                {bounds.min !== null && (
                    <div className="hof-pv-range">Range: {bounds.min} &ndash; {bounds.max}</div>
                )}
            </>
        );
    } else if (display === 'date_range') {
        body = (
            <div className="hof-pv-dates">
                <input type="date" aria-label={`${label} from`} value={toIso(selection.min)}
                    onChange={(e) => onChange({ min: toEpoch(e.target.value) })} />
                <input type="date" aria-label={`${label} to`} value={toIso(selection.max)}
                    onChange={(e) => onChange({ max: toEpoch(e.target.value, '23:59:59') })} />
            </div>
        );
    } else if (display === 'search') {
        body = (
            <input
                type="search"
                className="hof-pv-search"
                placeholder={facet.settings?.placeholder || 'Search'}
                aria-label={label}
                value={selection.q || ''}
                onChange={(e) => onChange({ q: e.target.value })}
            />
        );
    } else if (display === 'toggle') {
        // Like the shop: a switch with the facet's name, and its state below.
        const on = picked.length > 0;
        const flip = () => onChange({ values: on ? [] : ['on'] });
        return (
            <div className="hof-pv-facet hof-pv-toggle">
                <button type="button" className="hof-switch" role="switch" aria-checked={on} aria-label={label} onClick={flip} />
                <div onClick={flip}>
                    <h3 className="hof-pv-title">{label}</h3>
                    <p className="hof-pv-state">{on ? facet.settings?.on_label || label : facet.settings?.off_label ?? 'Off'}</p>
                </div>
            </div>
        );
    } else if (display === 'dropdown') {
        body = (
            <select
                className="hof-pv-select"
                aria-label={label}
                value={picked[0] || ''}
                onChange={(e) => onChange({ values: e.target.value ? [e.target.value] : [] })}
            >
                <option value="">Any</option>
                {values.map((v) => (
                    <option key={v.value} value={v.value}>{v.label} ({fmt(v.count)})</option>
                ))}
            </select>
        );
    } else if (display === 'swatch') {
        // The size of a tile follows its count, as in Renderer::render_swatch().
        const roots = values.map((v) => Math.sqrt(v.count));
        const least = Math.min(...roots);
        const range = Math.max(...roots) - least;
        body = (
            <div className="hof-pv-tiles">
                {values.map((v, i) => (
                    <button
                        key={v.value}
                        type="button"
                        className="hof-pv-tile"
                        style={{ '--weight': range > 0 ? (roots[i] - least) / range : 1 }}
                        aria-pressed={picked.includes(v.value)}
                        title={v.label}
                        onClick={() => pick(v.value, false)}
                    >
                        {/* With both a color and an image, the shop shows the image. */}
                        <span
                            className="hof-pv-swatch"
                            style={v.image ? { background: `center / cover url("${v.image}")` } : v.color ? { background: v.color } : undefined}
                            aria-hidden="true"
                        >
                            {!v.color && !v.image && v.label.charAt(0).toUpperCase()}
                        </span>
                        <span className="hof-pv-tile-name">{v.label}</span>
                        <span className="hof-pv-tile-count">{fmt(v.count)}</span>
                    </button>
                ))}
            </div>
        );
    } else if ((display === 'checkbox' || display === 'radio') && facet.settings?.style === 'buttons') {
        // Same options the public renderer reads: shape, fill, count, empty.
        const st = facet.settings;
        const shape = st.button_shape === 'square' ? 'square' : 'pill';
        const fill = st.button_fill === 'tinted' ? 'tinted' : 'outline';
        const shown = st.show_empty === false ? values.filter((v) => v.count > 0) : values;
        body = (
            <div className="hof-pv-buttons">
                {shown.map((v) => {
                    const on = picked.includes(v.value);
                    // A value with no results can't be picked, but a picked one can be cleared.
                    const empty = v.count === 0 && !on;
                    return (
                        <button
                            key={v.value}
                            type="button"
                            className={`hof-pv-btn hof-pv-btn--${shape} hof-pv-btn--${fill} ${empty ? 'is-empty' : ''}`}
                            aria-pressed={on}
                            disabled={empty}
                            onClick={() => pick(v.value, display === 'radio')}
                        >
                            {v.label}
                            {st.button_count !== false && <span className="hof-pv-btn-count">{fmt(v.count)}</span>}
                        </button>
                    );
                })}
            </div>
        );
    } else {
        // checkbox, radio, hierarchy
        const rows = display === 'hierarchy' ? treeOrder(values) : values;
        const single = display === 'radio';
        const name = `hof-pv-${facet.name || 'facet'}`;
        body = (
            <div className="hof-pv-list">
                {/* A picked radio can't be cleared, so the shop puts this one first. */}
                {single && (
                    <label className="hof-pv-row">
                        <input type="radio" name={name} checked={picked.length === 0} onChange={() => onChange({ values: [] })} />
                        Any
                    </label>
                )}
                {rows.map((v) => (
                    <label
                        key={v.value}
                        className="hof-pv-row"
                        style={display === 'hierarchy' && v.depth ? { paddingLeft: `${v.depth * 14}px` } : undefined}
                    >
                        <input
                            type={single ? 'radio' : 'checkbox'}
                            name={name}
                            checked={picked.includes(v.value)}
                            onChange={() => pick(v.value, single)}
                        />
                        {v.label}
                        <span className="hof-pv-n">{fmt(v.count)}</span>
                    </label>
                ))}
            </div>
        );
    }

    return (
        <div className="hof-pv-facet">
            <h3 className="hof-pv-title">{label}</h3>
            {body}
        </div>
    );
}
