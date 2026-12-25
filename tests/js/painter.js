import { vi } from 'vitest';

/** jsdom has no canvas. This one has a single pixel, and knows the colors as jsdom writes them, oklch() as a gray. */
export function mockPainter() {
    let pixel = [0, 0, 0];
    const rgb = (color) => {
        const parts = color === '#fff' ? [255, 255, 255] : color.match(/[\d.]+/g).map(Number);
        return color.startsWith('oklch') ? Array(3).fill(parts[0] * 255) : parts;
    };
    return vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(() => ({
        fillRect() {
            const [r, g, b, a = 1] = rgb(this.fillStyle);
            pixel = [r, g, b].map((value, i) => value * a * this.globalAlpha + pixel[i] * (1 - a * this.globalAlpha));
        },
        getImageData: () => ({ data: pixel }),
    }));
}
