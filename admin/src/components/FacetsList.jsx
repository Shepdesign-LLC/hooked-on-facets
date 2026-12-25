import { Fragment, useLayoutEffect, useRef } from 'react';
import {
    IconArrowDown,
    IconArrowUp,
    IconAlertTriangle,
    IconCopy,
    IconX,
} from '@tabler/icons-react';
import { validateFacet } from '../validation.js';
import {
    displayLabel,
    facetStatus,
    facetValues,
    groupFacets,
    sourceLabel,
} from '../lib/facets.js';
import { fmt } from '../lib/format.js';
import StatusPill from './ui/StatusPill.jsx';

export default function FacetsList({
    facets,
    stats,
    suggestions,
    onOpen,
    onAdd,
    onAddSuggestion,
    onDuplicate,
    onDelete,
    onMove,
    savedNames,
    availableDisplays,
}) {
    const groups = groupFacets(facets, stats);

    // A row is its slug, wherever it stands. Slugs can repeat or be empty until
    // they are fixed, so the repeats are numbered.
    const seen = new Map();
    const rowKey = ({ name }) => {
        seen.set(name, (seen.get(name) || 0) + 1);
        return `${name}#${seen.get(name)}`;
    };

    // The arrow pressed last, so the keyboard can follow the facet it moved.
    const pressed = useRef(null);
    const move = (entries, pos, step) => {
        pressed.current = { facet: entries[pos].facet, step };
        onMove(entries[pos].index, entries[pos + step].index);
    };

    return (
        <div className="hof-facets-list">
            {suggestions.length > 0 && (
                <div className="hof-suggest" role="region" aria-label="Found in your content">
                    <span className="hof-suggest-label">Found in your content</span>
                    <div className="hof-suggest-items">
                        {suggestions.map((s) => (
                            <button
                                key={s.facet.name}
                                type="button"
                                onClick={() => onAddSuggestion(s.facet)}
                            >
                                {s.prefix ? `${s.prefix}: ` : ''}{s.label}{' '}
                                <span>→ {s.display.toLowerCase()}</span>
                            </button>
                        ))}
                    </div>
                </div>
            )}

            {facets.length === 0 ? (
                <div className="hof-empty">
                    <p>No facets yet.</p>
                    <button className="hof-btn" onClick={onAdd} type="button">
                        Create your first facet
                    </button>
                </div>
            ) : (
                <div className="hof-table-wrap">
                    <table className="hof-table">
                        <thead>
                            <tr>
                                <th scope="col">Facet</th>
                                <th scope="col">Type</th>
                                <th scope="col">Source</th>
                                <th scope="col" className="hof-num">Values</th>
                                <th scope="col">Status</th>
                                <th scope="col"><span className="hof-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {groups.map((group) => (
                                <Fragment key={group.key}>
                                    <tr className="hof-table-group">
                                        <td colSpan={6}>
                                            <span className="hof-table-group-name">{group.label}</span>
                                            <span className="hof-table-group-meta">
                                                {' '}· {group.slug || 'no post type'}
                                                {group.items !== null && ` · ${fmt(group.items)} ${group.items === 1 ? 'item' : 'items'}`}
                                            </span>
                                        </td>
                                    </tr>
                                    {group.entries.map(({ facet, index }, pos) => (
                                        <FacetRow
                                            key={rowKey(facet)}
                                            facet={facet}
                                            facets={facets}
                                            stats={stats}
                                            savedNames={savedNames}
                                            availableDisplays={availableDisplays}
                                            first={pos === 0}
                                            last={pos === group.entries.length - 1}
                                            pressed={pressed}
                                            onOpen={() => onOpen(index)}
                                            onDuplicate={() => onDuplicate(index)}
                                            onDelete={() => onDelete(index)}
                                            onUp={() => move(group.entries, pos, -1)}
                                            onDown={() => move(group.entries, pos, 1)}
                                        />
                                    ))}
                                </Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {facets.length > 0 && (
                <p className="hof-note">
                    Facets are grouped by the post type they filter, with Search and Ask first because they
                    cover every type.
                </p>
            )}
        </div>
    );
}

function FacetRow({
    facet, facets, stats, savedNames, availableDisplays, first, last, pressed,
    onOpen, onDuplicate, onDelete, onUp, onDown,
}) {
    const name = facet.label || facet.name || 'untitled facet';
    const issues = validateFacet(facet, facets);
    const invalid = Object.keys(issues).length > 0;
    const issueSummary = Object.values(issues).join(' · ');
    const values = facetValues(facet, stats);
    const status = facetStatus(facet, stats, savedNames, availableDisplays);

    // After a move the keyboard belongs on the same arrow of this facet, or on
    // the other one: at the end of its group the arrow just pressed is disabled,
    // and a disabled button drops the focus to the page.
    const up = useRef(null);
    const down = useRef(null);
    useLayoutEffect(() => {
        if (pressed.current?.facet !== facet) return;
        const [same, other] = pressed.current.step < 0 ? [up, down] : [down, up];
        pressed.current = null;
        (same.current.disabled ? other : same).current.focus();
    });

    // The whole row opens the editor; the action buttons stop the click so
    // they don't also navigate.
    const stop = (fn) => (e) => {
        e.stopPropagation();
        fn();
    };

    return (
        <tr
            className={`hof-table-row ${invalid ? 'is-invalid' : ''}`}
            onClick={onOpen}
        >
            <td>
                <button
                    type="button"
                    className="hof-row-open"
                    onClick={(e) => { e.stopPropagation(); onOpen(); }}
                >
                    <span className="hof-row-name">{facet.label || facet.name || 'Untitled'}</span>
                    <span className="hof-row-slug hof-mono">{facet.name}</span>
                </button>
                {invalid && (
                    <span
                        className="hof-row-invalid"
                        role="img"
                        title={issueSummary}
                        aria-label={`Invalid: ${issueSummary}`}
                    >
                        <IconAlertTriangle size={14} stroke={1.75} aria-hidden="true" />
                    </span>
                )}
            </td>
            <td data-label="Type"><span className="hof-chip">{displayLabel(facet.display)}</span></td>
            <td data-label="Source" className="hof-row-source">{sourceLabel(facet) || '-'}</td>
            <td data-label="Values" className="hof-num">{fmt(values)}</td>
            <td data-label="Status">
                {/* Only the index knows how a saved facet stands, so say nothing until it has answered. */}
                {status === 'pending' && !stats ? '-' : <StatusPill status={status} percent={stats?.background?.percent} />}
            </td>
            <td className="hof-row-actions">
                <button ref={up} type="button" className="hof-icon-btn" title={`Move ${name} up`} aria-label={`Move ${name} up`}
                    disabled={first} onClick={stop(onUp)}>
                    <IconArrowUp size={14} stroke={1.75} aria-hidden="true" />
                </button>
                <button ref={down} type="button" className="hof-icon-btn" title={`Move ${name} down`} aria-label={`Move ${name} down`}
                    disabled={last} onClick={stop(onDown)}>
                    <IconArrowDown size={14} stroke={1.75} aria-hidden="true" />
                </button>
                <button type="button" className="hof-icon-btn" title={`Duplicate ${name}`} aria-label={`Duplicate ${name}`}
                    onClick={stop(onDuplicate)}>
                    <IconCopy size={14} stroke={1.75} aria-hidden="true" />
                </button>
                <button type="button" className="hof-icon-btn hof-icon-btn-danger" title={`Delete ${name}`} aria-label={`Delete ${name}`}
                    onClick={stop(onDelete)}>
                    <IconX size={14} stroke={1.75} aria-hidden="true" />
                </button>
            </td>
        </tr>
    );
}
