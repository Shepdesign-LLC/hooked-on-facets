// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';

// The block editor script ships as written, without a build, so the test runs
// the file itself against a stand-in for the wp.* globals.
const source = readFileSync('integrations/gutenberg/blocks/facet/index.js', 'utf8');

const ServerSideRender = () => null;

function edit(attributes, setAttributes = () => {}) {
    let block;
    const wp = {
        element: { createElement: (type, props, ...children) => ({ type, props: props || {}, children }) },
        i18n: { __: (text) => text },
        blocks: { registerBlockType: (name, settings) => { block = settings; } },
        blockEditor: { useBlockProps: () => ({}), InspectorControls: 'InspectorControls' },
        components: { TextControl: 'TextControl', PanelBody: 'PanelBody' },
        serverSideRender: ServerSideRender,
    };
    new Function('window', source)({ wp });
    return block.edit({ attributes, setAttributes });
}

const find = (node, type) => {
    if (!node?.children) return undefined;
    return node.type === type ? node : node.children.map((child) => find(child, type)).find(Boolean);
};

const text = (node) => (typeof node === 'string' ? node : (node?.children || []).map(text).join(' '));

describe('Hooked Facet block', () => {
    const wide = { facetName: 'brand', align: 'wide', anchor: 'shop', className: 'sale', style: { spacing: { margin: { top: '2rem' } } } };

    it('asks the server for the facet only, so spacing and alignment are drawn once', () => {
        expect(find(edit(wide), ServerSideRender).props.attributes).toEqual({ facetName: 'brand', isPreview: true });
    });

    it('does not fetch the preview again when nothing about the facet changed', () => {
        const before = find(edit(wide), ServerSideRender).props;
        const after = find(edit({ ...wide, className: 'sale big' }), ServerSideRender).props;
        // ServerSideRender compares its props by value, and two functions never match.
        expect(after).toEqual(before);
    });

    it('asks for a slug before there is one, and says where to find it', () => {
        const view = edit({ facetName: '' });
        expect(find(view, ServerSideRender)).toBeUndefined();
        expect(text(view)).toContain('Set a facet slug in the sidebar');
        expect(find(view, 'TextControl').props.help).toContain('Facets screen');
        expect(find(view, 'TextControl').props.help).not.toContain('HOF');
    });

    it('keeps only what a slug can hold', () => {
        const setAttributes = vi.fn();
        find(edit({ facetName: '' }, setAttributes), 'TextControl').props.onChange('Shop Brand!');
        expect(setAttributes).toHaveBeenCalledWith({ facetName: 'shopbrand' });
    });
});
