(() => {
    "use strict";

    /* The workspace inside the page of ILIAS; its state classes (busy, "My prompts" open) sit on this element. */
    const root = document.querySelector(".lpa");
    const config = JSON.parse(root?.dataset.config || "{}");
    const t = (key, ...values) => {
        let text = config.labels?.[key] ?? key;
        for (const value of values) text = text.replace(/%[sd]/u, () => String(value));
        return text;
    };

    const $ = selector => document.querySelector(selector);
    const actions = $(".lpa-actions");
    const log = $(".lpa-log");
    const composer = $(".lpa-composer");
    const input = $("#lpa-input");
    const sendButton = composer.querySelector("button");
    const stage = $(".lpa-stage");
    const badge = $(".lpa-badge");
    const status = $(".lpa-status");

    $(".lpa-name").textContent = t("tool_name");
    $(".lpa-context").textContent = config.moduleTitle + " › " + config.pageTitle;
    $("#lpa-chat-title").textContent = t("tool_name");
    $("#lpa-preview-title").textContent = t("ws_preview_title");
    $('label[for="lpa-input"]').textContent = t("ws_placeholder");
    input.placeholder = t("ws_placeholder");
    sendButton.textContent = t("ws_send");
    const editorLink = $(".lpa-editor");
    editorLink.href = config.editUrl;
    editorLink.textContent = t("ws_back");

    /*
     * Two places in the learning module where the teacher continues by hand, as buttons of the top bar:
     * "Präsentationsmodus" (the page as learners see it in ILIAS) and "Neue Seite" (the pages of the page's chapter,
     * where ILIAS adds new pages; without a chapter the chapter overview of the module).
     */
    const moduleLinks = document.createElement("span");
    moduleLinks.className = "lpa-module-links";
    for (const [keys, label] of [[["presentation"], "ws_menu_presentation"], [["pages", "chapters"], "ws_menu_new_page"]]) {
        const href = keys.map(key => config.links?.[key]).find(Boolean);
        if (!href) continue;
        const link = document.createElement("a");
        link.className = "btn btn-default";
        link.href = href;
        link.textContent = t(label);
        moduleLinks.append(link);
    }
    editorLink.before(moduleLinks);

    /*
     * The AI connection in the top bar: green when it works, red with the reason of the last refusal, grey while nothing
     * is known yet. A click answers in the chat with the details and offers a check with a short request.
     */
    if (config.aiStatus) {
        const status = document.createElement("span");
        status.setAttribute("role", "button");
        status.tabIndex = 0;
        const draw = state => {
            config.aiStatus = state;
            status.className = "lpa-ai-status lpa-ai-" + (state.state || (state.ok ? "ok" : "failed"));
            const title = document.createElement("span");
            title.className = "lpa-ai-title";
            title.textContent = state.text;
            status.replaceChildren(title);
            status.title = state.detail;
            if (state.state === "failed") {
                const detail = document.createElement("small");
                detail.textContent = state.detail;
                status.append(detail);
            }
        };
        const check = async () => {
            status.querySelector(".lpa-ai-title").textContent = t("ws_ai_checking");
            try {
                draw((await request({ action: "ai_check" }, false)).aiStatus);
                showInfo();
            } catch (error) {
                draw(config.aiStatus);
                message("assistant", error.message);
            }
        };
        const showInfo = () => message("assistant", config.aiStatus.info, [[t("ws_ai_check"), check]]);
        draw(config.aiStatus);
        status.addEventListener("click", showInfo);
        status.addEventListener("keydown", event => {
            if (event.key === "Enter" || event.key === " ") {
                event.preventDefault();
                showInfo();
            }
        });
        moduleLinks.before(status);
    }

    const chatKey = "lpa.chat." + config.pageId;
    /* The target level of this page, stored by the plugin (suggested at the import or confirmed in the chat). */
    let pageLevel = config.pageLevel?.level ?? "";
    let busy = false;

    /* ---------- chat ---------- */

    /*
     * The text of a message; the values in "bold" (a chosen level, page plan or pattern page) are set in bold at their
     * first place in the text, the rest stays plain text.
     */
    function messageBody(text, bold = []) {
        const body = document.createElement("p");
        let rest = text;
        for (const value of bold.filter(value => typeof value === "string" && value !== "")) {
            const index = rest.indexOf(value);
            if (index < 0) continue;
            const strong = document.createElement("strong");
            strong.textContent = value;
            body.append(document.createTextNode(rest.slice(0, index)), strong);
            rest = rest.slice(index + value.length);
        }
        body.append(document.createTextNode(rest));
        return body;
    }

    function message(role, text, buttons = [], bold = []) {
        const item = document.createElement("div");
        item.className = "lpa-message lpa-message-" + role;
        item.append(messageBody(text, bold));
        if (buttons.length) {
            const row = document.createElement("div");
            row.className = "lpa-message-buttons";
            for (const [label, handler, primary] of buttons) {
                const button = document.createElement("button");
                button.type = "button";
                button.className = "btn btn-sm " + (primary ? "btn-primary" : "btn-default");
                button.textContent = label;
                button.addEventListener("click", () => {
                    if (busy) return;
                    row.remove();
                    handler();
                });
                row.append(button);
            }
            item.append(row);
        }
        log.append(item);
        for (const indicator of activeIndicators) log.append(indicator);
        log.scrollTop = log.scrollHeight;
        if (!buttons.length) remember(role, text, bold);
        return item;
    }

    function remember(role, text, bold = []) {
        try {
            const history = JSON.parse(sessionStorage.getItem(chatKey) || "[]");
            history.push({ role, text, bold });
            sessionStorage.setItem(chatKey, JSON.stringify(history.slice(-40)));
        } catch {
            // The conversation simply starts fresh if tab storage is unavailable.
        }
    }

    function restoreHistory() {
        try {
            for (const { role, text, bold } of JSON.parse(sessionStorage.getItem(chatKey) || "[]")) {
                const item = document.createElement("div");
                item.className = "lpa-message lpa-message-" + role;
                item.append(messageBody(text, Array.isArray(bold) ? bold : []));
                log.append(item);
            }
        } catch {
            sessionStorage.removeItem(chatKey);
        }
        log.scrollTop = log.scrollHeight;
    }

    /* A running step: a spinner and the time so far show that the assistant is still working; it stays at the bottom. */
    const activeIndicators = new Set();

    function working(text) {
        const item = document.createElement("div");
        item.className = "lpa-message lpa-message-assistant lpa-working";
        const label = document.createElement("span");
        label.className = "lpa-working-label";
        label.textContent = text;
        const time = document.createElement("span");
        time.className = "lpa-working-time";
        item.append(label, time);
        const started = Date.now();
        const timer = setInterval(() => {
            const seconds = Math.floor((Date.now() - started) / 1000);
            time.textContent = " · " + Math.floor(seconds / 60) + ":" + String(seconds % 60).padStart(2, "0");
        }, 1000);
        const remove = item.remove.bind(item);
        item.remove = () => {
            clearInterval(timer);
            activeIndicators.delete(item);
            remove();
        };
        activeIndicators.add(item);
        log.append(item);
        log.scrollTop = log.scrollHeight;
        return item;
    }

    function setBusy(value) {
        busy = value;
        sendButton.disabled = value;
        for (const button of actions.querySelectorAll("button")) button.disabled = value;
        root.classList.toggle("lpa-busy", value);
    }

    /*
     * One request to the server. If the connection itself fails (the browser reports "Failed to fetch", for example while
     * the server restarts or the network drops for a moment), it is tried once more after a short pause.
     */
    async function request(payload, retry = true) {
        try {
            return await requestOnce(payload);
        } catch (error) {
            if (!retry || !(error instanceof TypeError)) throw error;
            await new Promise(resolve => setTimeout(resolve, 5000));
            try {
                return await requestOnce(payload);
            } catch (second) {
                throw second instanceof TypeError ? new Error(t("ws_connection_failed")) : second;
            }
        }
    }

    async function requestOnce(payload) {
        const multipart = payload instanceof FormData;
        const response = await fetch(config.endpoint, {
            method: "POST",
            credentials: "same-origin",
            headers: {
                ...(!multipart && { "Content-Type": "application/json" }),
                "X-XLPA-CSRF": config.csrf,
                // All requests of one action share this id in the run history of the administration.
                "X-XLPA-Interaction": interaction.id
            },
            body: multipart ? payload : JSON.stringify({ ...payload, contextRef: config.refId })
        });
        const result = await response.json().catch(() => null);
        if (result?.traceId) interaction.traced = true;
        if (!response.ok || result === null) {
            // Without JSON the server stopped (often a time limit); the HTTP status then helps to find the cause.
            // Technical details of server errors are only written to the ILIAS log, never sent to the browser.
            const reason = result === null ? " (HTTP " + response.status + ")" : "";
            throw new Error((result?.error || t("assistant_unavailable")) + reason);
        }
        return result;
    }

    async function run(label, task) {
        if (busy) return;
        setBusy(true);
        startInteraction();
        const indicator = working(label);
        try {
            await task();
        } catch (error) {
            message("assistant", error.message);
        } finally {
            indicator.remove();
            setBusy(false);
            if (interaction.traced && config.trace) ratingPrompt(interaction.id);
        }
    }

    /*
     * The current action of the chat. Its id goes with every request, so that the administration sees the requests of
     * one action together; "traced" tells whether the server recorded one, which the teacher can then rate.
     */
    let interaction = { id: "", traced: false };

    function startInteraction() {
        const id = (crypto.randomUUID?.() ?? Date.now().toString(36) + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9-]/gu, "");
        interaction = { id, traced: false };
        // A rating that was not used is replaced by the one of the new action.
        log.querySelectorAll(".lpa-rating:not(.lpa-rating-used)").forEach(item => item.remove());
    }
    startInteraction();

    /* A rating of the result: thumbs up or down, then an optional comment, all stored with the run history. */
    function ratingPrompt(id) {
        const item = document.createElement("div");
        item.className = "lpa-message lpa-message-assistant lpa-rating";
        const question = document.createElement("span");
        question.textContent = t("run_feedback_question") + " ";
        const note = document.createElement("p");
        note.className = "lpa-rating-note";
        const comment = document.createElement("textarea");
        comment.className = "form-control";
        comment.rows = 3;
        comment.maxLength = 4000;
        comment.hidden = true;
        let rating = 0;
        const send = async text => {
            try {
                await fetch(config.endpoint, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: { "Content-Type": "application/json", "X-XLPA-CSRF": config.csrf },
                    body: JSON.stringify({ action: "run_feedback", interaction: id, rating, text, contextRef: config.refId })
                }).then(response => { if (!response.ok) throw new Error(); });
                note.textContent = t("run_feedback_thanks");
            } catch {
                note.textContent = t("run_feedback_failed");
            }
        };
        const submit = button(t("run_feedback_send"), "btn-default btn-sm", async () => {
            submit.disabled = true;
            await send(comment.value.trim());
            comment.hidden = true;
            submit.hidden = true;
        });
        submit.hidden = true;
        const thumbs = [[1, "👍", "run_feedback_good", "run_feedback_comment_good"], [-1, "👎", "run_feedback_bad", "run_feedback_comment_bad"]]
            .map(([value, symbol, title, placeholder]) => {
                const thumb = button(symbol, "btn-default btn-sm", async () => {
                    rating = value;
                    item.classList.add("lpa-rating-used");
                    thumbs.forEach(other => { other.disabled = true; other.classList.toggle("btn-primary", other === thumb); });
                    comment.placeholder = t(placeholder);
                    comment.hidden = false;
                    submit.hidden = false;
                    await send("");
                });
                thumb.title = t(title);
                thumb.setAttribute("aria-label", t(title));
                return thumb;
            });
        const row = document.createElement("p");
        row.append(question, ...thumbs);
        item.append(row, comment, submit, note);
        log.append(item);
        log.scrollTop = log.scrollHeight;
    }

    function setStatus(text, kind) {
        status.textContent = "";
        badge.textContent = text;
        badge.dataset.kind = kind || "";
    }

    /* ---------- preview ---------- */

    function frameDocument(bodyHtml) {
        const links = (config.styles || []).map(href => `<link rel="stylesheet" href="${escapeHtml(href)}">`).join("");
        return `<!doctype html><html><head><meta charset="utf-8"><base href="${escapeHtml(location.href)}">${links}`
            + `<style>body{margin:0;background:#fff;overflow-x:hidden}table,figure,.ilc_media_cont_MediaContainer{max-width:100%}main{box-sizing:border-box;max-width:60rem;margin:0 auto;padding:1.5rem 2rem 3rem}`
            + `img{max-width:100%;height:auto}details{margin:.5rem 0;border:1px solid #d6dde5;border-radius:4px}`
            + `summary{cursor:pointer;padding:.5rem .75rem;font-weight:600}details>div{padding:0 .75rem .75rem}`
            + `.lpa-changed{background:#fff1a8;box-shadow:0 0 0 .2rem #fff1a8;border-radius:2px}</style>`
            + `</head><body><main>${bodyHtml}</main></body></html>`;
    }

    function showFrame(bodyHtml) {
        const frame = document.createElement("iframe");
        frame.className = "lpa-frame";
        frame.title = t("ws_preview_title");
        frame.setAttribute("sandbox", "allow-same-origin");
        frame.srcdoc = frameDocument(bodyHtml);
        const previous = stage.querySelector(".lpa-frame");
        const scroll = previous?.contentWindow?.scrollY ?? 0;
        frame.addEventListener("load", () => frame.contentWindow?.scrollTo(0, scroll), { once: true });
        stage.replaceChildren(frame);
    }

    /* Texts of the saved page with their block, to highlight what a draft changes. */
    let savedTexts = null;

    function previewTexts(preview) {
        const selector = "p, h1, h2, h3, h4, h5, h6, td, th, li, summary, figcaption";
        const items = [...preview.querySelectorAll(selector)].filter(element => !element.querySelector(selector));
        return items.map(element => {
            const block = element.closest("[class*='ilc_section_']")?.className.match(/ilc_section_\w+/)?.[0] ?? "";
            return { element, key: block + "|" + element.textContent.replace(/\s+/gu, "") };
        }).filter(item => item.key.split("|")[1] !== "");
    }

    function renderedPage(html, draft = false) {
        const preview = new DOMParser().parseFromString(html, "text/html");
        for (const toggler of preview.querySelectorAll(".il_VAccordionToggleDef, .il_HAccordionToggleDef")) {
            const content = toggler.nextElementSibling;
            if (!content) continue;
            const details = preview.createElement("details");
            const summary = preview.createElement("summary");
            summary.textContent = toggler.textContent.trim();
            details.open = !content.classList.contains("ilAccHideContent");
            content.classList.remove("ilAccHideContent");
            toggler.replaceWith(details);
            details.append(summary, content);
        }
        for (const element of preview.querySelectorAll("script, form, input, button")) element.remove();
        renderPowers(preview);
        for (const link of preview.querySelectorAll("a[href]")) link.removeAttribute("href");
        if (!draft) {
            savedTexts = new Set(previewTexts(preview).map(item => item.key));
        } else if (savedTexts) {
            // New, reworded or restyled content is highlighted; a closed accordion shows it on its title.
            for (const item of previewTexts(preview)) {
                if (!savedTexts.has(item.key)) item.element.classList.add("lpa-changed");
            }
            for (const details of preview.querySelectorAll("details")) {
                if (details.querySelector(".lpa-changed")) details.querySelector("summary")?.classList.add("lpa-changed");
            }
        }
        return preview.body.innerHTML;
    }

    /** MathJax cannot run in the sandboxed preview, so simple powers in TeX are shown as MathML. */
    /** Shows formulas in the preview, which has no MathJax: powers and indices as MathML, the rest as text. */
    function renderPowers(preview) {
        const ns = "http://www.w3.org/1998/Math/MathML";
        const walker = preview.createTreeWalker(preview.body, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) nodes.push(walker.currentNode);
        const pattern = /\[tex\]\s*([\s\S]*?)\s*\[\/tex\]|\\\(\s*([\s\S]*?)\s*\\\)|\\\[\s*([\s\S]*?)\s*\\\]/gu;
        const symbols = { "\\leq": "≤", "\\geq": "≥", "\\cdot": "·", "\\times": "×", "\\pm": "±", "\\le": "≤", "\\ge": "≥", "\\neq": "≠", "\\approx": "≈", "\\,": " " };
        const formula = source => {
            let text = source;
            for (const [command, symbol] of Object.entries(symbols)) text = text.split(command).join(symbol);
            const math = preview.createElementNS(ns, "math");
            const row = math.appendChild(preview.createElementNS(ns, "mrow"));
            const script = /([\p{L}\p{N}.\])]+)([\^_])\{([^{}]*)\}|([\p{L}\p{N}.\])]+)([\^_])([\p{L}\p{N}])/gu;
            let end = 0;
            for (const match of text.matchAll(script)) {
                if (match.index > end) row.appendChild(preview.createElementNS(ns, "mtext")).textContent = text.slice(end, match.index);
                const node = row.appendChild(preview.createElementNS(ns, (match[2] ?? match[5]) === "^" ? "msup" : "msub"));
                node.appendChild(preview.createElementNS(ns, "mn")).textContent = match[1] ?? match[4];
                node.appendChild(preview.createElementNS(ns, "mn")).textContent = match[3] ?? match[6];
                end = match.index + match[0].length;
            }
            if (end < text.length) row.appendChild(preview.createElementNS(ns, "mtext")).textContent = text.slice(end);
            return math;
        };
        for (const node of nodes) {
            pattern.lastIndex = 0;
            if (!pattern.test(node.data)) continue;
            pattern.lastIndex = 0;
            const fragment = preview.createDocumentFragment();
            let end = 0;
            for (const match of node.data.matchAll(pattern)) {
                fragment.append(node.data.slice(end, match.index));
                fragment.append(formula(match[1] ?? match[2] ?? match[3]));
                end = match.index + match[0].length;
            }
            fragment.append(node.data.slice(end));
            node.replaceWith(fragment);
        }
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/gu, character => ({
            "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
        })[character]);
    }

    /** Renders an import draft with the ILIAS content classes, before it exists as a page. */
    function draftHtml(page, media) {
        const lines = text => escapeHtml(text).replace(/\n/gu, "<br>");
        let html = '<div class="ilc_page_Page">';
        for (const block of page.blocks) {
            for (const id of block.imageIds ?? []) {
                const image = media?.[id];
                if (image) html += `<div class="ilc_media_cont_MediaContainer"><img alt="" src="data:${escapeHtml(image.mime)};base64,${image.data}" width="${image.displayWidth}"></div>`;
            }
            if (block.rows) {
                html += '<table class="ilc_table_StandardTable">' + block.rows.map((row, index) =>
                    "<tr>" + row.map(cell => (index < (block.headerRows ?? 1) ? "<th" : "<td")
                        + ' class="ilc_table_cell_' + (index < (block.headerRows ?? 1) ? 'StandardHeader' : 'StandardCell1')
                        + '">' + lines(cell) + (index < (block.headerRows ?? 1) ? "</th>" : "</td>")).join("") + "</tr>"
                ).join("") + "</table>";
                continue;
            }
            if (!block.text) continue;
            if (block.heading) {
                html += `<h${block.heading} class="ilc_heading${block.heading}_Headline${block.heading}">${escapeHtml(block.text)}</h${block.heading}>`;
                continue;
            }
            const paragraph = `<div class="ilc_Paragraph ilc_text_block_Standard">${lines(block.text)}</div>`;
            html += block.callout ? `<div class="ilc_section_${escapeHtml(block.callout)}">${paragraph}</div>` : paragraph;
        }
        return html + "</div>";
    }

    /* ---------- import into an empty page ---------- */

    const importState = { token: "", draft: null, append: false, level: "" };

    /* A page with content gets the material after its existing content; "back" returns to the page. */
    function showDropZone(append = false) {
        importState.append = append;
        const zone = document.createElement("div");
        zone.className = "lpa-drop";
        // Compact: the rights and the three ways on top, the room below for the chosen way (the tree needs it).
        zone.innerHTML = `<label class="lpa-rights"><input type="checkbox"> <span></span></label>
            <div class="lpa-source-tabs" role="tablist"></div>
            <div class="lpa-source-panel" data-source="file" role="tabpanel">
                <img class="lpa-drop-logo" src="${escapeHtml(document.querySelector(".lpa-logo").src)}" alt="">
                <h3></h3><p class="lpa-drop-hint"></p>
                <label class="btn btn-primary lpa-choose"><span></span><input type="file" accept=".pdf,.docx" hidden></label></div>
            <div class="lpa-source-panel" data-source="repository" role="tabpanel" hidden><ul class="c-tree lpa-ilias-tree" role="tree"></ul></div>
            <form class="lpa-source-panel lpa-ilias-pick" data-source="search" role="tabpanel" hidden>
                <div class="lpa-ilias-search"><input type="search" class="form-control input-sm">
                <button type="submit" class="btn btn-default btn-sm"></button></div><ul class="lpa-ilias-results"></ul></form>`;
        zone.querySelector("h3").textContent = t("ws_drop_title");
        zone.querySelector(".lpa-drop-hint").textContent = t("ws_drop_hint");
        zone.querySelector(".lpa-rights span").textContent = t("ws_rights");
        zone.querySelector(".lpa-choose span").textContent = t("ws_choose_file");
        const rights = zone.querySelector(".lpa-rights input");
        const choose = zone.querySelector(".lpa-choose");
        const fileInput = zone.querySelector('input[type="file"]');
        const refresh = () => choose.classList.toggle("disabled", !rights.checked);
        rights.addEventListener("change", refresh);
        refresh();
        choose.addEventListener("click", event => {
            if (!rights.checked) {
                event.preventDefault();
                rights.focus();
            }
        });
        fileInput.addEventListener("change", () => {
            const file = fileInput.files[0];
            fileInput.value = "";
            if (file) importFile(file, rights.checked);
        });
        // A file of ILIAS (repository or search): PDF and Word files the user may read; a click imports it like an upload.
        const empty = text => Object.assign(document.createElement("li"), { textContent: text });
        const icon = source => Object.assign(document.createElement("img"), { src: source || "", alt: "", className: "lpa-ilias-icon" });
        // A file found by the search: its title, file name and place.
        const fileItem = file => {
            const item = document.createElement("li");
            const take = button(file.title, "btn-link lpa-ilias-file", () => {
                if (!rights.checked) {
                    rights.focus();
                    zone.classList.add("lpa-drop-rights");
                    return;
                }
                importFile({ ref: file.ref, name: file.name }, true);
            });
            if (file.icon) take.prepend(icon(file.icon));
            const small = document.createElement("small");
            small.textContent = [file.name, file.place].filter(Boolean).join(" · ");
            item.append(take, small);
            return item;
        };

        // Three ways to the document, as tabs: a file of the computer, the repository of ILIAS, the search of ILIAS.
        const tabs = zone.querySelector(".lpa-source-tabs");
        const panels = [...zone.querySelectorAll(".lpa-source-panel")];
        let browsed = false;
        const open = source => {
            for (const tab of tabs.children) {
                const selected = tab.dataset.source === source;
                tab.classList.toggle("active", selected);
                tab.setAttribute("aria-selected", String(selected));
            }
            for (const panel of panels) panel.hidden = panel.dataset.source !== source;
            if (source === "repository" && !browsed) {
                browsed = true;
                browse();
            }
            if (source === "search") query.focus();
        };
        for (const source of ["file", "repository", "search"]) {
            const tab = button(t("ws_source_" + source), "btn-link lpa-source-tab", () => open(source));
            tab.dataset.source = source;
            tab.setAttribute("role", "tab");
            tabs.append(tab);
        }

        // "Datei aus Magazin": the repository as a tree of the ILIAS UI (classes c-tree…, styled by ILIAS), as in the file
        // dialog of ILIAS. A container opens on a click (its children are loaded then); a file is taken on a click.
        const tree = zone.querySelector(".lpa-ilias-tree");
        const treeNode = (entry, onActivate) => {
            const item = document.createElement("li");
            item.className = "c-tree__node c-tree__node--simple";
            item.setAttribute("role", "treeitem");
            const line = document.createElement("span");
            line.className = "c-tree__node__line";
            line.tabIndex = 0;
            const label = document.createElement("span");
            label.className = "c-tree__node__label";
            if (entry.icon) label.append(Object.assign(document.createElement("img"), { src: entry.icon, alt: "", className: "icon small" }));
            label.append(document.createTextNode(" " + entry.title));
            line.append(label);
            line.addEventListener("click", onActivate);
            line.addEventListener("keydown", event => {
                if (event.key !== "Enter" && event.key !== " ") return;
                event.preventDefault();
                onActivate();
            });
            item.append(line);
            return { item, line };
        };
        const fileNode = file => treeNode(file, () => {
            if (!rights.checked) {
                rights.focus();
                zone.classList.add("lpa-drop-rights");
                return;
            }
            importFile({ ref: file.ref, name: file.name }, true);
        }).item;
        const containerNode = folder => {
            const children = document.createElement("ul");
            children.setAttribute("role", "group");
            let loaded = false;
            const node = treeNode(folder, async () => {
                const expand = node.item.getAttribute("aria-expanded") !== "true";
                node.item.setAttribute("aria-expanded", String(expand));
                if (!expand || loaded) return;
                loaded = true;
                children.replaceChildren(empty(t("ws_ilias_searching")));
                try {
                    const result = await request({ action: "ilias_browse", ref: folder.ref });
                    children.replaceChildren(...result.folders.map(child => containerNode(child).item), ...result.files.map(fileNode));
                    if (!result.folders.length && !result.files.length) children.append(empty(t("ws_ilias_folder_empty")));
                } catch (error) {
                    loaded = false;
                    children.replaceChildren(empty(error.message));
                }
            });
            node.item.classList.add("expandable");
            node.item.setAttribute("aria-expanded", "false");
            node.item.append(children);
            return node;
        };
        async function browse() {
            tree.replaceChildren(empty(t("ws_ilias_searching")));
            try {
                const result = await request({ action: "ilias_browse" });
                const root = containerNode(result.node);
                tree.replaceChildren(root.item);
                root.line.click();
            } catch (error) {
                tree.replaceChildren(empty(error.message));
            }
        }

        // Suche: the search of ILIAS (title, description and keywords of the files).
        const pick = zone.querySelector(".lpa-ilias-pick");
        const query = pick.querySelector("input");
        const results = pick.querySelector(".lpa-ilias-results");
        query.placeholder = t("ws_ilias_search_placeholder");
        query.setAttribute("aria-label", t("ws_ilias_search_placeholder"));
        pick.querySelector("button").textContent = t("ws_ilias_search");
        pick.addEventListener("submit", async event => {
            event.preventDefault();
            if (busy || query.value.trim().length < 2) return;
            results.replaceChildren(empty(t("ws_ilias_searching")));
            try {
                const { files } = await request({ action: "ilias_files", query: query.value.trim() });
                results.replaceChildren(...(files.length ? files.map(fileItem) : [empty(t("ws_ilias_none"))]));
            } catch (error) {
                results.replaceChildren(empty(error.message));
            }
        });
        open("file");
        for (const type of ["dragenter", "dragover"]) {
            zone.addEventListener(type, event => {
                event.preventDefault();
                zone.classList.add("lpa-drop-active");
            });
        }
        zone.addEventListener("dragleave", () => zone.classList.remove("lpa-drop-active"));
        zone.addEventListener("drop", event => {
            event.preventDefault();
            zone.classList.remove("lpa-drop-active");
            const file = event.dataTransfer?.files?.[0];
            if (!file) return;
            if (!rights.checked) {
                rights.focus();
                zone.classList.add("lpa-drop-rights");
                return;
            }
            importFile(file, true);
        });
        if (append) {
            zone.querySelector("h3").textContent = t("ws_append_title");
            zone.querySelector(".lpa-drop-hint").textContent = t("ws_append_hint");
            zone.append(button(t("ws_append_cancel"), "btn-link", () => {
                importState.append = false;
                showPageActions();
                refreshPreview();
            }));
            actions.replaceChildren();
        }
        stage.replaceChildren(zone);
        setStatus(t(append ? "ws_append_title" : "ws_preview_empty"), "empty");
    }

    /* file: a file of the computer, or a file of ILIAS ({ ref, name }, see showDropZone()). */
    function importFile(file, rightsConfirmed) {
        if (!/\.(pdf|docx)$/iu.test(file.name)) return;
        message("user", file.name);
        run(t("ws_import_reading"), async () => {
            const payload = new FormData();
            payload.append("target", String(config.refId));
            payload.append("anchorId", String(config.pageId));
            if (file.ref) payload.append("iliasRef", String(file.ref));
            else payload.append("document", file);
            payload.append("rights_confirmed", rightsConfirmed ? "1" : "0");
            const result = await request(payload);
            importState.token = result.token;
            importState.draft = result.preview;
            showFrame(draftHtml(result.preview.single[0], result.preview.media));
            setStatus(t("ws_status_draft"), "draft");
        }).then(() => {
            if (!importState.token) return;
            // The AI cleanup always follows the import automatically; the chat says which prompt is at work.
            message("assistant", t("ws_import_prompt_info"));
            run(t("ws_import_cleaning"), async () => {
                let suggestions = [];
                let openPoints = [];
                let restored = [];
                let ready = false;
                try {
                    const result = await request({ action: "rebuild_word", token: importState.token, layout: "single",
                        callouts: {}, edits: {}, hints: {} });
                    importState.draft = result.preview;
                    suggestions = result.suggestions ?? [];
                    openPoints = result.openPoints ?? [];
                    restored = result.restored ?? [];
                    // Why the page plan of the AI was not used: the sheet was imported without it.
                    if (result.notice) message("assistant", result.notice);
                    importState.level = result.level?.level ?? "";
                    if (result.level) showImportLevel(result.level);
                    showFrame(draftHtml(result.preview.single[0], result.preview.media));
                    ready = true;
                } catch (error) {
                    message("assistant", t("ws_import_cleanup_failed") + "\n" + error.message);
                }
                const text = ready ? [t("ws_import_ready")] : [];
                if (restored.length) text.push("", t("ws_import_restored"), ...restored.map(item => "• " + item));
                if (openPoints.length) text.push("", t("ws_import_open_points"), ...openPoints.map(item => "• " + item));
                if (suggestions.length) text.push("", t("ws_import_ideas"), ...suggestions.map(item => "• " + item));
                if (text.length) message("assistant", text.join("\n"));
                showImportActions();
            });
        });
    }

    /* The level the AI suggests for the imported page, with the other levels to choose from; saved with the page. */
    function showImportLevel(suggestion) {
        message("assistant", t("ws_import_level", suggestion.level) + (suggestion.reason ? "\n" + suggestion.reason : ""),
            (config.levels ?? []).filter(({ name }) => name !== suggestion.level).map(({ name }) => [name, () => {
                importState.level = name;
                message("user", name);
                message("assistant", t("ws_import_level_chosen", name), [], [name]);
            }, false]), [suggestion.level]);
    }

    function showImportActions() {
        actions.replaceChildren();
        const save = button(t("ws_import_save"), "btn-primary", () => run(t("ws_working"), async () => {
            const saved = await request({ action: "import_into_page", token: importState.token, pageId: config.pageId,
                append: importState.append, editorId: config.editorId, level: importState.level || undefined });
            importState.token = "";
            message("assistant", (importState.append ? t("ws_append_saved") : t("ws_import_saved")) + visibleNote(saved.visible));
            if (importState.append) {
                importState.append = false;
                historyCount = saved.history ?? historyCount;
                showPageActions();
                updateHistoryButtons();
                await loadPage();
                await refreshPreview();
            } else {
                location.reload();
            }
        }));
        const discard = button(t("ws_import_discard"), "btn-link", () => {
            importState.token = "";
            importState.draft = null;
            actions.replaceChildren();
            message("assistant", t("ws_discarded"));
            if (importState.append) {
                importState.append = false;
                showPageActions();
                refreshPreview();
            } else {
                showDropZone();
            }
        });
        actions.append(save, discard);
    }

    function button(label, kind, handler) {
        const element = document.createElement("button");
        element.type = "button";
        element.className = "btn " + kind;
        element.textContent = label;
        element.addEventListener("click", () => {
            if (!busy) handler();
        });
        return element;
    }

    /* ---------- revising an existing page ---------- */

    const page = { version: "", blocks: [], edits: {}, headings: {}, inserts: [], mediaMoves: {}, splits: {}, tidy: false,
        solutionAccordion: false, semanticAccordion: false };
    let pendingLevel = null;
    /* The current whole-page draft of an optimization, kept on the server. */
    let draftToken = null;
    const saveButton = button(t("ws_save"), "btn-primary", saveDraft);
    const discardButton = button(t("ws_discard"), "btn-link", discardDraft);
    /* Saves of this workspace that can be taken back until it is closed. */
    let historyCount = 0;
    const undoLastButton = button(t("ws_history_last"), "btn-default", () => undo("last"));
    const undoAllButton = button(t("ws_history_all"), "btn-link", () => undo("all"));
    /* Back to the version of the import; only for imported pages, once the assistant or the teacher changed them. */
    let importOriginal = config.importOriginal ?? null;
    const importResetButton = button(t("ws_import_reset_button"), "btn-link", () => confirmImportReset());
    /* Chosen check documents for the own and the colleague view; empty means the prompt only. */
    const documentChoice = { own: "", colleague: "", learner: "", interactive: "" };
    const documentSelects = {};

    function changeCount() {
        return Object.keys(page.edits).length + Object.keys(page.headings).length
            + page.inserts.length + Object.keys(page.mediaMoves).length + Object.keys(page.splits).length + (page.tidy ? 1 : 0) + (page.solutionAccordion ? 1 : 0)
            + (draftToken ? 1 : 0);
    }

    function draftPayload() {
        return {
            target: config.refId, pageId: config.pageId, version: page.version, edits: page.edits,
            headings: page.headings, inserts: page.inserts, mediaMoves: page.mediaMoves, splits: page.splits, tidy: page.tidy,
            solutionAccordion: page.solutionAccordion, semanticAccordion: page.semanticAccordion,
            nativeSuperscripts: false, closeAccordions: false
        };
    }

    async function loadPage() {
        const result = await request({ action: "open_saved_page", target: config.refId, pageId: config.pageId });
        page.version = result.version;
        page.blocks = result.draft.blocks;
        page.solutionAccordion = false;
        page.semanticAccordion = false;
        page.edits = {};
        page.headings = {};
        page.inserts = [];
        page.mediaMoves = {};
        page.splits = {};
        page.tidy = false;
        draftToken = null;
        // The template button follows the saved page: after discarding a draft of "Musterseite anwenden" it offers to
        // apply the template again; after saving it, to complete it; after saving the completion, "Feintuning".
        setTemplateState(result.templateState);
    }

    async function refreshPreview() {
        stage.classList.add("lpa-loading");
        try {
            let result;
            try {
                result = await request({ action: "preview_saved_page", ...draftPayload() });
            } catch (error) {
                if (!page.solutionAccordion) throw error;
                // Answers that the draft removed or rewrote cannot be folded; the rest of the draft stays.
                page.solutionAccordion = page.semanticAccordion = false;
                result = await request({ action: "preview_saved_page", ...draftPayload() });
            }
            const dropped = result.dropped ?? {};
            let removed = 0;
            for (const id of dropped.edits ?? []) { delete page.edits[id]; removed++; }
            for (const id of dropped.headings ?? []) { delete page.headings[id]; removed++; }
            for (const id of dropped.splits ?? []) { delete page.splits[id]; removed++; }
            if (dropped.inserts > 0 && Array.isArray(result.inserts)) {
                removed += dropped.inserts;
                page.inserts = result.inserts;
            }
            if (dropped.accordion) { page.solutionAccordion = page.semanticAccordion = false; removed++; }
            if (removed > 0) message("assistant", t("ws_dropped", removed));
            showFrame(renderedPage(result.html, changeCount() > 0));
        } finally {
            stage.classList.remove("lpa-loading");
            const pending = changeCount();
            setStatus(pending ? t("ws_status_draft") : t("ws_status_saved"), pending ? "draft" : "saved");
        }
        const count = changeCount();
        setStatus(count ? t("ws_status_draft") : t("ws_status_saved"), count ? "draft" : "saved");
        saveButton.hidden = discardButton.hidden = count === 0;
    }

    /*
     * The perspective buttons shown in the box "optimize the page". For now only "Check" is offered there; the
     * perspectives ("own", "colleague", "learner", "interactive") stay in the code and come back by listing them here.
     */
    const SHOWN_PERSPECTIVES = [];

    function showPageActions() {
        actions.replaceChildren();
        const group = document.createElement("div");
        group.className = "lpa-perspectives";
        const title = document.createElement("span");
        title.className = "lpa-actions-title";
        title.textContent = t("ws_optimize_title");
        group.append(title);
        for (const perspective of SHOWN_PERSPECTIVES) {
            const cell = document.createElement("div");
            cell.className = "lpa-perspective-cell";
            cell.append(button(t("ws_perspective_" + perspective), "btn-default lpa-perspective",
                () => perspective === "interactive" ? chooseBlock() : optimize(perspective)));
            {
                const select = document.createElement("select");
                select.className = "form-control input-sm lpa-document-select";
                select.setAttribute("aria-label", t("ws_document_choice"));
                select.addEventListener("change", () => {
                    if (select.value.startsWith("action:")) {
                        const mode = select.value.slice(7);
                        select.value = documentChoice[perspective] ?? "";
                        if (busy) return;
                        message("user", t(mode === "off" ? "ws_solutions_hide" : "ws_solutions_show"));
                        toggleSolutions(mode);
                        return;
                    }
                    documentChoice[perspective] = select.value;
                });
                documentSelects[perspective] = select;
                cell.append(select);
            }
            group.append(cell);
        }
        // "Musterseite anwenden" (later "Fehlende Infos ergänzen"): the form of the pattern page chosen above, see applyTemplate().
        if (config.templateEntries?.apply && config.pagePattern) {
            const cell = document.createElement("div");
            cell.className = "lpa-perspective-cell lpa-template-cell lpa-cell-wide";
            updateTemplateButton();
            cell.append(templateButton);
            group.append(cell);
        }
        // "Automatisch optimieren": the AI checks the page anew and runs what fits now (autoOptimize()).
        {
            const cell = document.createElement("div");
            cell.className = "lpa-perspective-cell";
            cell.append(button(t("ws_auto_button"), "btn-default lpa-perspective", () => autoOptimize()));
            group.append(cell);
        }
        // "Individuell optimieren": the suggestions of the AI and every single entry to tick (chooseIndividual()).
        {
            const cell = document.createElement("div");
            cell.className = "lpa-perspective-cell";
            cell.append(button(t("ws_individual_button"), "btn-default lpa-perspective", () => chooseIndividual()));
            group.append(cell);
        }
        // "Didaktische Tools": interactive exercises, a graphic, removing them and showing or hiding the solutions. Not
        // every page needs them, so they have a button of their own; its entries open while the pointer is on it (or
        // the keyboard focus is in it, or after a click on touch screens).
        {
            const cell = document.createElement("div");
            cell.className = "lpa-perspective-cell lpa-cell-wide lpa-tools";
            const menu = document.createElement("div");
            menu.className = "lpa-tools-menu";
            menu.setAttribute("role", "menu");
            const close = () => cell.classList.remove("lpa-tools-open");
            const toggle = button(t("ws_tools_button"), "btn-default lpa-perspective lpa-tools-toggle",
                () => cell.classList.toggle("lpa-tools-open"));
            toggle.setAttribute("aria-haspopup", "menu");
            const entries = [
                [t("ws_tools_blocks"), () => chooseBlock()],
                [t("ws_block_all"), () => optimize("interactive", documentChoice.interactive ?? "", true)],
                [t("ws_graphic_button"), () => startGraphic()],
                [t("ws_remove_interactive"), () => chooseRemoval()],
                [t("ws_solutions_hide"), () => { message("user", t("ws_solutions_hide")); toggleSolutions("off"); }],
                [t("ws_solutions_show"), () => { message("user", t("ws_solutions_show")); toggleSolutions("on"); }]
            ];
            for (const [label, handler] of entries) {
                const entry = button(label, "btn-default lpa-tools-entry", () => { close(); handler(); });
                entry.setAttribute("role", "menuitem");
                menu.append(entry);
            }
            cell.addEventListener("mouseleave", close);
            cell.addEventListener("focusout", event => { if (!cell.contains(event.relatedTarget)) close(); });
            cell.append(toggle, menu);
            group.append(cell);
        }
        fillDocumentSelects();
        // Target level, page plan and pattern page stand above the buttons in one compact line: they say what the
        // buttons work with. The chat below gets all the remaining height.
        const infoLine = document.createElement("div");
        infoLine.className = "lpa-info-line";
        infoLine.append(levelInfo, planInfo, patternInfo);
        title.after(infoLine);
        updateLevelInfo();
        updatePatternInfo();
        const draft = document.createElement("div");
        draft.className = "lpa-draft-actions";
        draft.append(saveButton, discardButton, undoLastButton, undoAllButton);
        // Small links below the buttons: back to the import version, and appending material (only while no draft
        // is open).
        const append = button(t("ws_append_button"), "btn-link lpa-append", () => showDropZone(true));
        const syncAppend = () => { append.hidden = !saveButton.hidden; };
        new MutationObserver(syncAppend).observe(saveButton, { attributes: true, attributeFilter: ["hidden"] });
        syncAppend();
        const links = document.createElement("div");
        links.className = "lpa-link-row";
        links.append(importResetButton, append);
        actions.append(group, draft, links);
        saveButton.hidden = discardButton.hidden = changeCount() === 0;
        updateHistoryButtons();
    }

    /* The confirmed target level of this page; "change" lets the next optimization ask again. */
    const levelInfo = document.createElement("div");
    levelInfo.className = "lpa-level-info";

    function updateLevelInfo() {
        const level = storedLevel();
        levelInfo.replaceChildren();
        levelInfo.hidden = !level;
        if (!level) return;
        const text = document.createElement("span");
        text.textContent = t("ws_level_current", level) + " · ";
        levelInfo.append(text, button(t("ws_level_change"), "btn-link btn-sm", () => {
            message("assistant", t("ws_level_choose"), [
                ...(config.levels ?? []).filter(({ name }) => name !== pageLevel).map(({ name }) => [name, () => {
                    message("user", name);
                    const previous = pageLevel;
                    rememberLevel(name);
                    // The new level counts from the next optimization on; the teacher may also adapt the page right away,
                    // rebuilt from its starting version (rebuildForLevel) or from the page as it is now.
                    message("assistant", t("ws_level_saved", name), [
                        [t("ws_level_adapt"), () => rebuildForLevel(name, previous), true],
                        [t("ws_level_adapt_current"), () => adaptCurrent(name, previous), false]
                    ], [name]);
                }, false]),
                [t("ws_level_reassess"), () => {
                    rememberLevel("");
                    message("assistant", t("ws_level_reset"));
                }, false]
            ]);
        }));
    }

    /*
     * The pattern page that shapes this page, and where that comes from: chosen for this page, the pattern page of the
     * page plan of the import, the one the administration set for all pages, or (without a page plan) the AI picks.
     * "change" lets the teacher choose another pattern page for this page only, or follow the page plan again.
     */
    const patternInfo = document.createElement("div");
    patternInfo.className = "lpa-level-info lpa-pattern-info";

    /*
     * The page plan of this page (the kind of sheet: its structure, and which of the two pattern pages shapes it), who
     * chose it and, when the AI chose it at the import, why. "change" lets the teacher choose another one.
     */
    const planInfo = document.createElement("div");
    planInfo.className = "lpa-level-info lpa-pattern-info";

    function updatePlanInfo() {
        const state = config.pagePattern;
        planInfo.replaceChildren();
        planInfo.hidden = !state || !config.pageId;
        if (planInfo.hidden) return;
        const text = document.createElement("span");
        text.textContent = (state.planKey
            ? t(["ai", "setting", "teacher"].includes(state.planSource) ? "ws_plan_current_" + state.planSource : "ws_plan_current", state.plan)
            : t("ws_plan_none")) + " · ";
        planInfo.append(text, button(t("ws_level_change"), "btn-link btn-sm", () => {
            message("assistant", state.planKey ? t("ws_plan_choose", state.plan) : t("ws_plan_choose_none"),
                (config.pagePlans ?? []).filter(({ key }) => key !== state.planKey).map(({ key, title }) => [title, () => {
                    message("user", title);
                    rememberPlan(key);
                }, false]), [state.plan]);
        }));
        // Who chose the structure and the reason of the AI appear when hovering over the line, so they take no room.
        const source = state.planKey ? (["ai", "setting", "teacher"].includes(state.planSource) ? state.planSource : "") : "none";
        const hint = [source ? t("ws_plan_source_" + source) : "", state.planReason ? t("ws_plan_reason", state.planReason) : ""]
            .filter(Boolean).join("\n");
        if (hint) {
            text.title = hint;
            text.classList.add("lpa-has-tooltip");
        }
    }

    /* Stores another page plan for this page; its pattern page follows (unless one was chosen for the page). */
    function rememberPlan(key) {
        request({ action: "page_plan_save", target: config.refId, pageId: config.pageId, plan: key })
            .then(result => {
                config.pagePattern = result.pattern ?? null;
                updatePatternInfo();
                setTemplateState(result.templateState);
                if (config.pagePattern) {
                    message("assistant", t("ws_plan_saved", config.pagePattern.plan, config.pagePattern.title || t("ws_pattern_ai")), [],
                        [config.pagePattern.plan, config.pagePattern.title]);
                }
            })
            .catch(error => message("assistant", error.message));
    }

    function updatePatternInfo() {
        updatePlanInfo();
        const state = config.pagePattern;
        patternInfo.replaceChildren();
        patternInfo.hidden = !state || !config.pageId;
        if (patternInfo.hidden) return;
        const text = document.createElement("span");
        text.textContent = (state.source === "choice" ? t("ws_pattern_current_choice")
            : state.source === "plan" ? t("ws_pattern_current_plan", state.title, state.plan)
            : t("ws_pattern_current_" + state.source, state.title)) + " · ";
        // Where the design comes from appears when hovering over the line.
        if (["page", "plan", "setting", "choice"].includes(state.source)) {
            text.title = t("ws_pattern_source_" + state.source, state.plan);
            text.classList.add("lpa-has-tooltip");
        }
        patternInfo.append(text, button(t("ws_level_change"), "btn-link btn-sm", () => {
            message("assistant", t("ws_pattern_choose", state.title || t("ws_pattern_ai")), [
                ...(config.patterns ?? []).filter(({ key }) => key !== state.key).map(({ key, title }) => [title, () => {
                    message("user", title);
                    rememberPattern(key);
                }, false]),
                ...(state.source === "page" ? [[t("ws_pattern_follow_plan"), () => {
                    message("user", t("ws_pattern_follow_plan"));
                    rememberPattern("");
                }, false]] : [])
            ], [state.title]);
        }));
    }

    /* Stores the pattern page for this page ('' follows the page plan again); the next optimization uses it. */
    function rememberPattern(key) {
        request({ action: "page_pattern_save", target: config.refId, pageId: config.pageId, pattern: key })
            .then(result => {
                config.pagePattern = result.pattern ?? null;
                updatePatternInfo();
                setTemplateState(result.templateState);
                if (config.pagePattern) message("assistant", t("ws_pattern_saved", config.pagePattern.title || t("ws_pattern_ai")), [],
                    [config.pagePattern.title]);
            })
            .catch(error => message("assistant", error.message));
    }

    function fillDocumentSelects() {
        for (const [perspective, select] of Object.entries(documentSelects)) {
            const documents = config.documents?.[perspective] ?? [];
            // The prompt of the button alone, or together with a named prompt of the school.
            const groups = [];
            if (documents.length) {
                const group = document.createElement("optgroup");
                group.label = t("ws_document_group_school");
                group.append(...documents.map(item => new Option(item.title, item.scope + ":" + item.id)));
                groups.push(group);
            }
            // Under "make interactive" the solutions can also be shown or hidden directly (no AI, see toggleSolutions).
            if (perspective === "interactive") {
                const actions = document.createElement("optgroup");
                actions.label = t("ws_solutions_group");
                actions.append(new Option(t("ws_solutions_hide"), "action:off"), new Option(t("ws_solutions_show"), "action:on"));
                groups.push(actions);
            }
            select.replaceChildren(new Option(t("ws_document_base_school"), ""), ...groups);
            if (!documents.some(item => item.scope + ":" + item.id === documentChoice[perspective])) documentChoice[perspective] = "";
            select.value = documentChoice[perspective];
        }
    }

    function updateHistoryButtons() {
        undoLastButton.hidden = historyCount === 0;
        undoAllButton.hidden = historyCount < 2;
        importResetButton.hidden = !importOriginal?.changed;
    }

    /* Asks once more: going back drops everything added since the import (it comes as a draft that still has to be saved). */
    function confirmImportReset() {
        if (busy) return;
        if (draftToken) {
            message("assistant", t("ws_level_draft_open"));
            return;
        }
        message("user", t("ws_import_reset_button"));
        message("assistant", t("ws_import_reset_confirm"), [
            [t("ws_import_reset_yes"), () => importReset(), true],
            [t("ws_import_reset_no"), () => message("assistant", t("ws_import_reset_kept")), false]
        ]);
    }

    function importReset() {
        run(t("ws_working"), async () => {
            const result = await request({ action: "import_reset", target: config.refId, pageId: config.pageId, version: page.version });
            if (result.missing) {
                message("assistant", t("ws_import_reset_missing"));
                return;
            }
            showDraft(result, false);
            // The draft is the import version: the template is not applied to it.
            setTemplateState(TEMPLATE_NONE);
        });
    }

    function undo(mode) {
        if (changeCount() > 0 && !window.confirm(t("ws_history_confirm"))) return;
        run(t("ws_working"), async () => {
            const result = await request({ action: "history_undo", mode, editorId: config.editorId, target: config.refId, pageId: config.pageId });
            historyCount = result.history ?? 0;
            await loadPage();
            await refreshPreview();
            updateHistoryButtons();
            message("assistant", t(mode === "all" ? "ws_history_all_done" : "ws_history_last_done"));
        });
    }

    function storedLevel() {
        return pageLevel;
    }

    /*
     * A change of level is computed from the starting version of the page (kept in the ILIAS page history, see
     * ilLearningPageAssistantPageLevel), never level on level: the server makes a draft of it, the chat adapts it to
     * the new level and runs the remembered steps (building blocks, packages, model solutions, own requests) again.
     */
    function rebuildForLevel(level, previous) {
        if (busy) return;
        if (draftToken) {
            message("assistant", t("ws_level_draft_open"));
            return;
        }
        message("user", t("ws_level_adapt"));
        run(t("ws_working"), async () => {
            const result = await request({ action: "level_base", target: config.refId, pageId: config.pageId, version: page.version,
                previousLevel: previous || undefined });
            if (result.missing) {
                message("assistant", t("ws_level_base_missing"), [[t("ws_level_adapt_current"), () => adaptCurrent(level, previous), true]]);
                return;
            }
            const steps = result.steps ?? [];
            message("assistant", t("ws_level_rebuild_from", result.base.date, result.base.level || "–", steps.length));
            // The starting version is the draft now (as showDraft does, without announcing changes: there are none yet).
            draftLosses = result.losses ?? [];
            draftToken = result.token;
            showFrame(renderedPage(result.html, true));
            setStatus(t("ws_status_draft"), "draft");
            saveButton.hidden = discardButton.hidden = false;
            // The starting version written for this very level needs no rewriting, only its steps.
            if (result.base.level !== level) await adaptStep(level);
            await replaySteps(steps, level);
            message("assistant", t("ws_level_rebuild_done", level));
            levelChanges();
        });
    }

    /* The page as it is now becomes the starting version and is adapted; the remembered steps are part of it already. */
    function adaptCurrent(level, previous) {
        if (busy) return;
        if (draftToken) {
            message("assistant", t("ws_level_draft_open"));
            return;
        }
        message("user", t("ws_level_adapt_current"));
        run(t("ws_working"), async () => {
            await request({ action: "level_base", target: config.refId, pageId: config.pageId, version: page.version,
                previousLevel: previous || undefined, useCurrent: true });
            await adaptStep(level);
            message("assistant", t("ws_level_rebuild_done", level));
            levelChanges();
        });
    }

    /*
     * After a change of level the draft differs from the saved page on purpose: tips, questions, additional tasks and
     * texts are written anew for the level. That is said once as information, not as a warning that stops saving.
     */
    function levelChanges() {
        if (!draftLosses.length) return;
        message("assistant", [t("ws_level_changes_title"), ...draftLosses.map(line => "• " + line)].join("\n"));
        draftLosses = [];
    }

    /* Rewrites the current draft (or the saved page) for the level; the server keeps structure and building blocks. */
    async function adaptStep(level) {
        const indicator = working(t("ws_level_adapting"));
        try {
            const result = await request({ action: "level_adapt", target: config.refId, pageId: config.pageId, version: page.version,
                token: draftToken || undefined, targetLevel: level });
            if (result.changed) showDraft(result, false);
            else message("assistant", t("ws_no_changes"));
        } finally {
            indicator.remove();
        }
    }

    /* How a remembered step is named in the chat. */
    function replayName(step) {
        if (step.kind === "checks") return t("ws_check_button") + ": " + (config.checks ?? [])
            .filter(check => step.checks.includes(check.key)).map(check => check.title).join(", ");
        if (step.kind === "solutions") return t("ws_model_solution_" + step.mode);
        if (step.kind === "toggle") return t(step.mode === "off" ? "ws_solutions_hide" : "ws_solutions_show");
        if (step.kind === "graphic") return t("ws_graphic_step");
        if (step.chain) return step.chain.map(entry => stepName(entry.perspective)).join(" + ");
        if (step.perspective) return stepName(step.perspective);
        if (step.documentScope === "own") return promptLabel(OWN_PROMPT, "own:" + step.document);
        return "„" + step.request + "“";
    }

    /* Runs the remembered steps one after the other on the draft, each with its own request as when it was made. */
    async function replaySteps(steps, level) {
        const actions = { optimize: "optimize_page", checks: "check_page", solutions: "page_solutions", toggle: "solutions_toggle", graphic: "graphic_place" };
        for (const [index, step] of steps.entries()) {
            const action = actions[step.kind];
            if (!action) continue;
            const name = replayName(step);
            const indicator = working(t("ws_level_replay", index + 1, steps.length, name));
            try {
                const { kind, ...fields } = step;
                const result = await request({ ...fields, action, target: config.refId, pageId: config.pageId, version: page.version,
                    token: draftToken || undefined, targetLevel: level });
                if (result.changed) showDraft(result, false);
            } catch (error) {
                message("assistant", t("ws_level_replay_failed", name) + "\n" + error.message);
            } finally {
                indicator.remove();
            }
        }
    }

    /* Stores the target level of the page; an empty level lets the next optimization assess it again. */
    function rememberLevel(level) {
        pageLevel = level;
        updateLevelInfo();
        request({ action: "page_level_save", target: config.refId, pageId: config.pageId, level })
            .catch(error => message("assistant", error.message));
    }

    /* "Make interactive" offers the building blocks; each has its own base prompt and named prompts. */
    const BLOCKS = ["block_selftest", "block_quiz", "block_tasks", "block_imagemap", "block_hints", "block_challenge", "block_flashcards", "block_glossary", "block_starter", "block_checklist"];

    /*
     * The list of building blocks mirrors the page: what is already on it (the open draft if there is one) is ticked.
     * Ticking adds a building block, taking the tick away removes it from the page again (no AI needed for that).
     * The server recognises the parts by their form (ilLearningPageAssistantChatGUI::interactiveGroups()).
     */
    function chooseBlock() {
        if (busy) return;
        message("user", t("ws_tools_button"));
        run(t("ws_working"), async () => {
            // Building block → ids of its parts on the page.
            const present = new Map();
            try {
                const result = await request({ action: "interactive_list", target: config.refId, pageId: config.pageId,
                    version: page.version, token: draftToken || undefined });
                for (const group of result.groups ?? []) {
                    if (group.block) present.set(group.block, [...(present.get(group.block) ?? []), group.id]);
                }
            } catch (error) {
                // Without the list the building blocks can still be added; nothing is ticked then.
                console.warn("Learning Page Assistant: interactive_list", error);
            }
            showBlockChoices(present);
        });
    }

    /* Adds the ticked building blocks that are not on the page yet and removes the present ones whose tick was taken away. */
    function syncBlocks(selected, present) {
        const added = [...selected.values()].filter(option => !present.has(option.block));
        const removed = [...present.keys()].filter(block => !selected.has(block));
        if (!added.length && !removed.length) {
            message("assistant", t("ws_block_nothing_changed"));
            return;
        }
        if (!removed.length) {
            optimizeSelected(added);
            return;
        }
        message("user", t("ws_block_remove_selected") + "\n" + removed.map(block => "• " + t("ws_" + block)).join("\n"));
        run(t("ws_working"), async () => {
            const result = await request({ action: "interactive_remove", target: config.refId, pageId: config.pageId,
                version: page.version, token: draftToken || undefined, groups: removed.flatMap(block => present.get(block)) });
            if (result.changed) showDraft(result);
        }).then(() => {
            // The new building blocks go into the draft that the removal left.
            if (added.length) optimizeSelected(added);
        });
    }

    function showBlockChoices(present) {
        const selected = new Map();
        const item = message("assistant", t(present.size ? "ws_block_sync_question" : "ws_block_multi_question"), [
            [t(present.size ? "ws_block_sync_apply" : "ws_block_apply_selected"), () => syncBlocks(selected, present), true]
        ]);
        const actions = item.querySelector(".lpa-message-buttons");
        const apply = actions.querySelector("button");
        apply.disabled = true;
        const choices = document.createElement("div");
        choices.className = "lpa-block-choices";
        // The apply button works as soon as the ticks differ from the page.
        const differs = () => [...selected.keys()].some(block => !present.has(block)) || [...present.keys()].some(block => !selected.has(block));
        for (const block of BLOCKS) {
            const option = { block, document: "" };
            const label = document.createElement("label");
            label.className = "lpa-block-choice";
            const checkbox = document.createElement("input");
            checkbox.type = "checkbox";
            checkbox.checked = present.has(block);
            if (checkbox.checked) selected.set(block, option);
            label.append(checkbox, document.createTextNode(t("ws_" + block)));
            if (present.has(block)) {
                const hint = document.createElement("span");
                hint.className = "lpa-block-present";
                hint.textContent = t("ws_block_present");
                label.append(hint);
            }
            choices.append(label);
            const named = block === "block_imagemap" ? [] : config.documents?.[block] ?? [];
            const select = document.createElement("select");
            if (named.length) {
                select.className = "form-control";
                select.setAttribute("aria-label", t("ws_block_prompt_question", t("ws_" + block)));
                select.add(new Option(t("ws_block_base_prompt"), ""));
                for (const entry of named) {
                    select.add(new Option(entry.title, entry.scope + ":" + entry.id));
                }
                select.hidden = true;
                select.addEventListener("change", () => { option.document = select.value; });
                choices.append(select);
            }
            checkbox.addEventListener("change", () => {
                if (checkbox.checked) selected.set(block, option);
                else selected.delete(block);
                // A prompt only matters for a building block that is added.
                select.hidden = !checkbox.checked || present.has(block);
                apply.disabled = !differs();
            });
        }
        actions.prepend(choices);
        log.scrollTop += item.getBoundingClientRect().top - log.getBoundingClientRect().top - 8;
    }

    /*
     * The plan of the AI for "Automatisch optimieren" and "Individuell optimieren": on every click the AI looks at the
     * page as it is now (the open draft or the saved page) and picks from the entries of the tab "Checks" (checks for
     * small errors, the parts of the base perspectives) and the model solutions what makes sense now, each with a
     * reason of one sentence (prompt optimize_plan_prompt). Nothing is cached, so the plan always follows the page.
     */
    async function optimizePlan() {
        const result = await request({ action: "optimize_plan", target: config.refId, pageId: config.pageId,
            version: page.version, token: draftToken || undefined, targetLevel: storedLevel() || undefined });
        return Array.isArray(result.chosen) ? result.chosen : [];
    }

    /* The run for a set of entry keys: checks, one step per base perspective with its parts, and the model solutions. */
    function planRun(keys, emphasis = new Set()) {
        const entries = (config.checks ?? []).filter(entry => keys.includes(entry.key));
        const steps = CHAIN.map(perspective => ({ block: perspective, document: "",
            aspects: entries.filter(entry => entry.kind === perspective).map(entry => entry.key),
            emphasis: entries.filter(entry => entry.kind === perspective && emphasis.has(entry.key)).map(entry => entry.key) }))
            .filter(step => step.aspects.length);
        return {
            checks: entries.filter(entry => entry.kind === "check").map(entry => entry.key),
            steps,
            model: MODEL_SOLUTION_MODES.filter(mode => keys.includes("solution_" + mode))
        };
    }

    /* The name of an entry of the plan: a check, a part of a perspective or a model solution step. */
    const entryTitle = key => key.startsWith("solution_") ? t("ws_model_solution_" + key.slice(9))
        : (config.checks ?? []).find(entry => entry.key === key)?.title ?? key;

    /*
     * "Automatisch optimieren": the AI checks the page anew, the chat shows briefly what it will do and why, and then
     * everything runs in one go on the same draft, which the teacher sees before saving.
     */
    function autoOptimize() {
        if (busy) return;
        message("user", t("ws_auto_button"));
        run(t("ws_plan_working"), async () => {
            const chosen = await optimizePlan();
            if (!chosen.length) {
                message("assistant", t("ws_plan_nothing"));
                return;
            }
            // After this run, so that the buttons of the proposal are not blocked by it.
            setTimeout(() => proposeAuto(chosen), 0);
        });
    }

    /*
     * The proposal of "Automatisch optimieren" in the chat: what the AI would do, as small entries below the text (the
     * reason of the AI as tooltip). A click on an entry switches it off for this run (struck through) and on again.
     * Nothing runs before the teacher presses "Ausführen".
     */
    function proposeAuto(chosen) {
        const active = new Set(chosen.map(item => item.key));
        const item = message("assistant", t("ws_auto_plan"), [
            [t("ws_auto_run"), () => {
                const keys = chosen.map(entry => entry.key).filter(key => active.has(key));
                const plan = planRun(keys);
                runChecks(plan.checks, plan.steps, "", plan.model, t("ws_auto_button"));
            }, true],
            [t("ws_chat_cancel"), () => message("assistant", t("ws_chat_cancelled")), false]
        ]);
        const row = item.querySelector(".lpa-message-buttons");
        const runButton = row.querySelector("button");
        const items = document.createElement("div");
        items.className = "lpa-package-items lpa-auto-items";
        for (const { key, reason } of chosen) {
            const chip = document.createElement("button");
            chip.type = "button";
            chip.className = "lpa-package-item";
            chip.textContent = entryTitle(key);
            chip.title = (reason ? reason + "\n" : "") + t("ws_package_item_toggle");
            chip.setAttribute("aria-pressed", "true");
            chip.addEventListener("click", () => {
                // Once the proposal is run or cancelled (its buttons are gone), its entries stay as they were.
                if (busy || !row.isConnected) return;
                active.has(key) ? active.delete(key) : active.add(key);
                chip.classList.toggle("lpa-package-item-off", !active.has(key));
                chip.setAttribute("aria-pressed", String(active.has(key)));
                // Without any entry there is nothing to run.
                runButton.disabled = !active.size;
            });
            items.append(chip);
        }
        row.before(items);
        log.scrollTop = log.scrollHeight;
    }

    /*
     * "Individuell optimieren": the same check by the AI, but its suggestions are a list to tick, each with its reason.
     * Below them every single entry: the checks, the parts of Anwendersicht, Schulische Vorgaben and Schülersicht, the
     * teacher's own text of a perspective and every named prompt (of the school and the teacher's own prompts and
     * prompt combinations) assigned to its button, and the model solutions. Every part of a perspective can also be
     * "strengthened": the AI then goes about it more thoroughly (prompt aspect_emphasis_prompt).
     */
    function chooseIndividual() {
        if (busy) return;
        message("user", t("ws_individual_button"));
        run(t("ws_plan_working"), async () => {
            let suggested = [];
            try {
                suggested = await optimizePlan();
            } catch (error) {
                // Without suggestions the single entries are still offered.
                message("assistant", error.message);
            }
            setTimeout(() => showIndividual(suggested), 0);
        });
    }

    function showIndividual(suggested) {
        const checks = (config.checks ?? []).filter(entry => entry.kind === "check");
        // What is ticked: entry keys (checks, parts, solutions), strengthened parts, and whole prompts as steps.
        const chosenKeys = new Set();
        const emphasis = new Set();
        const promptSteps = new Map();
        const reasons = new Map(suggested.map(item => [item.key, item.reason || ""]));
        const item = message("assistant", suggested.length ? t("ws_individual_intro") : t("ws_individual_intro_none"), [
            [t("ws_check_run"), () => {
                const plan = planRun([...chosenKeys], emphasis);
                runChecks(plan.checks, [...plan.steps, ...promptSteps.values()], "", plan.model, t("ws_individual_button"));
            }, true],
            // "Feinschliff": one pass of the AI over language and form only, without any of the points below.
            [t("ws_polish_button"), () => polishPage(), false]
        ]);
        const actions = item.querySelector(".lpa-message-buttons");
        const apply = actions.querySelector("button");
        const update = () => { apply.disabled = !chosenKeys.size && !promptSteps.size; };
        const choices = document.createElement("div");
        choices.className = "lpa-block-choices";
        // Every area is a box of its own with a coloured head; kind gives the colour.
        let target = choices;
        const heading = (text, kind) => {
            target = document.createElement("div");
            target.className = "lpa-check-group lpa-check-group-" + kind;
            const element = document.createElement("strong");
            element.className = "lpa-check-category";
            element.textContent = text;
            target.append(element);
            choices.append(target);
        };
        // One entry to tick; the suggestions of the AI come ticked and with their reason. A part of a perspective
        // has a second box "verstärken".
        const choice = (text, key, strengthen = false) => {
            const row = document.createElement("div");
            row.className = "lpa-block-choice-row";
            const label = document.createElement("label");
            label.className = "lpa-block-choice";
            const checkbox = document.createElement("input");
            checkbox.type = "checkbox";
            checkbox.checked = reasons.has(key);
            if (checkbox.checked) chosenKeys.add(key);
            checkbox.addEventListener("change", () => {
                checkbox.checked ? chosenKeys.add(key) : chosenKeys.delete(key);
                update();
            });
            label.append(checkbox, document.createTextNode(text));
            row.append(label);
            if (strengthen) {
                const strong = document.createElement("label");
                strong.className = "lpa-block-strengthen";
                const box = document.createElement("input");
                box.type = "checkbox";
                box.addEventListener("change", () => {
                    box.checked ? emphasis.add(key) : emphasis.delete(key);
                    // Strengthening a part also chooses it.
                    if (box.checked && !checkbox.checked) {
                        checkbox.checked = true;
                        chosenKeys.add(key);
                    }
                    update();
                });
                strong.append(box, document.createTextNode(t("ws_strengthen")));
                row.append(strong);
            }
            if (reasons.get(key)) {
                const reason = document.createElement("small");
                reason.className = "lpa-block-reason";
                reason.textContent = reasons.get(key);
                row.append(reason);
            }
            target.append(row);
        };
        // 1. The suggestions of the AI, at the top.
        if (suggested.length) {
            heading(t("ws_individual_suggested"), "check");
            for (const { key } of suggested) {
                const entry = (config.checks ?? []).find(candidate => candidate.key === key);
                choice(entryTitle(key), key, !!entry && entry.kind !== "check");
            }
        }
        const offered = new Set(suggested.map(entry => entry.key));
        // 2. The checks of the administration by category (what the AI suggested already stands above).
        let category = null;
        for (const check of checks.filter(entry => !offered.has(entry.key))) {
            if (check.category !== category) {
                category = check.category;
                heading(category, "check");
            }
            choice(check.title, check.key);
        }
        // 3. The base perspectives with their parts, then the teacher's own text of the perspective and every named
        //    prompt of the school assigned to the button, each a step of its own.
        for (const perspective of CHAIN) {
            heading(t("ws_perspective_" + perspective), perspective);
            const parts = (config.checks ?? []).filter(entry => entry.kind === perspective && !offered.has(entry.key));
            for (const part of parts) choice(part.title, part.key, true);
            const whole = !parts.length ? [""] : [];
            for (const documentId of [...whole, ...(config.documents?.[perspective] ?? []).map(entry => entry.scope + ":" + entry.id)]) {
                const id = perspective + "|" + documentId;
                const label = document.createElement("label");
                label.className = "lpa-block-choice";
                const checkbox = document.createElement("input");
                checkbox.type = "checkbox";
                checkbox.addEventListener("change", () => {
                    checkbox.checked ? promptSteps.set(id, { block: perspective, document: documentId }) : promptSteps.delete(id);
                    update();
                });
                label.append(checkbox, document.createTextNode(promptLabel(perspective, documentId)));
                target.append(label);
            }
        }
        // 4. The teacher's own prompts ("Meine Prompts"), each a step of its own; they are offered only here.
        if (config.ownPrompts?.length) {
            heading(t("ws_own_prompts_heading"), "own");
            for (const own of config.ownPrompts) {
                const documentId = "own:" + own.id;
                const label = document.createElement("label");
                label.className = "lpa-block-choice";
                const checkbox = document.createElement("input");
                checkbox.type = "checkbox";
                checkbox.addEventListener("change", () => {
                    checkbox.checked ? promptSteps.set(documentId, { block: OWN_PROMPT, document: documentId }) : promptSteps.delete(documentId);
                    update();
                });
                label.append(checkbox, document.createTextNode(own.title));
                target.append(label);
            }
        }
        // 5. Model solutions, always at the bottom: they collect the solutions at the end of the page under "Lösungen".
        const solutions = MODEL_SOLUTION_MODES.filter(mode => !offered.has("solution_" + mode));
        if (solutions.length) {
            heading(t("ws_model_solution_heading"), "solution");
            for (const mode of solutions) choice(t("ws_model_solution_" + mode), "solution_" + mode);
        }
        update();
        actions.prepend(choices);
        // The list is long: the chat shows its beginning, not its end.
        log.scrollTop += item.getBoundingClientRect().top - log.getBoundingClientRect().top - 8;
    }

    /*
     * "Musterseite anwenden": the page takes the form of the pattern page chosen above, its content stays as it is; this
     * is the named school prompt "Arbeitsblatt nach Musterseite gliedern" on the button "Schulische Vorgaben". Once the
     * template is applied to the page, the button becomes "Fehlende Infos ergänzen": the named school prompt "Fehlende
     * Inhalte ergänzen" on the button "Anwendersicht" fills what the template asks for and the original lacks.
     */
    /*
     * The states of the template button, as the server reads them from the saved steps (templateState in the PHP chat):
     * not applied ("Musterseite anwenden"), applied ("Fehlende Infos ergänzen"), completed ("Feintuning"). Choosing
     * another pattern page starts again with "Musterseite anwenden".
     */
    const TEMPLATE_NONE = "none";
    const TEMPLATE_APPLIED = "applied";
    const TEMPLATE_FILLED = "filled";
    let templateState = config.templateState || TEMPLATE_NONE;

    function setTemplateState(state) {
        if (![TEMPLATE_NONE, TEMPLATE_APPLIED, TEMPLATE_FILLED].includes(state)) return;
        templateState = state;
        updateTemplateButton();
    }

    /* The next step of the template button; without the named prompt "Fehlende Inhalte ergänzen" it stays "anwenden". */
    function templateStep() {
        const fill = { kind: "fill", block: "colleague", document: "school:" + config.templateEntries?.fill, label: t("ws_template_fill") };
        if (templateState === TEMPLATE_FILLED && config.templateEntries?.fill) return { ...fill, label: t("ws_template_finetune"), finetune: true };
        if (templateState === TEMPLATE_APPLIED && config.templateEntries?.fill) return fill;
        return { kind: "apply", block: "colleague", document: "school:" + config.templateEntries?.apply, label: t("ws_template_apply") };
    }

    /*
     * The template button never runs by itself: the chat first says what will happen and the teacher confirms it there
     * (or, for "Feintuning", chooses what to fine-tune).
     */
    function applyTemplate() {
        if (busy) return;
        if (!config.templateEntries?.apply) {
            message("assistant", t("ws_template_missing"));
            return;
        }
        const step = templateStep();
        const pattern = config.pagePattern?.title || t("ws_pattern_ai");
        message("user", step.label);
        const cancel = [t("ws_chat_cancel"), () => message("assistant", t("ws_chat_cancelled")), false];
        if (step.finetune) {
            message("assistant", t("ws_template_finetune_intro", pattern), [
                [t("ws_template_fill_again"), () => runTemplateStep(step, TEMPLATE_FILLED), false],
                [t("ws_polish_button"), () => polishPage(), false],
                [t("ws_finetune_individual"), () => chooseIndividual(), false],
                cancel
            ], [pattern]);
            return;
        }
        // Both steps run as the colleague's view; what tells them apart is the step itself.
        const applying = step.kind === "apply";
        message("assistant", t(applying ? "ws_template_apply_confirm" : "ws_template_fill_confirm", pattern), [
            [t(applying ? "ws_template_apply_run" : "ws_template_fill_run"), () =>
                runTemplateStep(step, applying ? TEMPLATE_APPLIED : TEMPLATE_FILLED), true],
            cancel
        ], [pattern]);
    }

    /* Runs a confirmed step of the template button; the button shows the next step at once (a discarded draft resets it). */
    function runTemplateStep(step, next) {
        optimize(step.block, step.document, true);
        setTemplateState(next);
    }

    const templateButton = button(t("ws_template_apply"), "btn-default lpa-perspective", () => applyTemplate());

    function updateTemplateButton() {
        templateButton.textContent = templateStep().label;
    }

    /* An own prompt of the teacher ("Meine Prompts") as a step: it runs on its own, without a perspective. */
    const OWN_PROMPT = "own_prompt";

    /* The name of a step of the list: a perspective, a building block or an own prompt. */
    const stepName = block => block === OWN_PROMPT ? t("ws_own_prompts_heading")
        : t(block.startsWith("block_") ? "ws_" + block : "ws_perspective_" + block);

    /* The prompt of a step: the ticked parts of a perspective by name, otherwise the prompt chosen for it. */
    const stepLabel = ({ block, document, aspects, documents }) => [
        aspects?.length
            ? (config.checks ?? []).filter(entry => aspects.includes(entry.key)).map(entry => entry.title).join(", ")
            : promptLabel(block, document),
        ...(documents ?? []).map(extra => promptLabel(block, extra))
    ].join(" + ");

    /*
     * Several ticked steps of one perspective (its parts and named prompts) become one step: the AI works them in a
     * single pass, so that it does not add the same kind of thing (e.g. transitions) once per step. The whole standard
     * prompt of a perspective covers its parts.
     */
    function mergeSteps(steps) {
        const merged = new Map();
        for (const step of steps) {
            // Own prompts run one by one, each as a request of its own.
            const key = step.block === OWN_PROMPT ? OWN_PROMPT + "|" + step.document : step.block;
            const current = merged.get(key);
            if (!current) {
                merged.set(key, { ...step, documents: [] });
                continue;
            }
            if (step.document) {
                if (!current.document && !current.aspects?.length && current.documents.length === 0 && current.whole !== true) {
                    current.document = step.document;
                } else {
                    current.documents.push(step.document);
                }
            } else if (!step.aspects?.length) {
                // The whole standard prompt of the perspective.
                current.whole = true;
            }
            current.aspects = [...new Set([...(current.aspects ?? []), ...(step.aspects ?? [])])];
            current.emphasis = [...new Set([...(current.emphasis ?? []), ...(step.emphasis ?? [])])];
        }
        return [...merged.values()].map(({ whole, ...step }) => whole ? { ...step, aspects: [], emphasis: [] } : step);
    }

    /*
     * The ideas of several steps, without repeats: ideas about the same thing (e.g. five times "add a working time")
     * count once; at most three are shown. Two ideas are about the same thing if two of their longer words share a
     * part of at least five letters ("Bearbeitungszeit", "Einzelarbeit").
     */
    function distinctIdeas(texts) {
        const generic = new Set(["ergänzen", "ergänze", "damit", "lernenden", "lernende", "festlegen", "realistische", "sollen",
            "werden", "einschätzen", "können"]);
        const tokens = text => (text.toLowerCase().match(/\p{L}{5,}/gu) ?? []).filter(word => !generic.has(word));
        const shares = (a, b) => {
            for (let i = 0; i + 5 <= a.length; i++) if (b.includes(a.slice(i, i + 5))) return true;
            return false;
        };
        const similar = (a, b) => tokens(a).some(x => tokens(b).some(y => shares(x, y)));
        const result = [];
        for (const line of texts.flatMap(text => text.split(/\n+/u)).map(line => line.trim()).filter(Boolean)) {
            if (!result.some(kept => similar(kept, line))) result.push(line);
        }
        return result.slice(0, 3);
    }

    /* The two entries for model solutions, in this order: first collect the solutions, then write the missing ones. */
    const MODEL_SOLUTION_MODES = ["detect", "create"];

    /* Runs the chosen model solution steps one after the other on the current draft (inside a running "run"). */
    async function modelSolutionSteps(modes) {
        for (const mode of modes) {
            const indicator = working(t("ws_model_solution_working"));
            try {
                const result = await request({ action: "page_solutions", mode, target: config.refId, pageId: config.pageId,
                    version: page.version, token: draftToken || undefined });
                if (result.changed) showDraft(result, false);
                else message("assistant", [result.note || t("ws_no_changes"),
                    ...(result.notes?.length ? ["", t("ws_opt_notes"), ...result.notes.map(point => "• " + point)] : [])].join("\n"));
            } catch (error) {
                // One failed step does not stop the next.
                message("assistant", t("ws_block_batch_failed", t("ws_model_solution_" + mode)) + "\n" + error.message);
            } finally {
                indicator.remove();
            }
        }
    }

    /* Runs what was ticked: solutions and checks first (no rewriting), then the perspectives and building blocks,
       and the model solutions always last, so that they stay at the bottom of the finished page. */
    /* The last selection of "Optimieren" (checks and rewriting steps), for "Feinschliff". */
    let lastRun = null;

    /*
     * "Feinschliff": the last optimization once more, now with the polish rule of the administration (polish_prompt),
     * which makes the AI look again for what can still be improved instead of finding the page already done. Without
     * an earlier selection it is one general polish pass. The plugin changes nothing of the form by itself here; the
     * form of the page comes only from "Musterseite anwenden".
     */
    function polishPage() {
        if (busy) return;
        const steps = lastRun?.steps ?? [];
        const keys = lastRun?.keys ?? [];
        message("user", [t("ws_polish_button"), ...steps.map(step => "• " + stepName(step.block) + " – " + stepLabel(step)),
            ...(config.checks ?? []).filter(check => keys.includes(check.key)).map(check => "• " + check.title)].join("\n"));
        run(t("ws_polish_working"), async () => {
            const level = storedLevel();
            const unchanged = [];
            const failed = [];
            const ideas = [];
            const jobs = [
                ...(keys.length ? [[t("ws_check_button"), () => request({ action: "check_page", checks: keys, target: config.refId,
                    pageId: config.pageId, version: page.version, token: draftToken || undefined })]] : []),
                ...(steps.length ? steps : [{ block: null }]).map(step => [step.block ? stepName(step.block) : t("ws_polish_general"),
                    () => improveRequest("", step.block, level, step.document ?? "", step.aspects, true, step.emphasis)]),
            ];
            for (const [index, [name, job]] of jobs.entries()) {
                const indicator = working(t("ws_block_batch_step", index + 1, jobs.length, name));
                try {
                    const result = await job();
                    if (result.changed) showDraft({ ...result, ideas: "" }, false);
                    else unchanged.push(name);
                    if (result.ideas) ideas.push(result.ideas);
                } catch (error) {
                    failed.push(name + ": " + error.message);
                } finally {
                    indicator.remove();
                }
            }
            const lines = [
                ...(unchanged.length ? [t("ws_batch_unchanged", unchanged.join(", "))] : []),
                ...(failed.length ? ["", t("ws_batch_failed"), ...failed.map(line => "• " + line)] : []),
                ...(ideas.length ? ["", t("ws_import_ideas"), ...ideas] : [])
            ];
            if (lines.length) message("assistant", lines.join("\n").trim());
            if (draftLosses.length) warnLosses();
        });
    }

    async function runChecks(keys, steps, solutions, model = [], label = t("ws_check_run")) {
        // Remembered for "Feinschliff" (polishPage()).
        if (keys.length || steps.length) lastRun = { keys: [...keys], steps: [...steps] };
        if (!keys.length && !steps.length && !solutions && !model.length) {
            message("assistant", t("ws_check_none_chosen"));
            return;
        }
        const titles = [
            ...(config.checks ?? []).filter(check => keys.includes(check.key)).map(check => "• " + check.title),
            ...(solutions ? ["• " + t(solutions === "off" ? "ws_solutions_hide" : "ws_solutions_show")] : []),
            ...steps.map(step => "• " + stepName(step.block) + " – " + stepLabel(step)),
            ...model.map(mode => "• " + t("ws_model_solution_" + mode))
        ];
        message("user", [label, ...titles].join("\n"));
        const after = model.length ? () => modelSolutionSteps(model) : null;
        if (solutions || keys.length || (after && !steps.length)) {
            await run(t("ws_check_working"), async () => {
                if (solutions) {
                    const result = await request({ action: "solutions_toggle", mode: solutions, target: config.refId, pageId: config.pageId,
                        version: page.version, token: draftToken || undefined });
                    if (result.note) message("assistant", result.note);
                    else showDraft(result);
                }
                if (keys.length) {
                    const result = await request({ action: "check_page", checks: keys, target: config.refId, pageId: config.pageId,
                        version: page.version, token: draftToken || undefined });
                    if (!result.changed) {
                        // Nothing replaced: what the AI could not replace itself is still shown, for correcting by hand.
                        message("assistant", [result.note || t("ws_no_changes"),
                            ...(result.notes?.length ? ["", t("ws_opt_notes"), ...result.notes.map(point => "• " + point)] : [])].join("\n"));
                    } else {
                        showDraft(result);
                    }
                }
                // Without rewriting steps the model solutions follow right here.
                if (after && !steps.length) await after();
            });
        }
        // The rewriting functions follow on the draft, with the target level as before; the model solutions after them.
        if (steps.length) optimizeSelected(steps, false, after);
    }

    /* announce: whether the chat names the selection; the list of "Check" has named it already. */
    /* after: work that follows the whole selection in the same run (the model solutions of the list "Check"). */
    function optimizeSelected(selection, announce = true, after = null) {
        if (selection.some(({ block }) => block === "block_imagemap")) {
            const remaining = selection.filter(({ block }) => block !== "block_imagemap");
            message("user", t("ws_block_imagemap"));
            chooseImage(remaining.length ? () => optimizeSelected(remaining, announce, after)
                : after ? () => run(t("ws_model_solution_working"), after) : null);
            return;
        }
        if (selection.length === 1 && announce && selection[0].block !== OWN_PROMPT) {
            optimize(selection[0].block, selection[0].document);
            return;
        }
        if (announce) {
            message("user", t("ws_block_apply_selected") + "\n" + selection.map(step =>
                "• " + stepName(step.block) + " – " + stepLabel(step)).join("\n"));
        }
        const level = storedLevel();
        if (level) {
            improveSelected(selection, level, after);
            return;
        }
        const first = selection.find(({ block }) => block !== OWN_PROMPT)?.block ?? "own";
        chooseTargetLevel(t("ws_perspective_" + first + "_request"), first, { selection, after });
    }

    /*
     * Runs several functions one after the other on the draft. A step that changes something shows its draft; steps
     * without changes, their remarks and failed steps are gathered into one message at the end instead of one each.
     * A failed step does not stop the others.
     */
    function improveSelected(selection, level, after = null) {
        run(t("ws_working"), async () => {
            const unchanged = [];
            const failed = [];
            const ideas = [];
            // One draft at the end with all changes, instead of one message per step.
            let last = null;
            const summary = [];
            const openPoints = [];
            const steps = mergeSteps(selection);
            for (const [index, step] of steps.entries()) {
                const { block, document, aspects, emphasis, documents } = step;
                // The exact step ("Schülersicht – Überleitungen …"), since one perspective may run with several prompts.
                const name = stepName(block) + " – " + stepLabel(step);
                const indicator = working(t("ws_block_batch_step", index + 1, steps.length, stepName(block)));
                try {
                    const result = await improveRequest("", block, level, document, aspects, false, emphasis, documents);
                    if (result.changed) {
                        // Later steps continue this draft.
                        draftToken = result.token;
                        last = result;
                        summary.push(...(result.summary ?? []));
                        openPoints.push(...(result.openPoints ?? []));
                    } else {
                        unchanged.push(name);
                    }
                    if (result.ideas) ideas.push(result.ideas);
                } catch (error) {
                    failed.push(name + ": " + error.message);
                } finally {
                    indicator.remove();
                }
            }
            if (last) showDraft({ ...last, summary, openPoints: [...new Set(openPoints)], ideas: "" }, false);
            const shownIdeas = distinctIdeas(ideas);
            const lines = [
                ...(unchanged.length ? [t("ws_batch_unchanged", unchanged.join("; "))] : []),
                ...(failed.length ? ["", t("ws_batch_failed"), ...failed.map(line => "• " + line)] : []),
                ...(shownIdeas.length ? ["", t("ws_import_ideas"), ...shownIdeas.map(line => "• " + line)] : [])
            ];
            if (lines.length) message("assistant", lines.join("\n").trim());
            if (after) await after();
            if (draftLosses.length) warnLosses();
        });
    }

    function optimize(perspective, documentId = documentChoice[perspective] ?? "", quiet = false) {
        const revision = t("ws_perspective_" + perspective + "_request");
        // The chat keeps the page's story, so it names the prompt that was used, not only the button.
        const name = quiet && perspective === "interactive" ? t("ws_block_all") : t("ws_perspective_" + perspective);
        message("user", name + " – " + promptLabel(perspective, documentId));
        const level = storedLevel();
        if (level) {
            improve("", perspective, level, documentId);
            return;
        }
        chooseTargetLevel(revision, perspective, { revision, perspective, document: documentId });
    }

    function chooseTargetLevel(revision, perspective, pending) {
        run(t("ws_level_working"), async () => {
            let result;
            try {
                result = await requestRevision({ revision, perspective, assessLevel: true });
            } catch {
                pendingLevel = pending;
                message("assistant", t("ws_level_manual"), (config.levels ?? []).map(({ name }) => [
                    name, () => confirmLevel(name), false
                ]));
                return;
            }
            pendingLevel = { ...pending, level: result.level };
            message("assistant", t("saved_page_level_proposal", result.level) + "\n" + result.reason, [], [result.level]);
            const others = (result.levels ?? []).filter(level => level !== result.level);
            message("assistant", t("ws_level_question"), [
                [t("ws_level_yes_named", result.level), () => confirmLevel(result.level), true],
                ...others.map(level => [level, () => confirmLevel(level), false])
            ]);
        });
    }

    /*
     * The name of the prompt a step runs with. Without a named prompt the base perspectives say what their standard
     * prompt does (e.g. "Lernziel und Lernweg schärfen") instead of only "standard"; "(mit meinem Text)" marks the
     * teacher's own version of it. Building blocks keep "Standard".
     */
    function promptLabel(perspective, documentId) {
        if (perspective === OWN_PROMPT) {
            const own = (config.ownPrompts ?? []).find(entry => "own:" + entry.id === documentId);
            return t("ws_document_own", own?.title ?? "");
        }
        const item = documentId ? (config.documents?.[perspective] ?? []).find(entry => entry.scope + ":" + entry.id === documentId) : null;
        // A prompt of the school is named by its title alone; only own prompts say so ("Mein Prompt: …").
        if (item) return item.title;
        if (CHAIN.includes(perspective)) return t("ws_base_function_" + perspective);
        return t("ws_document_base_school");
    }

    /* The perspectives that "all one after another" runs, each with the prompt chosen below its button. */
    const CHAIN = ["own", "colleague", "learner"];

    function optimizeAll(announce = true) {
        if (busy) return;
        if (announce) message("user", t("ws_chain_yes"));
        const level = storedLevel();
        if (level) {
            improveChain(level);
            return;
        }
        chooseTargetLevel(t("ws_perspective_" + CHAIN[0] + "_request"), CHAIN[0], { chain: true });
    }

    function improveChain(level) {
        run(t("ws_working"), async () => {
            // All base perspectives in one pass; the plugin itself repairs what the AI loses or changes.
            message("assistant", [t("ws_chain_one_pass"), ...CHAIN.map(perspective =>
                "• " + t("ws_perspective_" + perspective) + " – " + promptLabel(perspective, documentChoice[perspective] ?? ""))].join("\n"));
            const result = await request({
                action: "optimize_page", target: config.refId, pageId: config.pageId, version: page.version,
                token: draftToken || undefined, targetLevel: level, quick: true,
                chain: CHAIN.map(perspective => {
                    const documentId = documentChoice[perspective] ?? "";
                    return {
                        perspective,
                        document: documentId ? Number(documentId.split(":")[1]) : undefined,
                        documentScope: documentId ? documentId.split(":")[0] : undefined
                    };
                })
            });
            showDraft(result, false);
            if (!result.changed) return;
            if (draftLosses.length) await autoRestore();
            // Report problems without generating additional worksheet content.
            let indicator = working(t("ws_logic_working"));
            let problems;
            try {
                problems = await logicProblems();
            } finally {
                indicator.remove();
            }
            if (problems?.length) {
                message("assistant", [t("ws_logic_title"), ...logicLines(problems)].join("\n"));
            } else if (problems) {
                message("assistant", t("ws_logic_ok"));
            }
            message("assistant", t("ws_chain_done"));
            if (draftLosses.length) warnLosses();
        });
    }

    async function autoRestore() {
        const lost = draftLosses;
        const restored = await request({ action: "restore_losses", target: config.refId, pageId: config.pageId, version: page.version, token: draftToken });
        if (!restored.changed) return;
        draftToken = restored.token;
        draftLosses = restored.losses ?? [];
        showFrame(renderedPage(restored.html, true));
        message("assistant", [t("ws_losses_auto"), ...lost.map(line => "• " + line)].join("\n"));
    }

    function confirmLevel(level) {
        const pending = pendingLevel;
        pendingLevel = null;
        if (!pending) return;
        if (pending.chain) {
            message("user", level);
            rememberLevel(level);
            improveChain(level);
            return;
        }
        message("user", level);
        rememberLevel(level);
        if (pending.selection) {
            improveSelected(pending.selection, level, pending.after);
        } else {
            improve("", pending.perspective, level, pending.document);
        }
    }

    /** The AI rebuilds the whole page; the plugin checks it and lists what really changes. */
    function improveRequest(requestText, perspective, level, documentId = "", aspects = undefined, polish = false, emphasis = undefined,
        documents = undefined) {
        // Every optimization reports the pattern page it applied, so that the line above the chat stays true.
        const applied = result => {
            if (result && "pattern" in result) {
                config.pagePattern = result.pattern;
                updatePatternInfo();
            }
            return result;
        };
        return request({
            action: "optimize_page", target: config.refId, pageId: config.pageId, version: page.version,
            token: draftToken || undefined, request: requestText, perspective: perspective && perspective !== OWN_PROMPT ? perspective : undefined,
            targetLevel: level || storedLevel() || undefined,
            document: documentId ? Number(documentId.split(":")[1]) : undefined,
            documentScope: documentId ? documentId.split(":")[0] : undefined,
            // Further named prompts of the same button, worked in the same pass.
            documents: documents?.length ? documents.map(extra => ({ document: Number(extra.split(":")[1]), documentScope: extra.split(":")[0] }))
                : undefined,
            // The ticked parts of a base perspective instead of its whole standard prompt (list of "Check").
            aspects: aspects?.length ? aspects : undefined,
            // Parts of a perspective that the teacher strengthened under "Individuell optimieren".
            emphasis: emphasis?.length ? emphasis : undefined,
            // "Feinschliff": look again for what can still be improved (polish_prompt of the administration).
            polish: polish || undefined
        }).then(applied);
    }

    /* Keeps a wish from the chat as an own prompt ("Meine Prompts"); its title is the beginning of the wish. */
    function saveAsPrompt(text) {
        const title = text.length > 60 ? text.slice(0, 57).trimEnd() + " …" : text;
        run(t("ws_working"), async () => {
            const result = await request({ action: "docs_create", title, prompt: text });
            renderDocuments(result);
            message("assistant", t("ws_prompt_saved", title), [], [title]);
        });
    }

    function improve(requestText, perspective, level, documentId = "") {
        run(t("ws_working"), async () => {
            const result = await improveRequest(requestText, perspective, level, documentId);
            showDraft(result);
            // A wish from the chat that changed the page can be kept as an own prompt, for other pages.
            if (result.changed && requestText && !perspective) {
                message("assistant", t("ws_save_as_prompt_offer"), [[t("ws_save_as_prompt"), () => saveAsPrompt(requestText), false]]);
            }
            // The logic check follows new questions (building blocks) only, and never a correction it asked for itself.
            if (result.changed && isBlock(perspective) && !requestText) {
                const indicator = working(t("ws_logic_working"));
                try {
                    await checkLogic(perspective);
                } finally {
                    indicator.remove();
                }
            }
        });
    }

    /* A second reading by the AI, only for logical errors; correcting is the teacher's choice. */
    /* After a building block only its additions are checked; the rest of the page did not change. */
    const isBlock = perspective => typeof perspective === "string" && (perspective.startsWith("block_") || perspective === "interactive");

    async function logicProblems(perspective = "") {
        try {
            const result = await request({ action: "logic_check", target: config.refId, pageId: config.pageId, version: page.version,
                token: draftToken, focus: isBlock(perspective) ? "additions" : undefined });
            return result.failed ? null : (result.problems ?? []);
        } catch {
            return null;
        }
    }

    const logicLines = problems => problems.map(problem => "• " + problem.text + (problem.fix ? " → " + problem.fix : ""));

    async function checkLogic(perspective = "") {
        const problems = await logicProblems(perspective);
        if (problems === null) return;
        if (!problems.length) {
            message("assistant", t("ws_logic_ok"));
            return;
        }
        const lines = logicLines(problems);
        const item = message("assistant", [t("ws_logic_title"), ...lines].join("\n"), [
            [t("ws_logic_fix"), () => improve((t("ws_logic_request") + "\n" + lines.join("\n")).slice(0, 1900),
                isBlock(perspective) ? perspective : "", storedLevel()), true],
            [t("ws_logic_ignore"), () => {}, false]
        ]);
        item.classList.add("lpa-message-logic");
    }

    function toggleSolutions(mode) {
        run(t("ws_working"), async () => {
            const result = await request({ action: "solutions_toggle", mode, target: config.refId, pageId: config.pageId,
                version: page.version, token: draftToken || undefined });
            if (result.note) {
                message("assistant", result.note);
                return;
            }
            showDraft(result);
        });
    }

    /* What the current draft loses compared with the saved page; saving asks first while this is not empty. */
    let draftLosses = [];

    /*
     * Graphics drawn by the AI, in a dialog: the chat first agrees with the teacher where the graphic goes and what it
     * is meant to do, then draws it as SVG (see ilLearningPageAssistantChatGUI::graphicCommand()). The preview shows in
     * the chat; further messages change it; "Insert" puts it into the draft. While the dialog runs, every message of the
     * teacher goes to it. The drawing itself stays on the server, the browser only keeps the texts of the dialog.
     */
    let graphicDialog = null;

    function startGraphic(firstText = "") {
        graphicDialog = { turns: [], fresh: true };
        if (firstText) {
            graphicTurn(firstText);
            return;
        }
        message("assistant", t("ws_graphic_start"), [[t("ws_graphic_cancel"), endGraphic, false]]);
        awaitAnswer(true);
    }

    function endGraphic() {
        graphicDialog = null;
        awaitAnswer(false);
        message("assistant", t("ws_graphic_cancelled"));
    }

    /* Makes clear that the chat waits for an answer: the input says so, is marked and gets the focus. */
    function awaitAnswer(on) {
        input.placeholder = t(on ? "ws_graphic_answer_placeholder" : "ws_placeholder");
        input.classList.toggle("lpa-input-awaiting", on);
        if (on) input.focus();
    }

    function graphicTurn(text) {
        awaitAnswer(false);
        graphicDialog.turns.push({ role: "teacher", text });
        // Old buttons of the dialog would act on an earlier state.
        log.querySelectorAll(".lpa-graphic .lpa-message-buttons").forEach(row => row.remove());
        run(t("ws_graphic_drawing"), async () => {
            let result;
            try {
                result = await request({ action: "graphic_chat", target: config.refId, pageId: config.pageId, version: page.version,
                    token: draftToken || undefined, targetLevel: storedLevel() || undefined, dialog: graphicDialog.turns,
                    fresh: graphicDialog.fresh });
            } catch (error) {
                // A failed turn is not part of the dialog; the teacher can simply write again.
                graphicDialog?.turns.pop();
                throw error;
            }
            graphicDialog.fresh = false;
            graphicDialog.turns.push({ role: "assistant", text: result.reply });
            if (result.svg) result = await checkGraphic(result);
            // Answers to click: those the AI offers with its question, or else "Ja" and "Nein" for a question;
            // a click sends the answer like a typed message. Typing stays possible.
            let answers = result.options ?? [];
            if (!answers.length && /\?\s*$/u.test(result.reply)) answers = [t("ws_answer_yes"), t("ws_answer_no")];
            const buttons = [
                ...(result.svg ? [[t("ws_graphic_insert"), insertGraphic, true]] : []),
                ...answers.map((answer, index) => [answer, () => { message("user", answer); graphicTurn(answer); }, !result.svg && index === 0]),
                [t("ws_graphic_cancel"), endGraphic, false]
            ];
            const text = result.svg && result.place ? result.reply + "\n" + t("ws_graphic_place", result.place) : result.reply;
            const item = message("assistant", text, buttons);
            item.classList.add("lpa-graphic");
            awaitAnswer(answers.length > 0);
            remember("assistant", text);
            if (result.svg) {
                // Shown as an image, so the browser runs nothing from the drawing.
                const image = document.createElement("img");
                image.className = "lpa-graphic-preview";
                image.alt = result.alt || t("ws_graphic_preview_alt");
                image.src = URL.createObjectURL(new Blob([result.svg], { type: "image/svg+xml" }));
                item.insertBefore(image, item.querySelector(".lpa-message-buttons"));
                log.scrollTop = log.scrollHeight;
            }
        });
    }

    /* The drawing as a PNG picture (white background), so that the AI can look at it in the self-check. */
    function svgPicture(svg) {
        return new Promise(resolve => {
            const url = URL.createObjectURL(new Blob([svg], { type: "image/svg+xml" }));
            const image = new Image();
            image.onload = () => {
                const scale = Math.min(1, 1000 / (image.naturalWidth || 1000));
                const canvas = document.createElement("canvas");
                canvas.width = Math.round((image.naturalWidth || 1000) * scale);
                canvas.height = Math.round((image.naturalHeight || 600) * scale);
                const context = canvas.getContext("2d");
                context.fillStyle = "#ffffff";
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.drawImage(image, 0, 0, canvas.width, canvas.height);
                URL.revokeObjectURL(url);
                try {
                    resolve(canvas.toDataURL("image/png"));
                } catch {
                    resolve("");
                }
            };
            image.onerror = () => {
                URL.revokeObjectURL(url);
                resolve("");
            };
            image.src = url;
        });
    }

    /*
     * Self-check before the preview: the AI looks at the drawing as a picture and corrects errors (wrong number of
     * coloured parts, lines into nothing, overlapping text, a solution given away). Up to two rounds; a failed check
     * leaves the drawing as it is. Returns the drawing to show.
     */
    async function checkGraphic(result) {
        const indicator = working(t("ws_graphic_checking"));
        const found = [];
        try {
            for (let round = 0; round < 2; round++) {
                const image = await svgPicture(result.svg);
                if (!image) break;
                const check = await request({ action: "graphic_check", target: config.refId, pageId: config.pageId,
                    version: page.version, token: draftToken || undefined, image });
                if (check.ok || !check.svg) break;
                found.push(...(check.problems ?? []));
                result = { ...result, svg: check.svg, alt: check.alt || result.alt };
            }
        } catch (error) {
            console.warn("Learning Page Assistant: graphic_check", error);
        } finally {
            indicator.remove();
        }
        if (found.length) message("assistant", [t("ws_graphic_fixed"), ...found.map(line => "• " + line)].join("\n"));
        return result;
    }

    function insertGraphic() {
        message("user", t("ws_graphic_insert"));
        run(t("ws_working"), async () => {
            const result = await request({ action: "graphic_insert", target: config.refId, pageId: config.pageId, version: page.version,
                token: draftToken || undefined, targetLevel: storedLevel() || undefined });
            graphicDialog = null;
            awaitAnswer(false);
            showDraft(result);
            // Whether the page still reads well with the graphic is the teacher's choice (perspective "learner").
            if (result.changed) {
                message("assistant", t("ws_graphic_check_offer"), [[t("ws_graphic_check_yes"), () => {
                    // The perspective "learner" with a request that points it to the place of the new graphic.
                    message("user", t("ws_graphic_check_yes"));
                    improve(t("ws_graphic_check_request", result.graphic || "–"), "learner", storedLevel());
                }, true],
                    [t("ws_graphic_check_no"), () => {}, false]]);
            }
        });
    }

    function warnLosses() {
        const item = message("assistant", [t("ws_losses_title"), ...draftLosses.map(line => "• " + line)].join("\n"), [
            [t("ws_losses_restore"), () => restoreLosses(), true],
            [t("ws_losses_force"), () => saveDraft(true), false]
        ]);
        item.classList.add("lpa-message-warning");
    }

    function restoreLosses() {
        run(t("ws_working"), async () => {
            showDraft(await request({ action: "restore_losses", target: config.refId, pageId: config.pageId, version: page.version, token: draftToken }));
        });
    }

    /* warn: whether missing content is reported now; a chain reports it once at its end. */
    function showDraft(result, warn = true) {
        draftLosses = result.changed ? (result.losses ?? []) : draftLosses;
        if (result.changed) {
            draftToken = result.token;
            showFrame(renderedPage(result.html, true));
            setStatus(t("ws_status_draft"), "draft");
            saveButton.hidden = discardButton.hidden = false;
            message("assistant", [t("ws_proposal_ready", result.summary.length), "", ...result.summary.map(line => "• " + line)].join("\n"));
            if (result.openPoints?.length) {
                message("assistant", [t("ws_opt_notes"), ...result.openPoints.map(point => "• " + point)].join("\n"));
            }
        } else {
            message("assistant", result.proposed ? t("ws_no_changes") : t("ws_nothing_proposed"));
        }
        if (result.ideas) message("assistant", t("ws_import_ideas") + "\n" + result.ideas);
        if (warn && result.changed && draftLosses.length) warnLosses();
    }

    /* Image questions: the AI looks at one image and suggests areas; the teacher moves and resizes them before inserting. */
    async function chooseImage(next = null) {
        let offered = false;
        await run(t("ws_working"), async () => {
            const result = await request({ action: "imagemap_images", target: config.refId, pageId: config.pageId,
                version: page.version, token: draftToken || undefined });
            if (!result.images?.length) {
                message("assistant", t("ws_imagemap_none"));
                return;
            }
            const choices = result.images.map((image, index) =>
                [image.label, () => suggestImageQuestion(image, next), index === 0]);
            if (next) choices.push([t("ws_imagemap_cancel"), next, false]);
            message("assistant", t("ws_imagemap_choose"), choices);
            offered = true;
        });
        if (!offered) next?.();
    }

    async function suggestImageQuestion(image, next) {
        message("user", image.label);
        let opened = false;
        await run(t("ws_imagemap_looking"), async () => {
            const suggestion = await request({ action: "imagemap_suggest", target: config.refId, pageId: config.pageId,
                version: page.version, token: draftToken || undefined, mob: image.mob, targetLevel: storedLevel() || undefined });
            openImagemapEditor(image, suggestion, next);
            opened = true;
            message("assistant", t("ws_imagemap_edit_hint"));
        });
        if (!opened) next?.();
    }

    function openImagemapEditor(image, suggestion, next) {
        const preview = [...stage.childNodes];
        const previousStatus = { label: badge.textContent, kind: badge.dataset.kind };
        const node = (tag, className = "", text = "") => {
            const element = document.createElement(tag);
            if (className) element.className = className;
            if (text) element.textContent = text;
            return element;
        };
        const areas = (suggestion.areas ?? []).map(area => ({ ...area }));
        const wrap = node("div", "lpa-imap");
        const board = node("div", "lpa-imap-board");
        const picture = node("img");
        picture.src = suggestion.src;
        picture.alt = image.label;
        picture.draggable = false;
        board.append(picture);
        const list = node("div", "lpa-imap-list");
        const field = (labelKey, value, multiline = false) => {
            const label = node("label", "lpa-imap-field", t(labelKey));
            const input = node(multiline ? "textarea" : "input", "form-control");
            input.value = value ?? "";
            if (multiline) input.rows = 4;
            label.append(input);
            return [label, input];
        };
        const [questionLabel, questionInput] = field("ws_imagemap_question", suggestion.question, true);
        const multipleLabel = node("label", "lpa-imap-check");
        const multipleBox = node("input");
        multipleBox.type = "checkbox";
        multipleBox.checked = !!suggestion.multiple;
        multipleLabel.append(multipleBox, " " + t("ws_imagemap_multiple"));
        const [rightLabel, rightInput] = field("ws_imagemap_right", suggestion.right, true);
        const [wrongLabel, wrongInput] = field("ws_imagemap_wrong", suggestion.wrong, true);

        // Dragging moves an area; the handle in the lower right corner resizes it. All values are percent of the image.
        const drag = (area, mode) => event => {
            event.preventDefault();
            event.stopPropagation();
            const rect = board.getBoundingClientRect();
            const start = { x: event.clientX, y: event.clientY, area: { ...area } };
            const move = moveEvent => {
                const dx = (moveEvent.clientX - start.x) / rect.width * 100;
                const dy = (moveEvent.clientY - start.y) / rect.height * 100;
                if (mode === "move") {
                    area.x = Math.min(100 - area.width, Math.max(0, start.area.x + dx));
                    area.y = Math.min(100 - area.height, Math.max(0, start.area.y + dy));
                } else {
                    area.width = Math.min(100 - area.x, Math.max(1, start.area.width + dx));
                    area.height = Math.min(100 - area.y, Math.max(1, start.area.height + dy));
                }
                drawBoxes();
            };
            const stop = () => {
                window.removeEventListener("pointermove", move);
                window.removeEventListener("pointerup", stop);
            };
            window.addEventListener("pointermove", move);
            window.addEventListener("pointerup", stop);
        };
        function drawBoxes() {
            board.querySelectorAll(".lpa-imap-box").forEach(box => box.remove());
            areas.forEach((area, index) => {
                const box = node("div", "lpa-imap-box" + (area.correct ? " lpa-imap-correct" : ""), String(index + 1));
                Object.assign(box.style, { left: area.x + "%", top: area.y + "%", width: area.width + "%", height: area.height + "%" });
                box.title = area.label;
                box.addEventListener("pointerdown", drag(area, "move"));
                const handle = node("span", "lpa-imap-handle");
                handle.addEventListener("pointerdown", drag(area, "resize"));
                box.append(handle);
                board.append(box);
            });
        }
        function drawList() {
            list.replaceChildren(node("strong", "", t("ws_imagemap_areas")));
            areas.forEach((area, index) => {
                const row = node("div", "lpa-imap-row");
                const label = node("input", "form-control");
                label.value = area.label;
                label.addEventListener("input", () => { area.label = label.value; });
                const correct = node("label", "lpa-imap-check");
                const box = node("input");
                box.type = "checkbox";
                box.checked = area.correct;
                box.addEventListener("change", () => { area.correct = box.checked; drawBoxes(); });
                correct.append(box, " " + t("ws_imagemap_correct"));
                row.append(node("span", "lpa-imap-number", String(index + 1)), label, correct,
                    button(t("ws_imagemap_remove"), "btn-link btn-sm", () => { areas.splice(index, 1); drawAll(); }));
                list.append(row);
            });
            list.append(button(t("ws_imagemap_add"), "btn-default btn-sm", () => {
                areas.push({ label: t("ws_imagemap_new_area"), x: 40, y: 40, width: 20, height: 20, correct: false });
                drawAll();
            }));
        }
        function drawAll() {
            drawBoxes();
            drawList();
        }
        const insert = button(t("ws_imagemap_insert"), "btn-primary", async () => {
            let inserted = false;
            await run(t("ws_working"), async () => {
                showDraft(await request({ action: "imagemap_insert", target: config.refId, pageId: config.pageId, version: page.version,
                    token: draftToken || undefined,
                    mob: image.mob, question: questionInput.value, multiple: multipleBox.checked, right: rightInput.value,
                    wrong: wrongInput.value, areas: areas.map(area => ({ ...area, correct: !!area.correct })) }));
                inserted = true;
            });
            if (inserted) next?.();
        });
        const cancel = button(t("ws_imagemap_cancel"), "btn-link", () => {
            message("assistant", t("ws_discarded"));
            stage.replaceChildren(...preview);
            setStatus(previousStatus.label, previousStatus.kind);
            next?.();
        });
        wrap.append(node("p", "lpa-imap-hint", t("ws_imagemap_editor_hint")), board, questionLabel, multipleLabel, list,
            rightLabel, wrongLabel, node("div", "lpa-imap-actions"));
        wrap.lastChild.append(insert, cancel);
        stage.replaceChildren(wrap);
        setStatus(t("ws_imagemap_status"), "draft");
        drawAll();
    }

    /* Removing interactive parts needs no AI: the page lists them, the teacher ticks, the draft shows the result. */
    function chooseRemoval() {
        if (draftToken) {
            message("assistant", t("ws_remove_draft_open"));
            return;
        }
        run(t("ws_working"), async () => {
            const result = await request({ action: "interactive_list", target: config.refId, pageId: config.pageId, version: page.version });
            if (!result.groups?.length) {
                message("assistant", t("ws_remove_none"));
                return;
            }
            const item = message("assistant", t("ws_remove_question"), [[t("ws_remove_confirm"), () => {
                const groups = [...item.querySelectorAll("input:checked")].map(input => input.value);
                list.remove();
                if (!groups.length) {
                    message("assistant", t("ws_remove_nothing_chosen"));
                    return;
                }
                run(t("ws_working"), async () => {
                    showDraft(await request({ action: "interactive_remove", target: config.refId, pageId: config.pageId,
                        version: page.version, groups }));
                });
            }, true]]);
            const list = document.createElement("div");
            list.className = "lpa-remove-list";
            for (const group of result.groups) {
                const label = document.createElement("label");
                const box = document.createElement("input");
                box.type = "checkbox";
                box.value = group.id;
                box.checked = group.preselect;
                label.append(box, " " + group.label);
                list.append(label);
            }
            item.insertBefore(list, item.querySelector(".lpa-message-buttons"));
        });
    }

    function requestRevision(extra) {
        return request({ action: "revise_saved_page", ...draftPayload(), ...extra });
    }

    function revise(revision, perspective, level) {
        run(t("ws_working"), async () => {
            const result = await requestRevision({ revision, perspective: perspective || undefined, targetLevel: level || storedLevel() || undefined });
            if (result.rejectedEdits) console.warn("Learning Page Assistant: rejected edits", result.rejectedEdits);
            if (result.rejectedInserts) console.warn("Learning Page Assistant: rejected inserts", result.rejectedInserts);
            const before = changeCount();
            const summary = describeChanges(result);
            Object.assign(page.edits, result.edits ?? {});
            Object.assign(page.headings, result.headings ?? {});
            Object.assign(page.mediaMoves, result.mediaMoves ?? {});
            for (const id of Object.keys(result.edits ?? {})) {
                // A split was made for the earlier wording; a new text for the paragraph replaces it.
                if (!(id in (result.splits ?? {}))) delete page.splits[id];
            }
            for (const id of Object.keys(result.splits ?? {})) {
                // The split sets the block styles of the paragraph itself.
                delete page.headings[id];
            }
            Object.assign(page.splits, result.splits ?? {});
            if (result.tidy > 0 && !page.tidy) {
                page.tidy = true;
                summary.push("• " + t("ws_change_tidy"));
            }
            page.inserts.push(...(result.inserts ?? []));
            if (perspective === "own" && !page.solutionAccordion) await foldSolutions(summary);
            const added = changeCount() - before;
            // For a perspective, the chat lists only what was really applied; the AI text is offered as ideas.
            if (!perspective && result.reply) message("assistant", result.reply);
            if (result.learned) message("assistant", t("prefs_learned", result.learned));
            if (added > 0) {
                await refreshPreview();
                message("assistant", [t("ws_proposal_ready", changeCount()), "", ...summary].join("\n"));
                if (result.openPoints?.length) {
                    message("assistant", [t("ws_import_open_points"), ...result.openPoints.map(point => "• " + point)].join("\n"));
                }
            } else if (perspective) {
                message("assistant", result.proposed > 0 ? t("ws_nothing_applied") : t("ws_nothing_proposed"));
            } else if (!result.reply) {
                message("assistant", t("ws_no_changes"));
            }
            if (perspective && result.reply) message("assistant", t("ws_import_ideas") + "\n" + result.reply);
        });
    }

    /** Existing solutions go into accordions that start closed; the AI finds them, in any language. */
    async function foldSolutions(summary) {
        let groups = [];
        try {
            groups = (await request({ action: "identify_page_answers", target: config.refId, pageId: config.pageId,
                version: page.version })).solutionGroups ?? [];
        } catch {
            groups = [];
        }
        if (!groups.length) return;
        page.solutionAccordion = true;
        page.semanticAccordion = true;
        summary.push("• " + t("ws_change_solutions", groups.length));
    }

    /** Short, readable list of what a proposal changes, so that nothing happens unnoticed. */
    function describeChanges(result) {
        const short = text => {
            const value = String(text ?? "").replace(/\s+/gu, " ").trim();
            return value.length > 70 ? value.slice(0, 70) + "…" : value;
        };
        const blockText = id => page.edits[id] ?? page.blocks[Number(String(id).split(":")[1])]?.text ?? "";
        const lines = [];
        for (const [id, text] of Object.entries(result.edits ?? {})) {
            const before = String(blockText(id));
            let shared = 0;
            while (shared < before.length && shared < text.length && before[shared] === text[shared]) shared++;
            const from = Math.max(0, before.lastIndexOf(" ", Math.max(0, shared - 15)) + 1);
            lines.push(text === "" ? t("ws_change_removed", short(before))
                : t("ws_change_text", (from ? "…" : "") + short(before.slice(from)), (from ? "…" : "") + short(text.slice(from))));
        }
        for (const [id, format] of Object.entries(result.headings ?? {})) {
            const label = typeof format === "number" ? t("ws_format_heading", format) : t("ws_style_" + format);
            lines.push(t("ws_change_format", short(blockText(id)), label));
        }
        for (const insert of result.inserts ?? []) {
            lines.push(insert.style === "Accordion"
                ? t("ws_change_accordion", insert.text || t("ws_style_Accordion"), (insert.items ?? []).length)
                : t("ws_change_insert", t("ws_style_" + insert.style), short(insert.text)));
        }
        for (const [id, parts] of Object.entries(result.splits ?? {})) {
            lines.push(t("ws_change_split", short(blockText(id)), parts.map(part => t("ws_style_" + part.style)).join(", ")));
        }
        if (Object.keys(result.mediaMoves ?? {}).length) lines.push(t("ws_change_images"));
        return lines.slice(0, 12).map(line => "• " + line);
    }

    function saveDraft(force = false) {
        if (draftToken && draftLosses.length && force !== true) {
            warnLosses();
            return;
        }
        run(t("ws_working"), async () => {
            const saved = draftToken
                ? await request({ action: "save_optimized", target: config.refId, pageId: config.pageId, version: page.version,
                    token: draftToken, editorId: config.editorId })
                : await request({ action: "save_saved_page", ...draftPayload(), editorId: config.editorId });
            historyCount = saved.history ?? historyCount;
            // An imported page differs from its import version after a save (a reset saved goes back to it).
            if (importOriginal) importOriginal = { changed: saved.importOriginal?.changed ?? true };
            draftLosses = [];
            updateHistoryButtons();
            await loadPage();
            await refreshPreview();
            message("assistant", t("ws_saved") + visibleNote(saved.visible) + (saved.renamed ? "\n" + t("ws_page_renamed", saved.renamed) : ""));
        });
    }

    /* After saving, the plugin puts a page outside the table of contents into a chapter and activates it. */
    function visibleNote(visible) {
        if (!visible) return "";
        const notes = [];
        if (visible.chapter) notes.push(t("ws_visible_chapter", visible.chapter));
        if (visible.activated) notes.push(t("ws_visible_activated"));
        if (visible.failed) notes.push(t("ws_visible_failed"));
        return notes.length ? "\n" + notes.join(" ") : "";
    }

    function discardDraft() {
        run(t("ws_working"), async () => {
            await loadPage();
            await refreshPreview();
            message("assistant", t("ws_discarded"));
        });
    }

    /* ---------- personal preferences ---------- */

    const prefsButton = document.createElement("button");
    prefsButton.type = "button";
    prefsButton.className = "btn btn-default lpa-prefs-open";
    prefsButton.textContent = t("prefs_title");
    moduleLinks.before(prefsButton);
    /* "My prompts" replaces chat and preview while it is open, so that it has the whole width. */
    const prefsPanel = document.createElement("section");
    prefsPanel.className = "lpa-prefs";
    prefsPanel.hidden = true;
    $(".lpa-main").append(prefsPanel);
    const prefsHead = document.createElement("div");
    prefsHead.className = "lpa-prefs-head";
    const prefsTitle = document.createElement("h2");
    prefsTitle.textContent = t("prefs_title");
    prefsHead.append(prefsTitle, button(t("prefs_close"), "btn-default", () => setPrefsOpen(false)));
    const prefsGrid = document.createElement("div");
    prefsGrid.className = "lpa-prefs-grid";
    const ownColumn = document.createElement("div");
    ownColumn.className = "lpa-prefs-column";
    const sideColumn = document.createElement("div");
    sideColumn.className = "lpa-prefs-column";
    const schoolBox = document.createElement("div");
    const learnedBox = document.createElement("details");
    learnedBox.className = "lpa-card";
    sideColumn.append(schoolBox, learnedBox);
    prefsGrid.append(ownColumn, sideColumn);
    // How the request to the AI is put together, in one sentence each.
    const prefsIntro = document.createElement("div");
    prefsIntro.className = "lpa-prefs-intro";
    for (const key of ["prompts_intro_base", "prompts_intro_choice", "prompts_intro_own"]) {
        const line = document.createElement("p");
        line.textContent = t(key);
        prefsIntro.append(line);
    }
    // Two tabs: the prompts and, read-only, the target levels of the administration.
    const promptsPane = document.createElement("div");
    promptsPane.append(prefsIntro, prefsGrid);
    const levelsPane = document.createElement("div");
    levelsPane.className = "lpa-levels";
    levelsPane.hidden = true;
    const prefsTabs = document.createElement("div");
    prefsTabs.className = "lpa-prefs-tabs";
    prefsTabs.setAttribute("role", "tablist");
    const prefsTabButtons = [["prefs_tab_prompts", promptsPane], ["prefs_tab_levels", levelsPane]].map(([key, pane], index) => {
        const tab = button(t(key), "btn-link", () => {
            for (const [other, otherPane] of prefsTabButtons) {
                const active = other === tab;
                other.setAttribute("aria-selected", String(active));
                other.classList.toggle("active", active);
                otherPane.hidden = !active;
            }
        });
        tab.setAttribute("role", "tab");
        tab.setAttribute("aria-selected", String(index === 0));
        tab.classList.toggle("active", index === 0);
        prefsTabs.append(tab);
        return [tab, pane];
    });
    prefsPanel.append(prefsHead, prefsTabs, promptsPane, levelsPane);

    function renderLevels(levels, analysis, copyButton) {
        const make = (tag, className = "", text = "") => {
            const node = document.createElement(tag);
            if (className) node.className = className;
            if (text) node.textContent = text;
            return node;
        };
        levelsPane.replaceChildren(make("p", "lpa-prefs-info", t("levels_info")), make("p", "lpa-levels-note", t("levels_admin_only")));
        // Read only: the analysis prompt and one card per level with its prompt.
        if (analysis) {
            const card = make("details", "lpa-card");
            const head = make("summary");
            head.append(make("strong", "", t("levels_analysis")));
            card.append(head, make("pre", "", analysis), copyButton(analysis));
            levelsPane.append(card);
        }
        if (!levels.length) {
            levelsPane.append(make("p", "lpa-prefs-info", t("levels_empty")));
            return;
        }
        const list = make("div", "lpa-cards");
        for (const level of levels) {
            const card = make("details", "lpa-card");
            const head = make("summary");
            head.append(make("strong", "", level.name));
            card.append(head);
            if (level.description) card.append(make("pre", "", level.description), copyButton(level.description));
            else card.append(make("p", "lpa-prefs-info", t("levels_no_prompt")));
            list.append(card);
        }
        levelsPane.append(list);
    }

    /* Quick guide: the same kind of panel as "My prompts", one short step per line. */
    const guideButton = document.createElement("button");
    guideButton.type = "button";
    guideButton.className = "btn btn-default lpa-prefs-open";
    guideButton.textContent = t("guide_title");
    prefsButton.before(guideButton);
    const guidePanel = document.createElement("section");
    guidePanel.className = "lpa-prefs lpa-guide";
    guidePanel.hidden = true;
    $(".lpa-main").append(guidePanel);
    const guideHead = document.createElement("div");
    guideHead.className = "lpa-prefs-head";
    const guideTitle = document.createElement("h2");
    guideTitle.textContent = t("guide_title");
    guideHead.append(guideTitle, button(t("prefs_close"), "btn-default", () => setGuideOpen(false)));
    const guideList = document.createElement("ol");
    guideList.className = "lpa-guide-steps";
    for (let step = 1; step <= 9; step++) {
        const item = document.createElement("li");
        const title = document.createElement("strong");
        title.textContent = t("guide_" + step + "_title");
        const text = document.createElement("p");
        text.textContent = t("guide_" + step + "_text");
        item.append(title, text);
        guideList.append(item);
    }
    guidePanel.append(guideHead, guideList);
    guideButton.addEventListener("click", () => setGuideOpen(guidePanel.hidden));

    /* Feedback and wishes for the plugin; the administration reads them. */
    const feedbackButton = document.createElement("button");
    feedbackButton.type = "button";
    feedbackButton.className = "btn btn-default lpa-prefs-open";
    feedbackButton.textContent = t("feedback_title");
    guideButton.before(feedbackButton);
    const feedbackPanel = document.createElement("section");
    feedbackPanel.className = "lpa-prefs lpa-feedback";
    feedbackPanel.hidden = true;
    $(".lpa-main").append(feedbackPanel);
    const feedbackHead = document.createElement("div");
    feedbackHead.className = "lpa-prefs-head";
    const feedbackTitle = document.createElement("h2");
    feedbackTitle.textContent = t("feedback_title");
    feedbackHead.append(feedbackTitle, button(t("prefs_close"), "btn-default", () => setFeedbackOpen(false)));
    const feedbackInfo = document.createElement("p");
    feedbackInfo.className = "lpa-prefs-info";
    feedbackInfo.textContent = t("feedback_info");
    const feedbackText = document.createElement("textarea");
    feedbackText.className = "form-control";
    feedbackText.rows = 8;
    feedbackText.maxLength = 4000;
    feedbackText.placeholder = t("feedback_placeholder");
    const feedbackStatus = document.createElement("p");
    feedbackStatus.className = "lpa-prefs-info";
    const feedbackSend = button(t("feedback_send"), "btn-primary", async () => {
        const text = feedbackText.value.trim();
        if (!text) return;
        feedbackSend.disabled = true;
        try {
            await request({ action: "feedback_send", text, pageId: config.pageId });
            feedbackText.value = "";
            feedbackStatus.textContent = t("feedback_thanks");
        } catch (error) {
            feedbackStatus.textContent = error.message;
        } finally {
            feedbackSend.disabled = false;
        }
    });
    feedbackPanel.append(feedbackHead, feedbackInfo, feedbackText, feedbackSend, feedbackStatus);
    feedbackButton.addEventListener("click", () => setFeedbackOpen(feedbackPanel.hidden));

    function setFeedbackOpen(open) {
        if (open) {
            setGuideOpen(false);
            setPrefsOpen(false);
            feedbackStatus.textContent = "";
        }
        feedbackPanel.hidden = !open;
        root.classList.toggle("lpa-prefs-active", open);
        feedbackButton.setAttribute("aria-pressed", String(open));
    }

    function setGuideOpen(open) {
        if (open) {
            setPrefsOpen(false);
            if (!feedbackPanel.hidden) setFeedbackOpen(false);
        }
        guidePanel.hidden = !open;
        root.classList.toggle("lpa-prefs-active", open);
        guideButton.setAttribute("aria-pressed", String(open));
    }

    function setPrefsOpen(open) {
        if (open && !guidePanel.hidden) setGuideOpen(false);
        if (open && !feedbackPanel.hidden) setFeedbackOpen(false);
        prefsPanel.hidden = !open;
        root.classList.toggle("lpa-prefs-active", open);
        prefsButton.setAttribute("aria-pressed", String(open));
        if (open) {
            preferences("prefs_list");
            documents("docs_list");
        }
    }

    function renderPreferences(result) {
        const items = result.items ?? [];
        const wasOpen = learnedBox.open;
        learnedBox.replaceChildren();
        const summary = document.createElement("summary");
        summary.textContent = t("prefs_learned_heading") + " (" + items.length + ")";
        const info = document.createElement("p");
        info.className = "lpa-prefs-info";
        info.textContent = t("prefs_info");
        const list = document.createElement("ul");
        for (const item of items) {
            const row = document.createElement("li");
            const field = document.createElement("textarea");
            field.rows = 2;
            field.value = item.text;
            field.setAttribute("aria-label", t("prefs_learned_heading"));
            const source = document.createElement("small");
            source.textContent = t(item.source === "manual" ? "prefs_manual" : "prefs_learned_label");
            const save = button(t("prefs_save"), "btn-default btn-sm", () => preferences("prefs_update", { id: item.id, text: field.value }));
            const remove = button(t("prefs_delete"), "btn-link btn-sm", () => preferences("prefs_delete", { id: item.id }));
            row.append(field, source, save, remove);
            list.append(row);
        }
        if (!items.length) {
            const empty = document.createElement("li");
            empty.textContent = t("prefs_empty");
            list.append(empty);
        }
        const add = document.createElement("form");
        add.className = "lpa-prefs-add";
        const field = document.createElement("textarea");
        field.rows = 2;
        field.placeholder = t("prefs_add_placeholder");
        field.setAttribute("aria-label", t("prefs_add_placeholder"));
        const submit = button(t("prefs_add"), "btn-primary btn-sm", () => {
            if (field.value.trim()) preferences("prefs_add", { text: field.value });
        });
        add.append(field, submit);
        learnedBox.append(summary, info, list, add);
        learnedBox.open = wasOpen;
    }

    /* Own check documents: shown in the preferences panel, chosen in the list beside "own view". */
    const documentsSection = ownColumn;
    documentsSection.classList.add("lpa-docs");
    schoolBox.className = "lpa-docs";

    function renderDocuments(result) {
        const items = result.items ?? [];
        const school = result.school ?? [];
        if (result.choices) config.documents = result.choices;
        config.ownPrompts = items.map(item => ({ id: item.id, title: item.title }));
        fillDocumentSelects();
        documentsSection.replaceChildren();
        schoolBox.replaceChildren();
        const make = (tag, className, text) => {
            const element = document.createElement(tag);
            if (className) element.className = className;
            if (text !== undefined) element.textContent = text;
            return element;
        };
        const field = (tag, value, label, rows) => {
            const element = make(tag, tag === "input" ? "form-control input-sm" : "");
            element.value = value;
            if (rows) element.rows = rows;
            element.setAttribute("aria-label", label);
            return element;
        };
        // Copies a prompt to the clipboard; the label confirms it briefly.
        const copyButton = text => {
            const copy = button(t("prompt_copy"), "btn-link btn-sm lpa-copy", async () => {
                const value = typeof text === "function" ? text() : text;
                try {
                    await navigator.clipboard.writeText(value);
                } catch {
                    const helper = document.createElement("textarea");
                    helper.value = value;
                    helper.setAttribute("readonly", "");
                    helper.style.position = "fixed";
                    helper.style.opacity = "0";
                    document.body.append(helper);
                    helper.select();
                    document.execCommand("copy");
                    helper.remove();
                }
                copy.textContent = t("prompt_copied");
                setTimeout(() => { copy.textContent = t("prompt_copy"); }, 1500);
            });
            return copy;
        };
        const buttonNames = buttons => t("docs_selectable", buttons.map(name => "„" + t("ws_perspective_" + name) + "“").join(", "));
        // A read-only prompt of the school in a card: to read and to copy.
        const readCard = (title, preview, text, extra = []) => {
            const card = make("details", "lpa-card");
            const head = make("summary");
            head.append(make("strong", "", title), make("small", "lpa-card-preview", preview));
            const body = make("div", "lpa-card-body");
            body.append(make("pre", "", text), copyButton(text), ...extra);
            card.append(head, body);
            return card;
        };

        // Right: the prompts of the school, read-only. The design rules, the prompts of the buttons and the named
        // prompts; a named prompt can be taken over as an own copy.
        const schoolList = make("div", "lpa-cards");
        if (result.design) schoolList.append(readCard(t("design_title"), t("design_fixed"), result.design));
        for (const [name, text] of Object.entries(result.base ?? {})) {
            if (text) schoolList.append(readCard(t("ws_document_button", t("ws_perspective_" + name)), t("base_fixed"), text));
        }
        for (const item of school) {
            const extra = item.checklist ? [make("small", "", t("docs_checklist")), make("pre", "", item.checklist)] : [];
            schoolList.append(readCard(item.title, buttonNames(item.buttons), item.prompt,
                [...extra, button(t("docs_copy"), "btn-default btn-sm", () => documents("docs_copy", { id: item.id }))]));
        }

        // Left: the teacher's own prompts, fully editable; they are offered under "Individuell optimieren".
        const list = make("div", "lpa-cards");
        for (const item of items) {
            const card = make("details", "lpa-card");
            const head = make("summary");
            head.append(make("strong", "", item.title));
            const row = make("div", "lpa-card-body");
            card.append(head, row);
            const name = field("input", item.title, t("docs_title"));
            const prompt = field("textarea", item.prompt, t("docs_prompt"), 5);
            row.append(make("small", "", t("docs_title")), name, make("small", "", t("docs_prompt")), prompt);
            let checklist = null;
            if (item.checklist || item.source) {
                checklist = field("textarea", item.checklist, t("docs_checklist"), 6);
                row.append(make("small", "", t("docs_checklist") + " · " + (item.origin ? t("docs_copy_of") : t("docs_source") + ": " + item.source)), checklist);
            } else if (item.origin) {
                row.append(make("small", "", t("docs_copy_of")));
            }
            row.append(button(t("prefs_save"), "btn-default btn-sm", () => documents("docs_update", {
                id: item.id, title: name.value, prompt: prompt.value, checklist: checklist ? checklist.value : ""
            })));
            if (item.source) row.append(button(t("docs_rebuild"), "btn-default btn-sm", () => documents("docs_rebuild", { id: item.id })));
            row.append(copyButton(() => prompt.value));
            row.append(button(t("docs_delete"), "btn-link btn-sm", () => documents("docs_delete", { id: item.id })));
            list.append(card);
        }
        if (!items.length) list.append(make("p", "lpa-prefs-info", t("docs_own_empty")));

        // A new own prompt written by hand (optionally with a document for a checklist); a wish from the chat is saved
        // under its draft ("Als meinen Prompt speichern", see improve()).
        const createCard = make("details", "lpa-card lpa-card-new");
        createCard.append(make("summary", "", "+ " + t("docs_new")));
        const create = make("div", "lpa-docs-upload lpa-card-body");
        createCard.append(create);
        const newName = field("input", "", t("docs_title"));
        newName.placeholder = t("docs_title");
        const newPrompt = field("textarea", "", t("docs_prompt"), 3);
        newPrompt.placeholder = t("docs_prompt");
        const file = document.createElement("input");
        file.type = "file";
        file.accept = ".pdf,.docx,.txt,.md";
        file.setAttribute("aria-label", t("docs_file"));
        create.append(newName, newPrompt, make("small", "", t("docs_file_info")), file,
            button(t("docs_upload"), "btn-primary btn-sm", () => {
                if (file.files?.[0]) {
                    const payload = new FormData();
                    payload.append("action", "docs_add");
                    payload.append("contextRef", String(config.refId));
                    payload.append("title", newName.value);
                    payload.append("prompt", newPrompt.value);
                    payload.append("document", file.files[0]);
                    documents(null, payload);
                } else if (newPrompt.value.trim()) {
                    documents("docs_create", { title: newName.value, prompt: newPrompt.value });
                }
            }));

        documentsSection.append(make("h3", "", t("docs_own_heading")), make("p", "lpa-prefs-info", t("docs_own_info")), createCard, list);
        schoolBox.append(make("h3", "", t("docs_school_heading")), make("p", "lpa-prefs-info", t("docs_school_info")), schoolList);
        renderLevels(result.levels ?? [], result.levelPrompt ?? "", copyButton);
    }

    async function documents(action, payload = {}) {
        try {
            documentsSection.classList.add("lpa-loading");
            const result = await request(action === null ? payload : { action, ...payload });
            renderDocuments(result);
        } catch (error) {
            message("assistant", error.message);
        } finally {
            documentsSection.classList.remove("lpa-loading");
        }
    }

    async function preferences(action, extra = {}) {
        try {
            const result = await request({ action, ...extra });
            renderPreferences(result);
        } catch (error) {
            message("assistant", error.message);
        }
    }

    prefsButton.addEventListener("click", () => setPrefsOpen(prefsPanel.hidden));

    /* ---------- content style for the worksheet pattern page ---------- */

    /* A select of the style choices (installed variants of the plugin and the ILIAS default style). */
    function styleSelect(value, onChange) {
        const select = document.createElement("select");
        select.className = "form-control";
        for (const choice of config.contentStyle?.choices ?? []) {
            const option = document.createElement("option");
            option.value = choice.key;
            option.textContent = choice.label;
            option.selected = choice.key === value;
            select.append(option);
        }
        select.addEventListener("change", () => onChange(select.value, select));
        return select;
    }

    async function saveStyle(action, choice, select) {
        select.disabled = true;
        try {
            const result = await request({ action, choice });
            config.contentStyle = result.contentStyle;
            renderModuleStyle();
            renderUserStyle();
            message("assistant", t(action === "style_choice_save" ? "ws_style_user_saved" : "ws_style_module_saved"));
        } catch (error) {
            message("assistant", error.message);
        } finally {
            select.disabled = false;
        }
    }

    /* "Meine Prompts": the personal choice for the first application of the worksheet pattern page in a module. */
    const userStyleBox = document.createElement("div");
    userStyleBox.className = "lpa-card lpa-style-card";
    sideColumn.prepend(userStyleBox);
    function renderUserStyle() {
        userStyleBox.replaceChildren();
        const state = config.contentStyle;
        const heading = document.createElement("h3");
        heading.textContent = t("ws_style_user_heading");
        const info = document.createElement("p");
        info.className = "lpa-prefs-info";
        info.textContent = t(state?.installed ? "ws_style_user_info" : "ws_style_not_installed");
        userStyleBox.append(heading, info);
        if (state?.installed) {
            userStyleBox.append(styleSelect(state.userChoice, (choice, select) => saveStyle("style_choice_save", choice, select)));
        }
    }
    renderUserStyle();

    /* "Dieses Lernmodul": the style of this learning module, for all its pages; it applies at once. */
    const moduleButton = document.createElement("button");
    moduleButton.type = "button";
    moduleButton.className = "btn btn-default lpa-module-open";
    moduleButton.textContent = t("ws_module_title");
    prefsButton.after(moduleButton);
    const modulePanel = document.createElement("div");
    modulePanel.className = "lpa-card lpa-module-panel";
    modulePanel.hidden = true;
    modulePanel.style.cssText = "position:absolute;z-index:20;max-width:420px;padding:12px;background:#fff;box-shadow:0 2px 8px rgba(0,0,0,.2)";
    moduleButton.after(modulePanel);
    function renderModuleStyle() {
        modulePanel.replaceChildren();
        const state = config.contentStyle;
        const label = document.createElement("label");
        label.textContent = t("ws_style_module_label");
        const hint = document.createElement("p");
        hint.className = "lpa-prefs-info";
        hint.textContent = t("ws_style_module_hint");
        modulePanel.append(label, hint);
        const note = (key) => {
            const line = document.createElement("p");
            line.className = "lpa-prefs-info";
            line.textContent = t(key);
            modulePanel.append(line);
        };
        if (!state?.installed) {
            note("ws_style_not_installed");
        } else if (state.fixed) {
            note("ws_style_fixed");
        } else {
            const value = state.choice ?? (state.current === "" ? state.userChoice : state.current);
            modulePanel.append(styleSelect(value, (choice, select) => saveStyle("module_style_save", choice, select)));
            if (state.current === "") note("ws_style_own");
        }
        modulePanel.append(button(t("prefs_close"), "btn-link", () => { modulePanel.hidden = true; }));
    }
    renderModuleStyle();
    moduleButton.addEventListener("click", () => { modulePanel.hidden = !modulePanel.hidden; });

    /* ---------- composer ---------- */

    /*
     * What a chat message asks for, found by the AI in any language (chain "chat_intent" of the administration):
     * confirm, solutions_show, solutions_hide, optimize_all, graphic or request. Without an answer it is a request.
     */
    async function chatIntent(text) {
        setBusy(true);
        try {
            const result = await request({ action: "chat_intent", message: text, levelPending: Boolean(pendingLevel) });
            return result.intent ?? "request";
        } catch {
            return "request";
        } finally {
            setBusy(false);
        }
    }

    composer.addEventListener("submit", async event => {
        event.preventDefault();
        const text = input.value.trim();
        if (!text || busy) return;
        input.value = "";
        message("user", text);
        if (config.empty) {
            message("assistant", t("ws_welcome_empty"));
            return;
        }
        // While the graphic dialog runs, every message belongs to it (see startGraphic()).
        if (graphicDialog) {
            graphicTurn(text);
            return;
        }
        const intent = await chatIntent(text);
        if (pendingLevel) {
            // Agreeing accepts the suggested level; any other answer names the level itself.
            const level = intent === "confirm" ? pendingLevel.level : text;
            if (!level) {
                message("assistant", t("ws_level_manual"));
                return;
            }
            log.querySelectorAll(".lpa-message-buttons").forEach(row => row.remove());
            confirmLevel(level);
            return;
        }
        // A wish for a graphic starts the graphic dialog with this message.
        if (intent === "graphic") {
            startGraphic(text);
            return;
        }
        // Showing or hiding all solutions is done by the plugin itself.
        if (intent === "solutions_show" || intent === "solutions_hide") {
            toggleSolutions(intent === "solutions_hide" ? "off" : "on");
            return;
        }
        // "All base prompts" (the automatic mode) is started from the chat; there is no button for it on purpose.
        if (intent === "optimize_all") {
            optimizeAll(false);
            return;
        }
        improve(text, null, storedLevel());
    });
    input.addEventListener("keydown", event => {
        if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            composer.requestSubmit();
        }
    });

    window.addEventListener("beforeunload", event => {
        if (changeCount() > 0 || importState.token) {
            event.preventDefault();
            event.returnValue = "";
        }
    });

    /* ---------- start ---------- */

    restoreHistory();
    if (config.empty) {
        if (!log.children.length) message("assistant", t("ws_welcome_empty") + "\n" + t("ws_ai_notice"));
        showDropZone();
    } else {
        showPageActions();
        run(t("ws_preview_loading"), async () => {
            await loadPage();
            await refreshPreview();
            if (!log.children.length) message("assistant", t("ws_welcome_page") + "\n" + t("ws_ai_notice"));
        });
    }
})();
