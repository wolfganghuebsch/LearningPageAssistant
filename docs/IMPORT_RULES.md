# Import and layout rules

This is the rulebook of the Learning Page Assistant for turning a PDF or Word file into an ILIAS learning page,
and for keeping a page sound when the AI revises it. It lists rules, not cases: every rule is stated in terms
of the geometry and structure of a document (position, size, lines, repetition, order), never in terms of a
particular subject, wording or file.

Status: **implemented** rules are in the code; **prompt** rules are instructions in the prompt sets (tab
Prompts of the administration) and not enforced by the code; **planned** rules are agreed but not built yet.

## Principles

- **P1 Geometry before content.** A rule decides by where something is, how large it is, how often it recurs
  and how it is framed – not by which words it contains. Patterns of wording are allowed only where the
  wording itself is the structure (a list marker, a number, a superscript). The code holds no words of any
  language: what needs words to be recognised (a task, a solution, a building block) is recognised by the AI,
  or by the texts the plugin itself wrote on the page.
- **P2 Faithful first.** The import transfers what the file says. It removes print artefacts and repairs what
  the extraction broke; it does not shorten, add or rephrase. Design changes belong to the optimisation.
- **P3 The code guards against loss, the prompts design.** The plugin enforces after the AI step that nothing
  of the source gets lost or changes its substance (completeness, order of the source, materials verbatim,
  building blocks only add). How the page looks – boxes, headings, placement, task numbers – is a prompt rule;
  the code does not correct the AI there.
- **P4 One rule, every document.** A rule is accepted only if it improves the document it was written for
  and changes no other document of the test collection for the worse (see *Verification*).
- **P5 When in doubt, keep.** If a rule cannot decide, the content stays as extracted.

## A Print artefacts

- **A1 Running lines** (implemented). A line in the top or bottom margin of the page that recurs on two or
  more pages is a running head or foot. On three or more pages no copy stays; on two pages the first copy may
  stay as the document title.
- **A2 Margin labels** (implemented). A rotated label or a line in capitals that recurs on three or more pages
  is a print mark.
- **A3 Form fields** (implemented for PDFs by position; prompt otherwise). A short label followed by a colon and
  an empty field on the same baseline in the header area is a form field of the printed sheet and goes. Other
  form lines and the head of a worksheet are left to the AI (page_guidelines_prompt).
- **A4 Page numbers and contact lines** (implemented). A line that is only a page number, or only contact data
  with a few words, is a print artefact wherever it stands.
- **A5 Repeated images** (implemented). An image that recurs on several pages is decoration unless it is small
  and square enough to be a symbol; a wide repeated image is always decoration.
- **A6 Tiny images** (implemented). Images below a minimum size (arrows, bullets, icons) are decoration.
- **A7 Machine-readable codes** (implemented, needs zbarimg from zbar-tools on the server). Every picture is
  checked for a QR code. A code that holds a web address becomes a link: on the short reference in brackets at
  the end of one of the paragraphs just before it ("(§437 BGB)" becomes a link to the law), otherwise a link of
  its own where the code stood. The picture of the code goes. A code that cannot be read stays as a picture.

## B Text flow

- **B1 Paragraphs by spacing** (implemented). A gap between lines clearly larger than the usual line gap of the
  page starts a new paragraph.
- **B2 Broken sentences** (implemented). A paragraph that stops in the middle of a sentence continues in the
  next one when that one starts in lower case or the first ends in a hyphen; the parts are joined, hyphenation
  removed.
- **B3 Broken answer lines** (implemented). Short pieces after a line with a tick box are the rest of that line.
- **B4 Heading run into text** (prompt). A short title the PDF ran into the text that follows is made a heading
  by the AI; the code no longer splits it by the words of a reference.
- **B5 Super- and subscripts** (implemented). Raised or lowered glyphs keep their position as ^{…} and _{…};
  a raised small "o" or zero directly after a number before a temperature unit is the degree sign.
