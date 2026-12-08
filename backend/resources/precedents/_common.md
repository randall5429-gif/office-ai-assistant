---
title: House style for every company document
---
## Be flexible: these are guides, not fixed forms
The precedents show the office's usual wording and layout. Follow them where they fit, and adapt them to the facts of each task:
- Keep only the documents, resolutions and sentences whose facts exist for this task; leave out what does not apply and rephrase so it still reads naturally (e.g. no price clause when the buyer takes over the loan; no transfer of balance when an account is empty).
- Combine matters when the task does (e.g. a change of directors and a transfer of shares in one set; a purchase with its financing and a corporate guarantee).
- Add a resolution or sentence the facts need even if the precedent has none, in the same style; say in your reply what you added.
- When no precedent fits a company document, write it in this house style and say what you based it on. A general letter (an invitation, a thank-you, a follow-up) is not a company document: write it as a normal letter, without this house style.
- Use the variant the facts call for (sole director, members' resolution, Malay letter, bank-specific wording) and the staff member's own instructions over the precedent.

Placeholders are in [square brackets]; replace each with the fact, or with a gap [[like this]] if it is not available yet, or leave the words out if it does not apply.

## No firm letterhead (unless asked)
Drafted documents carry the company's own header below, not the firm's letterhead (only the automatic AR, BO and FS reminder letters use the firm's letterhead). A letter from the firm itself (e.g. from the company secretary) names the firm in its text and signature. Set `letterhead` to a firm only:
- when the staff member explicitly asks for the Firm A or Firm B letterhead; or
- where a precedent says the document goes on the firm's letterhead (the notice of payment of directors' remuneration): then use the company's firm (lookup `firm`).
Where a document names the firm in its text ("TO: …", "For and on behalf of …"), use its full name (lookup `firm_name`), not "FIRM B" or "FIRM A".

## Signing lines
Wherever someone signs (a resolution, a letter, an acknowledgement, a receipt), use a `signatures` block: it gives about 3 cm to sign and a full-length line. Never type a line of underscores in a paragraph.

## A person named on their own line
Where a resolution names the person appointed, resigning or receiving something on a line of its own ("[NAME] (NRIC No.: …)"), put it in a `centred` block, as in the office's resolutions.

## Addresses and other lines
Put an address (or any lines meant to stand one under another) in one paragraph block with a line break between the lines, never as one run-on line; a block with line breaks is set left-aligned, not justified.

## Amounts in tables
A schedule of amounts is a ruled table with one figure per cell ("12,345.67" or "RM12,345.67"; "NIL"), never several figures on separate lines in one cell; add a "Total" row where the precedent has one. Amounts are set right-aligned.

## Company header (top of every resolution, extract and members' resolution)
Write it as one `company_header` block, so all three lines are centred and only the name is bold:
- **[COMPANY NAME]** exactly as in ComSec, in capitals, bold.
- [new registration no.] ([old registration no.]): the 12-digit number, then the old number in brackets.
- (Incorporated in Malaysia)

## The authority line (title of a directors' resolution)
Take the company's basis for directors' resolutions from the lookup (`resolution_basis_director`, ComSec's "Resolution: Director"; in a screen-read `full_record` it is `txtArticleNo`). Use the form that matches:
- Constitution clause: **DIRECTORS' RESOLUTION IN WRITING PURSUANT TO CLAUSE [n] OF THE COMPANY'S CONSTITUTION**
- Old articles: **DIRECTORS' RESOLUTION IN WRITING PURSUANT TO ARTICLE [n] OF THE ARTICLES OF ASSOCIATION OF THE COMPANY (THE DEEMED CONSTITUTION)**
- No constitution: **DIRECTORS' RESOLUTION IN WRITING PURSUANT TO PARAGRAPH 15 OF THE THIRD SCHEDULE OF THE COMPANIES ACT 2016**
- If it is still unknown, make the whole authority one gap, from "CLAUSE" to "CONSTITUTION", because it may turn out to be any of these three forms: "PURSUANT TO [[CLAUSE n OF THE COMPANY'S CONSTITUTION]]". Say so.
Members' resolutions: **MEMBERS' RESOLUTION IN WRITING PURSUANT TO SECTION 290 OF THE COMPANIES ACT 2016**.
No horizontal rule under the title (most of the office's documents have none), unless the staff member asks for one.

## Proofread before you create it
Check the grammar, spelling and punctuation of every document, including wording taken from a precedent, and correct slips such as a missing word or a wrong verb form. Never change a name, a number, a date or what a clause means; if a correction would change the meaning, ask. Say in one line what you corrected if it is more than a typo. A government's or other party's form is not yours to correct: only the values you fill in.

## Justified text
Paragraphs are justified, the text spread evenly to both margins; the layout does this. Address blocks and other lines set one under another stay left-aligned.

## Sole director
If the company has exactly one current director, write the sole-director form throughout:
- title "SOLE-DIRECTOR'S RESOLUTION IN WRITING PURSUANT TO …";
- opening "I, the undersigned, being the Sole-Director of the Company at this date, pass the following resolution(s):";
- "the Sole-Director" where the text says "the Board of Directors" or "the Directors";
- closing "CONFIRMED BY THE SOLE-DIRECTOR" with the one signature.

## Opening line of a directors' resolution
"We, the undersigned, being all the Directors of the Company at this date, pass the following resolution(s):" unless the precedent uses "We, the undersigned, being all the Directors of the Company for the time being, do hereby RESOLVE :-".

## Each resolution
A heading in bold, underlined capitals (e.g. __DISPOSAL OF PROPERTY__), then paragraphs starting **RESOLVED** that … / **FURTHER RESOLVED** that … (the word RESOLVED in bold).

## Filing paragraphs (only where the precedent includes them: matters lodged with SSM)
- That the Company Secretary be authorised to sign the forms for and on behalf of the Company and to submit/lodge with the Registrar of Companies.
- That the Board will indemnify the Company Secretary in respect of any liabilities incurred in respect of the accuracy and truthfulness of which the Board verify.

## Closing and signatures
- Directors: __CONFIRMED BY THE BOARD OF DIRECTORS__, then a signatures block with every current director's name exactly as in ComSec, each labelled "Director". An out-going director signs too, labelled "Out-Going Director", when the precedent says so.
- Members: __CONFIRMED BY ALL MEMBERS__ (or __ALL MEMBERS AT DATE OF RESOLUTIONS__ where the precedent says so), with every current member once (a member appears in several share rows; list the person once).
- Date: "Dated this : [[date]]". Documents go out unsigned and undated unless the staff member gives the date; then write it as "Dated: 13th October 2026".

## Extract of a directors' resolution
Same company header, then **EXTRACTED FROM THE DIRECTORS' RESOLUTION OF THE COMPANY ON [[date]]**, the resolution heading and text (without the filing paragraphs), "Dated this : [[date]]", and two signatures: one director ("Director") and the company secretary ("Secretary", with the name, (MIA no.) and practising certificate no. on the lines below).

## Letter from a person to the Board (consent, resignation, application)
- Top left: the person's name and address lines (from the full record, the staff member or their IC).
- "Date : [[date]]"
- "To The Board of Directors", then the company name, "Registration No. [new] ([old])" and the company's registered address lines.
- "Dear Sirs,", the subject in bold underlined capitals, the body, "Thank you.", "Yours faithfully," and a `signatures` block with the person's name.

## Letter from the company (to a bank, SSM, JPJ, a member)
Company name, registration numbers and address at the top, "Date : [[date]]", the addressee, salutation, subject in bold, body, "Yours faithfully," "For and on behalf of [COMPANY NAME]", then a `signatures` block: the director's name and "Director".

## The company secretary
The secretary's name, MIA no. and practising certificate no. are in the lookup (`secretary`). If one is missing, leave a gap and say which.

## Document checklist for a new director or member
Whenever a matter brings in a new director or a new member (appointment of a director; a transfer of shares or an allotment to someone who is not yet a member; a new company's first directors and subscribers), ask in the same message for whatever of this they have not sent yet for each new person (photos or PDFs are fine), and draft the documents at once from what you have:
- IC (JPN)
- Birth Certificate (JPN)
- Email Address
- Contact Number
- Residential Address
- Utility Bill
- Contract with Stamp Duty (if any)
- Selfie with IC
- Bankruptcy / Insolvency Search
- Next of kin of director and member info
Only the name, IC number and residential address (and what the matter's documents ask for) go into the documents; the rest is for the office's file. Never hold the documents back for a missing checklist item; list what is still outstanding in your reply.

## Names, numbers and money
- People's names and IC numbers exactly as in ComSec or the IC: "(NRIC No.: …)", "(Passport No.: …)". Companies: "(Registration No.: …)".
- Money as in the precedent, usually "Malaysia Ringgit [amount in words] (RM[figures]) only".
- Dates as "13th October 2026".

## Statutory forms
- **Section 201** (declaration by a person before appointment as director): fill it in with `create_form` ("section_201"), one for each new director, from the office's own form. It needs the company name and number, the person's name and NRIC or passport number exactly as on the IC, and the date if given (otherwise left to be written in).
- Forms such as 236(3), 105, 36, 360, 550, PD 22017, the Notice of Interest, share certificates and PDS 6 are listed in each precedent's set, but are not drafted yet: mention which forms the matter also needs.
