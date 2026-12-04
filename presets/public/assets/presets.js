// What the preset pages add to the shell's script: the previews' frames and the copy buttons.
// A preview is an HTML file of its own for each theme, so a theme change loads the other one.
(() => {
    const root = document.documentElement;
    // The phone's filters fold behind a button only where this script runs to open them.
    root.classList.add("ps-js");
    const siteTheme = () => (root.dataset.theme === "light" ? "light" : "dark");
    let pick = "match";

    const paint = () => {
        for (const frame of document.querySelectorAll("iframe[data-src]")) {
            const theme = "pick" in frame.dataset && pick !== "match" ? pick : siteTheme();
            const src = frame.dataset.src + "?theme=" + theme;
            if (frame.getAttribute("src") !== src) {
                frame.loading = "lazy";
                frame.src = src;
            }
        }
    };
    new MutationObserver(paint).observe(root, {attributes: true, attributeFilter: ["data-theme"]});
    // site.js swaps the list of presets as the visitor types, and the new cards need their frames.
    new MutationObserver(paint).observe(document.body, {childList: true});
    paint();

    for (const button of document.querySelectorAll("[data-theme-pick]")) {
        button.addEventListener("click", () => {
            pick = button.dataset.themePick;
            for (const other of document.querySelectorAll("[data-theme-pick]")) {
                other.setAttribute("aria-pressed", String(other === button));
            }
            paint();
        });
    }

    // The phone's Filters button. site.js swaps the list as the visitor narrows it, so the click is the document's.
    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-filters]");
        const side = button === null ? null : document.getElementById(button.getAttribute("aria-controls"));
        if (side !== null) {
            const isOpen = side.classList.toggle("ps-side--open");
            button.setAttribute("aria-expanded", String(isOpen));
        }
    });

    // Send to My Tabularr opens the person's own Tabularr at its import of this preset, and the app asks the
    // website for the preset itself. The address is kept in this browser's storage alone, and no request of
    // this website carries it.
    const send = document.querySelector("[data-send]");
    if (send !== null) {
        const KEY = "tabularr-address";
        const opener = document.querySelector("[data-send-open]");
        const input = send.querySelector("input");
        const problem = send.querySelector(".ps-send-problem");
        const stored = () => {
            try {
                return localStorage.getItem(KEY) ?? "";
            } catch {
                return "";
            }
        };
        const keep = (value) => {
            try {
                if (value === "") {
                    localStorage.removeItem(KEY);
                } else {
                    localStorage.setItem(KEY, value);
                }
            } catch {
                // A browser that keeps nothing still sends; it asks again next time.
            }
        };
        // An address of the person's Tabularr: http or https, a host, and nothing after it but a path it is served under.
        const base = (text) => {
            try {
                const url = new URL(text.trim());
                return ["http:", "https:"].includes(url.protocol) && url.hostname !== "" && url.search === "" && url.hash === "" && url.username === "" && url.password === ""
                    ? url.origin + url.pathname.replace(/\/+$/, "")
                    : "";
            } catch {
                return "";
            }
        };
        const say = (text) => {
            problem.textContent = text;
            problem.hidden = text === "";
        };
        const toggle = (isOpen) => {
            send.hidden = !isOpen;
            opener.setAttribute("aria-expanded", String(isOpen));
            if (isOpen) {
                input.value = stored();
                say("");
                input.focus();
            }
        };
        opener.hidden = false;
        opener.addEventListener("click", () => toggle(send.hidden));
        send.addEventListener("keydown", (event) => {
            if (event.key === "Escape") {
                toggle(false);
                opener.focus();
            }
        });
        send.querySelector("[data-send-go]").addEventListener("click", () => {
            const address = base(input.value);
            if (address === "") {
                say("Write your Tabularr’s address as your browser shows it, such as http://192.168.1.20:7676.");
                return;
            }
            keep(address);
            window.open(address + "/presets/import/" + send.dataset.send, "_blank", "noopener,noreferrer");
            toggle(false);
        });
        send.querySelector("[data-send-forget]").addEventListener("click", () => {
            keep("");
            input.value = "";
            say("");
            input.focus();
        });
        input.addEventListener("keydown", (event) => {
            if (event.key === "Enter") {
                event.preventDefault();
                send.querySelector("[data-send-go]").click();
            }
        });
    }

    // Share… in Tabularr opens /submit with the preset and what it says of it after a #, which no browser sends. It is
    // kept in this tab's storage across the sign-in, filled into the form, and sent only with Send for approval.
    const SHARE = "ps-share";
    const shared = () => {
        try {
            const data = JSON.parse(sessionStorage.getItem(SHARE) ?? "null");
            return data !== null && typeof data === "object" && typeof data.file === "string" ? data : null;
        } catch {
            return null;
        }
    };
    if (window.location.hash.startsWith("#share=") && window.location.hash.length <= 90000) {
        try {
            const packed = window.location.hash.slice(7).replace(/-/g, "+").replace(/_/g, "/");
            const text = new TextDecoder().decode(Uint8Array.from(atob(packed), (c) => c.charCodeAt(0)));
            sessionStorage.setItem(SHARE, JSON.stringify(JSON.parse(text)));
        } catch {
            // A link that is not one of Tabularr's fills nothing.
        }
        history.replaceState(null, "", window.location.pathname + window.location.search);
    }
    const share = shared();
    const note = document.querySelector("[data-share-note]");
    if (share !== null && note !== null) {
        const fill = (id, value) => {
            const field = document.getElementById(id);
            if (field !== null && typeof value === "string" && field.value.trim() === "") {
                field.value = value;
            }
        };
        fill("ps-preset", share.file);
        fill("ps-description", share.description);
        fill("ps-words", share.words);
        const category = document.getElementById("ps-category");
        if (category !== null && category.value === "" && [...category.options].some((option) => option.value === share.category)) {
            category.value = share.category;
        }
        const license = [...document.querySelectorAll("input[name='license']")].find((radio) => radio.value === share.license);
        if (license !== undefined) {
            license.checked = true;
        }
        note.hidden = false;
        document.querySelector("form[action='/submit/send']")?.addEventListener("submit", () => {
            try {
                sessionStorage.removeItem(SHARE);
            } catch {
                // Storage that cannot be written holds nothing to remove.
            }
        });
    }

    // A file dropped or chosen goes into the box as text, and only the text is sent.
    const drop = document.querySelector("[data-drop]");
    if (drop !== null) {
        const box = document.getElementById("ps-preset");
        const picker = drop.querySelector("[data-drop-file]");
        const take = async (file) => {
            if (file !== undefined) {
                box.value = await file.text();
            }
        };
        drop.hidden = false;
        picker.addEventListener("change", () => take(picker.files[0]));
        drop.addEventListener("dragover", (event) => {
            event.preventDefault();
            drop.classList.add("ps-drop--over");
        });
        drop.addEventListener("dragleave", () => drop.classList.remove("ps-drop--over"));
        drop.addEventListener("drop", (event) => {
            event.preventDefault();
            drop.classList.remove("ps-drop--over");
            take(event.dataTransfer.files[0]);
        });
    }

    // Copies text, also where the clipboard is not offered, such as on a plain address.
    const copy = async (text) => {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            const area = document.createElement("textarea");
            area.value = text;
            area.className = "ps-copy-area";
            document.body.append(area);
            area.select();
            const done = document.execCommand("copy");
            area.remove();
            return done;
        }
    };
    for (const button of document.querySelectorAll("[data-copy], [data-copy-link]")) {
        const label = button.textContent;
        let timer = 0;
        button.addEventListener("click", async () => {
            const text = "copyLink" in button.dataset
                ? window.location.origin + window.location.pathname
                : document.getElementById(button.dataset.copy).textContent;
            const done = await copy(text);
            // A copy counts as a download. Nothing waits for it.
            if (done && "count" in button.dataset) {
                fetch(button.dataset.count, {method: "POST", body: new URLSearchParams(), keepalive: true}).catch(() => {});
            }
            button.textContent = done ? button.dataset.copied : "Could not copy";
            clearTimeout(timer);
            timer = setTimeout(() => { button.textContent = label; }, 1600);
        });
    }
})();
