import { useEffect, useRef, useState } from 'react';
import useLeaveQuestion from '../lib/useLeaveQuestion.js';
import Notice from './ui/Notice.jsx';
import Tip from './ui/Tip.jsx';
import ViewHeader from './ui/ViewHeader.jsx';
import { Toggle } from './editor/TypeSettings.jsx';

const CANONICAL_TIP =
    'A canonical tag tells Google which URL is the real one. Pointing every filtered view at the unfiltered page means ' +
    'ranking signals stack on one URL instead of scattering across thousands.';

const THRESHOLD_TIP =
    'How many facets have to be active before the page is marked noindex. Several choices in one facet count once: ' +
    'two brands are one filter, a brand and a color are two.';

// A whole number from 1, or null for anything else.
const toThreshold = (text) => {
    const n = Math.floor(Number(text));
    return n >= 1 ? n : null;
};

// Which filtered pages Google shows, and what their addresses look like. Every
// control saves on its own. `seo` is what useSeoSettings() returns.
export default function SeoSettings({ seo }) {
    const { form, loadError, note, load, change } = seo;
    const root = useRef(null);

    // The button goes away when it is pressed, so the screen takes the focus.
    const retry = () => {
        root.current.focus();
        load();
    };

    // This button goes away too.
    const saveAgain = () => {
        root.current.focus();
        change(note.part, {});
    };

    const settings = form?.settings;
    const pretty = form?.pretty_urls;
    const noteFor = (part) => note?.part === part && (
        <Notice
            type={note.type}
            action={note.again && <button type="button" className="hof-btn hof-btn-sm" onClick={saveAgain}>Try again</button>}
        >
            {note.text}
        </Notice>
    );

    return (
        <div className="hof-ai-settings" ref={root} tabIndex={-1}>
            <ViewHeader
                title="SEO"
                lede={'Every mix of filters has its own address, so a shop can end up with thousands of nearly identical '
                    + 'pages. These settings tell Google which ones matter.'}
            />

            {loadError && (
                <Notice type="error" action={<button type="button" className="hof-btn hof-btn-sm" onClick={retry}>Try again</button>}>
                    Could not load the SEO settings: {loadError}
                </Notice>
            )}
            {!form && !loadError && <p className="hof-ai-settings-status">Loading…</p>}

            {settings && (
                <section className="hof-ai-settings-section">
                    <h3 className="hof-ai-settings-section-title">Filtered pages in Google</h3>

                    <Switch
                        id="hof-seo-canonical"
                        label="Point Google to the unfiltered page"
                        tip={CANONICAL_TIP}
                        help={'A filtered page names the page without filters as the original, or its own address when '
                            + 'pretty URLs are on. Yoast SEO, Rank Math, All in One SEO and SEOPress do this '
                            + 'themselves, so it is skipped while one of them is active.'}
                        checked={!!settings.manage_canonical}
                        onChange={(on) => change('settings', { manage_canonical: on })}
                    />
                    <Switch
                        id="hof-seo-noindex"
                        label="Keep pages with several filters out of Google"
                        help="Shoppers can still open these pages, and Google still follows the links on them to your products."
                        checked={!!settings.noindex_combos}
                        onChange={(on) => change('settings', { noindex_combos: on })}
                    />

                    <div className="hof-ai-settings-input-row">
                        <div className="hof-ai-settings-label">
                            <label htmlFor="hof-seo-threshold">Start at this many filters</label>
                            <Tip text={THRESHOLD_TIP} />
                            <SavedField
                                id="hof-seo-threshold"
                                type="number"
                                min={1}
                                style={{ width: '5rem' }}
                                value={settings.noindex_threshold}
                                parse={toThreshold}
                                onSave={(n) => change('settings', { noindex_threshold: n })}
                            />
                        </div>
                        <p id="hof-seo-threshold-help" className="hof-ai-settings-row-sub">
                            Pages with this many filters or more are kept out of Google. With 2, Google can show a page
                            filtered by brand, but not one filtered by brand and color.
                        </p>
                    </div>

                    <Switch
                        id="hof-seo-title"
                        label="Add the filters to the page title"
                        help={'A shop page filtered by brand is then called something like "Shop · Brand: Acme", in the '
                            + 'browser tab and in search results.'}
                        checked={!!settings.title_suffix}
                        onChange={(on) => change('settings', { title_suffix: on })}
                    />

                    {noteFor('settings')}
                </section>
            )}

            {pretty && (
                <section className="hof-ai-settings-section">
                    <h3 className="hof-ai-settings-section-title">Pretty faceted URLs</h3>

                    {!pretty.available && (
                        <p id="hof-seo-permalinks" className="hof-note" role="note">
                            Your site uses plain permalinks, and pretty URLs can&apos;t work with those. Choose another
                            structure under <a href="options-permalink.php">Settings → Permalinks</a> first.
                        </p>
                    )}
                    {pretty.warning && <Notice type="error">{pretty.warning}</Notice>}

                    <Switch
                        id="hof-seo-pretty"
                        label="Show filters as words in the address"
                        help={(
                            <>
                                Turns <code>/shop/?hof[brand]=nike</code> into <code>/shop/filter/brand/nike/</code> on
                                the shop page and on product categories, tags and attributes. Links of the first kind
                                keep working: they forward to the second.
                            </>
                        )}
                        checked={!!pretty.enabled}
                        disabled={!pretty.available}
                        onChange={(on) => change('pretty_urls', { enabled: on })}
                    />

                    <div className="hof-ai-settings-input-row">
                        <div className="hof-ai-settings-label">
                            <label htmlFor="hof-seo-base">URL segment</label>
                            <SavedField
                                id="hof-seo-base"
                                type="text"
                                style={{ width: '8rem' }}
                                value={pretty.base}
                                disabled={!pretty.available}
                                parse={(text) => text.trim() || 'filter'}
                                onSave={(base) => change('pretty_urls', { base })}
                            />
                        </div>
                        <p id="hof-seo-base-help" className="hof-ai-settings-row-sub">
                            The word in front of the filters, <code>filter</code> unless you choose another. Addresses
                            with the old word stop working when you change it, also those in Google, emails and
                            bookmarks. So change it only when a category, tag or page of your site already uses
                            that word.
                        </p>
                    </div>

                    {noteFor('pretty_urls')}
                </section>
            )}
        </div>
    );
}

