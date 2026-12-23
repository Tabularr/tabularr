/**
 * Tests for combobox.js. CreateComboBox, getCombobox, getComboboxFromElement.
 *
 * Mirrors: web/assets/js/app/combobox.js
 */

import { describe, it, expect, afterEach, vi } from 'vitest';
import { createComboBox, getCombobox, getComboboxFromElement, initComboboxAuto } from 'app/combobox';

describe('createComboBox()', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('returns an API object with expected methods', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        });

        expect(cb).toBeDefined();
        expect(typeof cb.getValue).toBe('function');
        expect(typeof cb.setValue).toBe('function');
        expect(typeof cb.setOptions).toBe('function');
        expect(typeof cb.setDisabled).toBe('function');
        expect(typeof cb.subscribe).toBe('function');
        expect(typeof cb.destroy).toBe('function');
    });

    /**
     * A combobox's text is often a name, such as a library's, and the field cannot hold isolate
     * marks, so it reads in the direction of its own first letter.
     */
    /** A page that shows counts in a menu reads them again as the menu opens, on this event, because they may have changed since the menu was drawn. */
    it('tells its container each time its menu opens, and not while it stays open', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const opened = vi.fn();
        container.addEventListener('combobox-open', opened);
        const cb = createComboBox({container, options: [{value: 'a', label: 'Option A'}], selectedValue: 'a'});

        cb.open();
        cb.open();
        expect(opened).toHaveBeenCalledTimes(1);

        cb.close();
        cb.open();
        expect(opened).toHaveBeenCalledTimes(2);
    });

    it('takes the direction of its text from the text itself', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({container, options: [{value: 'a', label: 'סדרות'}], selectedValue: 'a'});

        const input = container.querySelector('.combobox-input');
        expect(input.getAttribute('dir')).toBe('auto');
        expect(input.value).toBe('סדרות');
    });

    /**
     * WebKit resets every autocomplete="off" input to its default value when Back restores a
     * page from the back-forward cache, as a form reset does, so each dropdown read empty.
     */
    it('keeps its text through a reset to the default value', () => {
        const form = document.createElement('form');
        container = document.createElement('div');
        form.appendChild(container);
        document.body.appendChild(form);
        const cb = createComboBox({
            container, name: 'theme', selectedValue: 'light',
            options: [{value: 'light', label: 'Light'}, {value: 'dark', label: 'Dark'}],
        });
        const input = container.querySelector('.combobox-input');
        const hidden = container.querySelector('input[type="hidden"]');

        form.reset();
        expect(input.value).toBe('Light');

        cb.setValue('dark');
        form.reset();
        expect(input.value).toBe('Dark');
        expect(hidden.value).toBe('dark');
        form.remove();
    });

    it('keeps the custom button label separate from option labels and form identity', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({
            container, options: [{value: '__none__', label: 'No preset'}, {value: '7', label: 'Hide extras'}],
            selectedValue: '7', title: 'Filters', name: 'filter_preset_id',
            buttonLabel: {primary: 'Hide extras', secondary: 'Task results', tooltip: 'Task results: Job #12'},
        });
        const input = container.querySelector('.combobox-input');
        expect(input.value).toBe('Hide extras');
        expect(container.querySelector('.combobox-summary').textContent).toBe('Task results');
        expect(container.querySelector('.combobox-summary').title).toBe('Task results: Job #12');
        expect(container.querySelector('.combobox').hasAttribute('title')).toBe(false);
        expect(container.querySelector('.combobox-menu').getAttribute('data-tooltip')).toBe('');
        expect(container.querySelector('.combobox-menu').parentElement.closest('[title]')).toBeNull();
        expect(container.querySelector('input[type="hidden"]').value).toBe('7');
        expect(cb.getOptions().map((option) => option.label)).toEqual(['No preset', 'Hide extras']);
        cb.setButtonLabel({primary: '', secondary: 'Search', tooltip: 'Search: kingdom'});
        expect(input.value).toBe('Search');
        expect(input.title).toBe('Search: kingdom');
        expect(cb.getValue()).toBe('7');
        expect(container.querySelector('.combobox-summary').hidden).toBe(true);
        cb.setButtonLabel(null);
        expect(input.value).toBe('Hide extras');
        expect(input.hasAttribute('aria-label')).toBe(false);
        cb.destroy();
    });

    it('hydrates a separate button label from server configuration', () => {
        container = document.createElement('div');
        container.id = 'button-label-test';
        container.dataset.combo = JSON.stringify({
            options: [{value: '__none__', label: 'No preset'}], value: '__none__',
            buttonLabel: {primary: '', secondary: 'Task results'},
        });
        document.body.appendChild(container);
        initComboboxAuto(container.parentElement);
        expect(container.querySelector('.combobox-input').value).toBe('Task results');
        expect(container.querySelector('.combobox').classList.contains('combobox--muted-label')).toBe(true);
        expect(getCombobox('button-label-test').getValue()).toBe('__none__');
        getCombobox('button-label-test').destroy();
    });

    it('marks the wrapper active while the value narrows away from neutralValue', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: '__all__', label: 'All Libraries' },
                { value: '1', label: 'Movies' },
            ],
            selectedValue: '__all__',
            neutralValue: '__all__',
        });
        const wrapper = cb.getElement();

        expect(wrapper.classList.contains('is-active')).toBe(false);
        expect(container.hasAttribute('data-combo-narrowing')).toBe(false);
        cb.setValue('1');
        expect(wrapper.classList.contains('is-active')).toBe(true);
        expect(container.hasAttribute('data-combo-narrowing')).toBe(true);
        cb.setValue('__all__', true);
        expect(wrapper.classList.contains('is-active')).toBe(false);
        expect(container.hasAttribute('data-combo-narrowing')).toBe(false);
    });

    it('treats an empty multi-select as neutral', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: '__all__', label: 'All Libraries' },
                { value: '1', label: 'Movies' },
                { value: '2', label: 'Shows' },
            ],
            selectedValue: ['1', '2'],
            multiSelect: true,
            clearValue: '__all__',
            neutralValue: '__all__',
        });
        const wrapper = cb.getElement();

        expect(wrapper.classList.contains('is-active')).toBe(true);
        cb.setValue([]);
        expect(wrapper.classList.contains('is-active')).toBe(false);
    });

    it('leaves the active class alone without a neutralValue', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [{ value: 'a', label: 'Option A' }, { value: 'b', label: 'Option B' }],
            selectedValue: 'b',
            className: 'combobox--flat',
        });

        expect(cb.getElement().classList.contains('is-active')).toBe(false);
    });

    it('getValue() returns the initial selectedValue', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        });

        expect(cb.getValue()).toBe('a');
    });

    it('exposes the full selected label on the trigger', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'short', label: 'Short' },
                { value: 'long', label: 'A much longer field label' },
            ],
            selectedValue: 'long',
        });

        expect(container.querySelector('.combobox-input').title).toBe('A much longer field label');
        cb.setValue('short');
        expect(container.querySelector('.combobox-input').title).toBe('Short');
    });

    it('writes its value before the wrapper joins the page and no option until it opens', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        let attached = null;
        container.appendChild = (node) => {
            attached = {
                value: node.querySelector('.combobox-input').value,
                options: node.querySelectorAll('.combobox-option').length,
            };
            return HTMLElement.prototype.appendChild.call(container, node);
        };

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'b',
            name: 'choice',
        });

        expect(attached).toEqual({ value: 'Option B', options: 0 });
        cb.open();
        expect(container.querySelectorAll('.combobox-option')).toHaveLength(2);
        cb.close();
        expect(container.querySelector('input[name="choice"]').value).toBe('b');
    });

    it('getValue() returns array for multiSelect', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: ['a', 'b'],
            multiSelect: true,
        });

        const val = cb.getValue();
        expect(Array.isArray(val)).toBe(true);
        expect(val).toContain('a');
        expect(val).toContain('b');
    });

    it('preserves a programmatic multi-select order change', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                {value: 'a', label: 'Option A'},
                {value: 'b', label: 'Option B'},
            ],
            selectedValue: ['a', 'b'],
            multiSelect: true,
        });

        cb.setValue(['b', 'a'], true);

        expect(cb.getValue()).toEqual(['b', 'a']);
    });

    it('setValue() updates the value silently with silent=true', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        });

        cb.setValue('b', true);
        expect(cb.getValue()).toBe('b');
    });

    it('renders the hidden input when name is provided', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: 'a', label: 'Option A' }],
            selectedValue: 'a',
            name: 'test_field',
        });

        const hiddenInput = container.querySelector('input[type="hidden"]');
        expect(hiddenInput).not.toBeNull();
        expect(hiddenInput.name).toBe('test_field');
    });

    it('renders a footer link with button styling when href is provided', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{value: 'a', label: 'Option A'}],
            selectedValue: 'a',
            footerButton: {label: 'Edit Libraries…', href: '/settings/libraries'},
        });

        const footer = container.querySelector('a.combobox-menu__footer-btn');
        expect(footer).not.toBeNull();
        expect(footer.getAttribute('href')).toBe('/settings/libraries');
        expect(footer.textContent).toBe('Edit Libraries…');
        expect(footer.getAttribute('data-action')).toBeNull();
    });

    describe('footer toggle', () => {
        function buildWithToggle(checked) {
            container = document.createElement('div');
            document.body.appendChild(container);
            return createComboBox({
                container,
                options: [{value: 'movie', label: 'Movies'}, {value: 'person', label: 'People'}],
                selectedValue: ['movie'],
                multiSelect: true,
                name: 'types',
                footerToggle: {label: 'Clear filters on search', checked, action: 'test.toggle', title: 'Clears all filters.'},
            });
        }

        it('renders a checkbox row under a divider, outside the options', () => {
            buildWithToggle(true);

            const row = container.querySelector('label.combobox-menu__footer-toggle');
            const box = row.querySelector('input[type="checkbox"]');
            expect(box.checked).toBe(true);
            expect(box.getAttribute('data-action-change')).toBe('test.toggle');
            expect(row.getAttribute('data-tooltip')).toBe('Clears all filters.');
            expect(row.textContent).toBe('Clear filters on search');
            expect(row.querySelector('i')).toBeNull();
            expect(row.previousElementSibling?.classList.contains('menu-sep')).toBe(true);
            expect(row.closest('.combobox-menu__options')).toBeNull();
        });

        it('flips on a click without touching the value or closing the menu', () => {
            const api = buildWithToggle(true);
            api.open();
            const row = container.querySelector('label.combobox-menu__footer-toggle');

            row.click();

            expect(row.querySelector('input').checked).toBe(false);
            expect(api.getValue()).toEqual(['movie']);
            expect(container.querySelector('input[name="types"]').value).toBe('movie');
            expect(container.querySelector('.combobox-menu').hidden).toBe(false);
        });

        it('takes a state from setFooterToggle without running anything', () => {
            const api = buildWithToggle(false);

            api.setFooterToggle(true);

            expect(container.querySelector('.combobox-menu__footer-toggle > input').checked).toBe(true);
        });
    });

    it('renders the trigger button', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: 'a', label: 'Option A' }],
            selectedValue: 'a',
        });

        const trigger = container.querySelector('.combobox-toggle');
        expect(trigger).not.toBeNull();
    });

    it('destroy() removes the combobox from the registry', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [{ value: 'a', label: 'Option A' }],
            selectedValue: 'a',
            registryId: 'test-combo-destroy',
        });

        expect(getCombobox('test-combo-destroy')).toBe(cb);
        cb.destroy();
        expect(getCombobox('test-combo-destroy')).toBeNull();
    });

    it('subscribe() receives value changes', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        });

        let receivedValue = null;
        cb.subscribe((v) => { receivedValue = v; });

        // setValue without silent should trigger subscribers
        cb.setValue('b');
        expect(receivedValue).toBe('b');
    });

    it('setDisabled() disables the trigger', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [{ value: 'a', label: 'Option A' }],
            selectedValue: 'a',
        });

        cb.setDisabled(true);
        const trigger = container.querySelector('.combobox-toggle');
        expect(trigger.disabled).toBe(true);

        cb.setDisabled(false);
        expect(trigger.disabled).toBe(false);
    });
});

