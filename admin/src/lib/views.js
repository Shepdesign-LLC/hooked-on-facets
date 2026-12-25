import {
    IconArrowsShuffle,
    IconDatabase,
    IconFilter,
    IconKey,
    IconLayoutGrid,
    IconPalette,
    IconSearch,
    IconSettings,
    IconSparkles,
} from '@tabler/icons-react';

// The nine admin screens. All stay; the rail only groups them. Ids are stable
// (addresses, help topics); labels are what a store owner reads.
export const VIEWS = [
    { id: 'dashboard',  label: 'Dashboard',   section: 'Build',  Icon: IconLayoutGrid },
    { id: 'facets',     label: 'Facets',      section: 'Build',  Icon: IconFilter },
    { id: 'queryloops', label: 'Query loops', section: 'Build',  Icon: IconArrowsShuffle },
    { id: 'indexer',    label: 'Indexer',     section: 'Build',  Icon: IconDatabase },
    { id: 'blueprint',  label: 'Playground',  section: 'Design', Icon: IconSparkles },
    { id: 'tokens',     label: 'Styles',      section: 'Design', Icon: IconPalette },
    { id: 'seo',        label: 'SEO',         section: 'Setup',  Icon: IconSearch },
    { id: 'license',    label: 'License',     section: 'Setup',  Icon: IconKey },
    { id: 'settings',   label: 'Settings',    section: 'Setup',  Icon: IconSettings },
];

export const SECTION_ORDER = ['Build', 'Design', 'Setup'];

/**
 * The screens this site has. License comes with Pro, and the Playground only
 * tunes Swipe deck facets, so it needs a site that offers that type.
 *
 * @param {{ proActive: boolean, displays?: string[] }} site
 */
export const availableViews = ({ proActive, displays = [] }) => VIEWS.filter(({ id }) => {
    if (id === 'license') return proActive;
    if (id === 'blueprint') return displays.includes('swiper');
    return true;
});
