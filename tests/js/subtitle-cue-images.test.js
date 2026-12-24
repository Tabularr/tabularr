/**
 * Mirrors: web/assets/js/app/subtitle-cue-images.js
 *
 * Every cue keeps the image it was read from through what a person does to the list, each line of an image
 * stands over its text at the text's own size, and only the images of the rows in the page are asked for.
 */
import {describe, expect, it, vi} from 'vitest';
import {fittingSize, imageLoader, lineScale, pairImages} from 'app/subtitle-cue-images';

const cue = (start, end, from) => ({start, end, text: 'x', from});
const FILE = [cue(1000, 2000, 'a'), cue(3000, 4000, 'b'), cue(5000, 6000, 'c')];
const IMAGES = [{start: 1000, end: 2000}, {start: 3000, end: 4000}, {start: 5000, end: 6000}];

describe('the image of each cue', () => {
    it('is the one that starts with it, however a clock rounded the time', () => {
        expect(pairImages(FILE, FILE, IMAGES)).toEqual([[0], [1], [2]]);
        expect(pairImages([cue(1033, 2000, 'a')], [cue(1033, 2000, 'a')], IMAGES)).toEqual([[0]]);
    });

    it('stays with a cue that was moved, and with both halves of one that was split', () => {
        const moved = [cue(1000, 1400, 'a'), cue(1400, 2000, 'a'), cue(3700, 4700, 'b'), FILE[2]];
        expect(pairImages(moved, FILE, IMAGES)).toEqual([[0], [0], [1], [2]]);
    });

    it('goes to the cue two were merged into, and to none when its cue was deleted', () => {
        expect(pairImages([cue(1000, 4000, 'a'), FILE[2]], FILE, IMAGES)).toEqual([[0, 1], [2]]);
        expect(pairImages([FILE[0], FILE[2]], FILE, IMAGES)).toEqual([[0], [2]]);
    });

    it('is none for a cue the person put in between two others', () => {
        expect(pairImages([FILE[0], cue(2200, 2800, ''), FILE[1]], FILE, IMAGES)).toEqual([[0], [], [1]]);
    });
});

describe('a line of an image', () => {
    it('has capitals as high as those of the text, and is drawn at most 16% wider or narrower', () => {
        const line = [0, 50, 10, 410, 40];
        const plain = lineScale(line, 40, 16);
        expect(plain.down * 40).toBeCloseTo(16 * 0.698, 5);
        expect(plain.across).toBe(plain.down);
        expect(lineScale(line, 40, 16, plain.width * 1.1).width).toBeCloseTo(plain.width * 1.1, 5);
        expect(lineScale(line, 40, 16, plain.width * 2).width).toBeCloseTo(plain.width * 1.16, 5);
        expect(lineScale(line, 40, 16, 1).width).toBeCloseTo(plain.width * 0.86, 5);
    });

    it('is drawn by its own height when its letters are much larger than the usual ones', () => {
        expect(lineScale([0, 120, 0, 300, 100], 40, 16).down * 100).toBeCloseTo(16 * 0.698, 5);
    });

    it('is drawn by its own height when its width shows that its letters are of another size', () => {
        // A disc made this line smaller to fit the picture, and its text is as wide as larger letters are.
        const small = [0, 40, 0, 1000, 30];
        const own = lineScale(small, 30, 16).width;
        expect(lineScale(small, 40, 16, own * 0.98).width).toBeCloseTo(own * 0.98, 5);
        // Small letters alone are low as well, but as wide as the usual ones.
        const low = [10, 40, 0, 200, 40];
        const usual = lineScale(low, 40, 16).width;
        expect(lineScale(low, 40, 16, usual * 1.05).down).toBe(lineScale(low, 40, 16).down);
    });

    it('and its text are drawn smaller when the longer of the two does not fit', () => {
        expect(fittingSize([300, 420], 500, 16, 8)).toBe(16);
        expect(fittingSize([300, 700], 500, 16, 8)).toBe(11.4);
        expect(fittingSize([9000], 500, 16, 8)).toBe(8);
    });
});

describe('asking for images', () => {
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

    it('sends one request at a time for the rows in the page, and none twice', async () => {
        let wanted = [1, 2, 3];
        /** @type {((value: Map<number, object>) => void)[]} */
        const answers = [];
        const load = vi.fn(() => new Promise((resolve) => answers.push(resolve)));
        const shown = vi.fn();
        const loader = imageLoader({load, wanted: () => wanted, shown, failed: vi.fn(), most: 2});
        loader.ask();
        loader.ask();
        await settle();
        expect(load.mock.calls).toEqual([[[1, 2]]]);

        // The person scrolls on while the first ones are on their way.
        wanted = [2, 90, 91];
        loader.ask();
        await settle();
        expect(load).toHaveBeenCalledTimes(1);
        answers[0](new Map([[1, {url: 'one', own: false}], [2, {url: 'two', own: false}]]));
        await settle();
        expect(shown).toHaveBeenCalledWith([1, 2]);
        expect(load.mock.calls[1]).toEqual([[90, 91]]);
        expect(loader.get(2)).toEqual({url: 'two', own: false});

        answers[1](new Map([[90, {url: 'ninety', own: true}]]));
        await settle();
        expect(loader.get(91)).toBeNull();
        expect(load).toHaveBeenCalledTimes(2);
    });

    it('forgets the images shown longest ago, and never one of a row in the page', async () => {
        let wanted = [1, 2];
        const loader = imageLoader({load: async (numbers) => new Map(numbers.map((number) => [number, {url: String(number), own: false}])), wanted: () => wanted, shown: () => {}, failed: () => {}, kept: 3});
        loader.ask();
        await settle();
        wanted = [2, 3, 4];
        loader.ask();
        await settle();
        expect([1, 2, 3, 4].map((number) => loader.get(number)?.url)).toEqual([undefined, '2', '3', '4']);
    });

    it('says that a request failed and asks for nothing more until it is asked again', async () => {
        const failed = vi.fn();
        const load = vi.fn().mockRejectedValueOnce(new Error('away')).mockResolvedValue(new Map([[1, {url: 'one', own: false}]]));
        const loader = imageLoader({load, wanted: () => [1], shown: () => {}, failed});
        loader.ask();
        await settle();
        expect(failed).toHaveBeenCalledTimes(1);
        expect(load).toHaveBeenCalledTimes(1);
        loader.ask();
        await settle();
        expect(loader.get(1)?.url).toBe('one');
    });
});