describe('getCombobox()', () => {
    it('returns null for unknown registry id', () => {
        expect(getCombobox('nonexistent-registry-id')).toBeNull();
    });
});

describe('getComboboxFromElement()', () => {
    it('returns null for an element not inside a combobox', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        expect(getComboboxFromElement(el)).toBeNull();
        document.body.removeChild(el);
    });
});

describe('option title attribute (empty-field hints)', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('renders an escaped title="" on an option button when title is set', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A', title: 'No data <here>' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        }).open();

        const withTitle = container.querySelector('.combobox-option[data-value="a"]');
        const without = container.querySelector('.combobox-option[data-value="b"]');
        expect(withTitle.getAttribute('data-tooltip')).toBe('No data <here>');
        expect(without.hasAttribute('title')).toBe(false);
    });

    // The combobox owns the escaping of a label, so a caller passes plain text. A caller
    // that pre-escaped its label shipped `Scan &amp;amp; Update` to the screen, because
    // the label is escaped here on the way into innerHTML and the trigger is an <input>
    // whose value is never HTML. Both readings below are the plain string.
    it('escapes an ampersand in a label exactly once', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [
                { value: 'scan-and-update', label: 'Scan & Update' },
                { value: 'scan', label: 'Scan' },
            ],
            selectedValue: 'scan-and-update',
        }).open();

        const option = container.querySelector('.combobox-option[data-value="scan-and-update"]');
        const label = option.querySelector('.menu-item-label');
        expect(label.textContent).toBe('Scan & Update');
        expect([...label.children].map((child) => child.tagName)).toEqual(["BDI"]);
        expect(label.firstElementChild.children.length).toBe(0);
        expect(container.querySelector('input.combobox-input').value).toBe('Scan & Update');
    });

    // Markup in a label is text, which is the other half of the escaping contract above.
    // An unescaped label would make `<b>` an element and drop it from textContent.
    it('renders markup in a label as text rather than as an element', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: 'a', label: 'A & <b>B</b>' }],
            selectedValue: 'a',
        }).open();

        const label = container.querySelector('.menu-item-label');
        expect(label.textContent).toBe('A & <b>B</b>');
        expect([...label.children].map((child) => child.tagName)).toEqual(["BDI"]);
        expect(label.firstElementChild.children.length).toBe(0);
    });
});

describe('option icons and separators', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('renders image icons with their own hover title and separators', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                {value: 'servarr', label: 'Servarr File', icon: {logo: 'servarr', title: 'Servarr metadata'}, separator: true},
                {value: 'plex', label: 'Plex File', icon: {logo: 'plex', title: 'Plex metadata'}},
            ],
            selectedValue: 'servarr',
        });

        cb.open();

        const icon = container.querySelector('.combobox-option[data-value="servarr"] span.logo.menu-item-icon');
        expect(icon.dataset.logo).toBe('servarr');
        expect(icon.getAttribute('data-tooltip')).toBe('Servarr metadata');
        expect(container.querySelectorAll('.menu-sep')).toHaveLength(1);
    });

    it.each([[null, 1], [{label: 'Edit Style Presets'}, 2]])('ends a list with no separator, before a footer too', (footerButton, count) => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{value: '__all__', label: 'All Styles'}, {value: '__none__', label: 'None'}],
            selectedValue: '__none__',
            separators: ['__all__', '__none__'],
            footerButton,
        }).open();

        expect(container.querySelectorAll('.menu-sep')).toHaveLength(count);
    });
});

describe('option descriptions and groups', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('draws a description under its label and heads each group', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        const cb = createComboBox({
            container,
            options: [
                {value: '', label: 'Task Defaults'},
                {value: '4', label: 'Standard', description: 'Repairs <only>.', group: 'Built-in'},
                {value: '5', label: 'One Line', group: 'Built-in'},
                {value: '9', label: 'Mine'},
            ],
            selectedValue: '',
        });

        cb.open();

        const menu = container.querySelector('.combobox-menu__options') || container.querySelector('.combobox-menu');
        const parts = Array.from(menu.children).map((el) => el.classList.contains('menu-heading')
            ? 'heading:' + el.textContent
            : (el.classList.contains('menu-sep') ? 'sep' : 'option:' + el.dataset.value));
        // A heading after other options has a line above it, so its group reads as a section of its own.
        expect(parts).toEqual(['option:', 'sep', 'heading:Built-in', 'option:4', 'option:5', 'sep', 'option:9']);

        const described = container.querySelector('.combobox-option[data-value="4"]');
        expect(described.classList.contains('menu-item--described')).toBe(true);
        expect(described.querySelector('.menu-item-label > .menu-item-description').textContent).toBe('Repairs <only>.');
        expect(container.querySelector('.combobox-option[data-value="5"]').classList.contains('menu-item--described')).toBe(false);
        expect(container.querySelector('.combobox-option[data-value="4"] .menu-item-label').firstChild.textContent).toBe('Standard');
    });

    /**
     * A preset's description follows the preset descriptions setting of the Media Table
     * settings page. Where the setting hides it, the description is the option's hover text,
     * Tabularr's own tooltip rather than a title attribute.
     */
    describe.each([
        ['automatic', 'toolbar', false],
        ['automatic', 'menu', true],
        ['automatic', 'builder', false],
        ['show', 'builder', true],
        ['show', 'toolbar', true],
        ['show', 'menu', true],
        ['hide', 'toolbar', false],
        ['hide', 'menu', false],
    ])('with preset descriptions set to %s, in a %s menu', (mode, place, shown) => {
        afterEach(() => {
            delete window.mediaUiBootstrap.presetMenuDescriptions;
        });

        it(shown ? 'draws the description under the name' : 'shows the description on hover only', () => {
            window.mediaUiBootstrap = window.mediaUiBootstrap || {};
            window.mediaUiBootstrap.presetMenuDescriptions = mode;
            container = document.createElement('div');
            document.body.appendChild(container);

            createComboBox({
                container,
                options: [{value: '4', label: 'Audio', description: 'Shows the audio.', presetDescription: place}],
                selectedValue: '',
            }).open();

            const option = container.querySelector('.combobox-option[data-value="4"]');
            expect(option.classList.contains('menu-item--described')).toBe(shown);
            expect(option.querySelector('.menu-item-description')?.textContent ?? null).toBe(shown ? 'Shows the audio.' : null);
            expect(option.getAttribute('data-tooltip')).toBe(shown ? null : 'Shows the audio.');
            expect(option.hasAttribute('title')).toBe(false);
        });
    });

    it("draws a description that is no preset's under its label whatever the preset setting says", () => {
        window.mediaUiBootstrap = window.mediaUiBootstrap || {};
        window.mediaUiBootstrap.presetMenuDescriptions = 'hide';
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({container, options: [{value: 'x', label: 'Token', description: 'The year.'}], selectedValue: ''}).open();

        expect(container.querySelector('.combobox-option[data-value="x"] .menu-item-description').textContent).toBe('The year.');
        delete window.mediaUiBootstrap.presetMenuDescriptions;
    });
});

