/**
 * Tests for builder-modes.js. SetBuilderView, toggleBuilderHamburger,
 * closeBuilderHamburger, syncBuilderDeleteButton.
 *
 * Mirrors: web/assets/js/app/builder-modes.js
 */

import { describe, it, expect, beforeEach } from 'vitest';
import { setBuilderView, toggleBuilderHamburger, closeBuilderHamburger, syncBuilderDeleteButton, withBuilderSaveBusy } from 'app/builder-modes';

describe('setBuilderView()', () => {
    let modal;

    beforeEach(() => {
        modal = document.createElement('dialog');
        modal.id = 'column-builder-modal';
        document.body.appendChild(modal);

        // Reset appState
        window.appState.columnBuilderView = 'default';
        window.appState.filterBuilderView = 'default';
        window.appState.styleBuilderView = 'default';
    });

    afterEach(() => {
        if (modal.parentNode) {
            modal.parentNode.removeChild(modal);
        }
    });

    it('sets data-view attribute on the modal', () => {
        setBuilderView('column', 'export');
        expect(modal.getAttribute('data-view')).toBe('export');
    });

    it('updates appState.columnBuilderView', () => {
        setBuilderView('column', 'templates');
        expect(window.appState.columnBuilderView).toBe('templates');
    });

    it('updates appState.filterBuilderView for filter builder', () => {
        const filterModal = document.createElement('dialog');
        filterModal.id = 'filter-builder-modal';
        document.body.appendChild(filterModal);

        setBuilderView('filter', 'import');
        expect(window.appState.filterBuilderView).toBe('import');

        document.body.removeChild(filterModal);
    });

    it('updates appState.styleBuilderView for style builder', () => {
        const styleModal = document.createElement('dialog');
        styleModal.id = 'style-builder-modal';
        document.body.appendChild(styleModal);

        setBuilderView('style', 'templates');
        expect(window.appState.styleBuilderView).toBe('templates');

        document.body.removeChild(styleModal);
    });

    it('does nothing when modal does not exist', () => {
        document.body.removeChild(modal);
        expect(() => setBuilderView('column', 'export')).not.toThrow();
    });

    it('does nothing for unknown builder key', () => {
        expect(() => setBuilderView('unknown', 'export')).not.toThrow();
    });
});

describe('setBuilderView() focus placement', () => {
    let modal;

    beforeEach(() => {
        modal = document.createElement('dialog');
        modal.id = 'column-builder-modal';
        // Header × first in the DOM, exactly as the real builder markup has it.
        // The hidden preset-id input leads the default region in the real
        // markup, and a hidden Apply button sits in the action row.
        modal.innerHTML = `
            <button class="modal-close" aria-label="Close"></button>
            <div class="shared-builder-default-only">
                <input type="hidden" id="preset-id">
                <button id="apply" hidden></button>
                <input id="default-first">
            </div>
            <div class="shared-builder-export"><button id="export-first"></button></div>
        `;
        document.body.appendChild(modal);
    });

    afterEach(() => {
        modal.remove();
    });

    /** setBuilderView defers the focus to the next frame. */
    const nextFrame = () => new Promise((resolve) => requestAnimationFrame(() => resolve()));

    it('does not park focus on the close button when a builder opens', async () => {
        setBuilderView('column', 'default');
        await nextFrame();
        expect(document.activeElement?.className).not.toBe('modal-close');
    });

    it('focuses the first control of the newly-visible region', async () => {
        setBuilderView('column', 'default');
        await nextFrame();
        expect(document.activeElement?.id).toBe('default-first');
    });

    it('skips controls that cannot take focus rather than losing the focus call', async () => {
        // A type="hidden" input passes :not([hidden]). Focusing it is a silent
        // no-op that would leave focus wherever it already was.
        setBuilderView('column', 'default');
        await nextFrame();
        expect(document.activeElement?.id).not.toBe('preset-id');
        expect(document.activeElement?.id).not.toBe('apply');
    });

    it('follows the switch into the export region', async () => {
        setBuilderView('column', 'export');
        await nextFrame();
        expect(document.activeElement?.id).toBe('export-first');
    });
});

