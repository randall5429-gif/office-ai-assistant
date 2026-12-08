---
title: Purchase of motor vehicle
group: Property, vehicles and assets
aliases: purchase of vehicle, purchase vehicle, buy vehicle, buy car, beli kenderaan, beli kereta, buy lorry, purchase lorry, purchase machinery, vehicle list, asset transfer, letter of sale, sell to company
summary: Directors' resolution to purchase a vehicle or machine and the seller's letter of sale, one for each when there is a list; the check list to send a client who gives only a list of vehicles.
---
## The set
1. Directors' resolution to purchase the vehicle (one per vehicle).
2. If the seller is a related business or a third party: the seller's letter of sale (one per vehicle).
3. If it is on a new hire purchase: the resolution in section 3 instead of section 1 (purchase and financing in one, the office's own form). If the seller's hire purchase is still running, the company takes over the loan repayment: section 4 instead. A hire purchase with only a financier's facility and a corporate guarantee is the hire-purchase precedent.
4. When a client gives only a list of vehicles: first, a check list for the client (see below).

Section 3 and the price wording come from the office's own sample. Sections 1, 2 and 4 are drawn from it and from the disposal and property resolutions: the office has no sample for a vehicle bought outright, a letter of sale or a take-over of a hire purchase yet. If this is the first time they are used for a request, say so in one line so the staff member checks the wording.

## What you need
- Stored copy: company, every current director, resolution clause.
- The vehicle: **make, model and registration no. as on its registration certificate**, e.g. "Toyota Hilux (ABC1234)", not the list's shorthand ("ABC1234 Hilux"); engine and chassis no. if given. Until the certificate is seen this is a gap: never add a make yourself. How many units: "one (1) unit" unless the item says otherwise ("two (2) units").
- The seller: name and NRIC, or company name and registration no. A business with a trading licence: its licence no., owner and manager, from the licence.
- A third party is an outsider. What it gives depends on what it is: a **sole proprietor** gives its trading licence; a **company** gives an invoice; an individual gives a copy of their IC (the office's check list for a secondhand vehicle).
- The price: the invoice's total amount from an outside seller or a third-party company; the **selling price** from a related business or any other third party. **Never use the Cost column of a vehicle list as the price**: a machine bought for 100,000 may be sold for 10,000 years later. Without the price, leave a gap.
- The proforma invoice number when there is one (it goes in the heading).
- On a new hire purchase: the financier's offer letter or agreement (financier, agreement no., agreement date, loan amount, hire period, instalments, insurance, total to repay).
- A hire purchase still running: whether the company will continue to pay (Yes / No), and if yes: the balance of the loan and the months left, which bank and branch, the monthly payment and the reference no. (the office's list).
- For what to collect from the client for one vehicle, see the check list "Purchase of motor vehicle" in `office-checklists`.

## A client's vehicle list
A client may give only a list (fixed assets with cost, seller and HP columns). The office has little time for these jobs, so the client prepares everything at one go:
**First, `mail_merge` `prepare` with the list's rows, then `checklist`** (when the staff member asks for a check list or sends the list without the details): `shared_by` "seller", `shared_fields` ["seller_id", "seller_address", "owner"], `context` ["item", "cost_on_list", "financier"], `ask_fields` as below, and no `extra_columns`: the boxes are bigger without them, and the box for the make, model and registration no. shows the certificate was seen, and `group_titles` for each seller group. The backend makes the tables and staff fill it in and send it back. Keep every row as written, numbered by section (P1 for Plant & Machinery 1, M1, L1). In `needs` and `questions`:
- What we need, numbered: the registration card of every item that has one, with its make, model and registration no. copied into the box; the trading licence of each related business (licence number, owner, manager); the selling price of every item from a related business or third party, which may be lower than the cost on the list; the offer letter and invoice from each outside seller, showing the total amount; the hire purchase offer letter or agreement of each item on a new hire purchase (agreement no. and date, loan amount, hire period, instalments, insurance, total to repay); for each third party (an outsider), its full name and contact number, with its trading licence if a sole proprietor, an invoice if a company, or a copy of the IC if an individual.
- The groups: **outside sellers** (a named company), **each related business** ("Asset transfer from …"; these share one owner), **the rows of a related business whose hire purchase is still running** ("HP still ongoing") and **third parties** ("Purchases used vehicle from 3rd party"). Keep a row's list details as row fields (`cost_on_list`, `financier`) so they can be shown.
- Check the row count against the list and say the count per group in your reply.
- `questions`: open points for the client to answer: for transfers between the owner's businesses, **whether any consideration happened: was money paid, or did the owner increase share capital instead?** Also a row that looks unusual, if the office cannot say ("P39 …: your list says "…". Do you want a letter for this item?"). Do not decide these yourself. Tell the staff member which rows you asked about.
- `ask_fields` (the office's list): for the group of rows with a hire purchase still running, `continue_paying` "Will continue to pay? (Yes / No)"; for the third-party group, `seller_type` "Sole proprietor, company or individual".
- **Settled by the office, so not asked:** a third-party company that gives an invoice needs no letter of sale; the letters carry the date in the list's remarks; the owner on the trading licence signs the letter of sale. A hire purchase already settled gets a letter like any other item, as section 1.
- **When the check list comes back,** act on `row_answers`: `continue_paying` "No": `update` those rows with `financier` and `hp_takeover` "-", so they get section 1. `seller_type` "Company": `update` those rows to `group` "third_party_company", so they get no letter of sale. Say how many of each.

**Then, when the details are back,** the letters: a purchase resolution for every row, and a letter of sale for every row whose seller is a related business or a third party.
- Only the rows they ask for. If they say "each car" on a list with sections or with rows that are not vehicles, ask once which sections.
- A seller, price or licence detail not yet provided is a gap. Do not use whoever paid as the seller.
- The date: from the list's remarks when it gives one (e.g. "Date : 01 January 2026"), for both the resolution and the letter of sale. Say that you took it from there.
- Which resolution a row gets: no financier: section 1 (`unless_field` "financier"). A new hire purchase: section 3 (`only_if_field` "financier", `unless_field` "hp_takeover"). A hire purchase still running ("HP still ongoing"): section 4 (`only_if_field` "hp_takeover"), with `hp_takeover` "yes" on the row until the client says they will not continue to pay. Leave `financier` empty, not "-", when there is none. Say how many rows get each. A hire purchase already settled is not taken over: if its row is unusual, ask.
- Use `mail_merge`, not `create_document` for each. Write the purchase resolution once for all rows, and the letter of sale once with `for_groups` ["related", "third_party"]. Each row: `ref` (P1, M1, L1), `group` ("outside", "related" or "third_party"), `item` (as on the list, to identify the row), `description` (make, model and registration no. per the certificate; `gap:Make, model and reg. no. per registration card`), `quantity` ("one (1) unit", or as the item says), `asset_type` ("motor vehicle", "lorry" or "plant and machinery", from the list's section), `seller`, `seller_id` (licence no., NRIC or company no.), `seller_address`, `owner` (from the trading licence), `price`, `date`, `pi_no`, on a new hire purchase `financier`, `agreement_no`, `agreement_date`, `loan_amount`, `hire_period`, and on a take-over `financier`, `hp_takeover`, `bank_branch`, `reference_no`, `outstanding_balance`, `remaining_period`, `monthly_instalment`. Copy the row's text as on the list; leave out what is not known, so it becomes a gap.
- `prepare` first; the staff member checks the samples and the table of rows. `run` when they approve. When the client's details come back, `update` only the changed fields by ref, then `run` again. `final` when they ask for final copies: it issues the rows with nothing missing.

## 1. Directors' resolution
Title: DIRECTORS' RESOLUTION IN WRITING MADE PURSUANT TO [authority] (one of the three forms in the house style, from ComSec; the sole-director form when there is one director).
Opening: "We, the undersigned, being all the Directors of the Company at this date, pass the following resolution(s):" (sole director: "I, the undersigned, being the Sole-Director of the Company at this date, pass the following resolution(s):")
"The Company intends to purchase one (1) unit of [make and model] ([registration no.]) from [seller]. (Vehicle details refer to JPJ Registration Card)" The JPJ sentence is in every resolution. With engine and chassis no. when given: "[make] / [model] / [engine no.] / [chassis no.] ([registration no.])". A company seller: its name and "(Registration No.: …)"; a person: "(NRIC No.: …)".
__PURCHASE OF [ASSET TYPE]__ (with the proforma invoice when there is one: __PURCHASE OF [ASSET TYPE] (PI NO.: [no.])__)
**RESOLVED** that the Board of Directors hereby unanimously agrees to purchase one (1) unit of [asset type] as above mentioned from [seller] at full sum of Ringgit Malaysia [amount in words] Only (RM[price]). (Sole director: "the Sole-Director hereby agrees". In a merge: "Ringgit Malaysia {price|words} Only (RM{price|money})".)
**FURTHER RESOLVED** that any one of the directors be hereby authorized to execute any relevant documents pertaining to the above purchase that may be required by the relevant authority/authorities for and on behalf of the Company. (Sole director: "that the Sole-Director be hereby authorized …". Or name one director if the staff member says who signs.)
CONFIRMED BY THE BOARD OF DIRECTORS, every director (or CONFIRMED BY THE SOLE-DIRECTOR). "Dated: [date]" (the date given, otherwise today's, and say so).

**[asset type]** depends on what the item is: "motor vehicle", "lorry" or "plant and machinery", from the list's section. In a merge it is the row field `asset_type`: "__PURCHASE OF {asset_type|upper}__" and "one (1) unit of {asset_type}".

**If the price was not paid in money** (the client's answer to the check list's question): do not write a sum in RM as if paid. Say what the answer means for these letters and ask how to word them; an increase in share capital is the allotment-of-shares matter.

## 2. Letter of sale (letter from the seller to the buyer)
From a related business or a third party to the company buying.
- Top left: the seller's name in bold; "Licence No.: [licence no.]" for a business, or the NRIC or company no.; the address.
- "Date : [date]"
- "The Board of Directors", then the buyer's name, "Registration No. [new] ([old])" and its registered address.
- "Dear Sirs,"; the subject __SALE OF [ASSET TYPE]__
- "We hereby agree to sell one (1) unit of [make and model] ([registration no.]) to [buyer] (Registration No.: [new]) at full sum of Ringgit Malaysia [amount in words] Only (RM[selling price])." (A person: "I, [name] (NRIC No.: [NRIC]), hereby agree to sell ...")
- "Thank you." "Yours faithfully," and a `signatures` block: the owner named on the trading licence, labelled "Owner"; or the person selling, labelled "Seller".

## 3. Purchase on hire purchase (one resolution; the office's own form)
Title, company header and opening as in section 1, with the sole-director form when there is one director.
"The Company had entered into a Hire Purchase Agreement with [financier] for the financing of [asset type]."
"The Company intends to purchase one (1) unit of [make and model] ([registration no.]) from [seller] ([seller's registration no.]). (Vehicle details refer to JPJ Registration Card)"
__PURCHASE OF [ASSET TYPE] (PI NO.: [no.])__ (leave out the PI part when there is none)
**RESOLVED** that the Board of Directors hereby unanimously agrees to purchase one (1) unit of [asset type] as above mentioned from [seller] at full sum of Ringgit Malaysia [amount in words] Only (RM[price]). (Sole director: "the Sole-Director hereby agrees".)
__HIRE PURCHASE FACILITIES FROM [FINANCIER] ([agreement no.])__
**RESOLVED** that the Company do and hereby activate and give full effect to the terms and conditions of the hire purchase agreement dated [agreement date] entered into with [financier].
"Details of Financing : [make and model] ([registration no.])", then a `details` block: "1. Loan Amount" RM[loan amount]; "2. Hire Period" [n] months.
**FURTHER RESOLVED** that any one of the directors be hereby authorized to sign relevant documents pertaining to the purchase of the [asset type]. (Sole director: "that the Sole-Director hereby be authorized to sign …".)
**FURTHER RESOLVED** that this resolution shall be linked and read together with the previous board of resolution passed in connection with the said agreement. (Only when there is an earlier related resolution; otherwise leave this out. If you do not know whether there is one, ask.)
CONFIRMED BY THE BOARD OF DIRECTORS, every director (or CONFIRMED BY THE SOLE-DIRECTOR). "Dated: [date]".

## 4. Purchase with a hire purchase still running (draft wording, no office sample yet)
The seller's hire purchase is still running and the company will continue to pay: it takes over the loan repayment. Title, company header and opening as in section 1, with the sole-director form when there is one director.
"[Seller] had entered into a Hire Purchase Agreement with [bank], [branch] Branch (Reference No.: [reference no.]) for the financing of [asset type], and the Company has agreed to take over the loan repayment."
"The Company intends to purchase one (1) unit of [make and model] ([registration no.]) from [seller] ([seller's licence or registration no.]). (Vehicle details refer to JPJ Registration Card)"
__PURCHASE OF [ASSET TYPE]__
**RESOLVED** as in section 1, at the full sum.
__TAKE OVER OF HIRE PURCHASE FACILITIES FROM [BANK] ([reference no.])__
**RESOLVED** that the Company hereby agrees to take over the loan repayment of the above hire purchase with effect from [date].
"Details of Financing : [make and model] ([registration no.])", then a `details` block: "1. Balance of Loan" RM[balance]; "2. Months Remaining" [n] months; "3. Monthly Payment" RM[payment].
**FURTHER RESOLVED** that any one of the directors be hereby authorized to sign relevant documents pertaining to the purchase of the [asset type] and the take over of the said hire purchase. (Sole director: "that the Sole-Director hereby be authorized to sign …".)
CONFIRMED BY THE BOARD OF DIRECTORS, every director (or CONFIRMED BY THE SOLE-DIRECTOR). "Dated: [date]".