// Submenu (nested options)
describe('submenu (nested options)', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    function build(selectedValue = 'file') {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            options: [
                { value: 'file', label: 'File' },
                {
                    value: 'servarr',
                    label: 'Servarr',
                    children: [
                        { value: 'mediamanager_title', label: 'Servarr Title' },
                        { value: 'mediamanager_file', label: 'Servarr File' },
                    ],
                },
            ],
            selectedValue,
        });
    }

    it('renders a parent option with a submenu arrow and does not inline its children', () => {
        const cb = build();
        cb.open();

        const parent = container.querySelector('.combobox-menu:not(.combobox-submenu) .combobox-option--parent[data-value="servarr"]');
        expect(parent).not.toBeNull();
        expect(parent.getAttribute('data-parent')).toBe('1');
        expect(parent.querySelector('.menu-item-arrow')).not.toBeNull();
        // Children are not present until the flyout is opened.
        expect(container.querySelector('[data-value="mediamanager_title"]')).toBeNull();
    });

    it('opens the flyout when the parent is clicked and lists its children', () => {
        const cb = build();
        cb.open();

        container.querySelector('.combobox-option--parent[data-value="servarr"]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));

        const submenu = container.querySelector('.combobox-submenu');
        expect(submenu.hidden).toBe(false);
        expect(submenu.querySelector('[data-value="mediamanager_title"]')).not.toBeNull();
        expect(submenu.querySelector('[data-value="mediamanager_file"]')).not.toBeNull();
    });

    it('caps a flyout width when its parent menu row is unusually wide', async () => {
        const cb = build();
        cb.open();
        const parent = container.querySelector('.combobox-option--parent[data-value="servarr"]');
        const originalRect = HTMLElement.prototype.getBoundingClientRect;
        HTMLElement.prototype.getBoundingClientRect = function () {
            if (this.classList?.contains('combobox-option--parent')) {
                return {top: 20, right: 540, bottom: 50, left: 20, width: 520, height: 30};
            }
            return originalRect.call(this);
        };

        try {
            parent.dispatchEvent(new MouseEvent('click', {bubbles: true}));
            await new Promise((resolve) => requestAnimationFrame(resolve));

            const submenu = container.querySelector('.combobox-submenu');
            expect(submenu.style.minWidth).toBe('360px');
            expect(submenu.style.maxWidth).toBe('360px');
        } finally {
            HTMLElement.prototype.getBoundingClientRect = originalRect;
        }
    });

    it('commits a child value (not the parent) when a flyout option is clicked', () => {
        const cb = build();
        cb.open();
        container.querySelector('.combobox-option--parent[data-value="servarr"]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));

        container.querySelector('.combobox-submenu [data-value="mediamanager_file"]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(cb.getValue()).toBe('mediamanager_file');
    });

    it('shows a selected child label and reveals its parent flyout on open', () => {
        const cb = build();
        cb.setValue('mediamanager_title', true);
        expect(container.querySelector('.combobox-input').value).toBe('Servarr Title');

        cb.open();
        const submenu = container.querySelector('.combobox-submenu');
        expect(submenu.hidden).toBe(false);
        const parent = container.querySelector('.combobox-option--parent[data-value="servarr"]');
        expect(parent.classList.contains('is-parent-active')).toBe(true);
    });

    it('does not commit a disabled flyout option from the keyboard', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({
            container,
            options: [{
                value: 'plex',
                label: 'Plex',
                children: [{value: 'plex_title', label: 'Plex Title', disabled: true}],
            }],
            selectedValue: '',
        });
        const input = container.querySelector('.combobox-input');

        input.click();
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));

        expect(cb.getValue()).toBe('');
        expect(container.querySelector('.combobox-submenu .is-highlighted')).toBeNull();
    });
});

// label association
//
// Regression guard: markup carries the id on the container <div>, but a <div> is
// not a labelable element. `<label for="<container-id>">` resolves to nothing and
// the label becomes decorative (clicking it focuses nothing). The combobox's text
// input is the only labelable element it owns, so it gets a derived id and the
// labels point at that. `label.control` is what a browser resolves on click, so
// asserting on it tests the real association rather than string equality.

