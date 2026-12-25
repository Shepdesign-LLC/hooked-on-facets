import { useEffect, useState } from 'react';

/**
 * Counts the tries of a request, for the effect that sends it. What failed is
 * tried again after a save, because then the server answers again: with an
 * expired session you log in and save, and nothing may go on asking for that.
 *
 * @param {string|null} error why the last try failed
 * @param {object[]} saved the facets on the site, a new list after every save
 * @returns {[number, () => void]} the count, and a way to try again by hand
 */
export default function useTries(error, saved) {
    const [tries, setTries] = useState(0);
    const again = () => setTries((n) => n + 1);

    useEffect(() => {
        if (error) again();
    }, [saved]);

    return [tries, again];
}
