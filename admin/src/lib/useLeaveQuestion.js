import { useEffect } from 'react';

/** The browser asks before the page goes away while something on it isn't saved. */
export default function useLeaveQuestion(unsaved) {
    useEffect(() => {
        if (!unsaved) return undefined;
        const ask = (e) => e.preventDefault();
        window.addEventListener('beforeunload', ask);
        return () => window.removeEventListener('beforeunload', ask);
    }, [unsaved]);
}