describe('combobox label association', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
        document.querySelectorAll('label[data-test-label]').forEach((el) => el.remove());
    });

    it('gives the text input an id derived from registryId', () => {
        container = document.createElement('div');
        container.id = 'filter-builder-preset-combo';
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: '6', label: 'ASS Subs' }],
            selectedValue: '6',
            registryId: 'filter-builder-preset-combo',
        });

        expect(container.querySelector('.combobox-input').id).toBe('filter-builder-preset-combo-input');
    });

    it('leaves the input unidentified when there is no registryId', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({ container, options: [], selectedValue: '' });

        expect(container.querySelector('.combobox-input').id).toBe('');
    });

    it('resolves a <label for> to the combobox input', () => {
        const label = document.createElement('label');
        label.setAttribute('for', 'my-combo-input');
        label.setAttribute('data-test-label', '');
        label.textContent = 'Preset';
        document.body.appendChild(label);

        container = document.createElement('div');
        container.id = 'my-combo';
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: 'a', label: 'A' }],
            selectedValue: 'a',
            registryId: 'my-combo',
        });

        // label.control is the element a browser focuses when the label is clicked.
        expect(label.control).toBe(container.querySelector('.combobox-input'));
    });

    it('does not resolve a <label for> aimed at the container div', () => {
        const label = document.createElement('label');
        label.setAttribute('for', 'my-combo');
        label.setAttribute('data-test-label', '');
        document.body.appendChild(label);

        container = document.createElement('div');
        container.id = 'my-combo';
        document.body.appendChild(container);

        createComboBox({ container, options: [], selectedValue: '', registryId: 'my-combo' });

        // A <div> is not labelable. This is the shape every builder label used to have.
        expect(label.control).toBeNull();
    });

    // An icon-only menu has an empty placeholder and no <label>, so ariaLabel is the one
    // name its field has.
    it('names the text input from ariaLabel', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({
            container,
            options: [{ value: 'edit', label: 'Edit' }],
            selectedValue: '',
            placeholder: '',
            icon: 'fa-solid fa-ellipsis-vertical',
            className: 'combobox--icon-menu',
            ariaLabel: 'Actions for Nightly backup',
        });

        expect(container.querySelector('.combobox-input').getAttribute('aria-label')).toBe('Actions for Nightly backup');
    });

    // A list beside a video says a long track name whole in the app's own tooltip, and only while its box cuts it.
    it('shows a value its box cuts in the app tooltip in place of the native title, when asked to', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const menu = createComboBox({
            container,
            options: [{ value: '0', label: 'Commentary by the Director [English]' }, { value: '1', label: 'French' }],
            selectedValue: '0',
            clippedTooltip: true,
        });
        const input = container.querySelector('.combobox-input');
        let textWidth = 240;
        Object.defineProperties(input, { clientWidth: { get: () => 120 }, scrollWidth: { get: () => textWidth } });
        const point = (type = 'mouseover') => input.dispatchEvent(new Event(type, { bubbles: true }));

        point();
        expect(input.dataset.tooltip).toBe('Commentary by the Director [English]');
        expect(input.hasAttribute('title')).toBe(false);

        textWidth = 60;
        menu.setValue('1');
        point();
        expect(input.dataset.tooltip).toBeUndefined();
        expect(input.hasAttribute('title')).toBe(false);

        textWidth = 240;
        point('focusin');
        expect(input.dataset.tooltip).toBe('French');
    });

    it('shows the whole text of an option whose label is short of it, though the box cuts nothing', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        createComboBox({
            container,
            options: [{ value: '0', label: 'Commentary by the… [English]', title: 'Commentary by the Director [English]' }],
            selectedValue: '0',
            clippedTooltip: true,
        });
        const input = container.querySelector('.combobox-input');

        input.dispatchEvent(new Event('mouseover', { bubbles: true }));
        expect(input.dataset.tooltip).toBe('Commentary by the Director [English]');
    });

    // The stylesheets light the icon from the input's hover and focus through `~`.
    it('puts the icon right after the input, behind the title', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({ container, options: [], selectedValue: '', icon: 'fa-solid fa-filter', title: 'Preset' });

        const input = container.querySelector('.combobox-input');
        expect(input.nextElementSibling?.classList.contains('combobox-icon')).toBe(true);
        expect(container.querySelector('.combobox-title + .combobox-input')).toBe(input);
    });

    // An icon menu shows no text, so a tooltip of the bare selection named nothing.
    it('leads an icon menu tooltip with its name, then its selection', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const menu = createComboBox({
            container,
            options: [{ value: 'matching', label: 'Only Matching Files' }, { value: 'folder', label: 'Files in the Same Folder' }],
            selectedValue: 'matching',
            icon: 'fa-solid fa-expand',
            className: 'combobox--icon-menu',
            ariaLabel: 'Also Show',
        });
        const input = container.querySelector('.combobox-input');

        expect(input.dataset.tooltip).toBe('Also Show: Only Matching Files');
        menu.setValue('folder');
        expect(input.dataset.tooltip).toBe('Also Show: Files in the Same Folder');
    });

    it('names an icon action menu with no selection by its name alone', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        createComboBox({
            container,
            options: [{ value: 'edit', label: 'Edit' }],
            selectedValue: '',
            placeholder: '',
            icon: 'fa-solid fa-ellipsis-vertical',
            className: 'combobox--icon-menu',
            ariaLabel: 'Actions for Nightly backup',
        });

        expect(container.querySelector('.combobox-input').dataset.tooltip).toBe('Actions for Nightly backup');
    });

    // A title on the container names the field, and the open menu must not show it over every option.
    it('keeps a container title off the options of its menu', () => {
        container = document.createElement('div');
        container.title = 'State';
        document.body.appendChild(container);
        createComboBox({ container, options: [{ value: '', label: 'All States' }], selectedValue: '' });

        expect(container.querySelector('.combobox-menu').getAttribute('data-tooltip')).toBe('');
        expect(container.querySelector('.combobox-submenu').getAttribute('data-tooltip')).toBe('');
    });

    it('leaves the input without aria-label when ariaLabel is absent', () => {
        container = document.createElement('div');
        document.body.appendChild(container);

        createComboBox({ container, options: [], selectedValue: '' });

        expect(container.querySelector('.combobox-input').hasAttribute('aria-label')).toBe(false);
    });
});

// Disabled-state lifecycle (regression: stale `disabled` closure)
//
// createComboBox() destructured `disabled` from the config into a const and
// every runtime guard (setOpen, toggle click, flat-variant mousedown) read
// that frozen value. setDisabled() only updated the DOM, so a combobox
// created disabled could never be opened again after being re-enabled, and
// one created enabled could still be opened programmatically after being
// disabled. The guards now read a live flag that setDisabled() maintains.
describe('setDisabled() lifecycle', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    function build(extra = {}) {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
            ...extra,
        });
    }

    it('a combobox created disabled can be opened after setDisabled(false)', () => {
        const cb = build({ disabled: true });
        const menu = container.querySelector('.combobox-menu');

        cb.open();
        expect(menu.hidden).toBe(true); // still disabled. Must not open

        cb.setDisabled(false);
        cb.open();
        expect(menu.hidden).toBe(false); // re-enabled. Must open
    });

    it('a combobox created enabled cannot be opened after setDisabled(true)', () => {
        const cb = build();
        const menu = container.querySelector('.combobox-menu');

        cb.setDisabled(true);
        cb.open();
        expect(menu.hidden).toBe(true);

        // And the toggle button click path is dead too.
        container.querySelector('.combobox-toggle').click();
        expect(menu.hidden).toBe(true);
    });

    it('re-enabling restores the toggle-button open path', () => {
        const cb = build({ disabled: true });
        const menu = container.querySelector('.combobox-menu');

        cb.setDisabled(false);
        container.querySelector('.combobox-toggle').click();
        expect(menu.hidden).toBe(false);
    });
});

// Menu inline-style cleanup on close
describe('menu positioning style cleanup', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('clears min-width/max-width and right-align state when the menu closes', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({
            container,
            options: [{ value: 'a', label: 'A' }],
            selectedValue: 'a',
        });
        const wrapper = container.querySelector('.combobox');
        const menu = container.querySelector('.combobox-menu');

        cb.open();
        // Simulate what positionMenu() writes (jsdom has no rAF layout pass).
        menu.style.minWidth = '120px';
        menu.style.maxWidth = '480px';
        wrapper.classList.add('is-right-align');

        cb.close();

        expect(menu.style.minWidth).toBe('');
        expect(menu.style.maxWidth).toBe('');
        expect(wrapper.classList.contains('is-right-align')).toBe(false);
    });
});

describe('htmx swap guard', () => {
    /** @type {HTMLElement | null} */
    let island;

    afterEach(() => {
        document.body.innerHTML = '';
        island = null;
    });

    /**
     * Build a combobox inside `parent` and open it.
     * @param {HTMLElement} parent
     */
    function openComboIn(parent) {
        const container = document.createElement('div');
        parent.appendChild(container);
        const cb = createComboBox({
            container,
            options: [{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }],
            selectedValue: 'a',
        });
        cb.open();
        return { cb, container };
    }

    /** Fire the event HTMX fires just before it replaces `el`. */
    function fireBeforeSwap(el) {
        el.dispatchEvent(new Event('htmx:beforeSwap', { bubbles: true }));
    }

    it('leaves an open menu alone when an unrelated region swaps', () => {
        // The live-scan shape: a self-refreshing sidebar widget elsewhere on the
        // page, and a dropdown open inside a modal. The sidebar re-fetches every
        // few seconds for the whole scan; the dropdown must survive all of it.
        const sidebar = document.createElement('div');
        sidebar.id = 'sidebar-scan-activity';
        document.body.appendChild(sidebar);

        const modal = document.createElement('div');
        document.body.appendChild(modal);
        const { cb, container } = openComboIn(modal);
        const menu = container.querySelector('.combobox-menu');

        fireBeforeSwap(sidebar);

        expect(menu.hidden).toBe(false);
        expect(container.querySelector('.combobox').classList.contains('is-open')).toBe(true);
        expect(container.querySelector('.combobox-input').getAttribute('aria-expanded')).toBe('true');
        cb.close();
    });

    it('closes an open menu when the region holding it swaps', () => {
        island = document.createElement('div');
        document.body.appendChild(island);
        const { container } = openComboIn(island);
        const menu = container.querySelector('.combobox-menu');

        fireBeforeSwap(island);

        expect(menu.hidden).toBe(true);
    });

    it('closes through the instance, so one click reopens the menu', () => {
        // Hiding the menu element behind the instance's back left it believing
        // it was still open, so the next click toggled it "closed" and the menu
        // took two clicks to come back.
        island = document.createElement('div');
        document.body.appendChild(island);
        const { container } = openComboIn(island);
        const wrapper = container.querySelector('.combobox');
        const input = container.querySelector('.combobox-input');
        const menu = container.querySelector('.combobox-menu');

        fireBeforeSwap(island);

        expect(wrapper.classList.contains('is-open')).toBe(false);
        expect(input.getAttribute('aria-expanded')).toBe('false');

        input.click();

        expect(menu.hidden).toBe(false);
        expect(input.getAttribute('aria-expanded')).toBe('true');
    });

    it('leaves an open menu alone when app/live-morph patched the region holding it', () => {
        // The Schedules list is patched in place on every task start and end, so a kebab
        // the patch kept is the same element and its menu stays open.
        island = document.createElement('div');
        document.body.appendChild(island);
        const { cb, container } = openComboIn(island);

        island.dispatchEvent(new CustomEvent('htmx:beforeSwap', { bubbles: true, detail: { liveMorphed: true } }));

        expect(container.querySelector('.combobox-menu').hidden).toBe(false);
        expect(container.querySelector('.combobox').classList.contains('is-open')).toBe(true);
        cb.close();
    });

    it('closes the menu of a combobox a patch removed, through the instance', () => {
        island = document.createElement('div');
        document.body.appendChild(island);
        const { container } = openComboIn(island);
        const input = container.querySelector('.combobox-input');
        container.remove();

        island.dispatchEvent(new CustomEvent('htmx:beforeSwap', { bubbles: true, detail: { liveMorphed: true } }));

        expect(input.getAttribute('aria-expanded')).toBe('false');
    });

    it('a swap that closes one combobox does not touch a sibling elsewhere', () => {
        island = document.createElement('div');
        const other = document.createElement('div');
        document.body.append(island, other);

        const inside = openComboIn(island);
        const outside = openComboIn(other);

        fireBeforeSwap(island);

        expect(inside.container.querySelector('.combobox-menu').hidden).toBe(true);
        expect(outside.container.querySelector('.combobox-menu').hidden).toBe(false);
        outside.cb.close();
    });

    it('destroy() unbinds an open combobox instead of bailing out on the flag', () => {
        island = document.createElement('div');
        document.body.appendChild(island);
        const { cb, container } = openComboIn(island);
        const wrapper = container.querySelector('.combobox');

        cb.destroy();

        // setOpen(false) must have run: it is what releases the window
        // resize/scroll listeners bound while the menu was open.
        expect(wrapper.classList.contains('is-open')).toBe(false);
        expect(wrapper.isConnected).toBe(false);
    });
});

