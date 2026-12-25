import { postTypeLabel, switchedOff } from '../../lib/facets.js';

/**
 * Why facets have no values although nothing is wrong with them: their post
 * type is switched off. With the way to the switch.
 *
 * @param {{ facets: object[], stats: object|null, onOpenSettings: () => void }} props
 *   facets: all that are on the site, or only the one in the editor.
 */
export default function TypesOff({ facets, stats, onOpenSettings }) {
    const empty = facets.filter((f) => switchedOff(f, stats));
    if (empty.length === 0) return null;

    const types = [...new Set(empty.map((f) => postTypeLabel(switchedOff(f, stats), stats)))];
    const many = empty.length > 1 ? `${empty.length} facets have` : '1 facet has';
    return (
        <div className="hof-banner" role="status">
            <span>
                {types.join(' and ')} {types.length > 1 ? 'are' : 'is'} off in Settings,
                so {facets.length > 1 ? many : 'this facet has'} no values.
            </span>
            <button className="hof-btn" type="button" onClick={onOpenSettings}>
                Open Settings
            </button>
        </div>
    );
}
