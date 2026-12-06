/**
 * Tests for tooltip-edge.js. Viewport clamping math.
 *
 * Mirrors: web/assets/js/app/tooltip-edge.js
 *
 * The repositionTooltip function does layout math that requires
 * getBoundingClientRect() and offsetWidth. We test the clamping
 * logic in isolation.
 */

import {beforeEach, describe, it, expect, vi} from 'vitest';
import {confirmAsk} from 'app/confirm';
import {glueTooltipTexts, initTooltipChips} from 'app/tooltip-edge';

// Clamping math (extracted from repositionTooltip)

const MARGIN = 8;

/**
 * Compute the clamped left offset for a tooltip given chip + tooltip geometry.
 * Extracted from repositionTooltip in tooltip-edge.js.
 *
 * @param {number} chipLeft     chip.getBoundingClientRect().left
 * @param {number} chipWidth    chip.getBoundingClientRect().width
 * @param {number} tooltipWidth tooltip.offsetWidth
 * @param {number} viewportW    document.documentElement.clientWidth
 * @returns {{clampedLeft: number, offsetFromChip: number}}
 */
function computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW) {
    // Desired: center the tooltip on the chip.
    const desiredLeft = chipLeft + chipWidth / 2 - tooltipWidth / 2;

    // Clamp to viewport with MARGIN.
    const minLeft = MARGIN;
    const maxLeft = viewportW - tooltipWidth - MARGIN;
    const clampedLeft = Math.max(minLeft, Math.min(maxLeft, desiredLeft));

    const offsetFromChip = clampedLeft - chipLeft;

    return { clampedLeft, offsetFromChip };
}

describe('computeTooltipPosition()', () => {
    it('centers tooltip on chip when there is room', () => {
        const viewportW = 1920;
        const chipLeft = 500;
        const chipWidth = 100;
        const tooltipWidth = 200;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Centered: 500 + 50 - 100 = 450
        expect(result.clampedLeft).toBe(450);
        expect(result.offsetFromChip).toBe(-50);
    });

    it('clamps to left margin when too far left', () => {
        const viewportW = 1920;
        const chipLeft = -50;  // off-screen left
        const chipWidth = 40;
        const tooltipWidth = 200;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Desired would be -50 + 20 - 100 = -130, clamped to MARGIN (8)
        expect(result.clampedLeft).toBe(MARGIN);
    });

    it('clamps to right margin when too far right', () => {
        const viewportW = 1024;
        const chipLeft = 900;
        const chipWidth = 120;
        const tooltipWidth = 200;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Desired: 900 + 60 - 100 = 860
        // Max: 1024 - 200 - 8 = 816
        expect(result.clampedLeft).toBe(816);
    });

    it('handles zero-width tooltip gracefully (maxLeft < minLeft)', () => {
        const viewportW = 800;
        const chipLeft = 100;
        const chipWidth = 50;
        const tooltipWidth = 800; // wider than viewport

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // maxLeft = 800 - 800 - 8 = -8, clamped to minLeft (8) = 8
        expect(result.clampedLeft).toBe(8);
    });

    it('returns offset 0 when chip is at left edge and tooltip fits', () => {
        const viewportW = 1920;
        const chipLeft = 0;
        const chipWidth = 60;
        const tooltipWidth = 100;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Desired: 0 + 30 - 50 = -20, clamped to 8
        expect(result.clampedLeft).toBe(MARGIN);
        expect(result.offsetFromChip).toBe(MARGIN);
    });

    it('handles chip at right edge of viewport', () => {
        const viewportW = 1024;
        const chipLeft = 984; // right edge
        const chipWidth = 40;
        const tooltipWidth = 120;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Desired: 984 + 20 - 60 = 944
        // Max: 1024 - 120 - 8 = 896
        expect(result.clampedLeft).toBe(896);
    });

    it('works with realistic values (small chip, narrow viewport)', () => {
        const viewportW = 375; // mobile
        const chipLeft = 300;
        const chipWidth = 60;
        const tooltipWidth = 150;

        const result = computeTooltipPosition(chipLeft, chipWidth, tooltipWidth, viewportW);

        // Desired: 300 + 30 - 75 = 255
        // Max: 375 - 150 - 8 = 217
        expect(result.clampedLeft).toBe(217);
    });
});