describe('unavailable options (option.disabled)', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    /** @returns {{cb: object, menu: HTMLElement, input: HTMLInputElement}} */
    function build() {
        container = document.createElement('div');
        document.body.appendChild(container);
        const cb = createComboBox({
            container,
            options: [
                { value: 'DEBUG', label: 'Debug', disabled: true, title: 'Nothing is written at this level' },
                { value: 'VERBOSE', label: 'Verbose', disabled: true },
                { value: 'INFO', label: 'Info' },
                { value: 'ERROR', label: 'Error' },
            ],
            selectedValue: 'INFO',
        });
        return {
            cb,
            menu: container.querySelector('.combobox-menu'),
            input: container.querySelector('.combobox-input'),
        };
    }

    it('renders a disabled option as a real disabled button carrying its reason', () => {
        const { cb, menu } = build();
        cb.open();

        const debug = menu.querySelector('.combobox-option[data-value="DEBUG"]');
        expect(debug.getAttribute('aria-disabled')).toBe('true');
        expect(debug.disabled).toBe(true);
        expect(debug.dataset.tooltip).toBe('Nothing is written at this level');

        expect(menu.querySelector('.combobox-option[data-value="INFO"]').disabled).toBe(false);
    });

    it('a click on a disabled option does not commit it', () => {
        const { cb, menu, input } = build();
        input.click();

        menu.querySelector('.combobox-option[data-value="DEBUG"]').click();

        expect(cb.getValue()).toBe('INFO');
    });

    it('arrow navigation steps over disabled options instead of landing on them', () => {
        const { menu, input } = build();
        input.click();

        // From INFO (index 2), up past VERBOSE and DEBUG, wrapping to ERROR.
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));

        const highlighted = menu.querySelector('.combobox-option.is-highlighted');
        expect(highlighted.dataset.value).toBe('ERROR');
    });

    it('type-to-select ignores a disabled option whose label matches', () => {
        const { cb, input } = build();
        input.click();

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'd', bubbles: true }));

        expect(cb.getValue()).toBe('INFO');
    });
});

describe('multi-select value coercion and consolidation', () => {
    let container;

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    function build(extra) {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            name: 'ui.default_library',
            options: [
                { value: 'last_used', label: 'Last used' },
                { value: '__all__', label: 'All Libraries' },
                { value: '1', label: 'Movies' },
                { value: '2', label: 'Shows' },
            ],
            selectedValue: '',
            multiSelect: true,
            checkmark: true,
            closeOnSelect: false,
            clearValue: '__all__',
            separators: ['__all__', 'last_used'],
            ...extra,
        });
    }

    it('accepts the comma-joined string form the hidden input carries', () => {
        const cb = build();

        // The settings reset-to-defaults pass hands back a raw field value.
        cb.setValue('1,2', true);

        expect(cb.getValue()).toEqual(['1', '2']);
        expect(container.querySelector('input[type=hidden]').value).toBe('1,2');
    });

    it('treats an empty string as no selection, not as one empty value', () => {
        const cb = build();

        cb.setValue('1', true);
        cb.setValue('', true);

        expect(cb.getValue()).toEqual([]);
    });

    it('consolidates a full selection to allValue, not to the first other separator', () => {
        const cb = build({ allValue: '__all__' });
        cb.open();
        const menu = container.querySelector('.combobox-menu');

        menu.querySelector('.combobox-option[data-value="1"]').click();
        menu.querySelector('.combobox-option[data-value="2"]').click();

        // "__all__" is also the clear value, so selecting everything means "".
        expect(cb.getValue()).toEqual([]);
        expect(container.querySelector('input[type=hidden]').value).toBe('');
        expect(container.querySelector('.combobox-input').value).toBe('All Libraries');
    });

    it('never consolidates a selection that holds an option allValue does not stand for', () => {
        const cb = build({
            allValue: '__all__',
            clearValue: '',
            separators: ['__all__'],
            options: [
                { value: '__all__', label: 'All Styles' },
                { value: '1', label: 'Flags' },
                { value: '2', label: 'Archive', outsideAll: true },
            ],
        });
        const option = (value) => container.querySelector(`.combobox-option[data-value="${value}"]`);
        cb.open();

        option('2').click();
        option('1').click();
        expect(cb.getValue()).toEqual(['2', '1']);

        option('2').click();
        expect(cb.getValue()).toEqual(['__all__']);
    });

    it('commits a non-clear sentinel exclusively', () => {
        const cb = build({ allValue: '__all__' });
        cb.open();
        const menu = container.querySelector('.combobox-menu');

        menu.querySelector('.combobox-option[data-value="1"]').click();
        menu.querySelector('.combobox-option[data-value="last_used"]').click();

        expect(cb.getValue()).toEqual(['last_used']);
        expect(container.querySelector('input[type=hidden]').value).toBe('last_used');
    });
});

/**
 * Escape ownership.
 *
 * An open menu is a layer on app/escape-layers, so it takes the key ahead of
 * every document listener, in either phase. Without that, one Escape inside the
 * Edit Tracks modal closed the combobox and tore the modal down, taking every
 * unsaved edit with it. A closed combobox holds no layer, so Escape still
 * leaves a dialog when nothing is open on top of it.
 */
