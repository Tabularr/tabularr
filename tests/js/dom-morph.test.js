/**
 * Tests for dom-morph.js, the in-place patch the task monitor applies its pulls with.
 *
 * Mirrors: web/assets/js/app/dom-morph.js
 */

import {describe, expect, it} from 'vitest';
import {morphChildren, morphElement} from 'app/dom-morph';

function fragment(html) {
    const template = document.createElement('template');
    template.innerHTML = html;
    return template.content;
}

describe('morphChildren()', () => {
    it('keeps a node the new markup leaves unchanged and patches the one that changed', () => {
        const list = document.createElement('div');
        list.innerHTML = '<p id="a">one</p><p id="b">two</p>';
        const a = list.querySelector('#a');
        const b = list.querySelector('#b');
        const bText = b.firstChild;

        morphChildren(list, fragment('<p id="a">one</p><p id="b" class="x">three</p>'));

        expect(list.querySelector('#a')).toBe(a);
        expect(list.querySelector('#b')).toBe(b);
        expect(b.firstChild).toBe(bText);
        expect(b.outerHTML).toBe('<p id="b" class="x">three</p>');
    });

    it('pairs elements by id across a reorder, adds new ones and drops stale ones', () => {
        const list = document.createElement('div');
        list.innerHTML = '<p id="a">a</p><p id="b">b</p><p id="c">c</p>';
        const c = list.querySelector('#c');
        const a = list.querySelector('#a');

        morphChildren(list, fragment('<p id="c">c</p><p id="d">d</p><p id="a">a</p>'));

        expect(list.innerHTML).toBe('<p id="c">c</p><p id="d">d</p><p id="a">a</p>');
        expect(list.querySelector('#c')).toBe(c);
        expect(list.querySelector('#a')).toBe(a);
    });

    it('never takes a kept element out of the page when an element before it leaves or one arrives', async () => {
        // A browser moves focus off an element taken out of the page, even for the moment of a
        // move, so a person working in a row after one that left would lose their place.
        const list = document.createElement('div');
        document.body.appendChild(list);
        list.innerHTML = '\n<p id="a">a</p>\n<p id="b">b</p>\n<p id="c">c</p>\n<p id="d">d</p>\n';
        const removed = [];
        const observer = new MutationObserver((records) => records.forEach((record) => removed.push(...Array.from(record.removedNodes))));
        observer.observe(list, {childList: true});

        morphChildren(list, fragment('\n<p id="new">new</p>\n<p id="b">b</p>\n<p id="d">d</p>\n'));
        await Promise.resolve();
        observer.disconnect();
        list.remove();

        expect(list.innerHTML).toBe('\n<p id="new">new</p>\n<p id="b">b</p>\n<p id="d">d</p>\n');
        expect(removed.filter((node) => node instanceof Element).map((node) => node.id)).toEqual(['a', 'c']);
    });

    it('pairs a refresh that starts without the blank text the page was first drawn with', () => {
        // The page includes the part on a line of its own, and the refresh answers with the part alone.
        const region = document.createElement('div');
        region.innerHTML = '\n    <header>Files</header>\n<div class="list"><p id="a">a</p></div>\n<footer>1</footer>\n';
        const [header, list, footer] = Array.from(region.children);

        morphChildren(region, fragment('<header>Files</header>\n<div class="list"><p id="a">b</p></div>\n<nav id="pager">1 of 1</nav>\n<footer>2</footer>\n'));

        expect(region.innerHTML).toBe('<header>Files</header>\n<div class="list"><p id="a">b</p></div>\n<nav id="pager">1 of 1</nav>\n<footer>2</footer>\n');
        expect([region.children[0], region.children[1], region.children[3]]).toEqual([header, list, footer]);
        expect(region.children[1]).toBe(list);
        expect(region.children[3]).toBe(footer);
    });

    it('pairs rows by data-morph-key, so a row that leaves takes no other row\'s place', () => {
        const list = document.createElement('div');
        list.innerHTML = '<p data-morph-key="1">one</p><p data-morph-key="2">two</p><p data-morph-key="3">three</p>';
        const three = list.querySelector('[data-morph-key="3"]');
        three.setAttribute('data-details', 'open');

        morphChildren(list, fragment('<p data-morph-key="1">one</p><p data-morph-key="3">three</p><p data-morph-key="4">four</p>'));

        expect(list.querySelector('[data-morph-key="3"]')).toBe(three);
        expect([...list.children].map((row) => row.textContent)).toEqual(['one', 'three', 'four']);
        expect(three.hasAttribute('data-details')).toBe(false);
    });

    it('leaves a kept keyed row exactly as it is, and patches a kept row that has no key', () => {
        const list = document.createElement('div');
        list.innerHTML = '<p class="row" data-morph-key="1" data-details="open">opened</p><p class="row">plain</p>';
        const one = list.querySelector('[data-morph-key="1"]');

        morphChildren(list, fragment('<p class="row" data-morph-key="1">closed</p><p class="row">drawn</p>'), {keep: '.row'});

        expect(list.querySelector('[data-morph-key="1"]')).toBe(one);
        expect(one.outerHTML).toBe('<p class="row" data-morph-key="1" data-details="open">opened</p>');
        expect(list.children[1].textContent).toBe('drawn');
    });

    it('keeps the open state a reader gave a details element', () => {
        const list = document.createElement('div');
        list.innerHTML = '<details><summary>More</summary><span>x</span></details>';
        list.querySelector('details').open = true;

        morphChildren(list, fragment('<details><summary>More</summary><span>y</span></details>'));

        expect(list.querySelector('details').open).toBe(true);
        expect(list.querySelector('span').textContent).toBe('y');
    });

    it('keeps the open state a reader gave a menu button, and patches the rest of it', () => {
        const list = document.createElement('div');
        list.innerHTML = '<button id="pages" aria-haspopup="menu" aria-expanded="false" title="Pages">Pages</button>';
        const button = list.querySelector('#pages');
        button.setAttribute('aria-expanded', 'true');

        morphChildren(list, fragment('<button id="pages" aria-haspopup="menu" aria-expanded="false" title="Pages, 12 files">Pages 12</button>'));

        expect(list.querySelector('#pages')).toBe(button);
        expect(button.getAttribute('aria-expanded')).toBe('true');
        expect(button.getAttribute('title')).toBe('Pages, 12 files');
        expect(button.textContent).toBe('Pages 12');
    });

    it('patches aria-expanded on an element that opens no menu, because the server knows that state', () => {
        const list = document.createElement('div');
        list.innerHTML = '<button id="row" aria-expanded="true">Row</button>';

        morphChildren(list, fragment('<button id="row" aria-expanded="false">Row</button>'));

        expect(list.querySelector('#row').getAttribute('aria-expanded')).toBe('false');
    });

    it('leaves the inside of an opaque element to its script until its configuration changes', () => {
        const list = document.createElement('div');
        list.innerHTML = '<div id="combo" data-combo="{&quot;v&quot;:1}" class="combo-initialized"><span class="built">built</span></div>';
        const combo = list.querySelector('#combo');
        const options = {opaque: '[data-combo]'};

        morphChildren(list, fragment('<div id="combo" data-combo="{&quot;v&quot;:1}"></div>'), options);
        expect(list.querySelector('#combo')).toBe(combo);
        expect(combo.querySelector('.built')).not.toBeNull();

        morphChildren(list, fragment('<div id="combo" data-combo="{&quot;v&quot;:2}"></div>'), options);
        expect(list.querySelector('#combo')).not.toBe(combo);
        expect(list.querySelector('#combo').children).toHaveLength(0);
    });
});

