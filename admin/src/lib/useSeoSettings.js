import { useEffect, useRef, useState } from 'react';
import { SESSION_EXPIRED } from '../api.js';
import { getSeoSettings, saveSeoSettings } from './seo.js';
import useLeaveQuestion from './useLeaveQuestion.js';

/**
 * The SEO settings, and the changes on their way to the server. App holds them,
 * so a change that isn't saved yet is still there after a look at another
 * screen, and the page asks before it goes away with it.
 *
 * @param {boolean} open whether the screen is the one you see
 */
export default function useSeoSettings(open) {
    const [form, setForm] = useState(null); // { settings, pretty_urls }, as the server sends it
    const [loadError, setLoadError] = useState('');
    const [note, setNote] = useState(null); // { part, type, text, again }

    const stored = useRef(null); // the last answer from the server
    const held = useRef(null); // changes it never saw, because the session had expired
    const queue = useRef(Promise.resolve());
    const waiting = useRef(0);

    const load = () => {
        setLoadError('');
        getSeoSettings()
            .then((res) => { stored.current = res; setForm(res); })
            .catch((e) => setLoadError(e.message));
    };

    // The screen starts over each time it opens, unless a change isn't saved
    // yet. Its note goes when you leave, unless you still have to act on it.
    useEffect(() => {
        if (!open) return undefined;
        if (form === stored.current) {
            stored.current = null;
            setForm(null);
            load();
        }
        return () => setNote((n) => (n?.again ? n : null));
    }, [open]);

    // Shows a change at once and saves it after the ones before it, so a slow
    // save can't undo a newer one. When the last answer is in, the form shows
    // what the server has: a change it refused goes back by itself. One it never
    // saw stays, and goes along with the next.
    const change = (part, patch) => {
        if (waiting.current === 0) setNote(null);
        waiting.current += 1;
        setForm((f) => ({ ...f, [part]: { ...f[part], ...patch } }));

        queue.current = queue.current.then(async () => {
            const changes = { ...held.current, [part]: { ...held.current?.[part], ...patch } };
            const { enabled, base } = stored.current.pretty_urls || {};
            try {
                stored.current = await saveSeoSettings(changes.pretty_urls
                    ? { ...changes, pretty_urls: { enabled, base, ...changes.pretty_urls } }
                    : changes);
                held.current = null;
                setNote((n) => (n?.type === 'error' ? n : { part, type: 'success', text: 'Saved.' }));
            } catch (e) {
                const again = e.code === SESSION_EXPIRED;
                held.current = again ? changes : null;
                setNote({ part, type: 'error', text: `Could not save: ${e.message}`, again });
            }
            waiting.current -= 1;
            if (waiting.current === 0 && !held.current) setForm(stored.current);
        });
    };

    // The form shows a change before the server has it.
    useLeaveQuestion(form !== stored.current);

    return { form, loadError, note, load, change };
}