describe('Escape ownership', () => {
    let container;
    let seen;

    /** @returns {*} */
    function build() {
        container = document.createElement('div');
        document.body.appendChild(container);
        seen = [];
        document.addEventListener('keydown', onDocumentKeydown);
        document.addEventListener('keydown', onDocumentKeydown, true);
        return createComboBox({
            container,
            options: [
                { value: 'a', label: 'Option A' },
                { value: 'b', label: 'Option B' },
            ],
            selectedValue: 'a',
        });
    }

    /** @param {KeyboardEvent} event */
    function onDocumentKeydown(event) {
        if (event.key === 'Escape') {
            seen.push(event.key);
        }
    }

    afterEach(() => {
        document.removeEventListener('keydown', onDocumentKeydown);
        document.removeEventListener('keydown', onDocumentKeydown, true);
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('keeps Escape to itself while the menu is open', () => {
        build();
        const input = container.querySelector('.combobox-input');

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        expect(container.querySelector('.combobox-menu').hidden).toBe(false);

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

        expect(container.querySelector('.combobox-menu').hidden).toBe(true);
        expect(seen).toEqual([]);
    });

    it('lets Escape through to the dialog once the menu is closed', () => {
        build();
        const input = container.querySelector('.combobox-input');

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

        expect(seen).toEqual(['Escape', 'Escape']);
    });
});

/**
 * Free text has to actually be typeable.
 *
 * A free-text combobox (`allowFreeText`) ran the same type-to-select as a plain select:
 * every printable key appended to a typeahead buffer, found the first option matching it,
 * and COMMITTED it, which rewrote the input with that option's label and left the caret
 * at the end of a word the user had not typed. Anything but the first match was literally
 * untypeable. Settings → Title Tags → new integration mapping is where it was reported:
 * a remote tag id that this install has not indexed yet is a legitimate value and is not
 * in the menu.
 *
 * The rule these pin: typing OFFERS the closest option (highlight) and never writes it;
 * Enter is how the offer is accepted; blur keeps whatever was typed.
 */
describe('free-text typing (allowFreeText)', () => {
    let container;

    /** @param {{value: string, label: string}[]} [options] @returns {*} */
    function build(options) {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            options: options ?? [
                { value: '208', label: 'Anime' },
                { value: '311', label: 'Animation' },
                { value: '42', label: 'Documentary' },
            ],
            selectedValue: '',
            allowFreeText: true,
        });
    }

    /** @param {HTMLInputElement} input @param {string} text */
    function type(input, text) {
        for (const character of text) {
            input.dispatchEvent(new KeyboardEvent('keydown', { key: character, bubbles: true }));
            input.value += character;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('leaves the typed text alone instead of replacing it with the first match', () => {
        const cb = build();
        const input = container.querySelector('.combobox-input');

        type(input, 'Anim');

        expect(input.value).toBe('Anim');
        expect(cb.getValue()).toBe('');
    });

    it('highlights the closest option so Enter can take it', () => {
        const cb = build();
        const input = container.querySelector('.combobox-input');

        type(input, 'Animat');
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        // The VALUE, not the label it was matched by. The two differ for a remote tag.
        expect(cb.getValue()).toBe('311');
        expect(input.value).toBe('Animation');
    });

    it('holds no highlight when nothing matches, so Enter cannot take a stray option', () => {
        const cb = build();
        const input = container.querySelector('.combobox-input');

        type(input, 'zzz');
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        expect(cb.getValue()).toBe('zzz');
    });

    it('keeps a hand-typed value on blur even when the option list is empty', () => {
        const cb = build([]);
        const input = container.querySelector('.combobox-input');

        type(input, '208');
        container.querySelector('.combobox').dispatchEvent(
            new FocusEvent('focusout', { bubbles: true, relatedTarget: document.body }),
        );

        expect(cb.getValue()).toBe('208');
    });

    it('does not re-commit the label of an option already chosen', () => {
        const cb = build();
        const input = container.querySelector('.combobox-input');

        type(input, 'Anime');
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        container.querySelector('.combobox').dispatchEvent(
            new FocusEvent('focusout', { bubbles: true, relatedTarget: document.body }),
        );

        expect(cb.getValue()).toBe('208');
    });
});

describe('initComboboxAuto()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    const config = JSON.stringify({ name: 'kind', options: [{ value: 'all', label: 'All tasks' }, { value: 'user', label: 'User tasks' }], value: 'user' });

    /**
     * HTMX gives a swapped element with a matching id the old element's class until it
     * settles, so the new, empty container arrives already marked `.combo-initialized`.
     */
    it('builds a container that carries the class but holds no combobox', () => {
        document.body.innerHTML = `<div id="kind-slot" class="combo-initialized" data-combo='${config}'></div>`;

        initComboboxAuto();

        const slot = document.getElementById('kind-slot');
        expect(slot.querySelectorAll(':scope > .combobox')).toHaveLength(1);
        expect(slot.querySelector('.combobox-input').value).toBe('User tasks');
    });

    /**
     * Reorder Files offers every episode of a series in each file's list, so the episodes are
     * drawn once and each list reads them, and each list still opens on its own value.
     */
    it('reads the options of several comboboxes from the one element that holds them', () => {
        const episodes = JSON.stringify([{ value: '1', label: 'S01E01 Pilot' }, { value: '2', label: 'S01E02 Second' }]);
        document.body.innerHTML = `<div id="eps" hidden data-combo-options='${episodes}'></div>`
            + `<div id="one" data-combo='${JSON.stringify({ name: 'choice[7]', value: '2', optionsFrom: 'eps' })}'></div>`
            + `<div id="two" data-combo='${JSON.stringify({ name: 'choice[8]', value: '1', optionsFrom: 'eps' })}'></div>`;

        initComboboxAuto();

        expect(document.querySelector('#one .combobox-input').value).toBe('S01E02 Second');
        expect(document.querySelector('#two .combobox-input').value).toBe('S01E01 Pilot');
        expect(document.querySelector('#one input[name="choice[7]"]').value).toBe('2');
    });

    /**
     * A-BLANK-LIST-OPENS-AT-THE-FILES-EPISODE: a blank list of Reorder Files opened at the first
     * special, so a person scrolled past every episode before the one the file is on.
     */
    it('opens a blank list at the option openAt names, which the arrows start from and Enter does not take', () => {
        const options = Array.from({ length: 30 }, (_, index) => ({ value: String(index), label: `Episode ${index}` }));
        const build = (/** @type {object} */ config) => {
            document.body.innerHTML = `<div id="blank" data-combo='${JSON.stringify({ name: 'choice[7]', searchable: true, options, ...config })}'></div>`;
            initComboboxAuto();
            const slot = document.getElementById('blank');
            const field = slot.querySelector('.combobox-input');
            const search = slot.querySelector('.combobox-search');
            const press = (/** @type {string} */ key) => search.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
            const type = (/** @type {string} */ text) => {
                search.value = text;
                search.dispatchEvent(new Event('input', { bubbles: true }));
            };
            return { field, press, type, value: () => slot.querySelector('input[name="choice[7]"]').value, lit: () => slot.querySelector('.is-highlighted')?.getAttribute('data-value') ?? null, open: () => field.getAttribute('aria-expanded') === 'true' };
        };

        const blank = build({ value: '', openAt: '13' });
        blank.field.click();
        expect([blank.open(), blank.lit()]).toEqual([true, null]);
        blank.press('Enter');
        expect([blank.open(), blank.value()], 'Enter right after the list opens sets nothing.').toEqual([true, '']);
        blank.press('ArrowDown');
        expect(blank.lit(), 'The first arrow lands on the episode.').toBe('13');
        blank.press('ArrowUp');
        expect(blank.lit()).toBe('12');
        blank.type('Episode 2');
        expect(blank.lit(), 'A search highlights its first match, as today.').toBe('2');
        blank.type('');
        expect(blank.lit(), 'Clearing it goes back to the episode.').toBeNull();
        blank.press('ArrowUp');
        blank.press('Enter');
        expect([blank.open(), blank.value()]).toEqual([false, '13']);

        const left = build({ value: '', openAt: '13' });
        left.field.click();
        left.field.click();
        expect([left.open(), left.value(), left.field.value], 'Closing the list leaves it blank.').toEqual([false, '', '']);

        for (const [config, lit] of [[{ value: '5', openAt: '13' }, '5'], [{ value: '', openAt: '' }, '0'], [{ value: '' }, '0']]) {
            const other = build(config);
            other.field.click();
            expect(other.lit()).toBe(lit);
        }
    });

    it('passes ariaLabel through to the text input', () => {
        const named = JSON.stringify({ options: [{ value: 'a', label: 'A' }], icon: 'fa-solid fa-gear', ariaLabel: 'Search types' });
        document.body.innerHTML = `<div id="named-slot" data-combo='${named}'></div>`;

        initComboboxAuto();

        expect(document.querySelector('#named-slot .combobox-input').getAttribute('aria-label')).toBe('Search types');
    });

    it('never builds a second combobox when the class is taken back after building', () => {
        document.body.innerHTML = `<div id="kind-slot" data-combo='${config}'></div>`;
        initComboboxAuto();
        const slot = document.getElementById('kind-slot');
        slot.classList.remove('combo-initialized');

        initComboboxAuto();

        expect(slot.querySelectorAll(':scope > .combobox')).toHaveLength(1);
        expect(slot.classList.contains('combo-initialized')).toBe(true);
    });

    it('shares a config and renders its option buttons when opened', () => {
        document.body.innerHTML = `
            <script id="shared-combo" type="application/json">${JSON.stringify({
                options: [{value: 'a', label: 'A'}, {value: 'b', label: 'B'}],
                value: 'a',
            })}</script>
            <div id="first-combo" data-combo-ref="shared-combo"></div>
            <div id="second-combo" data-combo-ref="shared-combo"></div>`;

        initComboboxAuto();

        const first = document.getElementById('first-combo');
        const second = document.getElementById('second-combo');
        expect(getComboboxFromElement(first).getValue()).toBe('a');
        expect(getComboboxFromElement(second).getValue()).toBe('a');
        expect(first.querySelectorAll('.combobox-option')).toHaveLength(0);
        expect(second.querySelectorAll('.combobox-option')).toHaveLength(0);

        getComboboxFromElement(first).open();
        expect(first.querySelectorAll('.combobox-option')).toHaveLength(2);
        expect(second.querySelectorAll('.combobox-option')).toHaveLength(0);
        first.querySelector('.combobox-option[data-value="b"]').click();
        expect(getComboboxFromElement(first).getValue()).toBe('b');
        expect(getComboboxFromElement(second).getValue()).toBe('a');
    });
});

describe('a combobox standing in for a select (changeEvent)', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    const config = (extra) => JSON.stringify({options: [{value: 'a', label: 'A'}, {value: 'b', label: 'B'}], value: 'a', ...extra});

    /** A select's change reached a `data-action-change` on it, and an unnamed combobox has no hidden input to carry one. */
    it('fires change on its container when a pick changes the value of a combobox with no name', () => {
        document.body.innerHTML = `<div id="pick" data-combo='${config({changeEvent: true})}'></div>`;
        initComboboxAuto();
        const host = document.getElementById('pick');
        const heard = [];
        const listen = (event) => heard.push(event.target);
        document.addEventListener('change', listen);

        getComboboxFromElement(host).open();
        host.querySelector('.combobox-option[data-value="b"]').click();
        getComboboxFromElement(host).open();
        host.querySelector('.combobox-option[data-value="b"]').click();

        document.removeEventListener('change', listen);
        expect(heard).toEqual([host]);
    });

    it('fires no change of its own without changeEvent', () => {
        document.body.innerHTML = `<div id="pick" data-combo='${config({})}'></div>`;
        initComboboxAuto();
        const host = document.getElementById('pick');
        let heard = 0;
        host.addEventListener('change', () => heard++);

        getComboboxFromElement(host).open();
        host.querySelector('.combobox-option[data-value="b"]').click();

        expect(heard).toBe(0);
    });

    it('builds a combobox the markup asks for disabled', () => {
        document.body.innerHTML = `<div id="pick" data-combo='${config({disabled: true})}'></div>`;
        initComboboxAuto();

        expect(document.querySelector('#pick .combobox-input').disabled).toBe(true);
        expect(document.querySelector('#pick .combobox').classList.contains('combobox--disabled')).toBe(true);
    });
});

