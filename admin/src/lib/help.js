// Help drawer content. Pure data and helpers so the copy, the links and the
// search live in one place and unit-test without a browser.

const REPO = 'https://github.com/Shepdesign-LLC/hooked-on-facets';
export const DOCS_INDEX = `${REPO}/wiki`;
export const ISSUES_URL = `${REPO}/issues`;

// Topic → page of the public wiki, which is made from docs/. A test checks that
// each page and heading exists there.
export const DOC_PAGES = {
    'getting-started': 'Getting-Started',
    'post-types':      'Getting-Started#filter-another-post-type',
    search:            'Facet-Type-Search',
    'page-builders':   'Page-Builders',
    'facet-types':     'Facet-Types',
    sources:           'Core-Concepts#sources',
    indexer:           'Getting-Started#build-the-index',
    blueprint:         'Facet-Type-Swipe-Deck',
    'design-tokens':   'Developer-Guide#design-tokens',
    seo:               'Pretty-Urls#seo-behavior',
    ask:               'Facet-Type-Ask#bring-your-own-key',
    'wp-cli':          'Developer-Guide#wp-cli-commands',
    checkbox:          'Facet-Type-Checkbox',
    radio:             'Facet-Type-Radio',
    dropdown:          'Facet-Type-Dropdown',
    toggle:            'Facet-Type-Toggle',
    range:             'Facet-Type-Range-Slider',
    date_range:        'Facet-Type-Date-Range',
    hierarchy:         'Facet-Type-Hierarchy',
    swatch:            'Facet-Type-Color-Swatch',
    spin_the_wheel:    'Facet-Type-Spin-The-Wheel',
    matrix:            'Facet-Type-Matrix',
    'ask-type':        'Facet-Type-Ask',
    visual_dna:        'Facet-Type-Visual-DNA',
    pagination:        'Facet-Type-Pagination',
    saved_bin:         'Facet-Type-Saved-Bin',
    blocks:            'Page-Builders#block-editor-and-woocommerce',
    elementor:         'Page-Builders#elementor--by-query-id',
    bricks:            'Page-Builders#bricks--by-css-class',
    breakdance:        'Page-Builders#breakdance--array-query-recipe',
    divi:              'Page-Builders#divi',
    requirements:      'Requirements',
    licensing:         'Licensing-And-Updates#for-site-owners',
};

export const docUrl = (topic) => `${DOCS_INDEX}/${DOC_PAGES[topic]}`;

// What each screen is for, shown in the "On this screen" card. `editor` is the
// Facets screen while one facet is open.
export const HELP_CONTEXT = {
    dashboard: 'Where each facet stands, which ones people use and which filters find nothing.',
    facets: 'Click any row to edit, or start from a suggestion under "Found in your content".',
    editor: 'Source first, then type. The preview on the right runs on your real content, before you save or reindex.',
    queryloops: "Every list your facets have filtered, and how often. If a page isn't filtering, check it's listed here.",
    indexer: 'The lookup table behind every filter. Reindex here if counts look wrong after a bulk import. Filters keep working while it runs.',
    blueprint: 'Tune the cards of your Swipe deck facets and try them out. Nothing changes on your site until you save.',
    tokens: 'CSS variables that every facet on your site reads. Change one, restyle everything.',
    seo: 'Canonical, noindex and title rules for filtered URLs. Defaults are safe for almost every store.',
    license: 'Your Pro license: enter the key from your receipt to activate it, re-check it, or free it for another site.',
    settings: 'Ask provider and key, sources, and which post types get indexed.',
};

// Screen names as the drawer shows them: "Facets list. …", "Query loops. …".
const HELP_TITLE = {
    dashboard: 'Dashboard',
    facets: 'Facets list',
    editor: 'Facet editor',
    queryloops: 'Query loops',
    indexer: 'Indexer',
    blueprint: 'Playground',
    tokens: 'Styles',
    seo: 'SEO',
    license: 'License',
    settings: 'Settings',
};

/**
 * The card for the current screen. The Facets screen reads as the editor
 * while a facet is open.
 */
export function helpContext(view, facetsScreen = 'list') {
    const key = view === 'facets' && facetsScreen === 'editor' ? 'editor' : view;
    if (!HELP_CONTEXT[key]) return { title: '', text: '' };
    return { title: HELP_TITLE[key], text: HELP_CONTEXT[key] };
}

