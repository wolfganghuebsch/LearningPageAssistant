(() => {
    "use strict";

    function mount() {
        const root = document.querySelector(".xlpa-learner:not([data-ready])");
        if (!root) return;
        root.dataset.ready = "1";
        const config = JSON.parse(root.dataset.config || "{}");
        const t = key => config.labels?.[key] ?? key;
        const history = [];

        const intro = document.createElement("p");
        intro.className = "xlpa-learner-intro";
        intro.textContent = config.pageId ? t("learner_chat_intro") : t("learner_chat_no_page");
        const log = document.createElement("div");
        log.className = "xlpa-learner-log";
        log.setAttribute("role", "log");
        log.setAttribute("aria-live", "polite");
        const form = document.createElement("form");
        form.className = "xlpa-learner-form";
        const input = document.createElement("textarea");
        input.rows = 2;
        input.placeholder = t("learner_chat_placeholder");
        input.setAttribute("aria-label", t("learner_chat_placeholder"));
        const send = document.createElement("button");
        send.type = "submit";
        send.className = "btn btn-primary btn-sm";
        send.textContent = t("ws_send");
        form.append(input, send);
        const notice = document.createElement("p");
        notice.className = "xlpa-learner-notice";
        notice.textContent = t("learner_chat_notice");
        root.append(intro, log, form, notice);
        if (!config.pageId) form.hidden = true;

        function add(role, text) {
            const item = document.createElement("div");
            item.className = "xlpa-learner-message xlpa-learner-" + role;
            item.textContent = text;
            log.append(item);
            log.scrollTop = log.scrollHeight;
            return item;
        }

        form.addEventListener("submit", async event => {
            event.preventDefault();
            const question = input.value.trim();
            if (!question || send.disabled) return;
            input.value = "";
            add("user", question);
            send.disabled = true;
            const waiting = add("assistant", "…");
            try {
                const response = await fetch(config.endpoint, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: { "Content-Type": "application/json", "X-Schulassistenz-CSRF": config.csrf },
                    body: JSON.stringify({ action: "learner_chat", refId: config.refId, pageId: config.pageId,
                        question, conversation: history.slice(-8) })
                });
                const result = await response.json().catch(() => null);
                if (!response.ok || !result?.reply) throw new Error(result?.error || t("assistant_unavailable"));
                waiting.textContent = result.reply;
                history.push({ role: "user", text: question }, { role: "assistant", text: result.reply });
            } catch (error) {
                waiting.textContent = error.message;
            } finally {
                send.disabled = false;
            }
        });
        input.addEventListener("keydown", event => {
            if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                form.requestSubmit();
            }
        });
    }

    // The tool slate is rendered lazily, so the chat mounts when it appears.
    new MutationObserver(mount).observe(document.documentElement, { childList: true, subtree: true });
    document.addEventListener("DOMContentLoaded", mount);
    mount();
})();
