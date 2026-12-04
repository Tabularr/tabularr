// Each way to give replaceChildren() its nodes, for tests/js/browser-floor.test.js.
/** @param {HTMLElement} element @param {HTMLTemplateElement} template @param {DocumentFragment|string} either */
export function loneFragments(element, template, either) {
    element.replaceChildren(template.content);
    element.replaceChildren(template.content.cloneNode(true));
    element.replaceChildren(either);
    element.replaceChildren(...template.content.childNodes);
    element.replaceChildren(element, template.content);
    element.replaceChildren(element.cloneNode(true));
    element.replaceChildren("text");
    element.replaceChildren();
    element.append(template.content);
}