describe('the mark and the search threshold', () => {
    let container;

    /** @param {object} [config] */
    function build(config = {}) {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            options: ['a', 'b', 'c'].map((value) => ({ value, label: value.toUpperCase() })),
            selectedValue: 'a',
            className: 'combobox--flat',
            title: 'Columns',
            ...config,
        });
    }

    afterEach(() => container.remove());

    it('puts a badge after the value and lights the wrapper, and takes both off', () => {
        const cb = build();
        const wrapper = cb.getElement();
        const mark = wrapper.querySelector('.combobox-mark');
        expect(mark.hidden).toBe(true);
        cb.setMark({ label: 'Modified', title: 'Why' });
        expect([mark.hidden, mark.textContent, mark.dataset.tooltip]).toEqual([false, 'Modified', 'Why']);
        expect(mark.classList.contains('badge--accent-highlight')).toBe(true);
        expect(wrapper.classList.contains('is-active')).toBe(true);
        expect(wrapper.classList.contains('has-mark')).toBe(true);
        cb.setMark(null);
        expect(mark.hidden).toBe(true);
        expect(wrapper.classList.contains('is-active')).toBe(false);
        expect(wrapper.classList.contains('has-mark')).toBe(false);
    });

    it('draws an option badge in its tone', () => {
        const cb = build({ options: [{ value: 'a', label: 'A', badge: 'Modified', badgeTone: 'accent-highlight' }] });
        cb.open();
        expect(container.querySelector('.combobox-option__badge').classList.contains('badge--accent-highlight')).toBe(true);
    });

    describe("a setting's default", () => {
        it('shows Default on the option the setting defaults to, in place of its own badge', () => {
            const cb = build({
                options: [
                    { value: 'auto', label: 'Automatic', badge: 'Recommended' },
                    { value: 'never', label: 'Never', badge: 'Recommended' },
                    { value: 'scan', label: 'Scan' },
                ],
                defaultValues: ['auto'],
            });
            cb.open();
            const badges = [...container.querySelectorAll('.combobox-option')].map((option) => option.querySelector('.combobox-option__badge')?.textContent ?? '');
            expect(badges).toEqual(['Default', 'Recommended', '']);
        });

        it('shows Default on every option of a multi-select default', () => {
            const cb = build({ multiSelect: true, selectedValue: ['a'], defaultValues: ['a', 'c'] });
            cb.open();
            const badged = [...container.querySelectorAll('.combobox-option')].filter((option) => option.querySelector('.combobox-option__badge'));
            expect(badged.map((option) => option.dataset.value)).toEqual(['a', 'c']);
        });

        it("draws a described option's badge on its name's line, so the description keeps the whole width", () => {
            const cb = build({
                options: [
                    { value: 'a', label: 'A', description: 'Does a.' },
                    { value: 'b', label: 'B', description: 'Does b.', badge: 'Recommended' },
                ],
                defaultValues: ['a'],
            });
            cb.open();
            for (const value of ['a', 'b']) {
                const option = container.querySelector(`.combobox-option[data-value="${value}"]`);
                const badge = option.querySelector('.combobox-option__badge');
                expect(badge.parentElement.classList.contains('combobox-option__name-line')).toBe(true);
                expect(option.querySelector('.menu-item-label > .menu-item-description').textContent).toBe(`Does ${value}.`);
                expect(option.querySelectorAll('.combobox-option__badge')).toHaveLength(1);
            }
        });

        it('reads to a screen reader as separate words: the name, Default, and the description', () => {
            const cb = build({
                options: [
                    { value: 'a', label: 'Automatic', description: 'Follows the disk.' },
                    { value: 'b', label: 'Never' },
                ],
                defaultValues: ['a', 'b'],
            });
            cb.open();
            const words = [...container.querySelectorAll('.combobox-option')].map((option) => option.textContent.replace(/\s+/g, ' ').trim());
            expect(words).toEqual(['Automatic Default Follows the disk.', 'Never Default']);
        });

        it("keeps a described option's badge at the end of the row in a menu that stands for no setting", () => {
            const cb = build({ options: [{ value: 'a', label: 'A', description: 'Does a.', badge: 'Removes Tracks' }] });
            cb.open();
            const badge = container.querySelector('.combobox-option__badge');
            expect(badge.parentElement.classList.contains('combobox-option')).toBe(true);
            expect(container.querySelector('.combobox-option__name-line')).toBeNull();
        });

        it('reads the default from a data-combo config', () => {
            container = document.createElement('div');
            container.setAttribute('data-combo', JSON.stringify({ name: 'x', options: [{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }], value: 'b', defaultValues: ['a'] }));
            document.body.appendChild(container);
            initComboboxAuto();
            getComboboxFromElement(container.querySelector('.combobox')).open();
            expect(container.querySelector('.combobox-option[data-value="a"] .combobox-option__badge').textContent).toBe('Default');
        });
    });

    it('shows the search box only while the list is longer than the threshold', () => {
        const cb = build({ searchable: true, searchAbove: 3 });
        const box = container.querySelector('.combobox-search');
        expect(box.hidden).toBe(true);
        cb.open();
        expect(document.activeElement).not.toBe(box);
        cb.close();
        cb.setOptions(['a', 'b', 'c', 'd'].map((value) => ({ value, label: value })), 'a');
        expect(box.hidden).toBe(false);
        cb.open();
        expect(document.activeElement).toBe(box);
    });

    it('keeps the focus in the search box when the control opens by its title', () => {
        build({ searchable: true });
        container.querySelector('.combobox-title').dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
        expect(document.activeElement).toBe(container.querySelector('.combobox-search'));
    });
});

describe('search box (searchable)', () => {
    let container;

    /** @returns {*} */
    function build() {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({
            container,
            options: [
                { value: 'clean', label: 'Clean Subtitle Files' },
                { value: 'vtt', label: 'Convert Embedded VTT to SRT', separator: true },
                { value: 'scan', label: 'Library Scan' },
            ],
            selectedValue: '',
            searchable: true,
            searchPlaceholder: 'Search tasks',
        });
    }

    /** @returns {HTMLInputElement} */
    function search() {
        return container.querySelector('.combobox-search');
    }

    /** @returns {string[]} */
    function shownLabels() {
        return [...container.querySelectorAll('.combobox-option')].map((button) => button.textContent);
    }

    /** @param {string} text */
    function typeInSearch(text) {
        search().value = text;
        search().dispatchEvent(new Event('input', { bubbles: true }));
    }

    afterEach(() => {
        if (container && container.parentNode) {
            container.parentNode.removeChild(container);
        }
    });

    it('opens with the search box focused over every option', () => {
        const cb = build();
        cb.open();

        expect(document.activeElement).toBe(search());
        expect(search().placeholder).toBe('Search tasks');
        expect(shownLabels()).toEqual(['Clean Subtitle Files', 'Convert Embedded VTT to SRT', 'Library Scan']);
        expect(container.querySelectorAll('.menu-sep')).toHaveLength(1);
    });

    it('keeps the options holding the text anywhere in their label, and drops the dividers', () => {
        const cb = build();
        cb.open();
        typeInSearch('scan');

        expect(shownLabels()).toEqual(['Library Scan']);
        expect(container.querySelectorAll('.menu-sep')).toHaveLength(0);

        typeInSearch('zzz');
        expect(shownLabels()).toEqual([]);
        expect(container.querySelector('.combobox-menu__empty')?.textContent).toBe('No matches');
    });

    it('keeps the search text change inside the menu, so a form saving on change does not hear it', () => {
        const heard = vi.fn();
        document.body.addEventListener('change', heard);
        const cb = build();
        cb.open();
        typeInSearch('scan');

        search().dispatchEvent(new Event('change', { bubbles: true }));

        expect(heard).not.toHaveBeenCalled();
        document.body.removeEventListener('change', heard);
    });

    it('takes the first match with Enter and gives the focus back to the field', () => {
        const cb = build();
        cb.open();
        typeInSearch('to srt');
        search().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        expect(cb.getValue()).toBe('vtt');
        expect(document.activeElement).toBe(container.querySelector('.combobox-input'));
        expect(search().value).toBe('');
    });

    it('moves among the matches with the arrows only', () => {
        const cb = build();
        cb.open();
        typeInSearch('c');
        search().dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        search().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

        // "c" leaves all three, and one step down from the first is the second.
        expect(cb.getValue()).toBe('vtt');
    });

    it('starts a search from a letter typed on the closed field instead of choosing', () => {
        const cb = build();
        const input = container.querySelector('.combobox-input');
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'l', bubbles: true }));

        expect(cb.getValue()).toBe('');
        expect(search().value).toBe('l');
        expect(shownLabels()).toEqual(['Clean Subtitle Files', 'Library Scan']);
    });

    it('is read from an auto-mounted config', () => {
        container = document.createElement('div');
        container.innerHTML = `<div id="task-slot" data-combo='${JSON.stringify({
            options: [{ value: 'a', label: 'A' }],
            value: '',
            searchable: true,
            searchPlaceholder: 'Search tasks',
        })}'></div>`;
        document.body.appendChild(container);
        initComboboxAuto();

        expect(container.querySelector('.combobox-search')?.getAttribute('aria-label')).toBe('Search tasks');
    });
});

