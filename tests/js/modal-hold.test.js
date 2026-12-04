/**
 * A dialog holds its top edge while a closed list inside it opens, and lets go once every list
 * in it is closed again or the dialog closes, so it opens centered the next time.
 */
import {afterEach, beforeEach, describe, expect, it} from 'vitest';
import {HELD_CLASS, HELD_TOP, installModalHold, uninstallModalHold} from 'app/modal-hold';

/** Draws a dialog 180 pixels from the backdrop's top, with two closed lists, and a list outside it. */
function drawDialog() {
    document.body.innerHTML = `
        <div class="modal-backdrop" id="backdrop">
            <div class="modal-content" id="content">
                <details id="adds"><summary>What Detailed Adds</summary><p>Cast and crew.</p></details>
                <details id="other"><summary>More</summary><p>More words.</p></details>
            </div>
        </div>
        <details id="outside"><summary>Outside</summary><p>Words.</p></details>`;
    Object.defineProperty(document.getElementById('content'), 'offsetTop', {configurable: true, value: 180});

    return /** @type {HTMLElement} */ (document.getElementById('backdrop'));
}

/**
 * Presses a list's summary, opens or closes the list as a browser does where jsdom does not, and
 * sends the toggle event a browser sends after it. A second toggle event changes nothing.
 */
async function press(id) {
    const details = /** @type {HTMLDetailsElement} */ (document.getElementById(id));
    const wasOpen = details.open;
    details.querySelector('summary')?.click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (details.open === wasOpen) {
        details.open = !wasOpen;
    }
    details.dispatchEvent(new Event('toggle'));

    return details;
}

describe('a dialog holds its top edge while a list inside it opens', () => {
    beforeEach(() => installModalHold());

    afterEach(() => {
        uninstallModalHold();
        document.body.innerHTML = '';
    });

    it('holds the dialog at the distance it stands from the top before the list opens', async () => {
        const backdrop = drawDialog();
        await press('adds');

        expect(backdrop.classList.contains(HELD_CLASS)).toBe(true);
        expect(backdrop.style.getPropertyValue(HELD_TOP)).toBe('180px');
    });

    it('keeps the hold while another list is still open, and lets go when the last one closes', async () => {
        const backdrop = drawDialog();
        await press('adds');
        await press('other');
        await press('adds');
        expect(backdrop.classList.contains(HELD_CLASS)).toBe(true);

        await press('other');
        expect(backdrop.classList.contains(HELD_CLASS)).toBe(false);
        expect(backdrop.style.getPropertyValue(HELD_TOP)).toBe('');
    });

    it('lets go when the dialog closes with a list still open', async () => {
        const backdrop = drawDialog();
        await press('adds');
        backdrop.hidden = true;
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(backdrop.classList.contains(HELD_CLASS)).toBe(false);
    });

    /**
     * A list that makes the dialog taller than the room under its held top would push its
     * buttons past the window's foot, where a centered dialog of that height would still fit, so
     * the hold rises by what the dialog would pass the backdrop's padding at the foot, and no
     * further than the top.
     */
    it.each([
        ['a dialog that grows to 600 pixels rises by the 60 it would pass the foot', 600, '120px'],
        ['a dialog that grows taller than the window rises to the top and no further', 900, '0px'],
        ['a dialog that still fits stays where it was', 500, '180px'],
    ])('%s', async (_name, grown, held) => {
        const backdrop = drawDialog();
        const content = /** @type {HTMLElement} */ (document.getElementById('content'));
        Object.defineProperty(backdrop, 'clientHeight', {configurable: true, value: 768});
        backdrop.style.paddingBottom = '48px';
        content.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 180, bottom: 180 + grown, height: grown});

        await press('adds');

        expect(backdrop.classList.contains(HELD_CLASS)).toBe(true);
        expect(backdrop.style.getPropertyValue(HELD_TOP)).toBe(held);
    });

    it('holds nothing for a list outside a dialog', async () => {
        const backdrop = drawDialog();
        await press('outside');

        expect(backdrop.classList.contains(HELD_CLASS)).toBe(false);
    });
});
