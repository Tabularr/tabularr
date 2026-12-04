import {expect} from "@playwright/test";
import {expectContained, expectNoPageOverflow} from "./visual-helpers.js";

/** Checks the shell and the vertical regions that keep its actions reachable. */
export async function expectShortDialog(page, dialog) {
    await expect(dialog).toBeVisible();
    await expectContained(dialog, page);
    const chrome = dialog.locator(".modal-header:visible, .modal-title:visible, .modal-close:visible, .modal-footer:visible, .modal-footer button:visible, .modal-footer a.btn:visible");
    expect(await chrome.count()).toBeGreaterThan(0);
    for (const element of await chrome.all()) {
        await expectContained(element, page);
    }
    const overlaps = await dialog.evaluate((root) => {
        const visible = (element) => element.getClientRects().length > 0 && !element.closest("[hidden]");
        const problems = [];
        for (const parent of [root, ...root.querySelectorAll(".modal-form, .br-body, .tpb")]) {
            const children = Array.from(parent.children).filter(visible).filter((child) => {
                const style = getComputedStyle(child);
                return style.visibility !== "hidden" && !["absolute", "fixed"].includes(style.position);
            });
            for (let index = 1; index < children.length; index++) {
                const before = children[index - 1].getBoundingClientRect();
                const after = children[index].getBoundingClientRect();
                if (after.top < before.bottom - 1) {
                    problems.push(`${children[index - 1].className} overlaps ${children[index].className}`);
                }
            }
        }
        return problems;
    });
    expect(overlaps).toEqual([]);
    const unreachable = await dialog.evaluate((root) => {
        const problems = [];
        for (const element of root.querySelectorAll("*")) {
            const style = getComputedStyle(element);
            if (!["auto", "scroll"].includes(style.overflowY) || element.scrollHeight <= element.clientHeight + 1 || element.clientHeight === 0) {
                continue;
            }
            const original = element.scrollTop;
            element.scrollTop = element.scrollHeight;
            if (element.scrollTop + element.clientHeight < element.scrollHeight - 1) {
                problems.push(element.id || element.className);
            }
            element.scrollTop = original;
        }
        return problems;
    });
    expect(unreachable).toEqual([]);
    await expectNoPageOverflow(page);
}

/** A pane keeps readable space and can reach its final row when it overflows. */
export async function expectUsablePane(pane) {
    await expect(pane).toBeVisible();
    await pane.scrollIntoViewIfNeeded();
    const metrics = await pane.evaluate((element) => {
        const original = element.scrollTop;
        element.scrollTop = element.scrollHeight;
        const reachedEnd = element.scrollTop + element.clientHeight >= element.scrollHeight - 1;
        element.scrollTop = original;
        const box = element.getBoundingClientRect();
        let visibleHeight = Math.min(box.bottom, innerHeight) - Math.max(box.top, 0);
        for (let parent = element.parentElement; parent; parent = parent.parentElement) {
            if (["hidden", "auto", "scroll", "clip"].includes(getComputedStyle(parent).overflowY)) {
                const bounds = parent.getBoundingClientRect();
                visibleHeight = Math.min(visibleHeight, Math.min(box.bottom, bounds.bottom) - Math.max(box.top, bounds.top));
            }
        }
        return {height: element.clientHeight, visibleHeight, overflows: element.scrollHeight > element.clientHeight + 1, reachedEnd};
    });
    expect(metrics.height).toBeGreaterThanOrEqual(120);
    expect(metrics.visibleHeight).toBeGreaterThanOrEqual(119);
    if (metrics.overflows) {
        expect(metrics.reachedEnd).toBe(true);
    }
}
