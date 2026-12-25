import { displayLabel } from '../../lib/facets.js';
import { isAvailable } from '../../lib/sources.js';
import Tip from '../ui/Tip.jsx';

// Type-specific controls, split the way the editor is: Behavior (how the
// facet filters) and Display (what shoppers see). Every setting the previous
// editor exposed is still here.

// Multi-value displays: a shopper can pick more than one value, so any/all
// (OR/AND) matching is meaningful.
export const MULTI_VALUE = new Set(['checkbox', 'swatch', 'swiper']);

// Displays that can target a color facet (Visual DNA).
export const COLOR_TARGETS = new Set(['checkbox', 'radio', 'dropdown', 'swatch', 'swiper']);

const STYLE_TIP =
    'List is the classic checkbox or radio column. Buttons renders each value as a tappable button, styled from your ' +
    'Styles so it matches your site. Same filtering either way.';

const EMPTY_TIP =
    'On: a value with zero matches still renders, dimmed and not clickable, so shoppers see the full set. ' +
    'Off: it disappears until something matches.';

const MATCH_TIP =
    'Any: show items that have at least one of the picked values. All: show only items that have every picked value. ' +
    'Most stores want Any.';

export function Seg({ value, options, onChange, label }) {
    return (
        <div className="hof-seg" role="group" aria-label={label}>
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    aria-pressed={value === o.value}
                    onClick={() => onChange(o.value)}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}

export function Toggle({ checked, onChange, label, disabled = false, id = undefined, describedBy = undefined }) {
    return (
        <button
            id={id}
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            aria-describedby={describedBy}
            className="hof-switch"
            disabled={disabled}
            onClick={() => onChange(!checked)}
        />
    );
}

export function Row({ label, tip, children }) {
    return (
        <div className="hof-row">
            <span>{label}{tip && <Tip text={tip} />}</span>
            {children}
        </div>
    );
}

export function BehaviorFields({ facet, settings, update, issues, colorTargetFacets, available }) {
    const d = facet.display;
    const targetIssue = issues['settings.target_facet'];
    return (
        <>
            {MULTI_VALUE.has(d) && (
                <Row label="Match" tip={MATCH_TIP}>
                    <Seg
                        label="Match"
                        value={settings.match || 'any'}
                        onChange={(match) => update({ match })}
                        options={[{ value: 'any', label: 'Any' }, { value: 'all', label: 'All' }]}
                    />
                </Row>
            )}

            {d === 'toggle' && (
                <label className="hof-field">
                    <span className="hof-field-label">Value that means yes</span>
                    <input
                        className="hof-input"
                        type="text"
                        value={settings.true_value || ''}
                        onChange={(e) => update({ true_value: e.target.value })}
                        placeholder="1"
                    />
                    <span className="hof-field-help">
                        Items with this value are shown when the toggle is on. Usually <code>1</code>, sometimes{' '}
                        <code>yes</code>, <code>true</code> or <code>instock</code>.
                    </span>
                </label>
            )}

            {d === 'date_range' && (
                <p className="hof-field-help">
                    The field has to hold dates, like <code>2026-03-01</code> or the <code>20260301</code> that
                    ACF stores.
                </p>
            )}

            {d === 'visual_dna' && (
                <label className={`hof-field ${targetIssue ? 'is-invalid' : ''}`}>
                    <span className="hof-field-label">Target color facet</span>
                    <select
                        className="hof-input"
                        value={settings.target_facet || ''}
                        onChange={(e) => update({ target_facet: e.target.value })}
                        aria-label="Target color facet"
                        aria-invalid={targetIssue ? 'true' : 'false'}
                        aria-describedby={`${targetIssue ? 'hof-ed-target-error ' : ''}hof-ed-target-help`}
                    >
                        <option value="">Pick a color facet</option>
                        {colorTargetFacets.map((f) => (
                            <option key={f.name} value={f.name}>{f.label || f.name} ({displayLabel(f.display)})</option>
                        ))}
                    </select>
                    {targetIssue
                        ? <span id="hof-ed-target-error" className="hof-field-error">{targetIssue}</span>
                        : colorTargetFacets.length === 0 && (
                            <span className="hof-field-help hof-field-warn">
                                No color facet yet. Add a checkbox, dropdown or swatch facet that reads your colors
                                first.
                            </span>
                        )}
                    <span id="hof-ed-target-help" className="hof-field-help">
                        It matches the color set on each term, the same one Fluid swatches show. A term without
                        one is matched by its name if that is a common color, such as red, navy or olive.
                    </span>
                </label>
            )}

            {d === 'pagination' && (
                <>
                    <label className="hof-field">
                        <span className="hof-field-label">Per page (optional)</span>
                        <input
                            className="hof-input"
                            type="number"
                            min="1"
                            value={settings.per_page || ''}
                            onChange={(e) => {
                                const v = e.target.value === '' ? null : Math.max(1, parseInt(e.target.value, 10) || 1);
                                update({ per_page: v });
                            }}
                            placeholder="As in Settings → Reading"
                        />
                        <span className="hof-field-help">
                            This doesn&apos;t change how many items a list shows. It is only used for lists made in a
                            page builder or with custom code: enter the number set there. Your shop and lists made with
                            blocks or shortcodes have their own.
                        </span>
                    </label>
                    <label className="hof-field">
                        <span className="hof-field-label">Neighbors visible</span>
                        <input
                            className="hof-input"
                            type="number"
                            min="0"
                            max="5"
                            value={settings.neighbors ?? 2}
                            onChange={(e) => update({ neighbors: Math.max(0, Math.min(5, parseInt(e.target.value, 10) || 0)) })}
                        />
                        <span className="hof-field-help">
                            How many page numbers show on each side of the current page. 2 fits most narrow sidebars.
                        </span>
                    </label>
                    <Row label="Show first/last buttons (« »)">
                        <Toggle
                            label="Show first and last buttons"
                            checked={settings.show_first_last !== false}
                            onChange={(v) => update({ show_first_last: v })}
                        />
                    </Row>
                    <Row label="Show prev/next buttons (‹ ›)">
                        <Toggle
                            label="Show previous and next buttons"
                            checked={settings.show_prev_next !== false}
                            onChange={(v) => update({ show_prev_next: v })}
                        />
                    </Row>
                </>
            )}

            {/* Without Pro there is no Playground. */}
            {d === 'swiper' && isAvailable(d, available) && (
                <p className="hof-field-help">
                    Save this facet, then set its variant, card size, deck depth and animation in the Playground.
                </p>
            )}
        </>
    );
}

export function DisplayFields({ facet, settings, update, source, typeLabel, onOpenTokens }) {
    const d = facet.display;
    const buttons = settings.style === 'buttons';
    const sourceName = source?.title || facet.source;
    return (
        <>
            {(d === 'checkbox' || d === 'radio') && (
                <>
                    <Row label="Style" tip={STYLE_TIP}>
                        <Seg
                            label="Style"
                            value={buttons ? 'buttons' : 'list'}
                            onChange={(style) => update({ style })}
                            options={[{ value: 'list', label: 'List' }, { value: 'buttons', label: 'Buttons' }]}
                        />
                    </Row>
                    {buttons && (
                        <>
                            <Row label="Shape">
                                <Seg
                                    label="Shape"
                                    value={settings.button_shape || 'pill'}
                                    onChange={(button_shape) => update({ button_shape })}
                                    options={[{ value: 'pill', label: 'Pill' }, { value: 'square', label: 'Square' }]}
                                />
                            </Row>
                            <Row label="Fill">
                                <Seg
                                    label="Fill"
                                    value={settings.button_fill || 'outline'}
                                    onChange={(button_fill) => update({ button_fill })}
                                    options={[{ value: 'outline', label: 'Outline' }, { value: 'tinted', label: 'Tinted' }]}
                                />
                            </Row>
                            <Row label="Count on the button">
                                <Toggle
                                    label="Count on the button"
                                    checked={settings.button_count !== false}
                                    onChange={(button_count) => update({ button_count })}
                                />
                            </Row>
                            <Row label="Show values with no results" tip={EMPTY_TIP}>
                                <Toggle
                                    label="Show values with no results"
                                    checked={settings.show_empty !== false}
                                    onChange={(show_empty) => update({ show_empty })}
                                />
                            </Row>
                            <p className="hof-note hof-btn-note">
                                Colors, radius and font come from{' '}
                                {onOpenTokens
                                    ? <button type="button" className="hof-link" onClick={onOpenTokens}>Styles</button>
                                    : 'Styles'}
                                . Override per facet with the <code>hof-facet--{facet.name || 'slug'}</code> class.
                            </p>
                        </>
                    )}
                </>
            )}

            {d === 'ask' && (
                <label className="hof-field">
                    <span className="hof-field-label">Placeholder text</span>
                    <input
                        className="hof-input"
                        type="text"
                        value={settings.placeholder || ''}
                        onChange={(e) => update({ placeholder: e.target.value })}
                        placeholder="Describe what you're looking for…"
                    />
                    <span className="hof-field-help">
                        Shown before the shopper types. Hint what kinds of asks work, e.g.{' '}
                        <em>&quot;comfy red shoes under $50&quot;</em>.
                    </span>
                </label>
            )}

            {d === 'toggle' && (
                <>
                    <label className="hof-field">
                        <span className="hof-field-label">On label (optional)</span>
                        <input
                            className="hof-input"
                            type="text"
                            value={settings.on_label || ''}
                            onChange={(e) => update({ on_label: e.target.value })}
                            placeholder="On"
                        />
                    </label>
                    <label className="hof-field">
                        <span className="hof-field-label">Off label (optional)</span>
                        <input
                            className="hof-input"
                            type="text"
                            value={settings.off_label || ''}
                            onChange={(e) => update({ off_label: e.target.value })}
                            placeholder="Off"
                        />
                    </label>
                </>
            )}

            {d === 'swatch' && facet.kind !== 'taxonomy' && (
                <p className="hof-field-help hof-field-warn">
                    Swatches need an attribute or taxonomy. With this source shoppers see a checkbox list.
                </p>
            )}
            {d === 'swatch' && facet.kind === 'taxonomy' && facet.source && (
                <p className="hof-field-help">
                    {source && !source.visual && 'No term has a color or image yet, so shoppers see first letters. '}
                    Set the color or image on each term
                    {facet.source.startsWith('pa_')
                        ? `, under Products → Attributes → ${sourceName}. `
                        : `: open ${sourceName} in the ${typeLabel || 'WordPress'} menu and edit one. `}
                    The fields appear once this facet is saved.
                </p>
            )}
        </>
    );
}