describe('tooltip chip interactions', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="outside"></div>
            <span class="chip-tooltip-host">
                <span class="chip-tooltip" aria-hidden="true">
                    <a data-temp-filter href="/media?value=AV1">AV1</a>
                    <span class="popup-filler">Details</span>
                </span>
            </span>
        `;
        const tooltip = document.querySelector('.chip-tooltip');
        Object.defineProperty(tooltip, 'offsetWidth', {configurable: true, value: 200});
        Object.defineProperty(document.documentElement, 'clientHeight', {configurable: true, value: 720});
        vi.spyOn(tooltip, 'getBoundingClientRect').mockReturnValue({top: 100});
        initTooltipChips();
    });

    it('pins the tooltip open when the chip is clicked', () => {
        const chip = document.querySelector('.chip-tooltip-host');
        const tooltip = document.querySelector('.chip-tooltip');

        chip.click();

        expect(chip.classList.contains('is-open')).toBe(true);
        expect(chip.getAttribute('aria-expanded')).toBe('true');
        expect(tooltip.getAttribute('aria-hidden')).toBe('false');
        expect(tooltip.style.maxHeight).toBe('612px');
    });

    it('closes a pinned tooltip on an outside click or Escape', () => {
        const chip = document.querySelector('.chip-tooltip-host');
        chip.click();

        document.getElementById('outside').click();
        expect(chip.classList.contains('is-open')).toBe(false);
        expect(chip.querySelector('.chip-tooltip').style.maxHeight).toBe('');

        chip.click();
        document.dispatchEvent(new KeyboardEvent('keydown', {bubbles: true, key: 'Escape'}));
        expect(chip.classList.contains('is-open')).toBe(false);
    });

    it('toggles a focused chip from the keyboard', () => {
        const chip = document.querySelector('.chip-tooltip-host');

        chip.dispatchEvent(new KeyboardEvent('keydown', {bubbles: true, key: 'Enter'}));

        expect(chip.classList.contains('is-open')).toBe(true);
        expect(chip.getAttribute('tabindex')).toBe('0');
    });

    it('allows popup links to reach delegated document click handlers', () => {
        const delegatedClick = vi.fn((event) => event.preventDefault());
        document.addEventListener('click', delegatedClick, {once: true});
        const link = document.querySelector('[data-temp-filter]');

        link.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        expect(delegatedClick).toHaveBeenCalledOnce();
        expect(delegatedClick.mock.calls[0][0].target).toBe(link);
    });

    it('keeps clicks on non-interactive popup content away from the containing row', () => {
        const rowClick = vi.fn();
        const chip = document.querySelector('.chip-tooltip-host');
        const filler = document.querySelector('.popup-filler');
        chip.parentElement.addEventListener('click', rowClick);

        filler.click();

        expect(rowClick).not.toHaveBeenCalled();
    });
});

// A pinned tooltip must survive a viewport resize (regression)
//
// repositionTooltip() bakes the viewport size into inline `left` and
// `max-height` values. A pinned tooltip stays open across a window resize, so
// both go stale: a popup opened in a tall window kept its old height and hung
// past the new viewport bottom, with the overflow unreachable (it is absolutely
// positioned, so the page cannot scroll to it). Observed on the source-detail
// popups, whose 34rem cap was moved out of CSS onto this inline value.
describe('a pinned tooltip on window resize', () => {
    /** @type {HTMLElement} */ let chip;
    /** @type {HTMLElement} */ let tooltip;

    /** @param {number} height @param {number} width */
    function setViewport(height, width) {
        Object.defineProperty(document.documentElement, 'clientHeight', {configurable: true, value: height});
        Object.defineProperty(document.documentElement, 'clientWidth', {configurable: true, value: width});
    }

    beforeEach(() => {
        document.body.innerHTML = `
            <span class="chip-tooltip-host">
                <span class="chip-tooltip" aria-hidden="true">Info</span>
            </span>
        `;
        chip = document.querySelector('.chip-tooltip-host');
        tooltip = document.querySelector('.chip-tooltip');
        Object.defineProperty(tooltip, 'offsetWidth', {configurable: true, value: 700});
        // The chip sits at x=577; the tooltip's top edge lands 226px down.
        vi.spyOn(chip, 'getBoundingClientRect').mockReturnValue({left: 577, width: 51});
        vi.spyOn(tooltip, 'getBoundingClientRect').mockReturnValue({top: 226});
        setViewport(720, 1280);
        initTooltipChips();
    });

    it('re-clamps the height so the popup cannot hang past a shortened viewport', () => {
        chip.click();
        // 720 - 226 - 8 = 486
        expect(tooltip.style.maxHeight).toBe('486px');

        setViewport(340, 1280);
        window.dispatchEvent(new Event('resize'));

        // 340 - 226 - 8 = 106, without the re-clamp this stayed at 486px and
        // the popup's bottom sat 152px below the viewport.
        expect(tooltip.style.maxHeight).toBe('106px');
        expect(226 + parseFloat(tooltip.style.maxHeight)).toBeLessThanOrEqual(340);
    });

    it('re-clamps the horizontal offset so the popup cannot run off a narrowed viewport', () => {
        chip.click();
        // Centered: 577 + 25.5 - 350 = 252.5, offset from the chip = -324.5
        expect(tooltip.style.left).toBe('-324.5px');

        setViewport(720, 760);
        window.dispatchEvent(new Event('resize'));

        // maxLeft = 760 - 700 - 8 = 52, so the offset from the chip is 52 - 577.
        expect(tooltip.style.left).toBe('-525px');
        expect(577 + parseFloat(tooltip.style.left) + 700).toBeLessThanOrEqual(760);
    });

    it('leaves closed tooltips alone on resize', () => {
        setViewport(340, 1280);
        window.dispatchEvent(new Event('resize'));

        expect(chip.classList.contains('is-open')).toBe(false);
        expect(tooltip.style.maxHeight).toBe('');
        expect(tooltip.style.left).toBe('');
    });
});

// Stacked confirm dialog owns Escape (regression)
//
// A confirm dialog opened over a pinned tooltip is the top layer on
// app/escape-layers. The first Escape cancels the confirm and nothing else,
// and the next one closes the tooltip.
describe('Escape with a confirm dialog open', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <span class="chip-tooltip-host" tabindex="0">
                <span class="chip-tooltip" aria-hidden="true">Info</span>
            </span>
        `;
        const tooltip = document.querySelector('.chip-tooltip');
        Object.defineProperty(tooltip, 'offsetWidth', {configurable: true, value: 200});
        initTooltipChips();
    });

    it('closes the confirm first and the pinned tooltip on the next press', async () => {
        const chip = document.querySelector('.chip-tooltip-host');
        chip.click();
        expect(chip.classList.contains('is-open')).toBe(true);

        const answer = confirmAsk({title: 'Remove the tag?'});
        document.querySelector('.confirm-backdrop button')?.focus();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {bubbles: true, key: 'Escape'}));
        expect((await answer).confirmed).toBe(false);
        expect(chip.classList.contains('is-open')).toBe(true);

        document.body.dispatchEvent(new KeyboardEvent('keydown', {bubbles: true, key: 'Escape'}));
        expect(chip.classList.contains('is-open')).toBe(false);
        expect(document.activeElement).toBe(chip);
    });
});

describe('glueTooltipTexts()', () => {
    /** A value that wraps in a table cell keeps its last two words together, and a short one stays as it is. */
    it('holds the last two words of each text in a chip tooltip together', () => {
        document.body.innerHTML = `<span class="chip-tooltip"><table class="chip-tooltip-table chip-tooltip-table--wrap"><tbody>
            <tr><td class="chip-tooltip-label">Episode</td><td class="chip-tooltip-num">The One Where Ross Finds Out</td></tr>
            <tr><td class="chip-tooltip-label">Aired On</td><td class="chip-tooltip-num">May 2</td></tr></tbody></table></span>`;
        const tooltip = /** @type {HTMLElement} */ (document.querySelector('.chip-tooltip'));

        glueTooltipTexts(tooltip);
        glueTooltipTexts(tooltip);

        const values = [...tooltip.querySelectorAll('td')].map((cell) => cell.textContent);
        expect(values).toEqual(['Episode', 'The One Where Ross Finds\u00a0Out', 'Aired On', 'May 2']);
    });
});
