import { request } from '../api.js';

// { available, settings, pretty_urls: { enabled, base, available, warning } }
export const getSeoSettings = () => request('seo-settings');

// Send only what changed: `settings` merges into what is stored, `pretty_urls`
// always needs both `enabled` and `base`. Answers like getSeoSettings().
export const saveSeoSettings = (changes) =>
    request('seo-settings', { method: 'POST', body: JSON.stringify(changes) });