describe('the message for a list with no options, and an option hint', () => {
    let container;

    /** @param {object} [config] */
    function build(config = {}) {
        container = document.createElement('div');
        document.body.appendChild(container);
        return createComboBox({ container, options: [], selectedValue: '', ...config });
    }

    /** @param {string} text */
    function typeInSearch(text) {
        const box = container.querySelector('.combobox-search');
        box.value = text;
        box.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /** @returns {string[]} */
    function shownValues() {
        return [...container.querySelectorAll('.combobox-option')].map((button) => button.dataset.value);
    }

    afterEach(() => container.remove());

    it('says why a list with no options is empty, in the markup the caller set', () => {
        const cb = build({ emptyMessageHtml: 'You have no apps yet. Add one in the <span class="option-name">Your Apps</span> section on this page.' });
        cb.open();

        const empty = container.querySelector('.combobox-menu__empty');
        expect(empty?.textContent).toBe('You have no apps yet. Add one in the Your Apps section on this page.');
        expect(empty?.querySelector('.option-name')?.textContent).toBe('Your Apps');
        expect(empty?.getAttribute('role')).toBe('status');
    });

    it('draws nothing in an empty list whose caller set no message', () => {
        const cb = build();
        cb.open();

        expect(container.querySelector('.combobox-menu__empty')).toBeNull();
    });

    it('drops the message once the list has an option', () => {
        const cb = build({ emptyMessageHtml: 'You have no apps yet.' });
        cb.setOptions([{ value: 'vlc', label: 'VLC' }], '');
        cb.open();

        expect(container.querySelector('.combobox-menu__empty')).toBeNull();
        expect(shownValues()).toEqual(['vlc']);
    });

    /**
     * 487-EPISODE-ORDER-DIALOG-AND-TEXT 1 (f): a note ends the list after a line, in the tone of a
     * menu note, such as Set Episode Order's New Order menu saying that no order fixes the files.
     * It is no option, and a filtered list, which shows a part of the list, draws none.
     */
    it('ends the list with its note after a line, in the warning tone, and no filtered list draws it', () => {
        const cb = build({
            options: [{ value: 'a', label: 'Aired' }, { value: 'b', label: 'Absolute' }],
            selectedValue: 'a',
            searchable: true,
            note: { text: 'No order <Lab Jellyfin> lists for this series has every file at its own episode number.', tone: 'warning' },
        });
        cb.open();

        const list = container.querySelector('.combobox-menu__options');
        const note = list?.lastElementChild;
        expect(note?.classList.contains('menu-note')).toBe(true);
        expect(note?.classList.contains('menu-note--warning')).toBe(true);
        expect(note?.textContent).toBe('No order <Lab Jellyfin> lists for this series has every file at its own episode number.');
        expect(note?.querySelector('i')?.className).toContain('fa-triangle-exclamation');
        expect(note?.previousElementSibling?.classList.contains('menu-sep')).toBe(true);
        expect(shownValues()).toEqual(['a', 'b']);

        typeInSearch('abs');
        expect(container.querySelector('[data-combobox-note]')).toBeNull();
        expect(shownValues()).toEqual(['b']);
    });

    it('draws an info note with the info icon and no warning class', () => {
        const cb = build({ options: [{ value: 'a', label: 'Aired' }], selectedValue: 'a', note: { text: 'One fact.' } });
        cb.open();

        const note = container.querySelector('[data-combobox-note]');
        expect(note?.classList.contains('menu-note--warning')).toBe(false);
        expect(note?.querySelector('i')?.className).toContain('fa-circle-info');
    });

    it('draws a hint after the label in faded text, so a screen reader reads it second', () => {
        const cb = build({ options: [{ value: 'video', label: 'Video', hint: '@video' }], selectedValue: 'video', checkmark: true });
        cb.open();

        const button = container.querySelector('.combobox-option');
        const hint = button.querySelector('[data-option-hint]');
        expect(hint?.textContent).toBe('@video');
        expect(hint?.classList.contains('menu-item-meta--value')).toBe(true);
        expect(hint?.getAttribute('title')).toBe('@video');
        expect(button.querySelector('.menu-item-label').compareDocumentPosition(hint) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(button.textContent).toContain('Video @video');
    });

    it('escapes a hint', () => {
        const cb = build({ options: [{ value: 'x', label: 'X', hint: '<b>@x</b>' }] });
        cb.open();

        expect(container.querySelector('[data-option-hint]')?.innerHTML).toBe('&lt;b&gt;@x&lt;/b&gt;');
    });

    it('finds an option by its hint as it finds one by its label', () => {
        const cb = build({
            options: [
                { value: 'video', label: 'Video', hint: '@video' },
                { value: 'subtitle', label: 'Subtitle', hint: '@subtitle' },
            ],
            searchable: true,
        });
        cb.open();

        typeInSearch('@vid');
        expect(shownValues()).toEqual(['video']);
        typeInSearch('sub');
        expect(shownValues()).toEqual(['subtitle']);
        typeInSearch('@zzz');
        expect(shownValues()).toEqual([]);
        expect(container.querySelector('.combobox-menu__empty')?.textContent).toBe('No matches');
    });

    it('finds an option by its keywords, which it never draws', () => {
        const cb = build({
            options: [
                { value: '38fe7369', label: 'Add SRT Files from Image-Based Subtitles', keywords: 'OCR Tesseract SUP bitmap' },
                { value: 'a5f62764', label: 'Convert Subtitle Files' },
            ],
            searchable: true,
        });
        cb.open();

        typeInSearch('ocr');
        expect(shownValues()).toEqual(['38fe7369']);
        expect(container.textContent).not.toContain('Tesseract');
    });
});

/**
 * A field that only shows its choice keeps the start of a long choice in view when it takes the
 * focus, so the text never scrolls sideways and stays scrolled after the focus leaves.
 */
describe('a field that shows a long choice', () => {
    it('keeps its caret at the start when it takes the focus', () => {
        const container = document.createElement('div');
        document.body.appendChild(container);
        createComboBox({ container, options: [{ value: 'a', label: 'Automatic: S34E01 “48 Hours Suspicion”: The Tiger King Mystery' }], selectedValue: 'a' });
        const input = /** @type {HTMLInputElement} */ (container.querySelector('.combobox-input'));
        input.setSelectionRange(input.value.length, input.value.length);

        input.focus();

        expect([input.selectionStart, input.selectionEnd, input.scrollLeft]).toEqual([0, 0, 0]);
        container.remove();
    });

    it('shows the start of its choice again when the focus leaves', () => {
        const container = document.createElement('div');
        document.body.appendChild(container);
        createComboBox({ container, options: [{ value: 'a', label: 'Automatic: S34E01 “48 Hours Suspicion”: The Tiger King Mystery' }], selectedValue: 'a' });
        const input = /** @type {HTMLInputElement} */ (container.querySelector('.combobox-input'));
        input.focus();
        input.scrollLeft = 24;

        input.blur();

        expect(input.scrollLeft).toBe(0);
        container.remove();
    });
});
