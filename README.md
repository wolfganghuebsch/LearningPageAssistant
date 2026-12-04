# Learning Page Assistant for ILIAS 10

Learning Page Assistant (Lernseiten-Assistent) is an ILIAS plugin for turning Word and PDF worksheets into editable learning-module pages. Teachers work in a chat next to the ILIAS learner preview and decide which changes to save.

## What it does

- Import DOCX and PDF into a learning-module page, including supported images, tables, lists and formulas. Scanned PDFs can be processed with OCR.
- Take the file from the computer, from the ILIAS repository ("Datei aus Magazin", a tree of the categories, courses, groups and folders the teacher may read) or from the ILIAS search ("Datei suchen"). Only PDF and Word files the teacher may read are offered.
- Review a page from the author or learner perspective, or apply school guidelines. Learner review offers light and thorough revisions.
- Use an administrator-managed sample page as a layout reference. The school presets can structure an existing worksheet or suggest content for missing fields such as the learning objective, working arrangement, scenario and task.
- Add activities from the chat, including self-check accordions, ILIAS questions, image-map questions, hints, flashcards, a glossary, a starter and a self-assessment checklist. Multiple activities can be selected and applied to one draft.
- Review the draft, restore omissions flagged by the plugin and save it from the workspace. An optional learner chat can be enabled by the administrator.

## Installation

The plugin ID is `xlpa`. The plugin directory must be named `LearningPageAssistant`.

1. In the ILIAS installation, clone this repository into `public/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/LearningPageAssistant`.
2. Run `composer dump-autoload` from the ILIAS root or use the equivalent step in your deployment.
3. In **Administration → Plugins**, install and activate **LearningPageAssistant**.
4. Open **Configure → AI connection** to configure your service, model and credentials. Use the **Prompts**, **Functions** (prompt chains), **Levels** and **Sample page** tabs to configure the workflow.

On an existing installation, run the ILIAS plugin update as needed and reload plugin languages after deploying changes to the language files.

## Server requirements

- ILIAS 10 with PHP cURL, DOM, mbstring and ZIP support.
- PDF processing uses Poppler (`pdfinfo`, `pdftotext`, `pdftoppm`, `pdfimages`, `pdftohtml`), Tesseract, Imagick, the `timeout` command and PHP `proc_open`. Tesseract needs the language packs set under **Configure → General** (default German and English, e.g. `deu+eng+fra` for French worksheets).
- Optional QR recognition uses `zbarimg` (Debian and Ubuntu package `zbar-tools`).
- Set `XLPA_CONFIG_KEY` to a 64-character hexadecimal value for encrypted API key storage (the older name `SCHULASSISTENZ_CONFIG_KEY` is still read).

The repository contains the plugin. ILIAS, the command-line tools and the configured AI service are supplied by the deployment.

On Debian or Ubuntu the command-line tools are installed with:

```sh
sudo apt-get update && sudo apt-get install -y poppler-utils tesseract-ocr tesseract-ocr-deu tesseract-ocr-eng zbar-tools
```

If ILIAS runs in Docker, put this command (without `sudo`) as a `RUN` line into the Dockerfile of the ILIAS image, so that the tools survive a rebuild of the container.

**Configure → Info** checks the server: it lists every program, OCR language pack and PHP extension the plugin needs, marks missing ones and shows the install command for exactly the missing packages.

## Prompts and backups

All prompts live in the ILIAS database, one prompt set per language (table `xlpa_prompt`): the plugin prompts, school prompts, target levels, page plans and checks. Users get the set of their ILIAS language. One language is the source language; if a text is missing in a user's language, the configured AI service translates it from the source language when it is first needed and stores it as "translated automatically". When a source text changes, its translations are marked as outdated until the administration translates them again. The administration edits each set separately (language bar above the tabs). The language files of the plugin contain only texts of the user interface.

Which texts go to the AI in which order is a prompt chain per function, arranged under **Functions** (table `xlpa_chain`): the code collects only the data and the switches of a run, never instructions of its own. The code also reads no words of any language: what a worksheet, a chat message or a part of a page is (a task, a solution, a building block) is recognised by the AI with prompts of the set, by the form of the document, or by the plugin's own texts. Design rules (where a self-test stands, how tasks look, that tasks carry no numbers) are prompts; the code only protects against loss of content.

Teachers do not copy prompts. The school's prompt of a button always applies; under "Meine Prompt-Texte" a teacher can add own sentences, which the chain appends after it (data element "Ergänzungen der Lehrkraft zum Prompt"), so later changes of the school reach every teacher. One exception is intended: when a teacher ticks single aspects under "Individuell optimieren", the instructions of those aspects take the place of the whole perspective prompt for that run. The rules for questions in accordions (self-tests, flashcards) stand once, in their own prompt. Target levels carry a key, so a level is found in every language even when sets are ordered differently.

A worksheet keeps its own language: the AI finds the language of every page on import or first edit, the prompt "Sprache der Lernseite" at the start of every chain that writes page content names it, and the texts the plugin itself puts on the page come from the prompt set of that language. A French worksheet stays French for a German teacher.

The files in [prompts](prompts) are an export of the prompt sets for this repository: the plugin writes them into the ILIAS data directory on every change, and the pre-push hook (`.githooks/pre-push`) copies them into the repository. The plugin does not read them while it works; an empty installation is filled from them once.

Under **Info** administrators can download and re-import a JSON backup of the prompt set of a language, including school prompts, checklists, target levels, page plans, checks, prompt assignments and supported general settings. AI connection credentials are excluded. The sample page and its media are managed separately in ILIAS. The [import rules](docs/IMPORT_RULES.md) describe how the plugin processes worksheets.

AI features send the relevant page or document content to the configured provider. PDF OCR and the optional PDF page plan can involve page images. Configure the service and learner access according to your institution’s requirements.

## License

Copyright © 2026 Wolfgang Hübsch and contributors.

Learning Page Assistant is distributed under the **GNU General Public License, version 3 or later** (SPDX: `GPL-3.0-or-later`). See [LICENSE](LICENSE). ILIAS and separately installed tools retain their own licenses.