describe('morphChildren() with stand-ins', () => {
    it('keeps the live row a stand-in names as it is and in its place, and puts a new row before it', () => {
        const list = document.createElement('div');
        list.innerHTML = '<div id="r1" class="row lead is-open" data-x="1"><b>one</b></div><div id="r2" class="row" data-x="2"><b>two</b></div>';
        const [r1, r2] = list.children;
        const inside = r1.firstChild;
        const changed = [];

        morphChildren(list, fragment('<div id="r3" class="row lead"><b>three</b></div>'
            + '<div id="r1" class="row" data-morph-same="lead"></div><div id="r2" class="row" data-morph-same="lead"></div>'), {changed});

        expect(Array.from(list.children).map((row) => row.id)).toEqual(['r3', 'r1', 'r2']);
        expect(list.children[1]).toBe(r1);
        expect(list.children[2]).toBe(r2);
        expect(r1.firstChild).toBe(inside);
        expect(r1.getAttribute('data-x')).toBe('1');
        expect(r1.hasAttribute('data-morph-same')).toBe(false);
        // The stand-in decides only the classes it names, so a class a script gave the row stays.
        expect(r1.className).toBe('row is-open');
        expect(changed.map((element) => element.id)).toEqual(['r3']);
    });

    it('takes out a live row the answer neither draws nor stands in for', () => {
        const list = document.createElement('div');
        list.innerHTML = '<div id="r1">one</div><div id="r2">two</div><div id="r3">three</div>';

        morphChildren(list, fragment('<div id="r1" data-morph-same=""></div><div id="r3" data-morph-same=""></div>'));

        expect(list.innerHTML).toBe('<div id="r1">one</div><div id="r3">three</div>');
    });

    it('names a stand-in whose row the page does not hold, and puts nothing in its place', () => {
        const list = document.createElement('div');
        list.innerHTML = '<div id="r1">one</div>';
        const missing = [];

        morphChildren(list, fragment('<div id="r1" data-morph-same=""></div><div id="r9" data-morph-same=""></div>'), {missing});

        expect(missing).toEqual(['#r9']);
        expect(list.innerHTML).toBe('<div id="r1">one</div>');
    });
});

describe('morphElement()', () => {
    it('removes attributes the new markup drops', () => {
        const element = document.createElement('div');
        element.setAttribute('hidden', '');
        element.setAttribute('data-x', '1');

        morphElement(element, fragment('<div data-x="2"></div>').firstElementChild);

        expect(element.hasAttribute('hidden')).toBe(false);
        expect(element.getAttribute('data-x')).toBe('2');
    });
});
