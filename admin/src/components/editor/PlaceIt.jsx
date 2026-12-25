import { useEffect, useRef, useState } from 'react';
import { docUrl } from '../../lib/help.js';
import Notice from '../ui/Notice.jsx';

// How to put the facet on a page, and how to make the list of results follow it.
// The names are the ones the plugin registers: see integrations/ and the bridges
// in src/Integrations/.
export default function PlaceIt({ slug, postType }) {
    const name = slug || 'facet';
    const shortcode = `[hof_facet name="${name}"]`;
    const [copied, setCopied] = useState(null); // true, false when it failed, null before
    const [tries, setTries] = useState(0);
    const timer = useRef(null);

    useEffect(() => () => clearTimeout(timer.current), []);

    const copy = async () => {
        let ok = true;
        try {
            await navigator.clipboard.writeText(shortcode);
        } catch {
            ok = false;
        }
        setCopied(ok);
        setTries((n) => n + 1);
        clearTimeout(timer.current);
        if (ok) timer.current = setTimeout(() => setCopied(null), 2000);
    };

    const enterSlug = <>and enter <code>{name}</code> as the facet slug.</>;

    return (
        <section aria-label="Place it">
            <h2 className="hof-dash-section-label">Place it</h2>
            <div className="hof-place-grid">
                <div className="hof-place-card">
                    <b>Shortcode</b>
                    <code>{shortcode}</code>
                    <button type="button" className="hof-btn hof-btn-sm" onClick={copy}>
                        {copied ? 'Copied' : 'Copy'}
                    </button>
                    <span className="hof-sr-only" role="status">{copied && 'Copied'}</span>
                    {copied === false && (
                        // A new one for every try, or a second failure would not be read out.
                        <Notice key={tries} type="error">Could not copy. Select the shortcode and copy it by hand.</Notice>
                    )}
                </div>
                <div className="hof-place-card">
                    <b>Block editor</b>
                    <span className="hof-note">Add the <em>Hooked Facet</em> block {enterSlug}</span>
                </div>
                <div className="hof-place-card">
                    <b>Bricks</b>
                    <span className="hof-note">
                        Add the <em>Hooked Facet</em> element {enterSlug} On the query loop it filters,
                        add <code>hof</code> under Style → CSS classes.
                    </span>
                </div>
                <div className="hof-place-card">
                    <b>Elementor</b>
                    <span className="hof-note">
                        Add the <em>Hooked Facet</em> widget {enterSlug} On the Loop Grid, Posts or Products widget
                        it filters, set Query ID to <code>hof</code>.
                    </span>
                </div>
                <div className="hof-place-card">
                    <b>Divi</b>
                    <span className="hof-note">
                        Add the <em>Hooked Facet</em> module {enterSlug} A Blog module outside an archive template
                        also needs a snippet: see{' '}
                        <a href={docUrl('page-builders')} target="_blank" rel="noopener noreferrer">Page builders</a>{' '}
                        in the docs.
                    </span>
                </div>
                <div className="hof-place-card">
                    <b>Breakdance</b>
                    <span className="hof-note">
                        Put the shortcode in a Shortcode element. In the Post Loop Builder it filters, set the query
                        to Array and enter:
                    </span>
                    <code>{`return hof_breakdance_query_args( [ 'post_type' => '${postType || 'product'}' ] );`}</code>
                </div>
            </div>
        </section>
    );
}
