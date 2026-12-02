# Import and layout rules

This is the rulebook of the Learning Page Assistant for turning a PDF or Word file into an ILIAS learning page,
and for keeping a page sound when the AI revises it. It lists rules, not cases: every rule is stated in terms
of the geometry and structure of a document (position, size, lines, repetition, order), never in terms of a
particular subject, wording or file.

Status: **implemented** rules are in the code; **planned** rules are agreed but not built yet.

## Principles

- **P1 Geometry before content.** A rule decides by where something is, how large it is, how often it recurs
  and how it is framed – not by which words it contains. Patterns of wording are allowed only where the
  wording itself is the structure (a list marker, a number, a superscript).
- **P2 Faithful first.** The import transfers what the file says. It removes print artefacts and repairs what
  the extraction broke; it does not shorten, add or rephrase. Design changes belong to the optimisation.
- **P3 The code guards, the AI proposes.** Whatever must always hold (order, completeness, structure) is
  enforced by the plugin after the AI step, not only asked for in a prompt.
- **P4 One rule, every document.** A rule is accepted only if it improves the document it was written for
  and changes no other document of the test collection for the worse (see *Verification*).
- **P5 When in doubt, keep.** If a rule cannot decide, the content stays as extracted.

## A Print artefacts

- **A1 Running lines** (implemented). A line in the top or bottom margin of the page that recurs on two or
  more pages is a running head or foot. On three or more pages no copy stays; on two pages the first copy may
  stay as the document title.
- **A2 Margin labels** (implemented). A rotated label or a line in capitals that recurs on three or more pages
  is a print mark.
- **A3 Form fields** (implemented). A short label followed by a colon and an empty field on the same baseline
  in the header area is a form field of the printed sheet and goes.
- **A4 Page numbers and contact lines** (implemented). A line that is only a page number, or only contact data
  with a few words, is a print artefact wherever it stands.
- **A5 Repeated images** (implemented). An image that recurs on several pages is decoration unless it is small
  and square enough to be a symbol; a wide repeated image is always decoration.
- **A6 Tiny images** (implemented). Images below a minimum size (arrows, bullets, icons) are decoration.
- **A7 Machine-readable codes** (planned). A small, square, high-contrast image with the regular pattern of a
  matrix code is not content for the screen; if its target can be read it becomes a link, otherwise it goes.

## B Text flow

- **B1 Paragraphs by spacing** (implemented). A gap between lines clearly larger than the usual line gap of the
  page starts a new paragraph.
- **B2 Broken sentences** (implemented). A paragraph that stops in the middle of a sentence continues in the
  next one when that one starts in lower case or the first ends in a hyphen; the parts are joined, hyphenation
  removed.
- **B3 Broken answer lines** (implemented). Short pieces after a line with a tick box are the rest of that line.
- **B4 Heading run into text** (implemented). A short title followed directly by a labelled reference on the
  same line is split into a heading and the text.
- **B5 Super- and subscripts** (implemented). Raised or lowered glyphs keep their position as ^{…} and _{…};
  a raised small "o" or zero directly after a number before a temperature unit is the degree sign.
- **B6 Scanned pages** (implemented). A page covered by one picture, or with almost no text, is a scan: the
  text is recognised anew, drawings are cut out of the picture, and the page picture itself is dropped when it
  would only repeat the text.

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
  is a margin note if it starts beyond the right edge of all running text and in the right part of the page, has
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
- **G2 Lists and tasks** (implemented). A run of consecutively numbered entries that ask nothing of the learner
  (no address, no question) is a list – also when its entries are full sentences. A numbered entry that
  addresses the learner is a task and stands in its own task box.
- **G3 Lists stay whole** (implemented). A list is never cut into separate highlighted boxes.
- **G4 Completeness** (implemented). Source text the AI left out is put back where it belongs; a source
  heading comes back as a heading.
- **G5 Unique element ids** (implemented). Before saving, a duplicated element is removed if identical, or gets
  an id of its own if it differs.

## H Optimisation guards

- **H1 Additions only** (implemented). Building blocks only add; the page itself stays as it was.
- **H2 Base views do not add exercises** (implemented). The base perspectives restructure existing content;
  questions, hints, self-tests, flashcards and glossaries come only from building blocks.
- **H3 Placement** (implemented). Self-tests stand at the end of their section, behind its tasks and solutions;
  flashcards and glossary at the end of the page; the additional task for fast learners at the end of the
  page before flashcards and glossary.
- **H4 Materials verbatim** (implemented). Numbered materials and their text stay word for word.
- **H5 Pattern page** (implemented). The school's pattern page goes along with every optimisation as a
  template for the design, never for the content.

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