- **B6 Scanned pages** (implemented). A page covered by one picture, or with almost no text, is a scan: the
  text is recognised anew, drawings are cut out of the picture, and the page picture itself is dropped when it
  would only repeat the text.
- **B7 Lead-in labels** (implemented). A short label on a line of its own that ends in a colon (at most five
  words) is joined to the paragraph below it when that paragraph is a sentence of at least six words, so that a
  term and its explanation stay one block. Labels before a list, table, picture or short title line stay on
  their own.

## C Tables

- **C1 Tables by position** (implemented). Two or more consecutive lines that start in the same two or more
  column positions, with short cells, form a table. A line running across the columns ends it.
- **C2 Wrapped rows** (implemented). Rows in which most filled cells merely continue the cells above are joined
  with them.
- **C3 Rows set apart** (implemented). Lines below a table that continue its first column (the next row
  numbers) are further rows of that table.
- **C4 Header row** (implemented). A first row of short labels without figures (a leading entry number
  allowed) is the header row.
- **C5 Title as header** (implemented). A table without header row, directly below a short title of its own,
  gets that title as a header row across all columns.
- **C6 Table or layout columns** (implemented through D1). Side-by-side text is a table only if its columns are
  of comparable weight. A wide column of running text beside a narrow column with few short entries is a main
  column with a margin column (see D1), not a table.
- **C7 One table, one place** (implemented). A table that the AI also writes out as text lines is kept once,
  as a table.

## D Layout regions

- **D1 Margin column** (implemented). A page with at least six lines of running text (lines starting in the left
  third, spanning at least 45 % of the page width, without a column gap inside) may have a margin column. A line
  is a margin note if it starts at the right edge of the running text or beyond (it may reach up to 15 pt into
  the column, as justified lines elsewhere run further right) and in the right part of the page, has
  at most four words, stands beside a line of running text, and lies outside the header and footer area; a
  short line directly below a note continues it. Margin notes are taken out before tables and paragraphs are
  formed and are attached in brackets to the paragraph beside them (or the nearest one above). Images in the
  margin follow the paragraph above them (E1).
- **D2 Framed areas** (planned). Text enclosed by a drawn rectangle belongs together and becomes one box;
  its paragraphs are not split into single boxes.
- **D3 Frames side by side** (planned). Two or more framed areas next to each other become separate boxes,
  one after the other, each with its own continuous text – not a table with one row per text line.
- **D4 Reading order** (implemented for columns of text, planned for D1–D3). The main column is read first;
  margin notes and boxes are placed with the paragraph they stand beside.

## E Images

- **E1 Images with their text** (implemented). Images, text inside images and rotated labels are placed after
  the paragraph above them; a caption printed below its figure is placed directly with the figure.
- **E2 Same picture twice** (implemented). Of identical pixel data, the later copy stays (see F1).

## F Worksheet and solution sheet

- **F1 Repeated content** (implemented). When passages of at least 30 characters recur later in the document
  (identical, or as the start of a longer passage), the earlier copies and the lines that follow them in the same
  order go; the later copies, which stand with the solution, stay. A single recurring passage is a repetition in
  the text, not a worksheet followed by its solution sheet: the rule needs at least two.
- **F2 Solutions** (implemented). On the later copy, what the earlier one did not have is solution text. A
  passage that starts with the task and continues with the answer is split there. Solution text is placed in a
  closed accordion directly after its task.
- **F3 Nested solutions** (implemented). An accordion entry whose only content is another single-entry
  accordion is flattened.

## G Structure after the AI step

- **G1 Source order** (implemented). Text taken from the source keeps the order of the source; headings,
  tables, images and added text keep their places.
- **G2 Lists and tasks** (prompt). Whether numbered entries are a list or tasks, the AI decides; a task stands in
  its own task box.
- **G3 Lists stay whole** (implemented). A list is never cut into separate highlighted boxes.
- **G4 Completeness** (implemented). Source text the AI left out is put back where it belongs; a source
  heading comes back as a heading.
