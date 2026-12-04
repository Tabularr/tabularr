/**
 * The parts of a builder's Templates view that `app/preset-browser` draws into, as
 * src/Web/Views/partials/media-table/builder-preset-browser.php and its footer render them.
 */

/**
 * @param {string} type
 * @returns {string}
 */
export function presetBrowserHtml(type) {
    const id = (part) => `${type}-builder-templates-${part}`;
    return `<div id="${type}-builder-modal" class="shared-builder-modal" data-view="templates" data-builder="${type}">
        <div id="${type}-builder-rows"></div>
        <input id="${type}-builder-preset-id" value="7"><input id="${type}-builder-name" value="Mine"><input id="${type}-builder-description" value="Mine described">
        <span id="${type}-builder-status"></span>
        <div id="${id('browser')}" class="preset-browser" data-origin="included" data-view="expanded" data-mode="browse">
            <div id="${id('bar')}">
                <div id="${id('origin')}">
                    <button data-origin="included">Included <span class="preset-browser-origin-count"></span></button>
                    <button data-origin="online">Online <span class="preset-browser-origin-count"></span></button>
                </div>
                <input id="${id('search')}" type="search">
                <div id="${id('rating')}" hidden></div>
                <div id="${id('sort')}"></div>
                <div id="${id('views')}">
                    <button data-view-name="expanded"></button><button data-view-name="compact"></button><button data-view-name="list"></button>
                </div>
            </div>
            <div id="${id('main')}">
                <nav id="${id('rail')}"></nav>
                <div id="${id('note')}" hidden></div>
                <span id="${id('summary')}"></span>
                <span id="${id('works-control')}" hidden><input id="${id('works')}" type="checkbox" checked></span>
                <div id="${id('list')}"></div>
            </div>
            <div id="${id('empty')}" hidden></div>
            <div id="${id('details')}" hidden></div>
        </div>
        <div id="${type}-builder-review"></div>
        <span id="${type}-builder-review-status"></span>
        <div id="${type}-builder-review-actions"></div>
        <button id="${id('back')}"></button>
        <div id="${id('status')}"></div>
        <span id="${id('count')}" hidden></span>
        <span id="${id('kept')}" hidden></span>
        <span id="${id('selection-control')}"><input id="${id('selection-mode')}" type="checkbox"></span>
        <button id="${id('customize')}" hidden></button>
        <button id="${id('add')}" hidden></button>
        <button id="${id('import')}" hidden><i></i><span id="${id('import-label')}"></span></button>
    </div>`;
}
