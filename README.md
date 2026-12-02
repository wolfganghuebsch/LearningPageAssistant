# Lernseiten-Assistent (Learning Page Assistant) for ILIAS 10

Plugin ID: `xlpa`. Database tables of the plugin start with this ID (`xlpa_prefs`).

The assistant works in its own workspace: chat on the left, the learner view of the page on the right. ILIAS itself is not modified.

## Functions

1. **Import into an empty page.** Create a new page in a learning module, open **Tools → Lernseiten-Assistent → Assistent öffnen**, and drop a Word (.docx) or PDF file into the workspace. The assistant extracts text, tables, images, text inside images (OCR), and formulas, prepares them automatically with AI in one short pass, and shows the result. Nothing is saved until you choose **In diese Seite übernehmen**.
2. **Optimize an existing page** from the teacher's view, a colleague's view, or the learners' view. The assistant proposes a target level once, then prepares a draft. The draft is shown as rendered by ILIAS. Existing solutions are folded into accordions that start closed. Changes are saved only when you choose **Speichern**.
3. **Personal preferences.** The assistant remembers lasting wishes from the chat (for example "always …"). Each user can view, change, and delete their own preferences under **Meine Vorlieben**.
4. **Make interactive.** Building blocks add content without changing the rest of the page:
   - self-tests (question → answer) and an ILIAS self-test with real ILIAS questions (single/multiple choice, cloze, matching, ordering),
   - tasks of the page as ILIAS questions,
   - image map questions,
   - graded hints,
   - flashcards,
   - glossary,
   - starter,
   - an additional, more demanding task for fast learners at the end of the page.

   Interactive elements can be removed again. If enabled in the administration, learners get a **Lernhilfe** chat about the current page.
5. **Automatic mode.** All three base prompts are applied in one pass. It is offered after an import or appended material, or started from the chat ("alle Grundprompts").
6. **Teacher's own questions.** Multiple-choice and other questions pasted into the chat become ILIAS questions.
7. **Safeguards enforced by the plugin, not by the AI:**
   - an import balance puts back anything the AI cleanup dropped from the file,
   - missing content is reported before saving and can be restored,
   - task numbers and material texts (M1, M2, …) stay unchanged,
   - duplicate tasks are removed.
8. **Logic check.** After new questions are added, a check flags questions that give away solutions, sit in the wrong section, or have their answer right above them.
9. **Feedback & wishes.** Teachers send messages from the workspace; the administration reads them in its own tab.
10. **Pattern page.** The administration keeps one pattern page that shows how a well designed learning page looks at the school. It is edited with the normal ILIAS page editor (in a temporary, offline learning module that is removed afterwards) and goes along with every optimisation as a template for the design, never for the content.

## Import and layout rules

The rules for turning PDF and Word files into ILIAS pages, and for keeping pages sound when the AI revises them, are documented in [docs/IMPORT_RULES.md](docs/IMPORT_RULES.md). They are stated in terms of geometry and structure only, never in terms of particular documents, and every change is checked against a local collection of worksheets before it is accepted.

## Installation

1. Put the plugin in `public/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/LearningPageImport` (the folder must be named `LearningPageImport`, e.g. `git clone https://github.com/wolfganghuebsch/LearningPageAssistant.git LearningPageImport`).
2. Run `composer dump-autoload` in the ILIAS root (or restart the container that does this on start) so that ILIAS registers the plugin and its classes.
3. Install, update, and activate **LearningPageImport** in **Administration → Plugins**. Updating creates the database tables and takes over settings of earlier versions.
4. Configure the AI connection and the prompts under **Konfigurieren**.

PDF import needs Poppler (`pdfinfo`, `pdftotext`, `pdftoppm`, `pdfimages`, `pdftohtml`), Tesseract with German and English data, the `timeout` command, PHP `proc_open`, and Imagick. Set `SCHULASSISTENZ_CONFIG_KEY` to a 64-character hexadecimal value for encrypted key storage.

## AI connection and prompts

The administration offers OpenAI or any service with an OpenAI-compatible chat interface (for example EU-hosted or school-operated models), the model, and the encrypted key. Each function has its own editable prompt: design rules for learning pages, import, the three views, making pages interactive, the review of proposals, and the learner chat.

## License

GNU General Public License version 3 or later (GPL-3.0-or-later). See [LICENSE](LICENSE).