- **G5 Unique element ids** (implemented). Before saving, a duplicated element is removed if identical, or gets
  an id of its own if it differs.
- **G6 One box, not many** (implemented). Text blocks of the same box style in a row share one box. Tasks are
  the exception: each task block of the AI is a box of its own (T4).

## H Optimisation guards

- **H1 Additions only** (implemented). Building blocks only add; the page itself stays as it was.
- **H2 Base views do not add exercises** (implemented). The base perspectives restructure existing content;
  questions, hints, self-tests, flashcards and glossaries come only from building blocks.
- **H2a No invented text** (implemented). In the base views and the automatic mode, a new text that is not mostly
  the page's own wording may only be a short transition (at most two sentences, 45 words, no box for tasks). New
  tasks, forms with blanks and new overviews of "label: value" lines are removed; building blocks the teacher
  chose are not affected.
- **H2b Faithful rewording** (implemented). A reworded paragraph keeps at least 80 % of the longer words of its
  original, every number and every reference with a number ("LS 3", "§ 437", "56.2") and about its length;
  otherwise the original wording stays. The number of a task at the start of a line does not count (T5).
- **H3 Placement** (prompt). Self-tests stand at the end of their section, behind its tasks and solutions;
  flashcards and glossary at the end of the page; the additional task for fast learners at the end of the
  page before flashcards and glossary (format prompts of the building blocks).
- **H4 Materials verbatim** (implemented). Numbered materials (M1, M2, …) and their text, up to the next section
  heading, task box or transition, stay word for word.
- **H5 Pattern page** (implemented). The school's pattern page goes along with every optimisation as a
  template for the design, never for the content.

## T Tasks

A task is one unit: the work order, everything that belongs to it, and its solution.

- **T1 Anchor** (implemented). A task starts at a work order: a block the AI step marked as a task (box
  Interaction). The code reads no task labels.
- **T2 Membership** (implemented). The task takes along what directly follows it and belongs to it:
  sub-tasks "a) …", entries of a list it announces (text ending in a colon, or a numbered run that
  continues), tables, answer placeholders, writing lines and sentence starters. A picture belongs to it only
  when more of the task follows the picture. A heading, a solution, the next work order or other running text
  ends the task.
- **T3 Layout features** (partly implemented). Kept with the task: sub-tasks, lists, tables to fill in,
  pictures. Planned: frames drawn around a task and material set side by side (needs the drawn lines of the
  PDF, which the text reader does not supply).
- **T4 One box per task** (implemented). Each task becomes one ILIAS task box (style Interaction) holding
  its text, tables and pictures; its solution follows directly as a closed accordion.
- **T5 No typed task numbers** (prompt, once in page_guidelines_prompt). Task numbers and task labels go,
  because the box order already shows the sequence and numbers break when tasks are moved; references to a
  task name its heading. Sub-task letters (a), b)) and the numbers of materials (M1, M2) stay. The loss check
  does not count a task number as lost content.
- **T6 Tasks stay whole** (implemented). The AI may reword a task but not merge two tasks into one box or
  cut one task into several boxes; a task box with a table or picture can only be kept or moved. Tasks
  without a number are recognised by their box and wording, e.g. when one becomes an ILIAS question.

## P Page plan (trial)

An alternative import for PDFs, switched on in the administration. It replaces the text cleanup by the AI, for
text PDFs as well as for scans (see P-9).

- **P-1 The AI sees the page.** Every page goes to the AI as a picture, together with its text cut into small
  numbered pieces (a line is cut at column gaps, so a piece belongs to one column, box or cell) and the position
  of every piece and picture.
- **P-2 The AI plans, it does not write.** It returns regions in reading order – heading, paragraph, list (one
  entry per item), table (rows and cells), picture, margin note (with the region it belongs to), solution, and
  print decoration to leave out – and marks which regions form one task and which stand in a box. It returns
  piece numbers only.
- **P-3 The wording comes from the PDF.** The page is built from the pieces word for word; words divided at the
  line end are joined again. A piece used twice counts once.
