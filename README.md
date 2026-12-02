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
   - starter.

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

## Installation

1. Put the plugin in `public/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/LearningPageImport` (the folder must be named `LearningPageImport`, e.g. `git clone https://github.com/wolfganghuebsch/LearningPageAssistant.git LearningPageImport`).
2. Run `composer dump-autoload` in the ILIAS root (or restart the container that does this on start) so that ILIAS registers the plugin and its classes.
3. Install, update, and activate **LearningPageImport** in **Administration → Plugins**. Updating creates the database tables and takes over settings of earlier versions.
4. Configure the AI connection and the prompts under **Konfigurieren**.

PDF import needs Poppler (`pdfinfo`, `pdftotext`, `pdftoppm`, `pdfimages`, `pdftohtml`), Tesseract with German and English data, the `timeout` command, PHP `proc_open`, and Imagick. Set `SCHULASSISTENZ_CONFIG_KEY` to a 64-character hexadecimal value for encrypted key storage.

QR codes on printed sheets are turned into links if `zbarimg` (package `zbar-tools`) is installed on the server, e.g. `apt-get install -y zbar-tools` in a Debian or Ubuntu based ILIAS container. A code next to a short reference such as "(§437 BGB)" turns that reference into a link; otherwise a link of its own takes the place of the code. Without `zbarimg`, QR codes stay pictures.

**AI page plan (trial).** Under **Konfigurieren → KI-Verbindung**, "PDF-Import mit KI-Seitenplan (Versuch)" replaces the AI text cleanup for PDFs with a text layer: the AI sees every page as an image and only decides the structure (reading order, tasks, boxes, lists, tables, margin notes); the wording is taken unchanged from the PDF. Each import then costs one additional AI request with page images. Scanned pages and text inside pictures are read by OCR with word positions and planned the same way. The page plan can use its own model (e.g. a larger one than the general model); model names are suggested from the AI service's model list. For diagnosis, the last page plan (text pieces, AI answer, resulting blocks) is kept in the ILIAS data directory and can be viewed from the same settings tab. The rules of the import are listed in [docs/IMPORT_RULES.md](docs/IMPORT_RULES.md).

## AI connection and prompts

The administration offers OpenAI or any service with an OpenAI-compatible chat interface (for example EU-hosted or school-operated models), the model, and the encrypted key. Each function has its own editable prompt: design rules for learning pages, import, the three views, making pages interactive, the review of proposals, and the learner chat.

## License

GNU General Public License version 3 or later (GPL-3.0-or-later). See [LICENSE](LICENSE).