describe('toggleBuilderHamburger()', () => {
    let menu, otherMenu;

    beforeEach(() => {
        menu = document.createElement('div');
        menu.id = 'column-builder-hamburger-menu';
        menu.hidden = true;
        document.body.appendChild(menu);
    });

    afterEach(() => {
        if (menu.parentNode) menu.parentNode.removeChild(menu);
        if (otherMenu && otherMenu.parentNode) otherMenu.parentNode.removeChild(otherMenu);
    });

    it('toggles hidden from true to false', () => {
        toggleBuilderHamburger('column');
        expect(menu.hidden).toBe(false);
    });

    it('toggles hidden from false to true', () => {
        menu.hidden = false;
        toggleBuilderHamburger('column');
        expect(menu.hidden).toBe(true);
    });

    it('closes other hamburger menus when opening', () => {
        otherMenu = document.createElement('div');
        otherMenu.id = 'filter-builder-hamburger-menu';
        otherMenu.hidden = true;
        document.body.appendChild(otherMenu);
        toggleBuilderHamburger('filter');
        expect(otherMenu.hidden).toBe(false);

        toggleBuilderHamburger('column');
        expect(otherMenu.hidden).toBe(true); // other closed
        expect(menu.hidden).toBe(false); // this opened
    });

    it('does nothing when menu does not exist', () => {
        document.body.removeChild(menu);
        expect(() => toggleBuilderHamburger('column')).not.toThrow();
    });

    it('does nothing for unknown builder key', () => {
        expect(() => toggleBuilderHamburger('unknown')).not.toThrow();
    });
});

describe('hamburger menu escapes its scrolling host', () => {
    let scroller, wrap, btn, menu;

    beforeEach(() => {
        // The real shape: menu absolutely positioned inside a wrapper that sits
        // inside .shared-builder-body, an overflow:auto host that clips it.
        scroller = document.createElement('div');
        scroller.className = 'shared-builder-body';
        wrap = document.createElement('div');
        wrap.className = 'shared-builder-hamburger-wrap';
        btn = document.createElement('button');
        btn.className = 'shared-builder-hamburger-btn';
        menu = document.createElement('div');
        menu.id = 'column-builder-hamburger-menu';
        menu.hidden = true;
        wrap.append(btn, menu);
        scroller.appendChild(wrap);
        document.body.appendChild(scroller);
    });

    afterEach(() => {
        scroller.remove();
    });

    it('pins the open menu into a fixed layer, which an overflow clip cannot reach', () => {
        toggleBuilderHamburger('column');
        expect(menu.hidden).toBe(false);
        expect(menu.style.position).toBe('fixed');
    });

    it('returns the menu to the stylesheet position when closed', () => {
        toggleBuilderHamburger('column');
        closeBuilderHamburger('column');
        expect(menu.hidden).toBe(true);
        expect(menu.style.position).toBe('');
        expect(menu.style.top).toBe('');
    });

    it('unpins when the same button toggles it shut', () => {
        toggleBuilderHamburger('column');
        toggleBuilderHamburger('column');
        expect(menu.hidden).toBe(true);
        expect(menu.style.position).toBe('');
    });

    it('stops tracking the anchor once closed', () => {
        toggleBuilderHamburger('column');
        closeBuilderHamburger('column');
        window.dispatchEvent(new Event('resize'));
        expect(menu.style.position).toBe('');
    });

    it('drops the stale tracker when the modal closed without closing the menu', () => {
        toggleBuilderHamburger('column');

        // Closing the whole builder hides the modal; the menu's own hidden flag
        // is flipped without routing through closeBuilderHamburger, so the first
        // open's tracker is still armed when the builder is opened again.
        menu.hidden = true;

        const removed = [];
        const realRemove = window.removeEventListener.bind(window);
        vi.spyOn(window, 'removeEventListener').mockImplementation((type, fn, opts) => {
            removed.push(type);
            realRemove(type, fn, opts);
        });

        toggleBuilderHamburger('column');
        expect(removed).toContain('resize'); // the stale tracker was torn down

        vi.restoreAllMocks();
        closeBuilderHamburger('column');
    });
});

describe('closeBuilderHamburger()', () => {
    let menu;

    beforeEach(() => {
        menu = document.createElement('div');
        menu.id = 'column-builder-hamburger-menu';
        menu.hidden = false;
        document.body.appendChild(menu);
    });

    afterEach(() => {
        if (menu.parentNode) menu.parentNode.removeChild(menu);
    });

    it('sets hidden to true', () => {
        closeBuilderHamburger('column');
        expect(menu.hidden).toBe(true);
    });

    it('does nothing when menu does not exist', () => {
        document.body.removeChild(menu);
        expect(() => closeBuilderHamburger('column')).not.toThrow();
    });

    it('does nothing for unknown builder key', () => {
        expect(() => closeBuilderHamburger('unknown')).not.toThrow();
    });
});

