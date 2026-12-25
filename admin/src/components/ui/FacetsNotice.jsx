import Notice from './Notice.jsx';

/** What a FacetsNotice shows when saving the facets failed. */
export const notSaved = (e) => {
    // This refusal is a whole answer, and the only one that a reload solves.
    const outdated = e.code === 'hof_facets_changed';
    return { type: 'error', text: outdated ? e.message : `Could not save: ${e.message}`, reload: outdated };
};

// A notice about the facets, the same on Facets and in the Playground.
export default function FacetsNotice({ type, text, reload = false }) {
    return (
        <Notice
            type={type}
            action={reload && (
                <button className="hof-btn hof-btn-sm" type="button" onClick={() => window.location.reload()}>
                    Reload
                </button>
            )}
        >
            {text}
        </Notice>
    );
}