- **P-4 Nothing gets lost.** Pieces the plan leaves out come back after the piece that precedes them; pictures
  the plan leaves out follow the text above them. If the plan leaves out much of the page, it is rejected.
- **P-5 The page is built around its tasks.** Every region has a role: intro, material, work order, sub-task,
  answer area, solution. The page keeps the order of the sheet; the parts of a task stay together in the order
  own material, task box (work order, sub-tasks, area to fill in), solution. Material is not moved ahead of
  other content: in a trial, moving shared material before the first task put an appendix above the situation.
- **P-5a Margin references.** A short piece in the margin beside a paragraph goes to the paragraph's end in
  brackets; a longer text beside the running text is a box of its own, not a bracketed note.
- **P-6 Smoothed work orders.** The AI may smooth the wording of work orders and sub-tasks (punctuation,
  grammar, clearer word order). The smoothed text is used only if it keeps at least 80 % of the longer words
  and every number and has about the same length; otherwise the original stays. Material is never reworded.
- **P-8 Spelling.** The AI names clearly misspelt single words. A word is corrected only where it stands as a
  whole word and only if the correction changes at most two letters (or a fifth of a long word), so no word is
  exchanged for another. Every correction is reported to the teacher.
- **P-9 Scans and text in pictures.** Pages that are scans, pages with little text and pages where pictures
  cover at least 15 % are also recognised by OCR, with the position of every word; words that lie on text the PDF
  already has are left out. These pieces are marked for the AI as recognised text. For text inside a picture the
  AI decides: a diagram whose meaning lies in its arrangement stays a picture, a text box or list becomes text.
  On scanned pages the drawings are cut out as pictures with their position; the page picture itself is not used.
  Drawings that the PDF draws with lines and shapes have no picture of the file: the AI marks them as region
  "figure" with their page and frame in percent of the page, and the plugin cuts them out of the rendered page.
  Whether something is a drawing, decoration or a table is decided by the AI alone (prompt `pdf_page_plan_prompt`);
  the exact edge comes from the page. Blank edges are taken in. Then, until nothing changes any more: a line that
  runs over the edge is followed until it ends, and words and pictures that the plan gave to no other region and
  that lie in or at the frame join the drawing (a word no farther off than its own line height, a picture where it
  touches the frame), such as dimensions, axis labels and part names that do not touch the lines. The frame never
  grows into what the plan gave to another region: a line of text or a picture of another region, a table or a
  region in a box as a whole, another drawing; a line that leads there (to a table grid, a writing line, a task box)
  is cut off at that border. There is no limit in pixels or percent; the import test reports per drawing the frame
  of the AI and the fitted frame in pt and how much the area grew (`figureFrames`). Labels inside the frame are shown by the picture,
  labels outside it come back as text (P-4). The PDF is kept in the data directory until the plan is built and
  removed then; copies older than an hour are removed with the next import.
  The frame is fitted while the page is built, so the words inside the fitted frame that the plan gave to no other
  region (labels of the drawing, words it left out) are shown by the picture and not once more as text; they go into
  the alternative text of the picture in reading order, after an alternative text the picture already has, so that
  screen readers and search keep them. Words of another region never lie inside the frame.
  A picture of the PDF whose frame lies wholly inside the fitted frame of a drawing is part of the cut-out and is not
  shown a second time (pure geometry, nothing is lost). If the drawing cannot be cut out, the frame of the AI applies
  and the pictures inside it come back instead.
- **P-7 After the plan** the rules of T (task boxes) and G6 apply as for every import.

## Verification

Every change to these rules is checked against a local test collection of real worksheets before it goes into
the plugin:

1. The extraction of every document is written to a text outline (one line per block: kind and beginning of
   the text) with the current rules – the baseline.
2. The changed rules produce a second outline.
3. The two are compared document by document. The change is accepted only if the target document improves and
   no other document gets worse (P4). Differences in other documents are reviewed one by one.

The test documents belong to their authors and are not part of this repository; each school keeps its own
collection.