// A setting that is on or off, with what that means below it.
function Switch({ id, label, tip = null, help, ...toggle }) {
    return (
        <div className="hof-ai-settings-input-row">
            <div className="hof-ai-settings-label">
                <label htmlFor={id}>{label}</label>
                {tip && <Tip text={tip} align="left" />}
                <Toggle id={id} label={label} describedBy={`${id}-help`} {...toggle} />
            </div>
            <p id={`${id}-help`} className="hof-ai-settings-row-sub">{help}</p>
        </div>
    );
}

// A field that saves once: when you leave it or press Enter. Until then the text
// is yours, also while something else saves. `parse` gives the value to save, or
// null for text that can't be one, which brings the saved value back.
function SavedField({ id, value, parse, onSave, ...input }) {
    const [text, setText] = useState(null); // null while nobody is typing
    const next = text === null ? null : parse(text);
    const unsaved = next !== null && next !== value;
    useLeaveQuestion(unsaved);

    const commit = () => {
        setText(null);
        if (unsaved) onSave(next);
    };

    // The browser's Back button takes the field away without a blur.
    const leave = useRef(commit);
    leave.current = commit;
    useEffect(() => () => leave.current(), []);

    return (
        <input
            id={id}
            className="hof-input"
            aria-describedby={`${id}-help`}
            value={text ?? value}
            onChange={(e) => setText(e.target.value)}
            onBlur={commit}
            onKeyDown={(e) => { if (e.key === 'Enter') commit(); }}
            {...input}
        />
    );
}
