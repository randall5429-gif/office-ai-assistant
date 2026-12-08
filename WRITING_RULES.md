# Writing rules — how drafted documents look

The presentation rules for the documents the assistant drafts (plan §3.5, §9). The wording of each matter is in the precedents (`backend/resources/precedents`, D-024) and the house style (`_common.md`); this file is about layout, letterheads, naming and copies. Decisions and reasons are in [DECISIONS.md](DECISIONS.md) (D-020, D-024–D-028).

The AR, BO and FS reminder letters are separate: fixed text with their own layout, matching ComSec's reminder letters ([REMINDERS.md](REMINDERS.md)).

## Page and text (D-027)

Measured from the office's own documents ("Current Procedure", 106 samples):

| | |
| --- | --- |
| Paper and margins | A4, 2.5 cm all round |
| Text | Arial 10 pt (PDF: Helvetica, same widths), single-spaced, a blank line between paragraphs, justified |
| Text with line breaks (addresses, lines one under another) | Left-aligned, never justified (Word stretches such lines) |
| Page numbers | "Page X of Y", centred at the bottom, counted within each document |

## Company documents

- **Company header** (top of resolutions, extracts, members' resolutions): centred; the company name bold and 12 pt; the registration number "<new> (<old>)" bold; "(Incorporated in Malaysia)" plain. A letter from the company may carry the address in it.
- **Title:** bold, centred, body size; no rule under it.
- **Headings:** bold (underlined where the precedent says), with the text straight after, no blank line.
- **A person named on their own line** ("NAME (NRIC No.: …)"): centred.
- **Closing:** "CONFIRMED BY THE BOARD OF DIRECTORS" (or MEMBERS) underlined, not bold.
- **Signatures:** two per row, each with a signing line and the person's lines below. The space to sign is about 2.5 cm from the text above to the line, as on the office's documents. The line before a signing block stays on the same page as it.
- **Signing every page (user, 2026-10-16):** a document that runs over more than one page has its signatories' signing lines (space to sign, line, name, designation; up to four side by side) at the foot of every page before the last, which has the signing block. In Word they are in the footer, shown by a field only while more pages follow; in the PDF the room is kept at the foot of each page.
- **Schedules of amounts:** a ruled table, one figure per cell; amounts and the "Total" label right-aligned.
- **Gaps:** information still missing is shown as **[description]**, highlighted yellow.

## Letterheads (D-024, D-027)

- **When:** drafted documents carry the company's header, not a firm's letterhead. A firm's letterhead is used only when the staff member asks for it, or where a precedent says so (the notice of payment of directors' remuneration, on the company's firm: Firm B for Ref No K-/L-/W-, otherwise Firm A).
- **Layout,** as on the office's letters: the logo on the left; the firm's name (16 pt bold) and registration number beside it, centred; the address, then phone (left) and email (right), in the footer of every page. Firm B uses a serif type.
- **Details** come from `config/reminders.php` (`firms`); the logos are in `backend/resources/letterheads`.

## Statutory forms (D-026)

Forms with prescribed wording are filled in on the office's own Word files (`backend/resources/forms`), not written by the assistant. So far: **Section 201** (paragraphs 4 and 5 and "Promoter" struck out, as on the office's form for a new director).

## Forms someone else made (D-030)

Government and bank forms are filled in on their own Word file, not rewritten: their layout, fonts, tables and headers stay exactly as they are. Only the filled text changes, in black; a value nobody has is a highlighted gap. They carry no DRAFT mark and no letterhead. Filled forms are named "<form> - <COMPANY>.docx", and a run's set "… (all forms).pdf" with "… (Word files).zip".

## Names of files (D-025)

- A document: "<document> - <COMPANY>", e.g. "Directors Resolution - Closure of Bank Account - ABC SDN. BHD.docx".
- A request's set: "<matter> - <COMPANY> (all documents).pdf" and "… (Word files).zip".
- Final copies: "<document> - <COMPANY> (Client's Copy).docx"; the set "… (final, all documents).pdf" and "… (final Word files).zip".

## Drafts and final copies (D-028)

1. **Draft:** every document is first sent marked **DRAFT** in red at the top right (a page header, not a Word watermark), as a Word file and a PDF. Staff check it and ask for changes; the assistant recreates the document complete.
2. **Final copy:** when staff ask for "the final copy", the agreed drafts are issued again without DRAFT, three times, marked in blue at the top right: **Secretary File**, **Client's Copy**, **Minutes Copy** (`config/documents.php`, `final_copies`). Nothing is rewritten. A document with a gap left is not issued.
3. **Delivery:** several documents from one request come as one message: all PDFs in one file (the documents' own PDFs joined, each with its own page numbers and marks; final copies set after set, so each set prints in one go) and all Word files in one zip. On WhatsApp this will be one message with those two attachments.
