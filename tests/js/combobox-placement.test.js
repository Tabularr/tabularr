import {afterEach, describe, expect, it, vi} from "vitest";
import {comboboxPlacement, createComboBox} from "app/combobox";

describe("combobox placement", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    it("caps a long list near the bottom at its resolved CSS height", () => {
        expect(comboboxPlacement(1600, 320, 650, 678, 700)).toEqual({up: true, height: 320});
    });

    it("opens a capped long list downward when its rendered height fits", () => {
        expect(comboboxPlacement(1600, 320, 280, 308, 700)).toEqual({up: false, height: 320});
    });

    it("keeps a short list below the field", () => {
        expect(comboboxPlacement(60, 320, 600, 628, 700)).toEqual({up: false, height: 60});
    });

    it("keeps an upward list below the covering header", () => {
        expect(comboboxPlacement(1600, 320, 400, 428, 700, 171)).toEqual({up: false, height: 264});
        expect(comboboxPlacement(1600, 320, 450, 478, 700, 171)).toEqual({up: true, height: 271});
    });

    it("keeps room for three options when the viewport squeezes the menu", () => {
        expect(comboboxPlacement(1600, 480, 150, 178, 230, 100)).toEqual({up: false, height: 96});
        expect(comboboxPlacement(40, 480, 150, 178, 230, 100)).toEqual({up: false, height: 40});
    });

    it("measures sticky surfaces in the trigger column and uses the top layer", () => {
        const container = document.createElement("div");
        const header = document.createElement("header");
        header.style.position = "sticky";
        document.body.append(header, container);
        const combo = createComboBox({container, options: [{value: "a", label: "A"}], selectedValue: "a"});
        const wrapper = combo.getElement();
        const menu = wrapper.querySelector(".combobox-menu");
        menu.style.maxHeight = "320px";
        vi.spyOn(wrapper, "getBoundingClientRect").mockReturnValue({left: 200, width: 100, top: 450, bottom: 478, right: 300});
        vi.spyOn(header, "getBoundingClientRect").mockReturnValue({bottom: 171});
        Object.defineProperty(menu, "scrollHeight", {value: 1600});
        vi.spyOn(document, "elementsFromPoint").mockReturnValue([header]);
        vi.stubGlobal("innerHeight", 700);
        const show = vi.spyOn(menu, "showPopover");
        combo.open();
        expect(show).toHaveBeenCalled();
        expect(menu.getAttribute("popover")).toBe("manual");
        expect(wrapper.classList.contains("is-menu-above")).toBe(true);
        expect(parseInt(menu.style.maxHeight)).toBeLessThanOrEqual(271);
        combo.close();
        combo.destroy();
        vi.unstubAllGlobals();
    });
});
