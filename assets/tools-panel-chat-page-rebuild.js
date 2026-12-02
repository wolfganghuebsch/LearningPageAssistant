(() => {
    function mount() {
        const bubble = document.querySelector("[data-schab]");
        if (!bubble || !bubble.hidden) {
            return;
        }

        const panel = bubble.querySelector(".schab-panel");
        const form = bubble.querySelector(".schab-form");
        const input = form.querySelector("textarea");
        const send = form.querySelector("button");
        const status = form.querySelector(".schab-status");
        const requestProgress = form.querySelector(".schab-request-progress");
        let pendingRequests = 0;
        const more = form.querySelector(".schab-more");
        more.addEventListener("click", event => {
            if (event.target.closest("button")) more.open = false;
        });
        const log = panel.querySelector(".schab-messages");
        const stepActions = form.querySelector(".schab-step-actions");
        function scrollToLatest() {
            requestAnimationFrame(() => {
                const latest = [...log.children].findLast(element => element.getClientRects().length > 0);
                if (!latest) return;
                const top = latest.getBoundingClientRect().top - log.getBoundingClientRect().top - log.clientTop;
                const padding = parseFloat(getComputedStyle(log).paddingTop) || 0;
                log.scrollTop += top - padding;
            });
        }
        const resizeObserver = new ResizeObserver(scrollToLatest);
        resizeObserver.observe(log);
        panel.addEventListener("keydown", event => {
            if (event.key !== "Enter" || event.shiftKey || event.isComposing || event.keyCode === 229
                || !event.target.matches(".schab-form textarea")) return;
            event.preventDefault();
            const composer = event.target.form;
            const sendButton = composer.querySelector('button[type="submit"]');
            if (!sendButton.disabled && event.target.value.trim()) composer.requestSubmit(sendButton);
        });
        const chatKey = "schab.chat." + bubble.dataset.chatToken;
        let messages = [];
        try {
            messages = JSON.parse(sessionStorage.getItem(chatKey) || "[]");
            messages.forEach(({ label, content }) => renderMessage(label, content));
        } catch {
            messages = [];
        }
        const suggestion = panel.querySelector(".schab-suggest");
        const locationLabel = panel.querySelector(".schab-location");
        const wordAttach = panel.querySelector(".schab-word-attach");
        const pageAudit = panel.querySelector(".schab-page-audit");
        const savedPageOpen = panel.querySelector(".schab-saved-page-open");
        const wordFile = panel.querySelector(".schab-word-file");
        const rightsStep = log.querySelector(".schab-rights-step");
        const rightsConfirm = rightsStep.querySelector(".schab-rights-confirm");
        const rightsActions = stepActions.querySelector(".schab-rights-actions");
        const rightsChoose = rightsActions.querySelector(".schab-rights-choose");
        const pdfApiNotice = rightsStep.querySelector(".schab-pdf-api-notice");
        const pdfApiConfirm = rightsActions.querySelector(".schab-pdf-api-confirm");
        let pendingPdf;
        const wordTarget = Number(bubble.dataset.wordTarget);
        let wordPreview;
        const main = document.querySelector("#mainscrolldiv");
        const pageHeading = [...(main?.querySelectorAll("h1") ?? [])].find(heading =>
            heading.getClientRects().length > 0 && !heading.closest("[role=dialog], .modal, [aria-hidden=true]")
        );
        const pageTitle = pageHeading?.textContent.trim() || document.title.split(": ILIAS")[0];
        locationLabel.textContent = "Du bist hier: " + pageTitle;
        function replaceHelpEntry() {
            const slate = bubble.closest(".il-maincontrols-slate");
            const helpSlate = document.getElementById("ilHelpPanel")?.closest(".il-maincontrols-slate");
            const opener = slate && document.querySelector(`button[aria-controls="${CSS.escape(slate.id)}"]`);
            if (!opener) return;
            const nativeHelp = helpSlate && document.querySelector(`button[aria-controls="${CSS.escape(helpSlate.id)}"]`);
            if (nativeHelp) nativeHelp.style.display = "none";
            document.querySelectorAll('a.il-link.link-bulky').forEach(link => {
                if (!link.querySelector(".glyphicon-question-sign") || !/^(Hilfe|Help)$/.test(link.textContent.trim())) return;
                link.querySelector(".bulky-label").textContent = bubble.dataset.toolName;
                link.addEventListener("click", event => {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (opener.getAttribute("aria-expanded") !== "true") opener.click();
                    panel.querySelector("form:not([hidden]) textarea")?.focus();
                }, true);
            });
        }
        replaceHelpEntry();
        window.addEventListener("load", replaceHelpEntry, { once: true });
        setTimeout(replaceHelpEntry, 300);
        suggestion.addEventListener("click", async () => {
            suggestion.disabled = true;
            try {
                await askEditorHelp(savedPageLabels.editor_help_overview);
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            } finally {
                suggestion.disabled = false;
            }
        });
        const draftButton = form.querySelector(".schab-draft");
        const preview = panel.querySelector(".schab-preview");
        const create = preview.querySelector(".schab-create");
        const cancel = preview.querySelector(".schab-cancel");
        const target = Number(bubble.dataset.moduleTarget);
        let draftToken = "";
        let busy = false;
        draftButton.hidden = target <= 0;
        function setBusy(value) {
            busy = value;
            send.disabled = value;
            draftButton.disabled = value;
            create.disabled = value;
            cancel.disabled = value;
            input.readOnly = value;
        }

        async function request(payload) {
            pendingRequests++;
            requestProgress.hidden = false;
            try {
                return await sendRequest(payload);
            } finally {
                requestProgress.hidden = --pendingRequests === 0;
            }
        }

        async function sendRequest(payload) {
            const multipart = payload instanceof FormData;
            const response = await fetch(bubble.dataset.chatUrl, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    ...(!multipart && { "Content-Type": "application/json" }),
                    "X-Schulassistenz-CSRF": bubble.dataset.chatToken
                },
                body: multipart ? payload : JSON.stringify({ ...payload, contextRef: wordTarget })
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || result === null) {
                throw new Error(result?.error || bubble.dataset.assistantUnavailable);
            }
            return result;
        }

        let savedPageId = Number(bubble.dataset.savedPageId);
        let savedPageModeUrl = bubble.dataset.savedPageModeUrl;
        if (!savedPageId && wordTarget > 0) {
            for (const link of document.querySelectorAll('a[href*="to_page=1"]')) {
                const url = new URL(link.href, location.href);
                const pageId = Number(url.searchParams.get("obj_id"));
                if (url.origin === location.origin && url.searchParams.get("baseClass")?.toLowerCase() === "illmeditorgui"
                    && Number(url.searchParams.get("ref_id")) === wordTarget && Number.isSafeInteger(pageId) && pageId > 0) {
                    savedPageId = pageId;
                    savedPageModeUrl = url.href;
                    break;
                }
            }
        }
        const savedPageLabels = JSON.parse(bubble.dataset.savedPageMessages || "{}");
        const editingSavedPage = bubble.dataset.savedPageEditing === "1";
        const handoffKeyForPage = (target, page) => chatKey + ".edit." + target + "." + page;
        const editHandoffKey = handoffKeyForPage(wordTarget, savedPageId);
        let savedPagePreview;
        let learnerPreviewTab;
        let savedPageBusy = false;
        let savedPageQuestion;
        let proposedTargetLevel;
        let optimizationRunning = false;
        let awaitingHideTarget = false;
        const savedPageTexts = new WeakMap();
        function hasSavedPageChanges(active) {
            return active.closeAccordions === true || active.accordions.length > 0 || Object.keys(active.headings ?? {}).length > 0
                || Object.keys(active.mediaMoves ?? {}).length > 0
                || (active.inserts ?? []).length > 0
                || active.layoutRepairs === true
                || active.fields.some((field, index) => savedPageTexts.get(field) !== active.blocks[index].text);
        }

        function refreshSavedPageActions(active) {
            if (!active) return;
            const changed = hasSavedPageChanges(active);
            active.actions.hidden = Boolean(active.proposal);
            active.save.hidden = !changed;
            active.presentation.hidden = true;
            savedPageOpen.hidden = Boolean(importActionVisibility) || changed || Boolean(active.proposal);
        }

        function refreshOptimizationButton() {
            savedPageOpen.disabled = optimizationRunning || proposedTargetLevel !== undefined;
        }

        function clearEditorProposal(active) {
            active.proposal?.controls.remove();
            active.proposal = undefined;
            refreshSavedPageActions(active);
        }

        function offerEditorProposal(active, description, label, apply, summary = description) {
            clearEditorProposal(active);
            const controls = document.createElement("div");
            controls.className = "schab-command-actions";
            const proposal = { controls, description, apply, summary };
            for (const [title, decision] of [[label, "accept"], [savedPageLabels.import_chat_dismiss, "reject"]]) {
                const button = document.createElement("button");
                button.type = "button";
                button.className = decision === "accept" ? "btn btn-primary" : "btn btn-link";
                button.textContent = title;
                button.addEventListener("click", () => resolveEditorProposal(active, proposal, decision));
                controls.append(button);
            }
            active.proposal = proposal;
            active.actions.before(controls);
            refreshSavedPageActions(active);
        }

        async function resolveEditorProposal(active, proposal, decision) {
            if (savedPageBusy || active !== savedPagePreview || active.proposal !== proposal) return;
            clearEditorProposal(active);
            if (decision === "accept") await proposal.apply();
            else appendMessage("Lernseiten-Import", savedPageLabels.editor_proposal_cancelled);
            if (active === savedPagePreview && proposal.next) await proposal.next();
        }

        async function handleEditorProposalReply(revision) {
            const active = savedPagePreview;
            const proposal = active?.proposal;
            if (isChangeQuestion(revision) && (proposal || active?.lastChangeSummary)) {
                const heading = proposal ? savedPageLabels.editor_changes_proposed : savedPageLabels.editor_changes_applied;
                appendMessage("Lernseiten-Import", heading + "\n\n" + (proposal?.summary ?? active.lastChangeSummary));
                return true;
            }
            if (!proposal) return false;
            let decision = editorProposalDecision(revision);
            if (!decision) {
                savedPageBusy = true;
                try {
                    const result = await request({ action: "interpret_editor_proposal", proposal: proposal.description, answer: revision });
                    decision = result.decision;
                } catch (error) {
                    appendMessage("Lernseiten-Import", error.message);
                    return true;
                } finally {
                    savedPageBusy = false;
                }
            }
            if (active !== savedPagePreview || active.proposal !== proposal) return true;
            if (decision === "new_request") {
                clearEditorProposal(active);
                return false;
            }
            if (decision === "accept" || decision === "reject") {
                await resolveEditorProposal(active, proposal, decision);
            } else {
                appendMessage("Lernseiten-Import", savedPageLabels.editor_proposal_unclear);
            }
            return true;
        }

        function isChangeQuestion(revision) {
            return /^(?:was\s+(?:hast\s+du\s+(?:denn\s+)?(?:geändert|verbessert|vorgeschlagen)|(?:wird|wurde|genau)\s+geändert|änderst\s+du)|welche\s+änderungen|what\s+(?:did\s+you\s+change|changed|are\s+you\s+changing)|show\s+(?:me\s+)?the\s+changes)\b/iu.test(revision.trim());
        }
        panel.querySelector(".schab-editor-catalog").addEventListener("click", async () => {
            try {
                const { elements } = await request({ action: "editor_catalog", pageId: savedPageId });
                appendMessage("Lernseiten-Import", savedPageLabels.editor_catalog_title + "\n"
                    + Object.values(elements).join("\n"));
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            }
        });

        function offerNativeEditor(element) {
            const active = savedPagePreview;
            if (!active) return;
            if (element) appendMessage("Lernseiten-Import", savedPageLabels.editor_native_insert.replace("%s", element));
            offerEditorProposal(active, element ? savedPageLabels.editor_native_insert.replace("%s", element)
                : savedPageLabels.editor_native_open, savedPageLabels.editor_native_open, () => {
                if (savedPageBusy || active !== savedPagePreview) return;
                if (hasSavedPageChanges(active)) {
                    appendMessage("Lernseiten-Import", savedPageLabels.editor_native_pending);
                    return;
                }
                closeSavedPage();
                const area = element
                    ? main?.querySelector('[data-copg-ed-type="add-area"]')
                    : main?.querySelector('[id^="CONTENT"]');
                const nativeControl = area?.querySelector("button, [tabindex]") || area;
                nativeControl?.scrollIntoView({ block: "center" });
                nativeControl?.focus({ preventScroll: true });
                if (element && nativeControl?.matches("button")) nativeControl.click();
            });
        }
        async function askEditorHelp(question) {
            try {
                const result = await request({ action: "editor_help", question, pageId: savedPageId,
                    view: pageTitle, conversation: recentConversation() });
                appendMessage("Lernseiten-Import", result.reply);
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            }
        }
        function isEditorHelpQuestion(value) {
            return /^(?:wie\s+(?:kann|füge|erstelle|bearbeite|lösche|verschiebe|formatiere|speichere)|how\s+(?:do|can|to)|wo\s+finde|where\s+(?:is|do|can)|was\s+ist\s+ein|what\s+is\s+an?)\b/iu.test(value)
                && /\b(?:ilias|seiteneditor|lernmodul\w*|akkordeon\w*|accordion\w*|seitenelement\w*|page editor|learning module|präsentationsmodus)\b/iu.test(value);
        }
        function handleHideQuestion(value) {
            if (/^(?:(?:wo|wie)\s+)?(?:ausblenden|verbergen|hide|einklappen)\s*[?.!]?$/iu.test(value)) {
                awaitingHideTarget = true;
                appendMessage("Lernseiten-Import", savedPageLabels.editor_help_hide_target);
                return "clarify";
            }
            if (awaitingHideTarget && /^(?:die\s+|the\s+)?(?:lösungen?|antworten?|solutions?|answers?)\s*[?.!]?$/iu.test(value)) {
                awaitingHideTarget = false;
                return "solutions";
            }
            awaitingHideTarget = false;
            return "";
        }
        // Two clear steps for teachers: import a file, then revise the page from teacher and learner perspective.
        const steps = document.createElement("nav");
        steps.className = "schab-steps";
        steps.setAttribute("aria-label", savedPageLabels.steps_label);
        const learnerView = document.createElement("button");
        learnerView.type = "button";
        learnerView.className = "btn btn-default schab-learner-view";
        learnerView.textContent = savedPageLabels.saved_page_presentation_preview;
        // One compact toolbar keeps the chat readable in the narrow ILIAS tool panel.
        function addStep(number, title, ...controls) {
            for (const control of controls) {
                if (control.matches("button")) control.title = number + ". " + title + ": " + control.textContent.trim();
            }
            steps.append(...controls);
        }
        if (wordTarget > 0) {
            wordAttach.classList.replace("btn-default", "btn-primary");
            for (const button of [wordAttach, savedPageOpen, pageAudit, learnerView]) button.classList.add("btn-sm");
            wordAttach.textContent = "1 · " + savedPageLabels.step_short_import;
            savedPageOpen.textContent = "2 · " + savedPageLabels.step_short_teacher;
            pageAudit.textContent = "2 · " + savedPageLabels.step_short_learner;
            learnerView.textContent = "3 · " + savedPageLabels.step_short_preview;
            form.querySelector('label[for="schab-message"]')?.classList.add("schab-visually-hidden");
            input.placeholder ||= savedPageLabels.step_chat_placeholder;
            addStep(1, savedPageLabels.step_import, wordAttach);
            if (savedPageId > 0) {
                addStep(2, savedPageLabels.step_edit, savedPageOpen, pageAudit);
            } else {
                const hint = document.createElement("p");
                hint.className = "schab-step-hint";
                hint.textContent = savedPageLabels.step_open_page_hint;
                addStep(2, savedPageLabels.step_edit, hint);
                pageAudit.remove();
            }
            if (savedPageId > 0 && editingSavedPage) {
                addStep(3, savedPageLabels.step_view, learnerView);
            }
            form.prepend(steps);
        }
        learnerView.addEventListener("click", async () => {
            if (savedPageBusy || wordPreview || pendingRequests) return;
            const openedForPreview = !savedPagePreview;
            if (!savedPagePreview) {
                // Open the tab during the click, so that the browser does not block it while the page loads.
                if (!learnerPreviewTab || learnerPreviewTab.closed) learnerPreviewTab = window.open("about:blank", "_blank");
                await openSavedPage(undefined, false);
                if (!savedPagePreview) {
                    learnerPreviewTab?.close();
                    return;
                }
            }
            await openDraftPresentation();
            // A preview of the unchanged page leaves no draft behind in the editor.
            if (openedForPreview && savedPagePreview && !hasSavedPageChanges(savedPagePreview)) closeSavedPage();
        });

        if (wordTarget > 0 && savedPageId > 0) {
            savedPageOpen.hidden = false;
            savedPageOpen.addEventListener("click", async () => {
                if (savedPageBusy || wordPreview || pendingRequests || savedPageOpen.disabled) return;
                const revision = savedPageLabels.saved_page_improve_request;
                appendMessage("Du", savedPageLabels.saved_page_open);
                if (!editingSavedPage) {
                    switchToPageEditor(revision);
                    return;
                }
                if (savedPagePreview) clearEditorProposal(savedPagePreview);
                savedPageQuestion = undefined;
                optimizationRunning = true;
                refreshOptimizationButton();
                try {
                    await openSavedPage(revision);
                } finally {
                    optimizationRunning = false;
                    refreshOptimizationButton();
                }
            });
            const modeButton = document.createElement("button");
            modeButton.type = "button";
            modeButton.className = editingSavedPage ? "btn btn-link" : "btn btn-default";
            modeButton.textContent = editingSavedPage ? savedPageLabels.saved_page_edit_off : savedPageLabels.saved_page_edit_on;
            modeButton.addEventListener("click", () => {
                if (savedPagePreview || savedPageBusy || wordPreview || pendingRequests) {
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_edit_pending);
                    return;
                }
                window.location.assign(savedPageModeUrl);
            });
            more.querySelector(".schab-more-content").prepend(modeButton);
            function switchToPageEditor(value, field) {
                try {
                    sessionStorage.setItem(editHandoffKey, JSON.stringify({ value, expires: Date.now() + 120000 }));
                } catch {
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_edit_required);
                    if (field) field.value = value;
                    more.hidden = false;
                    more.open = true;
                    modeButton.focus();
                    return;
                }
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_edit_switching);
                window.location.assign(savedPageModeUrl);
            }
            panel.addEventListener("submit", async event => {
                if (wordPreview || event.submitter?.matches(".schab-draft")) return;
                const field = event.target.querySelector("textarea");
                let value = field?.value.trim();
                if (!value) return;
                event.preventDefault();
                event.stopImmediatePropagation();
                if (savedPageBusy) return;
                appendMessage("Du", value);
                field.value = "";
                const hideTarget = handleHideQuestion(value);
                if (hideTarget === "clarify") return;
                if (hideTarget === "solutions") value = "Lösungen in ein Akkordeon";
                if (isEditorHelpQuestion(value)) {
                    askEditorHelp(value);
                    return;
                }
                if (proposedTargetLevel !== undefined) {
                    const answer = value.replace(/[.!?]+$/u, "").trim();
                    if (/^(?:abbrechen|cancel)$/iu.test(answer)) {
                        proposedTargetLevel = undefined;
                        refreshOptimizationButton();
                        appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_cancelled);
                    } else if (/^(?:nein(?:[,.!]?\s+danke)?|no(?:[,.!]?\s+thanks)?)$/iu.test(answer)) {
                        appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_alternative);
                    } else if (!answer || answer.length > 200) {
                        appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_invalid);
                    } else {
                        const targetLevel = /^(?:ja(?:[, ]+bitte)?|passt(?:\s+so)?|genau|stimmt|ok(?:ay)?|yes(?:[, ]+please)?|correct)$/iu.test(answer)
                            ? proposedTargetLevel : answer;
                        if (!targetLevel) {
                            appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_alternative);
                            return;
                        }
                        proposedTargetLevel = undefined;
                        optimizationRunning = true;
                        refreshOptimizationButton();
                        try {
                            await reviseSavedPage(savedPageLabels.saved_page_improve_request, false, targetLevel);
                        } finally {
                            optimizationRunning = false;
                            refreshOptimizationButton();
                        }
                    }
                    return;
                }
                if (!editingSavedPage) {
                    switchToPageEditor(value, field);
                    return;
                }
                if (savedPagePreview && /^(?:änderungen\s+speichern|speichern|save(?:\s+changes)?)[.!]?$/iu.test(value)) {
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_ready);
                    return;
                }
                if (savedPagePreview && /^(?:abbrechen|änderungen\s+verwerfen|cancel|discard(?:\s+changes)?)[.!]?$/iu.test(value)) {
                    savedPagePreview.close.focus();
                    return;
                }
                if (!savedPagePreview) {
                    openSavedPage(value);
                } else {
                    reviseSavedPage(value);
                }
            }, true);
        }

        async function openSavedPage(revision, promptForRevision = true) {
            if (!editingSavedPage || savedPageBusy || wordPreview) return;
            if (!savedPagePreview) {
                const host = main || document.querySelector("main");
                if (!host || host.contains(panel)) return;
                savedPageBusy = true;
                try {
                    const { draft, version, solutionGroups, accordionsToClose, layoutRepairsAvailable } = await request({ action: "open_saved_page", target: wordTarget, pageId: savedPageId });
                    const originals = [];
                    const nodes = new Map([...host.querySelectorAll('[id^="CONTENT"]')].map(node =>
                        [node.id.split(":").at(-1), node]));
                    const wrappers = draft.blocks.map(block => block.pcid && nodes.get(block.pcid));
                    if (!wrappers.some(Boolean) && !isMathRepair(revision) && !isSolutionAccordion(revision) && !isCloseAccordions(revision)) {
                        throw new Error(savedPageLabels.saved_page_unavailable);
                    }
                    const fields = draft.blocks.map((block, index) => {
                        const field = document.createElement(block.heading ? "h" + (block.heading + 1) : "p");
                        field.textContent = block.text;
                        field.contentEditable = "plaintext-only";
                        savedPageTexts.set(field, block.text);
                        field.addEventListener("input", () => {
                            savedPageTexts.set(field, field.innerText.trim());
                            refreshSavedPageActions(savedPagePreview);
                        });
                        const wrapper = wrappers[index];
                        if (!wrapper || originals.some(([original]) => original === wrapper)) return field;
                        const fieldContainer = document.createElement("div");
                        fieldContainer.className = "schab-page-preview schab-inline-preview";
                        fieldContainer.append(field);
                        wrapper.after(fieldContainer);
                        originals[index] = [wrapper, fieldContainer];
                        wrapper.classList.add("schab-inline-original");
                        return field;
                    });
                    const actions = document.createElement("div");
                    actions.className = "schab-command-actions schab-saved-page-actions";
                    const save = document.createElement("button");
                    save.type = "button";
                    save.className = "btn btn-primary";
                    save.textContent = savedPageLabels.saved_page_save;
                    save.addEventListener("click", () => saveSavedPage());
                    const close = document.createElement("button");
                    close.type = "button";
                    close.className = "btn btn-link";
                    close.textContent = savedPageLabels.saved_page_cancel;
                    close.addEventListener("click", closeSavedPage);
                    const presentation = document.createElement("button");
                    presentation.type = "button";
                    presentation.className = "btn btn-link";
                    presentation.textContent = savedPageLabels.saved_page_presentation_preview;
                    presentation.addEventListener("click", openDraftPresentation);
                    actions.append(save, presentation, close);
                    stepActions.append(actions);
                    savedPagePreview = { originals, fields, blocks: draft.blocks, headings: {}, mediaMoves: {}, inserts: [], insertNodes: [], version, save, close, actions, presentation, host,
                        layoutRepairsAvailable,
                        solutionGroups: solutionGroups ?? [],
                        accordionsToClose,
                        nodes,
                        solutionTables: [],
                        accordions: [] };
                    refreshSavedPageActions(savedPagePreview);
                    originals.find(Boolean)?.[1].scrollIntoView({ block: "start" });
                } catch (error) {
                    if (isSolutionAccordion(revision)) {
                        await findModuleSolutions();
                    } else if (revision?.endsWith("?") && error.message === savedPageLabels.saved_page_unavailable) {
                        try {
                            const result = await request({ action: "explain", question: revision, pageId: savedPageId,
                                view: pageTitle, conversation: recentConversation() });
                            appendMessage("Lernseiten-Import", result.reply);
                        } catch (explainError) {
                            appendMessage("Lernseiten-Import", explainError.message);
                        }
                    } else {
                        appendMessage("Lernseiten-Import", error.message);
                    }
                } finally {
                    savedPageBusy = false;
                }
            }
            if (revision && savedPagePreview) {
                await reviseSavedPage(revision);
            } else if (savedPagePreview && promptForRevision) {
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_prompt);
                panel.querySelector("form:not([hidden]) textarea")?.focus();
            }
        }

        function closeSavedPage() {
            if (!savedPagePreview || savedPageBusy) return;
            proposedTargetLevel = undefined;
            refreshOptimizationButton();
            for (const [original, replacement] of savedPagePreview.originals.filter(Boolean)) {
                original.classList.remove("schab-inline-original");
                replacement.remove();
            }
            for (const accordion of savedPagePreview.accordions) accordion.remove();
            for (const node of savedPagePreview.insertNodes ?? []) node.remove();
            for (const table of savedPagePreview.solutionTables) table.classList.remove("schab-inline-original");
            clearEditorProposal(savedPagePreview);
            savedPagePreview.actions.remove();
            savedPagePreview = undefined;
            savedPageQuestion = undefined;
            savedPageOpen.hidden = false;
        }

        async function openDraftPresentation() {
            const active = savedPagePreview;
            if (!active || savedPageBusy) return;
            const tab = learnerPreviewTab && !learnerPreviewTab.closed
                ? learnerPreviewTab : window.open("about:blank", "_blank");
            if (!tab) {
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_preview_popup_blocked);
                return;
            }
            learnerPreviewTab = tab;
            tab.opener = null;
            tab.focus();
            const tabDocument = tab.document;
            tabDocument.title = savedPageLabels.saved_page_presentation_preview + " · " + pageTitle;
            tabDocument.body.textContent = savedPageLabels.saved_page_preview_loading;
            try {
                const result = await updateSavedPage("preview_saved_page");
                if (!result || tab.closed) return;
                const preview = new DOMParser().parseFromString(result.html, "text/html");
                renderPreviewPowers(preview);
                for (const toggler of preview.querySelectorAll(".il_VAccordionToggleDef")) {
                    const content = toggler.nextElementSibling;
                    if (!content?.classList.contains("il_VAccordionContentDef")) continue;
                    const details = preview.createElement("details");
                    const summary = preview.createElement("summary");
                    summary.className = toggler.firstElementChild?.className || "";
                    summary.textContent = toggler.textContent.trim();
                    details.open = !content.classList.contains("ilAccHideContent");
                    content.classList.remove("ilAccHideContent");
                    toggler.replaceWith(details);
                    details.append(summary, content);
                }
                for (const link of preview.querySelectorAll("a[href]")) link.removeAttribute("href");
                const policy = preview.createElement("meta");
                policy.httpEquiv = "Content-Security-Policy";
                policy.content = `default-src 'none'; style-src ${location.origin} 'unsafe-inline'; img-src ${location.origin} data:; font-src ${location.origin}; form-action 'none'`;
                preview.head.prepend(policy);
                const base = preview.createElement("base");
                base.href = location.href;
                policy.after(base);
                for (const stylesheet of document.querySelectorAll('link[rel="stylesheet"]')) {
                    if (new URL(stylesheet.href, location.href).origin === location.origin) preview.head.append(stylesheet.cloneNode());
                }
                const viewport = preview.createElement("meta");
                viewport.name = "viewport";
                viewport.content = "width=device-width, initial-scale=1";
                preview.head.append(viewport);
                const layout = preview.createElement("style");
                layout.textContent = `
                    body.schab-learner-preview { margin: 0; background: #f4f6f8; }
                    .schab-learner-content {
                        box-sizing: border-box;
                        max-width: 74rem;
                        height: 100vh;
                        height: 100dvh;
                        margin-inline: auto;
                        padding: clamp(1rem, 4vw, 3rem);
                        background: #fff;
                        overflow-wrap: anywhere;
                        overflow: auto;
                    }
                    .schab-learner-content > :first-child { margin-block-start: 0; }
                    .schab-learner-content img { max-width: 100%; height: auto; }
                `;
                preview.head.append(layout);
                preview.body.classList.add("schab-learner-preview");
                const content = preview.createElement("main");
                content.className = "schab-learner-content";
                content.tabIndex = 0;
                content.setAttribute("aria-label", savedPageLabels.saved_page_presentation_preview);
                content.append(...preview.body.childNodes);
                preview.body.append(content);
                const frame = tabDocument.createElement("iframe");
                frame.title = savedPageLabels.saved_page_presentation_preview;
                frame.setAttribute("sandbox", "");
                frame.style.cssText = "display:block;width:100%;height:100vh;border:0";
                frame.srcdoc = "<!doctype html>" + preview.documentElement.outerHTML;
                tabDocument.body.style.margin = "0";
                tabDocument.body.replaceChildren(frame);
            } catch (error) {
                if (!tab.closed) tabDocument.body.textContent = error.message;
                appendMessage("Lernseiten-Import", error.message);
            }
        }

        function renderPreviewPowers(preview) {
            const walker = preview.createTreeWalker(preview.body, NodeFilter.SHOW_TEXT);
            const texts = [];
            while (walker.nextNode()) texts.push(walker.currentNode);
            for (const node of texts) {
                if (node.parentElement?.closest("pre, code, script, style, textarea, math, mjx-container")) continue;
                const source = node.data;
                const powers = source.matchAll(/\[tex\]\s*(\d+\^(?:\{[+-]?\d+\}|[+-]?\d+))\s*\[\/tex\]|\\\(\s*(\d+\^(?:\{[+-]?\d+\}|[+-]?\d+))\s*\\\)/giu);
                const fragment = preview.createDocumentFragment();
                let end = 0;
                for (const match of powers) {
                    const [formula, tagged, inline] = match;
                    const tex = tagged ?? inline;
                    const [base, exponent] = tex.replace(/[{}]/gu, "").split("^");
                    const mathElement = name => preview.createElementNS("http://www.w3.org/1998/Math/MathML", name);
                    const math = mathElement("math");
                    const semantics = math.appendChild(mathElement("semantics"));
                    const power = semantics.appendChild(mathElement("msup"));
                    power.appendChild(mathElement("mn")).textContent = base;
                    power.appendChild(mathElement("mn")).textContent = exponent;
                    const annotation = semantics.appendChild(mathElement("annotation"));
                    annotation.setAttribute("encoding", "application/x-tex");
                    annotation.textContent = tex;
                    fragment.append(source.slice(end, match.index), math);
                    end = match.index + formula.length;
                }
                if (end) {
                    fragment.append(source.slice(end));
                    node.replaceWith(fragment);
                }
            }
        }

        async function updateSavedPage(action, revision, levelOptions = {}) {
            const active = savedPagePreview;
            if (!active || savedPageBusy) return null;
            const edits = {};
            active.fields.forEach((field, index) => {
                const text = savedPageTexts.get(field);
                if (text !== active.blocks[index].text) edits["0:" + index] = text;
                field.contentEditable = "false";
            });
            active.save.disabled = active.close.disabled = savedPageBusy = true;
            if (!active.aiNoticeShown && ["revise_saved_page", "audit_saved_page", "identify_page_answers"].includes(action)) {
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_ai_notice);
                active.aiNoticeShown = true;
            }
            try {
                return await request({ action, target: wordTarget, pageId: savedPageId, version: active.version, edits, revision, ...levelOptions,
                    headings: active.headings,
                    mediaMoves: active.mediaMoves,
                    inserts: active.inserts,
                    solutionAccordion: active.accordions.length > 0, semanticAccordion: active.semanticAccordion === true,
                    nativeSuperscripts: active.nativeSuperscripts === true, closeAccordions: active.closeAccordions === true });
            } finally {
                savedPageBusy = active.save.disabled = active.close.disabled = false;
                for (const field of active.fields) field.contentEditable = "plaintext-only";
            }
        }

        function isMathRepair(revision) {
            return /\b(?:mathjax|tex|latex)\b/iu.test(revision ?? "");
        }

        function isSolutionAccordion(revision) {
            const text = revision ?? "";
            if (/\b(?:(?:muster)?lösungs[-\s]*)akkordeons?\b/iu.test(text)) return true;
            return /\b(?:(?:muster)?lösung(?:en)?|antwort(?:en)?|solutions?|answers?)\b/iu.test(text)
                && (/\b(?:akkordeons?|accordions?|(?:ein|aus|auf|zu)klapp(?:en|bar\w*)|auf[-\s]?(?:und|oder)\s+zuklappen|collapsible|expandable|collapse|expand|foldable)\b/iu.test(text)
                    || /\b(?:per|auf|mit(?:\s+einem)?)\s+klick\b[\s\S]*\b(?:öffnen|geöffnet|anzeigen|angezeigt|sichtbar)\b/iu.test(text));
        }

        function isCloseAccordions(revision) {
            const text = revision ?? "";
            return /akkordeon|accordion/iu.test(text)
                && (/\b(?:klapp(?:e|en)?|klappt)\b[^.!?]*\b(?:ein|zu)\b/iu.test(text)
                    || /\bklappe?\s+(?:die\s+)?akkordeons?\s+ei[.!?]?$/iu.test(text)
                    || (/\b(?:standard\s*mäßig|beim öffnen|beim laden|anfangs|initially|by default|on load)\b/iu.test(text)
                        && /\b(?:schließen|geschlossen|zugeklappt|einklappen|eingeklappt|closed|collapsed)\b/iu.test(text)));
        }

        function splitAccordionRequest(revision) {
            const separator = /(?:[,;]\s*|\s+\b(?:und|and|danach|then)\b\s+)/giu;
            for (const match of revision.matchAll(separator)) {
                const first = revision.slice(0, match.index).trim();
                const second = revision.slice(match.index + match[0].length).trim();
                if (first && !hasFollowingEditorAction(first) && !hasFollowingEditorAction(second)
                    && !isCloseAccordions(first) && !isSolutionAccordion(first) && isCloseAccordions(second)) {
                    return [first, second];
                }
            }
            return null;
        }

        function hasFollowingEditorAction(text) {
            return /(?:[,;]\s*|\b(?:und|and|danach|then)\s+)(?:bitte\s+)?(?:verbesser\w*|überarbeit\w*|kürz\w*|änder\w*|klapp\w*|schließ\w*|korrigier\w*|formatier\w*|füg\w*|lösche?\b|entfern\w*|improve|rewrite|change|close|insert|remove|format)\b/iu.test(text);
        }

        function showSavedTextProposal(active, revision, rawEdits, headings = {}) {
            const optimizing = revision === savedPageLabels.saved_page_improve_request;
            const ids = new Set([...Object.keys(rawEdits), ...Object.keys(headings)]);
            const edits = [...ids].map(id => {
                const index = Number(id.split(":")[1]);
                const field = active.fields[index];
                const before = savedPageTexts.get(field);
                return { id, index, field, text: rawEdits[id] ?? before, before, level: headings[id] };
            }).filter(edit => edit.field?.isConnected && (edit.before !== edit.text || edit.level !== undefined));
            if (optimizing) {
                const normalize = value => value.trim().replace(/\s+/gu, " ");
                const introIndex = active.blocks.findIndex((block, index) =>
                    !block.heading && !block.callout && active.fields[index]?.isConnected && !active.fields[index].hidden);
                const intro = savedPageTexts.get(active.fields[introIndex]) ?? "";
                const acceptable = edits.filter(({ index, before, text }) => {
                    const original = normalize(before);
                    const replacement = normalize(text);
                    const accordionClaim = /(?:akkordeon|accordion|eingeklappt|collapsed|zusammenklappbar|collapsible)/iu;
                    if (accordionClaim.test(replacement) && !accordionClaim.test(original)) return false;
                    if (active.blocks[index].heading) return true;
                    if (replacement.length > original.length && replacement.startsWith(original)) return false;
                    return original.length < 300 || replacement.length <= original.length;
                });
                if (!acceptable.some(edit => edit.level) && normalize(intro).length >= 300 && !intro.includes("\n")
                    && !acceptable.some(edit => edit.index === introIndex && edit.text.trim() !== ""
                        && (edit.text.includes("\n") || normalize(edit.text).length < normalize(intro).length))) return false;
                edits.splice(0, edits.length, ...acceptable);
            }
            if (!edits.length) return false;
            const snippet = (value, limit) => {
                const text = value.trim().replace(/\s+/gu, " ");
                return text.length > limit ? text.slice(0, limit).trimEnd() + "…" : text;
            };
            const shown = edits.slice(0, 8);
            const summary = shown.map(({ index, before, text }) => {
                const heading = active.blocks.slice(0, index + 1).findLast(block => block.heading)?.text;
                const { original, replacement } = textChangeExcerpts(before, text);
                return (heading ? snippet(heading, 70) + "\n" : "")
                    + savedPageLabels.editor_change_before + " „" + original + "“\n"
                    + savedPageLabels.editor_change_after + " " + (text ? "„" + replacement + "“" : savedPageLabels.editor_change_delete);
            }).join("\n\n") + (edits.length > shown.length
                ? "\n\n" + savedPageLabels.editor_changes_more.replace("%d", edits.length - shown.length) : "");
            const stageEdits = () => {
                if (edits.some(({ field, before }) => savedPageTexts.get(field) !== before)) {
                    appendMessage("Lernseiten-Import", savedPageLabels.editor_proposal_changed);
                    return;
                }
                for (const { id, field, text, level } of edits) {
                    savedPageTexts.set(field, text);
                    field.textContent = text;
                    field.hidden = text === "";
                    if (level) {
                        active.headings[id] = level;
                        if (typeof level === "number") {
                            field.setAttribute("role", "heading");
                            field.setAttribute("aria-level", String(level + 1));
                            field.classList.add("ilc_Paragraph_Headline" + level);
                        } else {
                            field.classList.add("ilc_section_" + level);
                        }
                    }
                    field.classList.add("schab-saved-page-changed");
                }
                edits.find(({ field }) => !field.hidden)?.field.scrollIntoView({ block: "center" });
                active.lastChangeSummary = summary;
                refreshSavedPageActions(active);
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_ready);
            };
            if (optimizing) {
                stageEdits();
            } else {
                appendMessage("Lernseiten-Import", savedPageLabels.editor_changes_proposed + "\n\n" + summary);
                offerEditorProposal(active, revision, savedPageLabels.import_chat_apply, stageEdits, summary);
            }
            return true;
        }

        function showSavedInserts(active, inserts) {
            // New hint, rule, example or warning blocks appear in the draft directly below their anchor paragraph.
            const added = [];
            for (const insert of inserts) {
                const index = Number(insert.after.split(":")[1]);
                const anchor = active.originals[index]?.[1] ?? active.fields[index];
                if (!anchor?.isConnected) continue;
                const block = document.createElement("div");
                block.className = "schab-page-preview schab-inline-preview schab-saved-page-changed schab-inserted-block ilc_section_" + insert.style;
                const label = document.createElement("strong");
                label.textContent = savedPageLabels["saved_page_insert_" + insert.style] ?? insert.style;
                const text = document.createElement("p");
                text.textContent = insert.text;
                block.append(label, text);
                const previous = active.insertNodes.filter(node => node.dataset.after === insert.after).at(-1) ?? anchor;
                block.dataset.after = insert.after;
                previous.after(block);
                active.insertNodes.push(block);
                active.inserts.push(insert);
                added.push(block);
            }
            if (!added.length) return false;
            refreshSavedPageActions(active);
            appendMessage("Lernseiten-Import", savedPageLabels.saved_page_inserts_ready.replace("%d", String(added.length)));
            return true;
        }

        function textChangeExcerpts(before, after) {
            let shared = 0;
            while (shared < before.length && shared < after.length && before[shared] === after[shared]) shared++;
            const start = Math.max(0, shared - 35);
            const end = shared + 115;
            const excerpt = text => (start ? "…" : "") + text.slice(start, end) + (text.length > end ? "…" : "");
            return { original: excerpt(before), replacement: excerpt(after) };
        }

        async function runEditorSteps(active, revision, result, index = 0) {
            if (active !== savedPagePreview || index >= result.steps.length) return;
            const step = result.steps[index];
            if (step.answer) appendMessage("Lernseiten-Import", step.answer);
            if (step.operation === "text" && result.steps.findIndex(item => item.operation === "text") === index) {
                if (!showSavedTextProposal(active, revision, result.edits)) {
                    appendMessage("Lernseiten-Import", savedPageLabels.editor_request_unresolved);
                }
            } else if (step.operation === "native_insert" || step.operation === "native_editor") {
                offerNativeEditor(step.element);
            } else if (step.operation === "accordion" || step.operation === "close_accordions" || step.operation === "math") {
                const commands = {
                    accordion: "Lösungen in ein Akkordeon",
                    close_accordions: "Akkordeons standardmäßig schließen",
                    math: "MathJax korrigieren"
                };
                await reviseSavedPage(commands[step.operation]);
            }
            if (active !== savedPagePreview) return;
            const next = () => runEditorSteps(active, revision, result, index + 1);
            if (active.proposal) active.proposal.next = next;
            else await next();
        }

        async function findModuleSolutions() {
            try {
                const { pages } = await request({ action: "find_module_solutions", pageId: savedPageId });
                const message = appendMessage("Lernseiten-Import", pages.length
                    ? savedPageLabels.saved_page_solutions_elsewhere : savedPageLabels.saved_page_no_solutions);
                for (const page of pages) {
                    const line = document.createElement("div");
                    const link = document.createElement("a");
                    link.href = page.url;
                    link.textContent = page.title;
                    line.append(link);
                    message.append(line);
                }
                scrollToLatest();
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            }
        }

        async function reviseSavedPage(revision, confirmedAccordion = false, targetLevel) {
            if (revision === savedPageLabels.saved_page_improve_request && !targetLevel) {
                if (savedPagePreview.layoutRepairsAvailable) {
                    savedPagePreview.layoutRepairs = true;
                    refreshSavedPageActions(savedPagePreview);
                }
                proposedTargetLevel = undefined;
                optimizationRunning = true;
                refreshOptimizationButton();
                const progress = renderMessage("Lernseiten-Import", savedPageLabels.saved_page_level_working);
                try {
                    const result = await updateSavedPage("revise_saved_page", revision, { assessLevel: true });
                    if (!result) return;
                    if (typeof result.level !== "string" || !result.level.trim()
                        || typeof result.reason !== "string" || !result.reason.trim()) {
                        throw new Error(savedPageLabels.saved_page_level_failed);
                    }
                    proposedTargetLevel = result.level;
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_proposal.replace("%s", () => result.level)
                        + "\n" + result.reason + "\n\n" + savedPageLabels.saved_page_level_confirm);
                    panel.querySelector(".schab-form textarea")?.focus();
                } catch (error) {
                    proposedTargetLevel = null;
                    appendMessage("Lernseiten-Import", error.message);
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_level_alternative);
                    panel.querySelector(".schab-form textarea")?.focus();
                } finally {
                    progress.remove();
                    optimizationRunning = false;
                    refreshOptimizationButton();
                }
                return;
            }
            const combined = !confirmedAccordion && splitAccordionRequest(revision);
            if (combined && savedPagePreview.proposal) clearEditorProposal(savedPagePreview);
            else if (!confirmedAccordion && await handleEditorProposalReply(revision)) return;
            if (combined) {
                const active = savedPagePreview;
                const [textRequest, accordionRequest] = combined;
                await reviseSavedPage(textRequest);
                if (active !== savedPagePreview) return;
                const next = () => reviseSavedPage(accordionRequest);
                if (active.proposal) active.proposal.next = next;
                else await next();
                return;
            }
            const compoundRequest = !confirmedAccordion && hasFollowingEditorAction(revision);
            if (!compoundRequest && isCloseAccordions(revision)) {
                const active = savedPagePreview;
                if (!active.accordionsToClose || active.closeAccordions) {
                    appendMessage("Lernseiten-Import", savedPageLabels.accordion_close_no_changes);
                    return;
                }
                appendMessage("Lernseiten-Import", savedPageLabels.accordion_close_offer.replace("%d", active.accordionsToClose));
                offerEditorProposal(active, savedPageLabels.accordion_close_offer.replace("%d", active.accordionsToClose),
                    savedPageLabels.import_chat_apply, () => {
                        active.closeAccordions = true;
                        refreshSavedPageActions(active);
                        appendMessage("Lernseiten-Import", savedPageLabels.accordion_close_ready);
                    });
                return;
            }
            if (!compoundRequest && isMathRepair(revision)) {
                const active = savedPagePreview;
                let first;
                let count = 0;
                let remaining;
                for (const [index, field] of active.fields.entries()) {
                    if (active.blocks[index].heading) continue;
                    const before = savedPageTexts.get(field);
                    const after = repairMathText(before);
                    if (/\\(?:[()[\]]|[a-z]+\b)|\[tex\]|\$[^$\n]*[=^][^$\n]*\$/iu.test(after)) {
                        remaining ??= field;
                    }
                    if (before === after) continue;
                    savedPageTexts.set(field, after);
                    field.textContent = after;
                    field.classList.add("schab-saved-page-changed");
                    if (field.isConnected) first ??= field;
                    count++;
                }
                if (count) active.nativeSuperscripts = true;
                refreshSavedPageActions(active);
                (remaining?.isConnected ? remaining : first)?.scrollIntoView({ block: "center" });
                if (remaining?.isConnected) remaining.classList.add("schab-audit-target");
                if (count) {
                    appendMessage("Lernseiten-Import", first ? savedPageLabels.saved_page_ready : savedPageLabels.saved_page_math_ready);
                }
                if (remaining || !count) {
                    appendMessage("Lernseiten-Import", remaining
                        ? savedPageLabels.saved_page_math_remaining : savedPageLabels.saved_page_no_changes);
                }
                return;
            }
            if (!compoundRequest && isSolutionAccordion(revision)) {
                const active = savedPagePreview;
                if (!confirmedAccordion && active.accordions.length === 0) {
                    await showAccordionHelp();
                    if (active !== savedPagePreview) return;
                    appendMessage("Lernseiten-Import", savedPageLabels.accordion_confirm);
                    offerEditorProposal(active, savedPageLabels.accordion_confirm, savedPageLabels.import_chat_apply,
                        () => reviseSavedPage(revision, true));
                    return;
                }
                if (!active.solutionGroups?.length) {
                    try {
                        const result = await updateSavedPage("identify_page_answers");
                        if (result?.solutionGroups?.length) {
                            active.solutionGroups = result.solutionGroups;
                            active.semanticAccordion = true;
                        }
                    } catch (error) {
                        appendMessage("Lernseiten-Import", error.message);
                    }
                    if (active !== savedPagePreview) return;
                    if (!active.solutionGroups?.length) {
                        await findModuleSolutions();
                        return;
                    }
                }
                if (!active.accordions.length) {
                    for (const [heading, ...answers] of active.solutionGroups) {
                        const details = document.createElement("details");
                        const summary = details.appendChild(document.createElement("summary"));
                        summary.textContent = heading === null ? savedPageLabels.saved_page_solution_caption
                            : savedPageTexts.get(active.fields[heading]).replace(/:\s*(?:\(\s*(?:Akkordeon|Accordion)\s*\)[\s\S]*)?$/iu, "");
                        const getAnchor = index => typeof index === "string" ? active.nodes.get(index) : active.originals[index]?.[1];
                        if ([heading, ...answers].every(index => index === null || getAnchor(index))) {
                            getAnchor(heading ?? answers[0]).before(details);
                            if (heading !== null) active.originals[heading][1].hidden = true;
                            for (const index of answers) {
                                if (typeof index === "string") {
                                    const wrapper = getAnchor(index);
                                    const table = wrapper.querySelector("table")?.cloneNode(true);
                                    if (table) {
                                        table.removeAttribute("id");
                                        for (const node of table.querySelectorAll("[id]")) node.removeAttribute("id");
                                        details.append(table);
                                        wrapper.classList.add("schab-inline-original");
                                        active.solutionTables.push(wrapper);
                                    }
                                } else {
                                    details.append(getAnchor(index));
                                }
                            }
                        } else {
                            for (const index of answers) {
                                if (typeof index === "string") continue;
                                const paragraph = document.createElement("p");
                                paragraph.textContent = savedPageTexts.get(active.fields[index]);
                                details.append(paragraph);
                            }
                            active.actions.before(details);
                        }
                        active.accordions.push(details);
                    }
                }
                active.accordions[0].scrollIntoView({ block: "center" });
                refreshSavedPageActions(active);
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_ready);
                return;
            }
            const progress = renderMessage("Lernseiten-Import", savedPageLabels.saved_page_working);
            try {
                const requestText = savedPageQuestion
                    ? JSON.stringify({ ...savedPageQuestion, answer: revision })
                    : revision;
                const firstParagraph = savedPagePreview.blocks.findIndex((block, index) =>
                    !block.heading && !savedPagePreview.fields[index].hidden);
                const removeFirst = /^(?:bitte\s+)?(?:entferne|lösche)\s+den\s+ersten\s+absatz[.!]?$/iu.test(revision)
                    || /^(?:please\s+)?(?:remove|delete)\s+the\s+first\s+paragraph[.!]?$/iu.test(revision);
                const result = removeFirst && savedPagePreview.blocks[firstParagraph]?.removable
                    && savedPagePreview.fields.filter(field => !field.hidden).length > 1
                    ? { edits: { ["0:" + firstParagraph]: "" } }
                    : await updateSavedPage("revise_saved_page", requestText, { targetLevel });
                if (!result) return;
                if (result.steps?.length) {
                    savedPageQuestion = undefined;
                    await runEditorSteps(savedPagePreview, revision, result);
                    return;
                }
                if (["accordion", "close_accordions", "math"].includes(result.operation)) {
                    savedPageQuestion = undefined;
                    await runEditorSteps(savedPagePreview, revision, { ...result, steps: [result] });
                    return;
                }
                if (result.operation === "native_insert" || result.operation === "native_editor") {
                    savedPageQuestion = undefined;
                    if (result.reply) appendMessage("Lernseiten-Import", result.reply);
                    offerNativeEditor(result.element);
                    return;
                }
                const active = savedPagePreview;
                const hasMediaMoves = Object.keys(result.mediaMoves ?? {}).length > 0;
                if (hasMediaMoves) {
                    Object.assign(active.mediaMoves, result.mediaMoves);
                    refreshSavedPageActions(active);
                    appendMessage("Lernseiten-Import", savedPageLabels.saved_page_media_moved);
                }
                const hasInserts = showSavedInserts(active, result.inserts ?? []);
                const hasEdits = showSavedTextProposal(active, revision, result.edits, result.headings) || hasMediaMoves || hasInserts;
                savedPageQuestion = hasEdits || !result.needsClarification ? undefined : {
                    request: savedPageQuestion?.request ?? revision.slice(0, 2500),
                    question: result.reply
                };
                if (!hasEdits) {
                    const rejectedOptimization = revision === savedPageLabels.saved_page_improve_request
                        && Object.keys(result.edits).length > 0;
                    appendMessage("Lernseiten-Import", rejectedOptimization
                        ? savedPageLabels.saved_page_optimization_rejected
                        : result.reply || savedPageLabels.editor_request_unresolved);
                }
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            } finally {
                progress.remove();
            }
        }

        function editorProposalDecision(revision) {
            const answer = revision.trim().replace(/[.!?]+$/, "");
            if (/^(?:nein(?:\s+danke)?|no(?:\s+thanks)?|abbrechen|cancel)$/iu.test(answer)) return "reject";
            if (/^(?:ja|yes|ok(?:ay)?|gerne|mach(?:e)?\s+es|go ahead)(?:[\s,]+(?:bitte|genau|mach(?:e)?\s+(?:das|es)|(?:das\s+)?hab(?:e)?\s+ich\s+(?:doch\s+)?(?:schon\s+)?gesagt|please))*$/iu.test(answer)) {
                return "accept";
            }
            return "";
        }

        async function showAccordionHelp() {
            try {
                const { titles } = await request({ action: "accordion_help" });
                if (titles.length) appendMessage("Lernseiten-Import", savedPageLabels.accordion_help_found + "\n" + titles.join("\n"));
            } catch {
                // The native editor command remains available without an installed help package.
            }
        }

        function repairMathText(text) {
            const operators = { cdot: "·", times: "×", dots: "…", ldots: "…", cdots: "…" };
            return text
                .replace(/\\\(\s*(\d+\^\{?[+-]?\d+\}?)\s*\\\)|\$\s*(\d+\^\{?[+-]?\d+\}?)\s*\$|\[tex\]\s*(\d+\^\{?[+-]?\d+\}?)\s*\[\/tex\]/giu,
                    (_, inline, dollar, tex) => inline ?? dollar ?? tex)
                .replace(/\\sum_\{([a-z]=[+-]?\d+)\}\^\{([+-]?\d+)\}/gi, "Σ_{$1}^{$2} ")
                .replace(/\\(cdot|times|dots|ldots|cdots)(?![a-z])/g, (_, operator) => operators[operator])
                .replace(/\$([\d\s+−*×·…=^{}().,\-]+)\$/g, "$1");
        }

        async function saveSavedPage() {
            const active = savedPagePreview;
            if (!active || savedPageBusy) return;
            if (!hasSavedPageChanges(active)) {
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_no_changes);
                return;
            }
            try {
                if (!await updateSavedPage("save_saved_page")) return;
                appendMessage("Lernseiten-Import", savedPageLabels.saved_page_saved);
                try {
                    sessionStorage.setItem(editHandoffKey, JSON.stringify({ reopen: true, expires: Date.now() + 120000 }));
                } catch {
                    // The saved content still needs to be refreshed if tab storage is unavailable.
                }
                window.location.reload();
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            }
        }

        async function auditSavedPage() {
            if (savedPageBusy || wordPreview) return;
            await openSavedPage(undefined, false);
            if (!savedPagePreview) return;
            const active = savedPagePreview;
            const progress = renderMessage("Lernseiten-Import", savedPageLabels.saved_page_auditing);
            try {
                const result = await updateSavedPage("audit_saved_page");
                if (!result || active !== savedPagePreview) return;
                appendMessage("Lernseiten-Import", result.summary);
                active.auditNext?.remove();
                if (!result.findings.length) return;

                const next = document.createElement("button");
                next.type = "button";
                next.className = "btn btn-default";
                next.textContent = savedPageLabels.saved_page_next_finding;
                active.auditNext = next;
                let index = 0;
                function showFinding() {
                    const finding = result.findings[index++];
                    appendMessage("Lernseiten-Import", [finding.location, finding.issue, finding.suggestion].join("\n"));
                    active.fields.forEach(field => field.classList.remove("schab-audit-target"));
                    const id = finding.blockId || finding.edit?.id;
                    const field = typeof id === "string" ? active.fields[Number(id.split(":")[1])] : null;
                    field?.classList.add("schab-audit-target");
                    field?.scrollIntoView({ block: "center", inline: "nearest" });
                    if (index === result.findings.length) next.remove();
                }
                next.addEventListener("click", showFinding);
                active.actions.append(next);
                showFinding();
            } catch (error) {
                appendMessage("Lernseiten-Import", error.message);
            } finally {
                progress.remove();
            }
        }

        if (Number.isSafeInteger(wordTarget) && wordTarget > 0) {
            wordAttach.hidden = false;
            pageAudit.hidden = false;
            pageAudit.addEventListener("click", async () => {
                if (savedPageId > 0 && editingSavedPage) {
                    await auditSavedPage();
                    return;
                }
                const scope = main || document.querySelector("main");
                const page = scope?.querySelector("#ilLMPageContent, .ilc_page_cont_PageContainer, .ilc_page_Page");
                const selector = 'h1,h2,h3,h4,h5,h6,[class*="ilc_Paragraph"],table';
                const nodes = [...(page || scope)?.querySelectorAll(selector) ?? []];
                const visibleNodes = nodes.filter(node => node.getClientRects().length > 0
                    && (page || node.closest('[data-copg-ed-type="pc-area"]'))
                    && !nodes.includes(node.parentElement.closest(selector)));
                const text = visibleNodes.map(node => {
                    const visibleText = node.innerText.trim();
                    if (!visibleText) return "";
                    if (node.matches("table")) return "Gerenderte ILIAS-Tabelle:\n"
                        + [...node.rows].map(row => "Zeile: " + [...row.cells].map(cell => cell.innerText.trim()).join("; ")).join("\n");
                    const level = node.tagName.match(/^H([1-6])$/)?.[1]
                        || [...node.classList].join(" ").match(/(?:heading|Headline)([1-3])/)?.[1];
                    return level ? "#".repeat(Number(level)) + " " + visibleText : visibleText;
                }).filter(Boolean).join("\n\n") || page?.innerText.trim() || "";
                if (!text) {
                    appendMessage("Lernseiten-Import", "Öffne eine konkrete Lernmodulseite, damit ich ihren Inhalt prüfen kann.");
                    return;
                }
                const source = pageTitle + "\n\n" + text;
                if (new TextEncoder().encode(source).length > 35000) {
                    appendMessage("Lernseiten-Import", "Diese Seite ist für ein gemeinsames Audit zu lang.");
                    return;
                }
                pageAudit.disabled = true;
                const progress = renderMessage("Lernseiten-Import", "Ich prüfe „" + pageTitle + "“ aus Lernersicht …");
                try {
                    const result = await request({ action: "audit_page", target: wordTarget, page: source });
                    const findings = result.findings.map(item => (item.severity === "blocker" ? "Freigabeblocker" : "Verbesserung")
                        + " · " + item.location + "\n" + item.issue + "\nVorschlag: " + item.suggestion);
                    appendMessage("Lernseiten-Import", [result.summary, ...findings].join("\n\n"));
                } catch (error) {
                    appendMessage("Lernseiten-Import", error.message);
                } finally {
                    progress.remove();
                    pageAudit.disabled = false;
                }
            });
            wordAttach.addEventListener("click", () => {
                if (savedPageBusy) return;
                if (rightsStep.hidden) {
                    rightsConfirm.checked = false;
                    rightsChoose.disabled = true;
                    rightsChoose.hidden = false;
                    pendingPdf = undefined;
                    pdfApiNotice.hidden = pdfApiConfirm.hidden = true;
                    log.append(rightsStep);
                    rightsStep.hidden = false;
                    rightsActions.hidden = false;
                    setImportActionsActive(true);
                }
                rightsConfirm.focus();
                scrollToLatest();
            });
            rightsConfirm.addEventListener("change", () => {
                rightsChoose.disabled = !rightsConfirm.checked;
                pdfApiConfirm.disabled = !rightsConfirm.checked;
            });
            rightsChoose.addEventListener("click", () => {
                if (rightsConfirm.checked && !wordAttach.disabled) wordFile.click();
            });
            rightsActions.querySelector(".schab-rights-cancel").addEventListener("click", () => {
                pendingPdf = undefined;
                rightsStep.hidden = true;
                rightsActions.hidden = true;
                setImportActionsActive(false);
                wordAttach.focus();
            });
            wordFile.addEventListener("change", () => {
                const file = wordFile.files[0];
                wordFile.value = "";
                if (!file || !rightsConfirm.checked || rightsStep.hidden) return;
                if (/\.pdf$/i.test(file.name)) {
                    pendingPdf = file;
                    rightsChoose.hidden = true;
                    pdfApiNotice.hidden = pdfApiConfirm.hidden = false;
                    pdfApiConfirm.disabled = false;
                    pdfApiConfirm.focus();
                    scrollToLatest();
                    return;
                }
                uploadDocument(file);
            });
            pdfApiConfirm.addEventListener("click", () => {
                if (pendingPdf) uploadDocument(pendingPdf);
            });

            async function uploadDocument(file) {
                if (wordAttach.disabled || savedPageBusy || rightsStep.hidden || !rightsConfirm.checked) return;
                pendingPdf = undefined;
                rightsConfirm.checked = false;
                rightsChoose.disabled = true;
                closeSavedPage();
                rightsStep.hidden = true;
                rightsActions.hidden = true;
                wordPreview?.close();
                wordPreview = undefined;
                setImportActionsActive(true);
                wordAttach.disabled = true;
                const payload = new FormData();
                payload.append("target", String(wordTarget));
                payload.append("anchorId", bubble.dataset.importAnchorId || "0");
                payload.append("document", file);
                payload.append("rights_confirmed", "1");
                appendMessage("Du", file.name);
                try {
                    const result = await request(payload);
                    showWordPreview(result, /\.pdf$/i.test(file.name));
                } catch (error) {
                    appendMessage("Lernseiten-Import", error.message);
                } finally {
                    wordAttach.disabled = false;
                    if (!wordPreview || !/\.pdf$/i.test(file.name)) {
                        setImportActionsActive(false);
                    }
                }
            }
            panel.addEventListener("submit", event => {
                if (!wordPreview) return;
                const field = event.target.querySelector("textarea");
                let value = field?.value.trim() || "";
                event.preventDefault();
                event.stopPropagation();
                if (!value) return;
                appendMessage("Du", value);
                field.value = "";
                const hideTarget = handleHideQuestion(value);
                if (hideTarget === "clarify") return;
                if (hideTarget === "solutions") value = "Lösungen in ein Akkordeon";
                if (isEditorHelpQuestion(value)) askEditorHelp(value);
                else wordPreview.submit(value);
            }, true);
        }

        let importActionVisibility;
        function setImportActionsActive(active) {
            if (active) {
                const controls = [steps, more];
                importActionVisibility ??= controls.map(control => [control, control.hidden]);
                more.open = false;
                for (const control of controls) control.hidden = true;
            } else if (!active && importActionVisibility) {
                for (const [control, hidden] of importActionVisibility) control.hidden = hidden;
                importActionVisibility = undefined;
                if (savedPagePreview) refreshSavedPageActions(savedPagePreview);
            }
        }

        function showWordPreview({ token, preview: pages, blockStyles: blockLabels = { Information: "Hinweis" } }, isPdf = false) {
            const previewHost = main || document.querySelector("main");
            if (!previewHost || previewHost.contains(panel)) {
                appendMessage("Lernseiten-Import", "Der rechte ILIAS-Inhaltsbereich konnte nicht geöffnet werden.");
                return;
            }
            const card = document.createElement("div");
            const composerField = panel.querySelector("form:not([hidden]) textarea");
            const previousPlaceholder = composerField?.placeholder;
            if (composerField) composerField.placeholder = savedPageLabels.import_chat_placeholder;
            card.className = "schab-message schab-word-preview";
            const heading = document.createElement("strong");
            heading.textContent = bubble.dataset.toolName;
            const question = document.createElement("p");
            question.className = "schab-word-question";
            const layout = "single";
            const list = document.createElement("div");
            const calloutChoices = {};
            const textEdits = {};
            const hintEdits = {};
            let titleEdit;
            const preview = document.createElement("section");
            preview.className = "schab-page-preview";
            preview.setAttribute("aria-label", "Bearbeitbare Lernmodulvorschau");
            const paragraphStyles = [
                ["", "Fließtext"],
                ["Headline1", "Überschrift 1"], ["Headline2", "Überschrift 2"], ["Headline3", "Überschrift 3"]
            ];
            const blockIcons = { Information: "ℹ", Mnemonic: "✦", Attention: "!", Example: "✎", Citation: "❞", Interaction: "☞" };
            let pickerNumber = 0;

            function createBlockPicker(value, onChange) {
                const group = document.createElement("fieldset");
                group.className = "schab-block-picker";
                const legend = document.createElement("legend");
                legend.textContent = "Blocktyp";
                const tiles = document.createElement("div");
                tiles.className = "schab-block-tiles";
                group.append(legend, tiles);
                const name = "schab-block-style-" + (++pickerNumber);
                for (const [style, title] of Object.entries(blockLabels)) {
                    const option = document.createElement("label");
                    option.className = "schab-block-option";
                    option.dataset.blockStyle = style;
                    const input = document.createElement("input");
                    input.type = "radio";
                    input.name = name;
                    input.value = style;
                    input.checked = value === style;
                    input.addEventListener("change", () => onChange(style));
                    const tile = document.createElement("span");
                    tile.className = "schab-block-tile";
                    const icon = document.createElement("span");
                    icon.className = "schab-block-icon";
                    icon.setAttribute("aria-hidden", "true");
                    icon.textContent = blockIcons[style] || "•";
                    tile.append(icon, document.createTextNode(title));
                    option.append(input, tile);
                    tiles.append(option);
                }
                return group;
            }
            const analyze = document.createElement("button");
            analyze.type = "button";
            analyze.className = "btn btn-default";
            analyze.textContent = isPdf ? savedPageLabels.pdf_local_ai : "Seite mit KI neu aufbauen";
            const skipAnalysis = document.createElement("button");
            skipAnalysis.type = "button";
            skipAnalysis.className = "btn btn-link";
            skipAnalysis.textContent = "Aktuellen Entwurf behalten";
            const analysisStatus = document.createElement("p");
            analysisStatus.setAttribute("role", "status");
            analysisStatus.hidden = true;
            const audit = document.createElement("button");
            audit.type = "button";
            audit.className = "btn btn-default";
            audit.textContent = "Aus Lernersicht prüfen";
            const auditResult = document.createElement("div");
            auditResult.setAttribute("role", "status");
            const reviews = document.createElement("div");
            reviews.className = "schab-command-actions";
            reviews.append(isPdf ? analyze : audit);
            const importButton = document.createElement("button");
            importButton.type = "button";
            importButton.className = "btn btn-primary";
            importButton.textContent = "Endgültig übernehmen";
            const discard = document.createElement("button");
            discard.type = "button";
            discard.className = "btn btn-link";
            discard.textContent = "Vorgang abbrechen";
            const notice = document.createElement("p");
            notice.textContent = pages.images ? "Einige eingebettete Medien konnten nicht übernommen werden." : "";
            if (pages.omittedHeaders) {
                notice.textContent = "Arbeitsblatt-Kopfzeile ausgeblendet. " + notice.textContent;
            }
            const actions = document.createElement("div");
            actions.className = "schab-command-actions";
            actions.append(importButton, discard);
            const journal = document.createElement("div");
            journal.className = "schab-audit-journal";
            const colors = ["#1b5fa0", "#a32651", "#235c3b", "#6742a2", "#8a460c"];
            let applied = [];
            const reviewFooter = document.createElement("div");
            reviewFooter.className = "schab-word-review";
            const setup = document.createElement("div");
            setup.className = "schab-command-actions";
            reviewFooter.append(auditResult, question, journal, analysisStatus);
            const controls = document.createElement("div");
            const decisions = document.createElement("div");
            const undoActions = document.createElement("div");
            const proposalActions = document.createElement("div");
            decisions.className = undoActions.className = proposalActions.className = "schab-command-actions";
            controls.append(proposalActions, setup, reviews, decisions, undoActions, actions);
            const previewLabel = document.createElement("p");
            previewLabel.className = "schab-page-preview-label";
            previewLabel.textContent = "Vorschau · Klicke in einen Absatz, um ihn zu ändern";
            preview.append(previewLabel, list, notice);
            const aiNotice = document.createElement("p");
            aiNotice.textContent = bubble.dataset.documentAiNotice;
            card.append(heading);
            if (isPdf) {
                const scopeNotice = document.createElement("p");
                scopeNotice.textContent = savedPageLabels.pdf_cleanup_scope;
                card.append(scopeNotice);
            }
            if (pages.importNotice) {
                const importNotice = document.createElement("p");
                importNotice.textContent = pages.importNotice;
                card.append(importNotice);
            }
            card.append(aiNotice, reviewFooter);
            let needsRebuild = false;
            let firstReview = true;

            function offerRebuild() {
                importButton.hidden = false;
                question.textContent = "Soll ich den Entwurf grundlegend neu aufbauen? Dabei geht der Arbeitsblatttext an OpenAI.";
                if (!isPdf) setup.replaceChildren(analyze, skipAnalysis);
                scrollToLatest();
            }

            function openPreview() {
                if (isPdf && (pages.pdfCleanupStarted === true || pages.pdfCleanupComplete === true)) analyze.remove();
                setup.replaceChildren();
                invalidateAudit();
                draw();
                previewHost.classList.add("schab-preview-active");
                previewHost.prepend(preview);
                preview.scrollIntoView({ block: "start" });
                scrollToLatest();
            }

            skipAnalysis.addEventListener("click", () => {
                needsRebuild = false;
                setup.replaceChildren();
                readyToSave();
            });

            function invalidateAudit() {
                proposalActions.replaceChildren();
                setup.replaceChildren();
                needsRebuild = false;
                auditResult.replaceChildren();
                journal.replaceChildren();
                decisions.replaceChildren();
                undoActions.replaceChildren();
                applied = [];
                audit.hidden = false;
                audit.textContent = "Prüfen";
                importButton.hidden = false;
                question.textContent = savedPageLabels.import_chat_ready;
            }

            function readyToSave() {
                if (needsRebuild) {
                    offerRebuild();
                    return;
                }
                importButton.hidden = false;
                question.textContent = applied.length ? "Passt die überarbeitete Vorschau?" : "Soll ich die Seite endgültig übernehmen?";
            }

            function applyFindings(changes) {
                applied = changes.map((finding, index) => {
                    const id = finding.edit.id;
                    const [pageIndex, blockIndex] = id.split(":").map(Number);
                    const hint = finding.edit.kind === "hint";
                    const edits = hint ? hintEdits : textEdits;
                    const before = edits[id];
                    const baseline = before ?? (hint ? "" : pages.single[pageIndex].blocks[blockIndex].text);
                    const after = hint ? { text: finding.edit.text, style: finding.edit.style || "Information" } : finding.edit.text;
                    return { finding, id, hint, edits, before, baseline, after, color: colors[index], enabled: true };
                }).filter(change => change.hint
                    ? change.baseline?.text !== change.after.text || change.baseline?.style !== change.after.style
                    : change.baseline.trim() !== change.after);
                journal.replaceChildren();
                decisions.replaceChildren();
                undoActions.replaceChildren();
                if (applied.length) {
                    const title = document.createElement("strong");
                    title.textContent = "Umgesetzte Änderungen";
                    journal.append(title);
                }
                for (const change of applied) {
                    const { edits } = change;
                    edits[change.id] = change.after;
                    const row = document.createElement("div");
                    row.className = "schab-audit-change";
                    const label = document.createElement("p");
                    label.style.color = change.color;
                    label.textContent = (change.hint ? blockLabels[change.after.style] + " · " : "")
                        + change.finding.location + ": " + change.finding.edit.text;
                    const toggle = document.createElement("button");
                    toggle.className = "btn btn-link";
                    toggle.type = "button";
                    toggle.textContent = "Rückgängig";
                    toggle.addEventListener("click", () => {
                        if (importButton.disabled) return;
                        change.enabled = !change.enabled;
                        if (change.enabled) edits[change.id] = change.after;
                        else if (change.before !== undefined) edits[change.id] = change.before;
                        else delete edits[change.id];
                        toggle.textContent = change.enabled ? "Rückgängig" : "Wiederherstellen";
                        label.style.textDecoration = change.enabled ? "" : "line-through";
                        draw();
                    });
                    row.append(label);
                    undoActions.append(toggle);
                    journal.append(row);
                }
                auditResult.replaceChildren();
                draw();
                readyToSave();
            }

            function closePreview() {
                if (isPdf) setImportActionsActive(false);
                draftQueueObserver.disconnect();
                queuedMessages.length = 0;
                preview.remove();
                previewHost.classList.remove("schab-preview-active");
                card.remove();
                controls.remove();
                if (composerField) composerField.placeholder = previousPlaceholder || "";
            }
            function showReviewStatus(element) {
                requestAnimationFrame(() => element.scrollIntoView({ block: "nearest", inline: "nearest" }));
            }

            function showPreviewBlock(id) {
                list.querySelectorAll(".schab-audit-target").forEach(node => node.classList.remove("schab-audit-target"));
                if (typeof id !== "string") return;
                const target = list.querySelector(`[data-preview-block="${CSS.escape(id)}"]`);
                target?.classList.add("schab-audit-target");
                target?.scrollIntoView({ block: "center", inline: "nearest" });
            }
            function draw() {
                const drafts = pages.single;
                list.replaceChildren();
                for (const [pageIndex, draft] of drafts.entries()) {
                    const details = document.createElement("article");
                    const titleLabel = document.createElement("label");
                    titleLabel.className = "schab-preview-title";
                    titleLabel.textContent = "Seitentitel";
                    const title = document.createElement("input");
                    title.type = "text";
                    title.required = true;
                    title.maxLength = 120;
                    title.value = titleEdit ?? draft.title;
                    title.addEventListener("input", () => { titleEdit = title.value; });
                    titleLabel.append(title);
                    details.append(titleLabel);
                    for (const [index, block] of (draft.blocks || [{ text: draft.text }]).entries()) {
                        const duplicateTitle = index === 0 && block.text.trim() === draft.title.trim() && draft.blocks?.length > 1;
                        const imageIds = block.imageIds || [];
                        if (duplicateTitle && !imageIds.length) continue;
                        const target = imageIds.length ? document.createElement("div") : details;
                        if (target !== details) {
                            target.className = "schab-preview-media-block";
                            details.append(target);
                        }
                        for (const id of imageIds) {
                            const picture = pages.media?.[id];
                            if (!picture || !["image/png", "image/jpeg"].includes(picture.mime)) continue;
                            const figure = document.createElement("figure");
                            figure.className = "schab-preview-media";
                            figure.dataset.align = picture.align;
                            const image = document.createElement("img");
                            image.src = "data:" + picture.mime + ";base64," + picture.data;
                            image.alt = picture.alt || "";
                            image.width = picture.displayWidth;
                            image.height = picture.displayHeight;
                            figure.append(image);
                            target.append(figure);
                        }
                        if (duplicateTitle || (!block.text && !block.rows)) continue;
                        const key = pageIndex + ":" + index;
                        if (block.rows) {
                            const table = document.createElement("table");
                            table.className = "ilc_table_StandardTable schab-preview-table";
                            table.dataset.previewBlock = key;
                            const headerRows = Math.max(1, block.headerRows || 0);
                            const head = table.createTHead();
                            const body = table.createTBody();
                            block.rows.forEach((row, rowIndex) => {
                                const header = rowIndex < headerRows;
                                const line = (header ? head : body).insertRow();
                                for (const [cellIndex, value] of row.entries()) {
                                    const cell = document.createElement(header ? "th" : "td");
                                    cell.className = header ? "ilc_table_cell_StandardHeader" : "ilc_table_cell_StandardCell1";
                                    if (header) cell.scope = "col";
                                    const span = block.colSpans?.[rowIndex]?.[cellIndex] || 1;
                                    if (span > 1) cell.colSpan = span;
                                    const width = block.widths?.[rowIndex]?.[cellIndex];
                                    if (width > 0) cell.setAttribute("width", width + "%");
                                    for (const text of value.split(/\r\n|[\n\r\u0085\u2028\u2029]/u).filter(Boolean)) {
                                        const paragraph = document.createElement("div");
                                        paragraph.className = "ilc_Paragraph ilc_text_block_TableContent";
                                        paragraph.textContent = text;
                                        cell.append(paragraph);
                                    }
                                    line.append(cell);
                                }
                            });
                            target.append(table);
                        } else {
                            const edits = textEdits;
                            const selectedStyle = calloutChoices[key] ?? block.callout ?? "";
                            const suggestedLevel = Number(selectedStyle.match(/^Headline([1-3])$/)?.[1]) || 0;
                            const level = block.heading || suggestedLevel;
                            const fragment = document.createElement("div");
                            fragment.className = "schab-preview-fragment";
                            fragment.dataset.previewBlock = key;
                            const contentBlock = document.createElement("div");
                            function styleFragment(style) {
                                contentBlock.className = Object.hasOwn(blockLabels, style)
                                    ? "ilc_section_" + style + " ilCOPageSection" : "";
                            }
                            styleFragment(selectedStyle);
                            function editableParagraph(headingLevel) {
                                const element = document.createElement(headingLevel ? "h" + (headingLevel + 1) : "div");
                                if (!headingLevel) element.className = "ilc_Paragraph ilc_text_block_Standard";
                                element.contentEditable = "plaintext-only";
                                element.textContent = edits[key] ?? block.text;
                                const change = applied.find(item => item.id === key && item.enabled && !item.hint);
                                if (change) element.style.color = change.color;
                                element.addEventListener("input", () => {
                                    edits[key] = element.innerText.trim();
                                    invalidateAudit();
                                });
                                return element;
                            }
                            let text = editableParagraph(level);
                            contentBlock.append(text);
                            fragment.append(contentBlock);
                            target.append(fragment);
                            if (!block.heading && draft.blocks) {
                                const choices = calloutChoices;
                                const wrapper = document.createElement("div");
                                wrapper.className = "schab-word-callout";
                                const select = document.createElement("select");
                                select.setAttribute("aria-label", "Absatzformat");
                                select.add(new Option("Absatzformat wählen", ""));
                                select.options[0].disabled = true;
                                for (const [value, title] of paragraphStyles) select.add(new Option(title, value || "Standard"));
                                select.value = Object.hasOwn(blockLabels, selectedStyle) ? "" : (selectedStyle || "Standard");
                                function applyStyle(style) {
                                    choices[key] = style;
                                    styleFragment(style);
                                    invalidateAudit();
                                    const level = Number(style.match(/^Headline([1-3])$/)?.[1]) || 0;
                                    const formatted = editableParagraph(level);
                                    text.replaceWith(formatted);
                                    text = formatted;
                                }
                                const picker = createBlockPicker(selectedStyle, style => {
                                    select.value = "";
                                    applyStyle(style);
                                });
                                select.addEventListener("change", () => {
                                    picker.querySelectorAll('input[type="radio"]').forEach(input => { input.checked = false; });
                                    applyStyle(select.value === "Standard" ? "" : select.value);
                                });
                                wrapper.append(select, picker);
                                fragment.append(wrapper);
                            }
                        }
                        const hintContent = hintEdits[key];
                        if (hintContent) {
                            const hint = document.createElement("div");
                            hint.className = "ilc_section_" + hintContent.style + " ilCOPageSection";
                            hint.setAttribute("aria-label", blockLabels[hintContent.style] || "Hinweis");
                            const paragraph = document.createElement("div");
                            paragraph.className = "ilc_Paragraph ilc_text_block_Standard";
                            paragraph.textContent = hintContent.text;
                            hint.append(paragraph);
                            const change = applied.find(item => item.id === key && item.enabled && item.hint);
                            if (change) hint.style.color = change.color;
                            target.append(hint);
                        }
                    }
                    list.append(details);
                }
            }
            audit.addEventListener("click", async () => {
                audit.disabled = analyze.disabled = importButton.disabled = true;
                let formatting = [...list.querySelectorAll("select, fieldset")];
                formatting.forEach(field => { field.disabled = true; });
                let editors = [...list.querySelectorAll('[contenteditable="plaintext-only"]')];
                editors.forEach(field => { field.contentEditable = "false"; });
                auditResult.classList.add("schab-waiting");
                auditResult.textContent = "Die KI prüft die Seite. Bitte warte …";
                question.textContent = "";
                showReviewStatus(auditResult);
                try {
                    const review = () => request({
                        action: "audit_word", token, layout, callouts: calloutChoices,
                        edits: textEdits, hints: hintEdits
                    });
                    let result = await review();
                    if (wordPreview?.card !== card) return;
                    appendMessage("Lernseiten-Import", result.summary);
                    if (firstReview && result.needsRebuild) {
                        appendMessage("Lernseiten-Import", savedPageLabels.import_audit_rebuilding);
                        await rebuildDraft();
                        if (wordPreview?.card !== card) return;
                        formatting = [...list.querySelectorAll("select, fieldset")];
                        formatting.forEach(field => { field.disabled = true; });
                        editors = [...list.querySelectorAll('[contenteditable="plaintext-only"]')];
                        editors.forEach(field => { field.contentEditable = "false"; });
                        appendMessage("Lernseiten-Import", savedPageLabels.import_audit_rebuilt);
                        firstReview = false;
                        result = await review();
                        if (wordPreview?.card !== card) return;
                        appendMessage("Lernseiten-Import", result.summary);
                    }
                    firstReview = false;
                    needsRebuild = result.needsRebuild === true;
                    auditResult.replaceChildren();
                    if (needsRebuild) {
                        offerRebuild();
                        return;
                    }
                    const selected = [];
                    function showFinding(index) {
                        const finding = result.findings[index];
                        decisions.replaceChildren();
                        showPreviewBlock(finding?.blockId || finding?.edit?.id);
                        if (!finding) {
                            if (!selected.length) {
                                readyToSave();
                                return;
                            }
                            question.textContent = selected.length + (selected.length === 1 ? " Änderung ist ausgewählt." : " Änderungen sind ausgewählt.");
                            const apply = document.createElement("button");
                            apply.type = "button";
                            apply.className = "btn btn-primary schab-apply-findings";
                            apply.textContent = "Umsetzen";
                            apply.addEventListener("click", () => applyFindings(selected));
                            decisions.append(apply);
                            return;
                        }
                        appendMessage("Lernseiten-Import", (index + 1) + "/" + result.findings.length + " · " + finding.location
                            + "\n" + finding.issue + "\n" + finding.suggestion
                            + (finding.edit ? "\n\n" + finding.edit.text : ""));
                        const buttons = document.createElement("div");
                        buttons.className = "schab-command-actions";
                        let styleChoice;
                        function decide(keep) {
                            if (keep) selected.push(finding);
                            showFinding(index + 1);
                        }
                        if (finding.edit) {
                            if (finding.edit.kind === "hint") {
                                styleChoice = createBlockPicker(finding.edit.style || "Information", style => {
                                    finding.edit.style = style;
                                });
                            }
                            const adopt = document.createElement("button");
                            adopt.type = "button";
                            adopt.className = "btn btn-primary schab-adopt-finding";
                            adopt.textContent = "Übernehmen";
                            adopt.addEventListener("click", () => decide(true));
                            buttons.append(adopt);
                        }
                        const reject = document.createElement("button");
                        reject.type = "button";
                        reject.className = "btn btn-default schab-reject-finding";
                        reject.textContent = finding.edit ? "Verwerfen" : "Weiter";
                        reject.addEventListener("click", () => decide(false));
                        buttons.append(reject);
                        if (styleChoice) decisions.append(styleChoice);
                        decisions.append(buttons);
                        question.textContent = finding.edit ? "Diesen Vorschlag vormerken?" : "Diesen Hinweis kannst du rechts selbst bearbeiten.";
                    }
                    showFinding(0);
                } catch (error) {
                    audit.hidden = false;
                    audit.textContent = "Erneut prüfen";
                    auditResult.replaceChildren();
                    appendMessage("Lernseiten-Import", error.message);
                    question.textContent = "Soll ich die Prüfung erneut versuchen?";
                    showReviewStatus(auditResult);
                } finally {
                    auditResult.classList.remove("schab-waiting");
                    audit.disabled = analyze.disabled = importButton.disabled = false;
                    formatting.forEach(field => { field.disabled = false; });
                    editors.forEach(field => { field.contentEditable = "plaintext-only"; });
                }
            });
            async function rebuildDraft() {
                const result = await request({ action: "rebuild_word", token, layout,
                    callouts: calloutChoices, edits: textEdits, hints: hintEdits });
                if (wordPreview?.card !== card) return;
                pages = result.preview;
                if (isPdf) analyze.remove();
                for (const edits of [calloutChoices, textEdits, hintEdits]) {
                    for (const key of Object.keys(edits)) delete edits[key];
                }
                openPreview();
            }
            analyze.addEventListener("click", async () => {
                if (analyze.disabled || !analyze.isConnected) return;
                if (isPdf) analyze.remove();
                analyze.disabled = skipAnalysis.disabled = audit.disabled = importButton.disabled = wordAttach.disabled = true;
                analysisStatus.hidden = false;
                analysisStatus.classList.add("schab-waiting");
                analysisStatus.textContent = isPdf ? savedPageLabels.pdf_cleanup_working
                    : "Die KI baut die Lernmodulseite neu auf. Bitte warte …";
                showReviewStatus(analysisStatus);
                try {
                    await rebuildDraft();
                    if (wordPreview?.card !== card) return;
                    analysisStatus.textContent = isPdf ? savedPageLabels.pdf_cleanup_ready
                        : "Der neue Entwurf steht rechts. Du kannst ihn ändern oder vor dem Speichern prüfen lassen.";
                } catch (error) {
                    analysisStatus.textContent = isPdf
                        ? savedPageLabels.pdf_cleanup_original + "\n\n" + error.message
                        : error.message;
                } finally {
                    analysisStatus.classList.remove("schab-waiting");
                    skipAnalysis.disabled = audit.disabled = importButton.disabled = wordAttach.disabled = false;
                    if (analyze.isConnected) analyze.disabled = false;
                    if (wordPreview?.card === card) showReviewStatus(analysisStatus);
                }
            });
            discard.addEventListener("click", () => {
                wordPreview = undefined;
                closePreview();
            });
            importButton.addEventListener("click", async () => {
                const title = list.querySelector(".schab-preview-title input");
                if (!title?.value.trim()) {
                    if (title) {
                        title.value = "";
                        title.reportValidity();
                    }
                    return;
                }
                audit.disabled = analyze.disabled = importButton.disabled = discard.disabled = wordAttach.disabled = true;
                try {
                    const result = await request({
                        action: "import_word", token, layout, callouts: calloutChoices,
                        edits: textEdits, hints: hintEdits, title: title.value.trim()
                    });
                    applied = [];
                    draw();
                    const message = appendMessage("Lernseiten-Import", result.pages.length === 1 ? "Eine Seite wurde angelegt." : result.pages.length + " Seiten wurden angelegt.");
                    const links = document.createElement("ul");
                    for (const page of result.pages) {
                        const item = document.createElement("li");
                        const link = document.createElement("a");
                        link.href = page.url;
                        link.textContent = page.title;
                        item.append(link);
                        links.append(item);
                    }
                    message.append(links);
                    scrollToLatest();
                    const firstPage = result.pages[0]?.url;
                    if (firstPage) {
                        const destination = new URL(firstPage, location.href);
                        if (destination.origin === location.origin) {
                            const target = Number(destination.searchParams.get("ref_id"));
                            const page = Number(destination.searchParams.get("obj_id"));
                            if (target === wordTarget && Number.isSafeInteger(page) && page > 0) {
                                try {
                                    sessionStorage.setItem(handoffKeyForPage(target, page),
                                        JSON.stringify({ reopen: true, expires: Date.now() + 120000 }));
                                } catch {
                                    // The imported page can still be opened if tab storage is unavailable.
                                }
                            }
                            location.assign(destination.href);
                        }
                    }
                    wordPreview = undefined;
                    closePreview();
                } catch (error) {
                    appendMessage("Lernseiten-Import", error.message);
                } finally {
                    audit.disabled = analyze.disabled = importButton.disabled = discard.disabled = wordAttach.disabled = false;
                }
            });
            let previousRevision = "";
            const queuedMessages = [];
            const draftQueueObserver = new MutationObserver(processDraftMessages);
            draftQueueObserver.observe(audit, { attributes: true, attributeFilter: ["disabled"] });
            draftQueueObserver.observe(importButton, { attributes: true, attributeFilter: ["disabled"] });

            function processDraftMessages() {
                if (wordPreview?.card !== card || audit.disabled || importButton.disabled || !queuedMessages.length) return;
                reviseDraft(queuedMessages.shift());
            }

            async function reviseDraft(value) {
                if (isSolutionAccordion(value)) {
                    const currentDraft = wordPreview;
                    audit.disabled = importButton.disabled = true;
                    try {
                        await showAccordionHelp();
                        if (wordPreview === currentDraft) appendMessage("Lernseiten-Import", savedPageLabels.accordion_import_first);
                    } finally {
                        audit.disabled = importButton.disabled = false;
                    }
                    return;
                }
                proposalActions.replaceChildren();
                audit.disabled = analyze.disabled = importButton.disabled = true;
                const editing = [...list.querySelectorAll("select, fieldset, [contenteditable]")];
                editing.forEach(field => {
                    if (field.matches("select, fieldset")) field.disabled = true;
                    else field.contentEditable = "false";
                });
                const pending = renderMessage("Lernseiten-Import", "Die KI überarbeitet den Entwurf. Bitte warte …");
                pending.classList.add("schab-waiting");
                try {
                    const revision = previousRevision
                        ? JSON.stringify({ previousRequest: previousRevision, currentRequest: value })
                        : value;
                    const result = await request({
                        action: "revise_word", token, layout,
                        callouts: calloutChoices, edits: textEdits,
                        hints: hintEdits, revision
                    });
                    if (wordPreview?.card !== card) return;
                    const changes = Object.entries(result.edits).flatMap(([id, after]) => {
                        const [pageIndex, blockIndex] = id.split(":").map(Number);
                        const before = textEdits[id] ?? pages.single[pageIndex]?.blocks[blockIndex]?.text;
                        return typeof before === "string" && before !== after ? [{ id, before, after }] : [];
                    });
                    if (changes.length) {
                        previousRevision = "";
                        const apply = document.createElement("button");
                        apply.type = "button";
                        apply.className = "btn btn-primary";
                        apply.textContent = savedPageLabels.import_chat_apply;
                        apply.addEventListener("click", () => {
                            if (audit.disabled || importButton.disabled) return;
                            for (const { id, after } of changes) textEdits[id] = after;
                            invalidateAudit();
                            draw();
                            showPreviewBlock(changes[0].id);
                        });
                        const dismiss = document.createElement("button");
                        dismiss.type = "button";
                        dismiss.className = "btn btn-link";
                        dismiss.textContent = savedPageLabels.import_chat_dismiss;
                        dismiss.addEventListener("click", () => {
                            proposalActions.replaceChildren();
                            showPreviewBlock();
                        });
                        proposalActions.append(apply, dismiss);
                        const summary = changes.slice(0, 8).map(({ before, after }) => {
                            const { original, replacement } = textChangeExcerpts(before, after);
                            return savedPageLabels.editor_change_before + " „" + original + "“\n"
                                + savedPageLabels.editor_change_after + " "
                                + (after ? "„" + replacement + "“" : savedPageLabels.editor_change_delete);
                        }).join("\n\n");
                        const moreChanges = changes.length > 8
                            ? "\n\n" + savedPageLabels.editor_changes_more.replace("%d", changes.length - 8) : "";
                        appendMessage("Lernseiten-Import", savedPageLabels.editor_changes_proposed + "\n\n" + summary + moreChanges);
                        showPreviewBlock(changes[0].id);
                    } else {
                        previousRevision = value;
                        appendMessage("Lernseiten-Import", result.reply || savedPageLabels.editor_request_unresolved);
                    }
                } catch (error) {
                    appendMessage("Lernseiten-Import", error.message);
                } finally {
                    pending.remove();
                    audit.disabled = analyze.disabled = importButton.disabled = false;
                    editing.forEach(field => {
                        if (field.matches("select, fieldset")) field.disabled = false;
                        else field.contentEditable = "plaintext-only";
                    });
                }
            }

            wordPreview = { card, close: closePreview,
                submit(value) {
                    queuedMessages.push(value);
                    processDraftMessages();
                },
            };
            log.append(card);
            stepActions.append(controls);
            openPreview();
            scrollToLatest();
        }

        function appendMessage(label, content) {
            messages.push({ label, content });
            messages = messages.slice(-60);
            try {
                sessionStorage.setItem(chatKey, JSON.stringify(messages));
            } catch {
                // Keep the current chat usable if browser storage is unavailable.
            }
            return renderMessage(label, content);
        }

        function recentConversation(limit = 6) {
            return messages.filter(({ label }) => label === "Du" || label === "Lernseiten-Import")
                .slice(-limit).map(({ label, content }) => ({ label, content: content.slice(0, 3600) }));
        }

        function renderMessage(label, content) {
            const message = document.createElement("p");
            message.className = label === "Du" ? "schab-message schab-message-user" : "schab-message";
            const author = document.createElement("strong");
            author.textContent = ["Lernseiten-Import", "Schulassistenz"].includes(label) ? bubble.dataset.toolName : label;
            message.append(author, document.createTextNode(content));
            log.append(message);
            scrollToLatest();
            return message;
        }

        form.addEventListener("submit", async (event) => {
            event.preventDefault();
            const content = input.value.trim();
            if (busy || content === "") {
                return;
            }
            const draftMode = event.submitter === draftButton;
            setBusy(true);
            status.textContent = "Suche und Antwort werden vorbereitet …";
            try {
                const result = await request({
                    question: content, action: draftMode ? "draft_module" : "explain", target,
                    pageId: savedPageId,
                    page: main?.querySelector("#ilLMPageContent, .ilc_page_cont_PageContainer, .ilc_page_Page")?.innerText.slice(0, 18000),
                    view: pageTitle, conversation: recentConversation()
                });
                if (draftMode) {
                    draftToken = result.draftToken;
                    preview.querySelector(".schab-target").textContent = "Ziel: " + result.targetName;
                    preview.querySelector(".schab-draft-title").textContent = "Titel: " + result.draft.title;
                    preview.querySelector(".schab-draft-page").textContent = "Seite: " + result.draft.page;
                    preview.querySelector(".schab-draft-text").textContent = result.draft.text;
                    preview.hidden = false;
                    status.textContent = "Entwurf zur Prüfung bereit.";
                    return;
                }
                appendMessage("Du", content);
                appendMessage("Lernseiten-Import", result.reply);
                if (result.sources?.length > 0) {
                    appendMessage("ILIAS-10-Online-Hilfe", result.sources.join("\n"));
                }
                input.value = "";
                status.textContent = "Antwort erhalten.";
            } catch (error) {
                status.textContent = error.message;
            } finally {
                setBusy(false);
            }
        });

        cancel.addEventListener("click", () => {
            draftToken = "";
            preview.hidden = true;
            input.focus();
            status.textContent = "Vorschau geschlossen.";
        });

        create.addEventListener("click", async () => {
            if (busy || draftToken === "") {
                return;
            }
            setBusy(true);
            status.textContent = "Lernmodul wird angelegt …";
            try {
                const result = await request({ action: "create_module", draftToken });
                const link = document.createElement("a");
                link.href = result.module.url;
                link.textContent = result.module.title + " im Editor öffnen";
                log.append(link);
                scrollToLatest();
                status.textContent = "Offline-Lernmodul angelegt.";
            } catch (error) {
                status.textContent = error.message;
            } finally {
                draftToken = "";
                preview.hidden = true;
                setBusy(false);
            }
        });

        bubble.hidden = false;
        const slate = bubble.closest(".il-maincontrols-slate");
        if (editingSavedPage) {
            let handoff;
            try {
                handoff = JSON.parse(sessionStorage.getItem(editHandoffKey) || "null");
                sessionStorage.removeItem(editHandoffKey);
            } catch {
                handoff = null;
            }
            if (handoff?.expires > Date.now() && (handoff.reopen === true || typeof handoff.value === "string")) {
                if (slate?.id) {
                    const selector = `[aria-controls="${CSS.escape(slate.id)}"]`;
                    const reveal = () => {
                        const opener = document.querySelector(selector);
                        if (!opener || !opener.hasAttribute("aria-expanded")) return;
                        controlsReady.disconnect();
                        if (opener.getAttribute("aria-expanded") !== "true") opener.click();
                        if (handoff.reopen === true) scrollToLatest();
                    };
                    const controlsReady = new MutationObserver(reveal);
                    controlsReady.observe(document.body, { subtree: true, attributes: true,
                        attributeFilter: ["aria-controls", "aria-expanded"] });
                    reveal();
                    window.setTimeout(() => { reveal(); controlsReady.disconnect(); }, 2000);
                }
                if (typeof handoff.value === "string") openSavedPage(handoff.value);
            }
        }
        let scrollArea = bubble.parentElement;
        while (scrollArea && scrollArea !== document.body
            && !/^(auto|scroll)$/.test(getComputedStyle(scrollArea).overflowY)) {
            scrollArea = scrollArea.parentElement;
        }
        if (slate) {
            const resizeChat = () => {
                if (!bubble.getClientRects().length) return;
                const viewportBottom = document.documentElement.clientHeight;
                const bottom = scrollArea && scrollArea !== document.body
                    ? Math.min(viewportBottom, scrollArea.getBoundingClientRect().bottom) : viewportBottom - 48;
                const height = Math.floor(bottom - bubble.getBoundingClientRect().top);
                if (height > 0) bubble.style.setProperty("--schab-height", `${height}px`);
            };
            const layoutObserver = new ResizeObserver(resizeChat);
            if (scrollArea && scrollArea !== document.body) layoutObserver.observe(scrollArea);
            layoutObserver.observe(slate);
            layoutObserver.observe(document.documentElement);
            resizeChat();
        }

    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", mount, { once: true });
    } else {
        mount();
    }
})();
