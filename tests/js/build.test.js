import { describe, expect, it } from 'vitest';
import { build } from 'vite';
import config from '../../vite.config.js';

describe('the build', () => {
    // A plugin lives in /wp-content/plugins/…, on some sites below a folder.
    it('looks for fonts and images next to the stylesheet, not at the root of the site', async () => {
        const { output } = await build({ ...config, configFile: false, logLevel: 'silent', build: { ...config.build, write: false, sourcemap: false } });
        const css = output.filter((file) => file.fileName.endsWith('.css')).map((file) => String(file.source)).join('\n');
        const addresses = [...css.matchAll(/url\(["']?([^"')]+)/g)].map((match) => match[1]).filter((url) => !url.startsWith('data:'));

        expect(addresses.length).toBeGreaterThan(0);
        expect(addresses.filter((url) => !url.startsWith('../'))).toEqual([]);
    });
});
