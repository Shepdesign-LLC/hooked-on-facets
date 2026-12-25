import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

// The picker behind the swatch image field on the term screens. It has no file
// of its own (SwatchTermFields prints it inline), so read it out of the PHP.
const php = readFileSync(
    resolve(dirname(fileURLToPath(import.meta.url)), '../../src/Admin/SwatchTermFields.php'),
    'utf8'
);
const script = php.match(/<<<'JS'\n([\s\S]*?)\nJS;/)[1].replace('__HOF_STRINGS__', '{}');

// Same shape as SwatchTermFields::render_image_picker(), with an image chosen.
const PICKER = `
    <div data-hof-swatch-picker>
        <input type="hidden" name="hof_swatch_image" value="42" data-hof-swatch-input>
        <div data-hof-swatch-preview><img src="hook.jpg" alt=""></div>
        <button type="button" data-hof-swatch-choose>Choose image</button>
        <button type="button" data-hof-swatch-remove>Remove</button>
    </div>`;

const ADDED = '<wp_ajax><response action="add-tag_9"><term id="9"/></response></wp_ajax>';
const REFUSED = '<wp_ajax><response action="add-tag_0"><taxonomy id="0"><wp_error code="term_exists">A term with that name exists.</wp_error></taxonomy></response></wp_ajax>';

let ajaxComplete = () => {};
const answer = (data, xml) =>
    ajaxComplete({}, { responseXML: new DOMParser().parseFromString(xml, 'text/xml') }, { data });

const $ = (sel) => document.querySelector(sel);
const image = () => ({
    id: $('[data-hof-swatch-input]').value,
    preview: $('[data-hof-swatch-preview]').children.length,
    removable: !$('[data-hof-swatch-remove]').hidden,
});
const CHOSEN = { id: '42', preview: 1, removable: true };
const NONE = { id: '0', preview: 0, removable: false };

beforeAll(() => {
    vi.stubGlobal('wp', { media: vi.fn() });
    vi.stubGlobal('jQuery', () => ({ on: (name, fn) => { if (name === 'ajaxComplete') ajaxComplete = fn; } }));
    new Function(script)();
});

beforeEach(() => {
    document.body.innerHTML = PICKER;
});

describe('the swatch image after "Add new"', () => {
    it('is cleared, so the next term starts without one', () => {
        answer('action=add-tag&taxonomy=pa_color&tag-name=Hook', ADDED);
        expect(image()).toEqual(NONE);
    });

    it('stays when WordPress refuses the term', () => {
        answer('action=add-tag&taxonomy=pa_color&tag-name=Hook', REFUSED);
        expect(image()).toEqual(CHOSEN);
    });

    it('stays when another request finishes', () => {
        answer('action=query-attachments', ADDED);
        answer(undefined, ADDED);
        expect(image()).toEqual(CHOSEN);
    });
});

describe('Remove', () => {
    it('clears the image and hands the focus to Choose image', () => {
        $('[data-hof-swatch-remove]').click();
        expect(image()).toEqual(NONE);
        expect(document.activeElement).toBe($('[data-hof-swatch-choose]'));
    });
});
