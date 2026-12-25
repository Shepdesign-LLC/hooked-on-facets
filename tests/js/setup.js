// jsdom misses a handful of DOM APIs the public-runtime modules touch
// during normal use. Stubbing the no-op surface here keeps individual
// tests focused on behavior instead of environment plumbing.

if (typeof Element !== 'undefined' && !Element.prototype.setPointerCapture) {
    Element.prototype.setPointerCapture = function () {};
    Element.prototype.releasePointerCapture = function () {};
    Element.prototype.hasPointerCapture = function () { return false; };
}

// No pictures either: getContext() would only print that it isn't there. A
// browser that keeps the canvas from scripts gives null, too.
if (typeof HTMLCanvasElement !== 'undefined') {
    HTMLCanvasElement.prototype.getContext = () => null;
}

// Node 25+ has a `localStorage` global of its own. It is undefined unless Node
// is started with a storage file, and it hides the working one from jsdom.
if (typeof window !== 'undefined' && !window.localStorage && globalThis.jsdom) {
    Object.defineProperty(globalThis, 'localStorage', {
        configurable: true,
        value: globalThis.jsdom.window.localStorage,
    });
}