// `about` holds what people search for and the title doesn't say. Plurals, as
// "colors" is found by "color" too. Sections with `more` only show in a search:
// in the list they would bury the short one that everyone starts with.
export const DOC_SECTIONS = [
    {
        title: 'Start here',
        kind: 'Guide',
        links: [
            { slug: 'getting-started', label: 'Your first facet in 3 minutes', about: 'install create define place shortcodes active filters clear results' },
            { slug: 'post-types', label: 'Filtering a custom post type', about: 'posts pages events blog content types' },
            { slug: 'search', label: 'The Search facet', about: 'text words titles facet types' },
            { slug: 'page-builders', label: 'Facets in your page builder', about: 'page builders lists loops elements widgets modules' },
        ],
    },
    {
        title: 'Reference',
        kind: 'Reference',
        links: [
            { slug: 'facet-types', label: 'All 16 facet types', about: 'displays' },
            { slug: 'sources', label: 'Sources: taxonomies, attributes, fields', about: 'categories tags brands prices stock custom fields values acf advanced meta box pods woocommerce' },
            { slug: 'indexer', label: 'Reindexing: when and how', about: 'indexer rebuild wrong counts numbers products missing import update' },
            { slug: 'blueprint', label: 'Swipe deck and the Playground', about: 'cards swiper facet types' },
            { slug: 'design-tokens', label: 'Styles, design tokens and theme CSS', about: 'colors fonts radius corners look custom css variables' },
            { slug: 'seo', label: 'SEO for faceted URLs', about: 'google search engines canonical noindex titles pretty addresses links' },
            { slug: 'ask', label: 'Setting up Ask with your own key', about: 'ai api claude anthropic settings' },
            { slug: 'wp-cli', label: 'WP-CLI commands', about: 'command line terminal reindex' },
        ],
    },
    {
        title: 'Facet types',
        kind: 'Facet type',
        more: true,
        links: [
            { slug: 'checkbox', label: 'Checkbox', about: 'several values lists buttons pills any all' },
            { slug: 'radio', label: 'Radio', about: 'one value single choice lists buttons pills' },
            { slug: 'dropdown', label: 'Dropdown', about: 'select menus long lists one value' },
            { slug: 'toggle', label: 'Toggle', about: 'switch on off yes no in stock on sale featured' },
            { slug: 'range', label: 'Range', about: 'prices numbers sliders minimum maximum between weight size' },
            { slug: 'date_range', label: 'Date range', about: 'dates calendars events between' },
            { slug: 'hierarchy', label: 'Hierarchy', about: 'nested categories category subcategories trees' },
            { slug: 'swatch', label: 'Fluid swatches', about: 'colors colours images tiles attributes variations' },
            { slug: 'spin_the_wheel', label: 'Spin the wheel', about: 'random games gamified one value' },
            { slug: 'matrix', label: 'Intersection matrix', about: 'stack combine match all values' },
            { slug: 'ask-type', label: 'Ask', about: 'ai questions natural language chat' },
            { slug: 'visual_dna', label: 'Visual DNA', about: 'colors colours images photos match' },
            { slug: 'pagination', label: 'Pagination', about: 'page numbers next previous' },
            { slug: 'saved_bin', label: 'Saved bin', about: 'compare comparison favorites wishlist pin save items' },
        ],
    },
    {
        title: 'Page builders',
        kind: 'Page builder',
        more: true,
        links: [
            { slug: 'blocks', label: 'Block editor and WooCommerce', about: 'gutenberg blocks query loops product collection shop' },
            { slug: 'elementor', label: 'Elementor', about: 'query id loop grid posts products widgets' },
            { slug: 'bricks', label: 'Bricks', about: 'query loops css class elements' },
            { slug: 'breakdance', label: 'Breakdance', about: 'query loops array post loop builder' },
            { slug: 'divi', label: 'Divi', about: 'theme builder blog modules' },
        ],
    },
    {
        title: 'Setup',
        kind: 'Guide',
        more: true,
        links: [
            { slug: 'requirements', label: 'What your site needs', about: 'requirements php mysql mariadb wordpress woocommerce versions hosting browsers' },
            { slug: 'licensing', label: 'Pro license and updates', about: 'activate keys renewal sites' },
        ],
    },
];

/**
 * Sections narrowed to a search query. Matches what a page is about, its
 * section and its slug, case-insensitively and on every word, so "bricks loop"
 * finds "Bricks". Sections with no matches drop out.
 */
export function filterDocs(query, sections = DOC_SECTIONS) {
    const words = String(query || '').toLowerCase().split(/\s+/).filter(Boolean);
    if (words.length === 0) return sections.filter((section) => !section.more);

    return sections
        .map((section) => ({
            ...section,
            links: section.links.filter((link) => {
                const hay = `${link.label} ${link.about} ${section.title} ${section.kind} ${link.slug}`.toLowerCase();
                return words.every((w) => hay.includes(w));
            }),
        }))
        .filter((section) => section.links.length > 0);
}

export const countLinks = (sections) => sections.reduce((n, s) => n + s.links.length, 0);
