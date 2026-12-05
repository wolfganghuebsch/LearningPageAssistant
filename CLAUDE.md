# LearningPageAssistant (ILIAS 10 plugin, id xlpa)

Imports PDF/Word worksheets into ILIAS learning pages and optimises them with AI.

## Working rules
- Code and prompts are strictly separate. Every instruction to the AI lives in the prompt store (database, editable in the plugin administration). No word lists in code; code only protects against content loss.
- What the plugin knows about AI services and their models (providers, addresses, which models read images, give JSON, take an effort, are hidden) lives in the catalog, tab "KI-Modelle" (`ilLearningPageAssistantAiCatalog`, key `ai_catalog` of the prompt files), not in code.
- No redundancy. The pattern page dictates the structure, the prompts follow it.
- Discuss concept changes with the user before making them. The automatic choice of page plan and pattern page stays.
- Nothing that works may break. Prove each change on the test collection before and after.
- A prompt change in the shipped files `prompts/prompts_<lang>.json` needs a database step in `sql/dbupdate.php` (`ilLearningPageAssistantPromptSeed::reword()` and friends) plus a version bump in `plugin.php`, otherwise existing installations never get it.
- The JSON files contain everything the administration holds: prompts, chains, texts, school prompts, levels, page plans, checks and both pattern pages with their pictures. Admin → Info → "Prompts exportieren" gives the current state; Admin → Prompts → "Mitgelieferte Prompts importieren" applies the files.
- The user writes German; answer in German.

## Environment (tuxedo1)
- ILIAS 10 runs in Docker (`docker ps`, image srsolutions/ilias:10, ILIAS at /var/www/html in the container). This folder is bind-mounted into the container, so changes are live.
- ILIAS data: /media/d/kivinet/opt/iliasdata. It also holds pupils' submissions: use teachers' worksheets only.
- This is a backup system, not the live school ILIAS.
- Commands in the container that need root (composer, apt) run with `docker exec` without `-u`; files of this folder belong to www-data (`sudo -u www-data` for git).
- PDF tools needed in the container: poppler-utils, tesseract-ocr (+deu, eng), zbar-tools, Imagick (Admin → Info shows what is missing).
- Git: one branch, `main` on github.com/wolfganghuebsch/LearningPageAssistant. Pull before working, push after each finished step; unfinished work goes on a branch of its own and back into `main` when it is done.

## Testing
- `php tests/...` is not set up here; the offline harness lived elsewhere. Syntax check every changed PHP file with `php -l` (in the container).
- Import test without creating pages (admin only, see `classes/class.ilLearningPageAssistantImportTest.php`): POST to the workspace endpoint (`document.body.dataset.config` of the workspace page: `endpoint`, `csrf`, `refId`) with
  - `{action: "import_test_list", contextRef}` → PDFs in the folder `testsammlung/` of the plugin, or with `containerRef` the PDF file objects below that repository node;
  - `{action: "import_test", contextRef, file}` or `{..., iliasRef}` → imports like the workspace (page plan of the AI) and compares with the original (coverage of words, headings, tables, pictures). Reports go to `<ILIAS data dir>/xlpa_importtest/`.
- The last page plan of a real import is kept in `<ILIAS data dir>/xlpa_last_page_plan.json`.

## Open work (PDF import)
- A: the most prominent line is the title; "Thema: …" lines are head information, not H1 (prompt `pdf_page_plan_prompt`).
- C: drawings (axis cross, diagrams, Word drawings) are lost; they should become a picture: a region type "figure" with a box, cropped from the page rendering (today `Pdf::figureCrops()` only on scanned pages). Prompt + code, docs/IMPORT_RULES.md rule P-9.
- Done: tables split by a page break are joined again; bold marks leave headings.
- Later: Word → PDF via LibreOffice so that both formats take one import path; findings: Du/Sie mixed, task line as heading outside the box, grey table header, stray "·" button.
- Goal of the user: import many real worksheets, compare with the originals, improve prompts and code until the import matches.
