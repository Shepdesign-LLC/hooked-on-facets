import { useRef, useState } from 'react';
import { saveFacets } from '../api.js';

/** A facet as "New facet" starts it. */
export const blankFacet = (postType = '') => ({
    name: '',
    label: '',
    source: '',
    kind: 'taxonomy',
    display: 'checkbox',
    ...(postType ? { post_type: postType } : {}),
});

const sortKeys = (v) => (v && typeof v === 'object' && !Array.isArray(v)
    ? Object.fromEntries(Object.keys(v).sort().map((k) => [k, sortKeys(v[k])]))
    : v);

// Two facets are the same when they save the same: the order of the keys
// doesn't matter, and PHP sends empty settings as a list.
const print = (f) => JSON.stringify(sortKeys({ ...f, settings: { ...f.settings } }));
const same = (a, b) => a.length === b.length && a.every((f, i) => f === b[i] || print(f) === print(b[i]));

/** Whether this is a new facet nobody has filled in yet. */
export const isBlank = (facet) => same([facet], [blankFacet(facet.post_type)]);

const filled = (facets) => facets.filter((f) => !isBlank(f));

// Says which facet is which while its slug changes. Only this page knows it:
// spreading a facet takes the ID along, but JSON, Object.keys() and
// structuredClone() don't see it. So it is never sent and never counts as a
// change, and a copy of a facet is a new one.
const ID = Symbol('facet');
const withId = (facet, id = facet[ID] || Symbol()) => (facet[ID] === id ? facet : { ...facet, [ID]: id });

/** The same facet in another list, whatever its slug is there. */
export const twin = (facet, facets) => facets.find((f) => f[ID] === facet[ID]);

/** What saving these facets changes on the site. */
const compare = (facets, saved) => {
    const mine = filled(facets);
    const kept = mine.filter((f) => twin(f, saved));
    return {
        edited: kept.filter((f) => print(f) !== print(twin(f, saved))),
        added: mine.filter((f) => !twin(f, saved)),
        deleted: saved.filter((f) => !twin(f, mine)),
        moved: saved.filter((f) => twin(f, mine)).some((f, i) => f[ID] !== kept[i][ID]),
    };
};

// Merges, never replaces: the Playground owns only the deck's own settings and
// must not wipe the rest, such as match. `patches` is keyed by ID.
const withSettings = (facets, patches) => facets.map((f) => (patches.has(f[ID])
    ? { ...f, settings: { ...f.settings, ...patches.get(f[ID]) } }
    : f));

/**
 * The facets being worked on, next to the ones the site has.
 *
 * "Unsaved" is the difference between the two, worked out rather than tracked,
 * so a save, a Discard or a change made by the Playground can't leave it wrong.
 * A facet is the same one in every list by its ID, not by its slug: a new slug
 * that isn't saved yet is not on the site.
 *
 * @param {{ facets: object[], facetsRevision: string }} bootstrap
 */
export default function useFacetList(bootstrap) {
    // facets: the working list. saved: the site's.
    const [lists, setLists] = useState(() => {
        const site = (Array.isArray(bootstrap.facets) ? bootstrap.facets : []).map((f) => withId(f));
        return { facets: site, saved: site };
    });
    const [saving, setSaving] = useState(false);

    // A save answers long after the render that started it, so everything
    // below works from the lists as they are by then.
    const now = useRef(lists);
    const update = (patch) => {
        now.current = { ...now.current, ...patch };
        setLists(now.current);
    };

    const revision = useRef(bootstrap.facetsRevision);
    const running = useRef(Promise.resolve());

    // Saves run one after the other: each has to start from the list and the
    // revision the one before it returned.
    const put = (build, settle) => {
        const run = running.current.then(async () => {
            const sent = build();
            const res = await saveFacets(sent, revision.current);
            revision.current = res.revision;
            // The answer is plain JSON, so a facet is known by the slug it was sent with.
            return settle(res.facets.map((s) => withId(s, sent.find((f) => f.name === s.name)?.[ID])), sent);
        });
        running.current = run.catch(() => {});
        return run;
    };

    /**
     * Save the working list. What changes while it runs stays, unsaved.
     * Resolves with the slug each facet on the site had, and the one it has now.
     */
    const save = async () => {
        setSaving(true);
        try {
            return await put(() => filled(now.current.facets), (site, sent) => {
                const stored = (f) => (sent.includes(f) && twin(f, site)) || f;
                const kept = now.current.saved.filter((f) => twin(f, site));
                update({ facets: now.current.facets.map(stored), saved: site });
                return Object.fromEntries(kept.map((f) => [f.name, twin(f, site).name]));
            });
        } finally {
            setSaving(false);
        }
    };

    /**
     * Save a few settings of facets the site has, keyed by slug. Goes on top
     * of the site's list, never the working one: that would publish edits and
     * deletions nobody has saved. Resolves with the facets the site then has.
     */
    const saveSettings = (patches) => {
        // Look the facets up now: a save that is still running may give one a new slug.
        const wanted = new Map(now.current.saved.filter((f) => patches[f.name]).map((f) => [f[ID], patches[f.name]]));
        return put(() => withSettings(now.current.saved, wanted), (site) => {
            // Take over only the keys saved here; the other settings may hold unsaved edits.
            const taken = new Map(site.filter((f) => wanted.has(f[ID])).map((f) => [
                f[ID],
                Object.fromEntries(Object.keys(wanted.get(f[ID])).map((k) => [k, f.settings[k]])),
            ]));
            update({ facets: withSettings(now.current.facets, taken), saved: site });
            return site;
        });
    };

    return {
        facets: lists.facets,
        saved: lists.saved,
        unsaved: !same(filled(lists.facets), lists.saved),
        changes: compare(lists.facets, lists.saved),
        saving,
        /** The slug a facet has on the site right now, '' while it isn't there. */
        siteSlug: (facet) => twin(facet, lists.saved)?.name || '',
        /** Replace the working list with what `fn` makes of it. */
        change: (fn) => update({ facets: fn(now.current.facets).map((f) => withId(f)) }),
        /** Go back to the facets the site has, and return them. */
        discard: () => {
            update({ facets: now.current.saved });
            return now.current.saved;
        },
        save,
        saveSettings,
    };
}