describe('withBuilderSaveBusy()', () => {
    let button;
    let icon;

    beforeEach(() => {
        document.body.innerHTML = '<button class="btn btn--primary" id="style-builder-save-btn">'
            + '<i class="fa-solid fa-floppy-disk button-icon"></i>Save Preset</button>';
        button = document.getElementById('style-builder-save-btn');
        icon = button.querySelector('i');
    });

    it('spins the save icon for the duration of the save', async () => {
        let iconWhileSaving = '';
        let disabledWhileSaving = null;

        await withBuilderSaveBusy('style', async () => {
            iconWhileSaving = icon.className;
            disabledWhileSaving = button.disabled;
        });

        expect(iconWhileSaving).toContain('fa-spin');
        expect(iconWhileSaving).not.toContain('fa-floppy-disk');
        expect(disabledWhileSaving).toBe(true);
    });

    it('puts the button back exactly as it was once the save finishes', async () => {
        await withBuilderSaveBusy('style', async () => {
        });

        expect(icon.className).toBe('fa-solid fa-floppy-disk button-icon');
        expect(button.disabled).toBe(false);
        expect(button.hasAttribute('aria-busy')).toBe(false);
    });

    it('marks the button busy BEFORE the save runs, not after its first await', async () => {
        // The saves open with synchronous work (flushing token inputs, syncing
        // row state). If the spinner were applied inside `run` it would never
        // reach the screen before that work blocked the main thread.
        let busyAtEntry = null;
        await withBuilderSaveBusy('style', async () => {
            busyAtEntry = button.getAttribute('aria-busy');
        });

        expect(busyAtEntry).toBe('true');
    });

    it('restores the button when the save throws, and lets the error through', async () => {
        await expect(withBuilderSaveBusy('style', async () => {
            throw new Error('save failed');
        })).rejects.toThrow('save failed');

        expect(button.disabled).toBe(false);
        expect(icon.className).toBe('fa-solid fa-floppy-disk button-icon');
    });

    it('returns whatever the save returned', async () => {
        await expect(withBuilderSaveBusy('style', async () => 'saved')).resolves.toBe('saved');
    });

    it('runs the save even when the page never paints', async () => {
        // A hidden or backgrounded page does not composite, so its rAF callbacks
        // never fire. Waiting on a painted frame alone would mean a Save clicked
        // there silently never saves. The spinner is a nicety, the save is not.
        const rafs = [];
        const realRaf = globalThis.requestAnimationFrame;
        globalThis.requestAnimationFrame = (cb) => {
            rafs.push(cb);
            return rafs.length;
        };
        try {
            let ran = false;
            await withBuilderSaveBusy('style', async () => {
                ran = true;
            });
            expect(ran).toBe(true);
            // Nothing ever called back. The timeout carried it.
            expect(rafs).toHaveLength(1);
        } finally {
            globalThis.requestAnimationFrame = realRaf;
        }
    });

    it('still runs the save when the builder has no save button on the page', async () => {
        document.body.innerHTML = '';
        let ran = false;

        await withBuilderSaveBusy('style', async () => {
            ran = true;
        });

        expect(ran).toBe(true);
    });
});

describe('syncBuilderDeleteButton()', () => {
    let button;

    beforeEach(() => {
        document.body.innerHTML = '<button class="btn btn--danger" id="filter-builder-delete-btn">Delete Preset</button>';
        button = document.getElementById('filter-builder-delete-btn');
    });

    it("turns a new preset's button into a ghost Discard Draft", () => {
        syncBuilderDeleteButton('filter', 'create');

        expect(button.textContent).toBe('Discard Draft');
        expect(button.classList.contains('btn--ghost')).toBe(true);
        expect(button.classList.contains('btn--danger')).toBe(false);
    });

    it('gives a saved preset the danger Delete Preset back', () => {
        syncBuilderDeleteButton('filter', 'create');
        syncBuilderDeleteButton('filter', 'edit');

        expect(button.textContent).toBe('Delete Preset');
        expect(button.classList.contains('btn--danger')).toBe(true);
        expect(button.classList.contains('btn--ghost')).toBe(false);
    });

    it('does nothing when the builder has no delete button on the page', () => {
        document.body.innerHTML = '';

        expect(() => syncBuilderDeleteButton('style', 'create')).not.toThrow();
    });
});
