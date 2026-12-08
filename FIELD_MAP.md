# Field Map — Superior ComSec 2026.19

This file maps ComSec fields to the controls the worker reads them from. Plan reference: §9 (FIELD_MAP.md), D-015.

All values are from the `comsec-inspect` 0.1.1 and 0.1.2 runs on the AI PC on 2026-10-12, checked field by field against the user's screenshots the same day. **No record values are stored here, only control names.**

## How to find a field

- **Find each field by its AutomationId, not by the label next to it.** ComSec is Windows Forms, and each field's UIA AutomationId is the developer's control name (`txtEmail`, `dtDateOfBirth`). These stay the same between sessions.
- **Label positions and UIA names are not reliable.** For example, the Sex combo box has the UIA *name* "Date of Birth", inherited from a nearby label.
- **Wrapped text boxes:** a text box is an outer Edit (which has the AutomationId) containing inner Edits that report the same value. Read the outer Edit's UIA Value pattern; the inner native edit's Win32 text gives the same value.
- **Date and time pickers** (`dt...`) are standard WinForms DateTimePickers. UIA gives no Value pattern, so read the MSAA value, the UIA name or the Win32 text.
  - If the picker has a tick box (`DTS_SHOWNONE` style), read the MSAA *checked* state first. An unticked picker still shows a date that is **not** in use.
  - Seen as checked: Date of Birth (MSAA state `0x00100010`).
- **Custom date edits:** "Appoint on" uses a custom picker. Its text box is a native EDIT that UIA reports as a Pane, so read it through Win32 text. The parent's UIA name gives the long form, e.g. "Monday, 4 September, 2023".
- **Date format:** ComSec displays dates as **d/m/yyyy**, with no leading zeros. This was confirmed against an IC number whose birth date matched the Date of Birth field. Time format is `h:mm:ss AM/PM`.
- **Multi-line text:** addresses keep their line breaks as `\r\n`.
- **Split fields:** an IC number is three boxes (`txtICNo0`-`1`-`2`), and phone/fax numbers are prefix + number (`...0`, `...1`). Join them with "-" only when a document format needs it.
- **Tabs:** a tab's controls exist only after the tab has been shown once. After that they stay readable through Win32 while the tab is hidden; UIA sees only the tab in front.

## Edit Company → Address tab → Registered Address sub-tab

| Field | AutomationId | Control | Read via | Checked against screen |
| --- | --- | --- | --- | --- |
| Registered address (multi-line) | `txtRegAddress` | Edit | UIA Value, MSAA, Win32 | ✅ exact, including line breaks |
| Post code | `txtRegPostCode` | Edit | UIA Value, MSAA, Win32 | ✅ |
| Town | `txtRegTown` | Edit | UIA Value, MSAA, Win32 | ✅ |
| State | `cbRegState` | ComboBox | UIA Value, MSAA, Win32 | ✅ |

The other address sub-tabs (Business, Register Book kept, Financial records kept, Other, Branch) were not opened. Their AutomationIds are still to be captured.

## Edit Company → Address tab → Working Day & Hour

| Field | AutomationId | Control | Read via | Checked |
| --- | --- | --- | --- | --- |
| By Time / By Description | `rBtnUseWorkingHour` / `rBtnUseWorkingHourDesc` | RadioButton | UIA SelectionItem | ✅ |
| Working day from / to | `cbFromWorkDay` / `cbToWorkDay` | ComboBox | UIA Value, MSAA | ✅ |
| Working hour from / to | `dtFromWorkHour` / `dtToWorkHour` | DateTimePicker (with tick box) | MSAA value, UIA name, Win32 | ✅ values; shown in summaries from 0.1.2 |
| Optional working day/time | `chkUseSecondWorkDate` | CheckBox | UIA Toggle | ✅ |

## Edit Company → Secretary tab

| Field | AutomationId | Control | Read via | Checked |
| --- | --- | --- | --- | --- |
| Secretary list (name, licence no, certificate no, status, appoint date, RR date) | `dgSecretarys` | Table (rows of DataItems) | UIA tree cells | ✅ |
| Show all (include past) | `chkIsHistorySecretary` | CheckBox | UIA Toggle | ✅ |

## Secretary window (opened from the Secretary tab)

| Field | AutomationId | Control | Read via | Checked |
| --- | --- | --- | --- | --- |
| Name | `txtName` | Edit | UIA Value, MSAA, Win32 | ✅ |
| New IC No (3 parts) | `txtICNo0`, `txtICNo1`, `txtICNo2` | Edit | UIA Value, MSAA, Win32 | ✅ |
| Old IC No | `txtOldICNo` | Edit | as above | ✅ (empty) |
| Passport No | `txtPassportNo` | Edit | as above | ✅ (empty) |
| Race | `cbRace` | ComboBox | UIA Value, MSAA | ✅ |
| Date of Birth | `dtDateOfBirth` | DateTimePicker (with tick box) | MSAA value + checked state, UIA name, Win32 | ✅ value; shown in summaries from 0.1.2 |
| Occupation | `txtOccupation` | Edit | UIA Value, MSAA, Win32 | ✅ |
| Nationality | `cbCountryResId` | ComboBox | UIA Value, MSAA | ✅ |
| Sex | `cbIsMale` | ComboBox | UIA Value, MSAA (its UIA name is wrong: "Date of Birth") | ✅ |
| Email | `txtEmail` | Edit | UIA Value, MSAA, Win32 | ✅ |
| Tel No (prefix, number) | `txtTelNo0`, `txtTelNo1` | Edit | as above | ✅ |
| Fax No (prefix, number) | `txtFaxNo0`, `txtFaxNo1` | Edit | as above | ✅ (empty) |
| HP No (prefix, number) | `txtHPNo0`, `txtHPNo1` | Edit | as above | ✅ |
| Firm | `txtFirmName` | Edit | as above | ✅ (empty) |
| Firm No (2 parts) | `txtSecretaryBusRegisterNo0`, `txtSecretaryBusRegisterNo1` | Edit | as above | ✅ (empty) |
| Firm new registration number | `txtSecretaryNewBusRegisterNumber` | Edit | as above | ✅ (empty) |
| Use Custom ID | `chkUseCustomID` | CheckBox | UIA Toggle | ✅ (labelled correctly from 0.1.2) |
| Licence No | `txtSecretaryLicenseNo` | Edit | UIA Value, MSAA, Win32 | ✅ |
| Practicing Certificate No | `txtSecretaryCertificateNo` | Edit | as above | ✅ |
| Appoint on | (custom date edit; only a numeric ID was captured) | Pane → native EDIT | Win32 text, plus the parent's UIA long date | ✅ |
| Resign on | (custom date edit) | Pane → native EDIT | Win32 text | ✅ (empty) |
| Removal | `chkIsRemoval` | CheckBox | UIA Toggle | ✅ (labelled correctly from 0.1.2) |
| Residential address / post code / town / state / country | `txtAddress`, `txtPostCode`, `txtTown`, `cbState`, `lupCountry` | Edit / ComboBox | UIA Value, MSAA, Win32 | ✅ |
| Business address / post code / town / state / country | `txtSAddress`, `txtSPostCode`, `txtSTown`, `cbSState`, `lupSCountry` | Edit / ComboBox | UIA Value, MSAA, Win32 | ✅ |

## Main window ("Superior ComSec"), after login

From `comsec-worker status --details` on the AI PC (2026-10-12). The toolbar and menu items have **no AutomationId**. Find them by name, scoped to the main window's toolbar (depth 2) or menu path.

| Control | Name | Type | Notes |
| --- | --- | --- | --- |
| Search Company | "Search Company" | Toolbar Button (Invoke) | Opens the Search Company window (lookup step 1) |
| Search Personal | "Search Personal" | Toolbar Button | Not needed yet |
| **Never press** | "Create New Company", " Create Search Name", unnamed "toolStripButton1" (two) | Toolbar Button | They create records or do something unknown; outside D-017 |
| Company shortcuts (once a company is open) | "Company Info", "Activities", "Director", "Secretary", "Manager", "Member", "Charge/Discharge", "Beneficial Owner" | Hyperlink (Invoke) | Side panel; an alternative way into Edit Company tabs |
| Menus | Setting, Report, Window, Tools, Batch, Help, Exit | MenuItem | Not used. "Switch User", "Change User Password" and "Reload" are under Setting and are never touched |
| Logged-in user / server | e.g. "<login name>", "Server : 192.168.1.10" | Text | Read by `comsec-worker login` to confirm the session |

The window title is "Superior ComSec" with no company open, and "Superior ComSec - <COMPANY NAME>" after one is selected.

## Login window ("Login to Superior ComSec")

Used by the auto-login (plan §4.3.1, D-016). Inspected 2026-10-12 with 0.1.2; the password field was skipped.

| Field / control | AutomationId | Control | Notes |
| --- | --- | --- | --- |
| Server name | `cbServerName` (lookup `gridLookUpEdit`) | Edit | Shows `192.168.1.10\SPC`. Must be checked before logging in |
| Login name | `txtLoginName` | Edit (Value pattern) | Empty when ComSec starts: no remembered user |
| Password | `txtPassword` | Edit, UIA `IsPassword` | Value pattern available for setting; never read |
| Login / Cancel | `btnLogin` / `btnCancel` | Button (Invoke) | |
| Port label | (Win32 static text only) | Static | "Port : 3119" |

**When the ComSec server PC is off** (screenshot from the AI PC, 2026-10-15): after Login, ComSec shows a message box titled **"Fatal Error"**:
- **Text:** "A network-related or instance-specific error occurred while establishing a connection to SQL Server. … (provider: SQL Network Interfaces, error: 26 - Error Locating Server/Instance Specified)".
- **Button:** one **OK**.
- **What the worker does:** worker 0.9.0 recognises it by the title plus "SQL Server" in the text, and closes it with OK.
- **After OK** (user, 2026-10-15): the message closes and the login window stays open, with the login name and password still filled in. The next try fills them in again and presses Login.

## Search Company

Compared with the screen on 2026-10-12 (0.1.2): all values match.

| Field / control | AutomationId | Control | Read via |
| --- | --- | --- | --- |
| Name | `txtName` | Edit | UIA Value, MSAA, Win32 |
| Reference No | `txtReferenceNo` | Edit | as above |
| Company No (2 parts) | `txtBusRegisterNo0`, `txtBusRegisterNo1` | Edit | as above |
| New Register No | `txtNewBusRegisterNumber` | Edit | as above |
| Status / Identifier | `cbStatus` / `cbIdentifier` | ComboBox | UIA Value, MSAA |
| Company Status filter | `cbCompanyStatus` | Edit (lookup) | UIA Value, MSAA. Defaults to **Active**. It takes **no typing**. Its own child Button is named "Open" while the list is closed and "Close" while it is open (Invoke; MSAA default action of the same name). The list opens as an **untitled top-level window** directly below the editor (class `WindowsForms10.Window.20008…`, plus a `SysShadow` window). Each row there has one DataItem named "Company Status" whose UIA **Value is the item text**, with Invoke and the MSAA default action "Activate". Items (AI PC, 2026-10-13): -All-, Active, Cease Office, Dissolved (Client), Dissolved (SSM), Non-Active, Strike Off, Transfered Out, Vacated, Winding Up. From `comsec-worker` 0.5.1 the worker opens the list, chooses "-All-" and reads the filter back |
| Incorporation month / year | `cbDateIncorporateMonth` / `cbDateIncorporateYear` | Edit (lookup) | UIA Value, MSAA |
| Results grid | `dgCompanies` | Table, rows of DataItems | UIA tree cells. Columns: Company Name, Reference No, New Register No, Status, Company No, Date.Inc, Identifier, Category List, CS-(In), ... |
| Member/share details grid | `dgCompanyDetails` | Table | UIA tree cells |
| Search / Stop / Select / Cancel | `btnSearch` / `btnStop` / `btnSelect` / `btnCancel` | Button (Invoke) | Opening a result: select the row, then `btnSelect` (or double-click the row) |

## Edit Company → Company Info tab

Compared with the screen on 2026-10-12 (0.1.2): all 34 values match. The tab control is `tabControlDetails` (Selection pattern); the tab items have no AutomationId, so select them by name.

| Field | AutomationId | Control | Read via |
| --- | --- | --- | --- |
| Company name | `txtName` | Edit | UIA Value, MSAA, Win32 |
| Company status (beside the name) | `cbCompanyStatus` | Edit (lookup) | UIA Value, MSAA |
| Company No (2 parts, e.g. number + check letter) | `txtBusRegisterNo0`, `txtBusRegisterNo1` | Edit | UIA Value, MSAA, Win32 |
| New registration number | `txtNewBusRegisterNumber` | Edit | as above |
| Former name | `txtExCompanyName` | Edit | as above. The current legal name is always `txtName` |
| Show former name in report | `chkIsShowExCompanyNameInRpt` | CheckBox | UIA Toggle |
| GST register no | `txtGSTRegisterNo` | Edit | UIA Value, MSAA, Win32 |
| Reference no | `txtReferenceNo` | Edit | as above |
| PLC | `chkIsPLC` | CheckBox | UIA Toggle |
| Tax file no | `txtTaxRefNo0` | Edit | UIA Value, MSAA, Win32 |
| Employer's no | `txtEmployerNo0` | Edit | as above |
| Approval no | `txtApprovalNo` | Edit | as above |
| Identifier / Category | `cbIdentifier` / `cbCompanyCategory` | ComboBox / Edit | UIA Value, MSAA |
| Date of incorporation | `dtDateIncorporate` | Custom date edit (wrapper pane → native EDIT) | Win32 text plus the wrapper's UIA long date |
| Email / Website | `txtEmail` / `txtWebsite` | Edit | UIA Value, MSAA, Win32 |
| Tel / Fax / HP (prefix, number) | `txtTelNo0`-`1`, `txtFaxNo0`-`1`, `txtHPNo0`-`1`; HP country `txtHPPhoneCodeCountryId` | Edit | as above |
| SSM info | `lblSSMName`, `lblSSMCode` | Edit (read-only) | UIA Value, MSAA |
| Resolution: Director / Member / Election basis | `txtArticleNo` / `txtMemberArticleNo` / `txtElectionArticleNo` | ComboBox | UIA Value, MSAA, Win32. These are company-specific record values; authority checks still apply (plan §3.2) |
| Last / next A/R | `dtLastARMadeDate` / `dtNextARDueDate` | Custom date edit | Win32 text plus UIA long date |
| A/R reminders | `cbFirstARRemindMonth`; `chkFirstARIsAlarm`, `chkSecondARIsAlarm`, `chkThirdARIsAlarm` | ComboBox / CheckBox | UIA |
| Last / next A/C | `dtLastAccMadeDate` / `dtNextAccDueDate` | Custom date edit | Win32 text plus UIA long date |
| A/C reminders | `cbFirstAccRemindMonth`; `chkFirstAccIsAlarm`, `chkSecondAccIsAlarm`, `chkThirdAccIsAlarm` | ComboBox / CheckBox | UIA |
| Password protection | `txtPassword` | Edit, UIA `IsPassword` | **Never read** |
| Create By / Change By | (static text) | Text | UIA name |
| Date of change, common seal in/out dates | (custom date edits, empty here) | | Win32 text when set |

## Edit Company → Director tab

| Field / control | AutomationId | Control | Read via |
| --- | --- | --- | --- |
| Director list (name, appoint date, RR date, Man, Alt) | `dgDirectors` | Table, rows of DataItems | UIA tree cells. Empty cells read as empty from 0.1.3 |

**DevExpress grid structure** (`dgDirectors`; `dgSecretarys` and `dgCompanies` are built the same way). Observed 2026-10-12 with `comsec-inspect` 0.3.8, before and after the user clicked row 2:
- **Tree:** Table → "Header Panel" (Header items; default action "Sort ascending", **never pressed**) → "Data Panel" → one Custom row per record (MSAA role `row`) → DataItem cells (Value pattern; empty cells have none and are named "<column> row <n>") → "Group Panel".
- **Current row:** MSAA state `0x00300046` (FOCUSED and SELECTED), with no default action. Other rows have state `0x00300040` and default action "Activate". Every cell's default action is "Focus".
- **Selecting a row:** the grid ignores MSAA select and UIA offers no SelectionItem. `comsec-worker` 0.3.9 runs the first cell's "Focus" action (else the row's "Activate"), then checks that the row now has FOCUSED/SELECTED before pressing View.
| Show all (include past) | `chkIsHistoryDirector` | CheckBox | UIA Toggle |

## Director window (opened from the Director tab)

Compared with the screen on 2026-10-12 (0.1.2): all values match. Most AutomationIds are the same as in the Secretary window.

| Field | AutomationId | Control | Read via |
| --- | --- | --- | --- |
| Name | `txtName` | Edit | UIA Value, MSAA, Win32 |
| New IC No (3 parts) / Old IC / Passport | `txtICNo0`-`2` / `txtOldICNo` / `txtPassportNo` | Edit | as above |
| Race / Sex / Nationality | `cbRace` / `cbIsMale` / `cbCountryResId` | ComboBox | UIA Value, MSAA |
| Date of birth | `dtDateOfBirth` | DateTimePicker (with tick box; `DTS_SHOWNONE`) | MSAA value + checked state, UIA name, Win32 |
| Show year only | `chkShowDateOfBirthByYear` | CheckBox | UIA Toggle |
| Occupation | `txtOccupation` | Edit | UIA Value, MSAA, Win32 |
| First / Managing / Alternative director | `chkIsFirstDirector` / `chkIsManDirector` / `chkIsAltDirector` | CheckBox | UIA Toggle |
| Use custom ID | `chkUseCustomID` | CheckBox | UIA Toggle |
| Appoint on | `dtAppointDate` | Custom date edit | Win32 text plus UIA long date |
| Resign on / Removal | (custom date edit) / `chkIsRemoval` | | Win32 text / UIA Toggle |
| Email | `txtEmail` | Edit | UIA Value, MSAA, Win32 |
| Tel / Fax / HP (prefix, number), HP country | `txtTelNo0`-`1`, `txtFaxNo0`-`1`, `txtHPNo0`-`1`, `txtHPPhoneCodeCountryId` | Edit | as above |
| Show service address & email in AR1 | `rShowSAddressEmailAR1` | Radio group (List of RadioButtons) | UIA SelectionItem; listed as one field from 0.1.3 |
| Residential address / post code / town / state / country | `txtAddress`, `txtPostCode`, `txtTown`, `cbState`, `lupCountry` | Edit / ComboBox | UIA Value, MSAA, Win32 |
| Service address / post code / town / state / country | `txtSAddress`, `txtSPostCode`, `txtSTown`, `cbSState`, `lupSCountry` | Edit / ComboBox | as above |

## Still to capture

Not yet inspected:
- the other Address sub-tabs (Business, Register Book kept, Financial records kept, Other, Branch)
- the Member, Manager, Bank, Share Capital and Charge tabs, as the document workflows need them

## Master Listing (Report → Master Listing)

From `comsec-inspect` 0.5.5 on the AI PC (2026-10-13), with the user's screenshots. Control names only.

- **Where:** an MDI child of the main window, which is then titled "Superior ComSec - <company> - [Master Listing]". It opens from the main menu: **Report → Master Listing**.
- **Filters:**
  - `txtName` (Company name; nothing lists until Search is pressed or Enter is pressed in this box);
  - `cbCompanyStatus` (a lookup, defaults to **Active**; same kind as in Search Company);
  - `cbIdentifier`, `cbLodgeBy`;
  - month/year lookups: `cbDateIncorporateMonth`/`Year` (incorporation), `cbLastACMadeUpMonth`/`Year`, `cbNextACDueMonth`/`Year`, `cbLastARMadeUpMonth`/`Year`, `cbNextARDueMonth`/`Year`;
  - `cbTypeOfShares`, `cbDetailOfShares` (ComboBox);
  - `chkDisplayOnlySelectedCategories`;
  - sorting radio buttons "Company Name" / "Reference No".
- **Buttons:** `btnSearch`, `btnPreview` (report preview), `btnColumnSelect` ("Show Columns Selector"), `btnClose`.
- **Grid:** `gridControl1` (DevExpress; Table with LegacyIAccessible, no Grid pattern). Status bar text: "N record(s) found." (215 with Status Active).
  - **Columns (32):** Ref No, Company Name, Register No, New Register No, **Y/E** (e.g. "Jun-2025"), **Date Incorporate** (d/m/yyyy), Acc. Last Submit, Acc. Next Due, AR. Last Submit, AR. Next Due, AGM Date, Auditor Name, **Secretary Name**, Tax Agent Name, DI(D), DI(M), **Registered Address**, Business Address, Register Book kept Address, Financial records kept Address, **Email**, GST Register No, **Tel Number**, **HP Number**, Fax Number, Category List, MSIC Code(s), Tax File No, Employer's No, Strike Off Date, **Details Of Shares**, **Type Of Shares**.
  - **Details Of Shares / Type Of Shares** (user's screenshot, 2026-10-16): values such as "Cash", "Cash/ Otherwise" and "Ordinary". Kept as the company columns `details_of_shares` and `type_of_shares`, to choose companies for forms (D-030); they match the listing's filters "Details of Shares" and "Type Of Shares" (`cbDetailOfShares`, `cbTypeOfShares`).
  - **Virtualized:** only the rows and columns on screen are exposed (6 rows × 12 columns at 1366×768). Cells are DataItems named "<column> row <n>". The scroll buttons "Page Down"/"Page Right" etc. are exposed. Reading every row needs paging both ways, or an export.
- **Observed values:** Y/E is the last financial year end (month-year). In the rows checked, Acc. Next Due = the next year end + 6 months, and AR. Next Due = the next incorporation anniversary.

### Opening it from the menu (inspected 2026-10-14)

- **Menu tree:** the main window's `menuStrip1` exposes **every** menu item in UIA, including submenu items, even while the menus are closed. Each is a MenuItem with Invoke and the MSAA default action "Press".
- **The item to use:** **Report → Master Listing**. Names repeat across menus ("Company Profile" is under both Setting and Report), so find the item by its parent: the MenuItem "Master Listing" whose parent MenuItem is "Report".
- **What ComSec also offers (not used):** Report → Reminder Letter (Annual Return / Financial Statements / Beneficial Ownership) and Tools → Batch Email / Sent Email exist. The office does **not** send through ComSec (D-021).
- **Grid exposure** (inspected while scrolled):
  - Rows are named with their **absolute** index ("Email row 19"), so paging can be checked for gaps (0 … N-1).
  - About 6 rows and 10–13 columns are exposed at a time, so reading every column takes about 3 horizontal positions.
  - Cell values are complete, even where the display truncates them (e.g. the full email address).
- **Preview and CSV export (inspected 2026-10-14; tried in worker 0.6.0–0.6.4, then dropped).** The worker could not drive the Preview's export menu: "CSV File" exists only while the Export submenu is open, that submenu opens only on a real mouse hover (posted mouse moves did not open it), and clicking "Export Document..." runs the default PDF export. **From 0.7.0 the worker pages through the grid instead** (see below). `btnPreview` opens a separate window titled "Preview" (DevExpress print preview, `PrintPreviewFormExBase`; about 112 pages for 215 companies). Export steps:
  1. In Preview, MenuItem **File → Export Document… → CSV File** (each item has Invoke, MSAA "Press"). These DevExpress menu items list their children, but walking **up** from "CSV File" did not find its parents (0.6.0 on the AI PC). Find them **top-down**: "File", then "Export Document..." inside it, then "CSV File" inside that (0.6.2). In a freshly opened Preview, "CSV File" was not found under "Export Document..." (0.6.2): the submenu's items probably exist only once it has been opened. From 0.6.3 the worker opens **File**, then **Export Document...**, then looks for "CSV File" inside it and in the submenu's popup window (untitled, same process). On failure it lists the items it saw. **0.6.3 on the AI PC:** there were no items under "Export Document..." at all, and running its default action started the **PDF** export (the ✓ default format). So "Export Document..." must be **hovered**, never clicked. From 0.6.4 the worker:
  - opens File (default action; or a posted click if its items are not on screen);
  - posts mouse moves over "Export Document..." until the submenu opens;
  - then posts a click on "CSV File".

  A "PDF Export Options" window opened by mistake is cancelled (`btnCancel`).
  2. Window **"CSV Export Options"** (WinForms): Encoding Windows-1252, Text export mode "Text", separator ",", "Quote strings with separators" on. Keep the defaults and press `btnOK`.
  3. Window **"Save As"** (standard dialog, class `#32770`): file name Edit AutomationId `1001` (inside the ComboBox `FileNameControlHost`); **Save** is Button `1`, Cancel is `2`. Type a full path into `1001`, then press Save.
  4. Prompt **"Export"** (WinForms) asks "Do you want to open this file?". Press **"&No"**.
  5. Close Preview (title-bar Close or File → Exit).
- **The CSV file** (comma-separated, Windows-1252, CRLF):
  - **Rows 0–2:** "Print :" with the date, "Page" with the page, and the title "Master Listing Report".
  - **Row 3:** the column headers.
  - **Then one row per company:** 215 rows for 215 records. Nothing repeats per page.
  - **36 fields:** the grid's 32 columns plus 4 empty spacer fields after "AR. Next Due" (fields 10–13). Map them **by header name**.
  - **Multi-line addresses** are quoted, with embedded newlines.
  - **Value formats seen:** Y/E "Mmm-yyyy" (blank for some companies); Date Incorporate d/m/yyyy (always filled); Email a single address or blank; Ref No prefixes K-, W-, L-, PLT-, T- or none.
  - **Check:** the data row count must equal the listing's "N record(s) found."

## Edit Company → Member tab (inspected 2026-10-14)

- **Grid:** `gridControlMember` (DevExpress). Each row is a share **event** (Allot, Transfer), not a person: the same member appears once per event.
  - **Columns:** Event, E. No, Share Category, Cert No, **Name**, Date In, Date Out, Total Share, Share(C), Share(O), N-Amt, Con Amt, -R-.
  - **Cells:** named "<column> row <n>".
- **Other controls:**
  - `chkIsHistory` ("Show all (Include past)", **off by default**: only current holdings are listed);
  - the "View" hyperlink, which opens the selected row (as on the Director tab);
  - `btnPrintMember`, `btnConfirmationLetter`, `btnCancel`.
- **Members for BO letters:** group the rows by person, matching IC or passport number from the detail window, then name.

## Allotment Info (for Company) window (Member → View on a corporate member; seen 2026-10-15)

- **When it opens:** Member → View opens this window instead of "Initial Member Info" when the member is a company.
- **What it shows** (from the window's texts in the worker's error; the AutomationIds are still to be captured with `comsec-inspect`):
  - Name, Company No, New Registration Number, Place of Incorporation, Date Incorporate;
  - Controlled by, Citizen / Non Citizen, Native / Non Native;
  - Represent By;
  - Address, Post code, Town, State, Country;
  - Share Info: Share Category, Cert No, Event No, Total Unit of shares, Nominal amt of each share, Consideration Amt, Amt due and payable on each share, Type (Held).
- **Close:** Cancel.
- **Worker 0.10.0:** reads all its fields as they are (`detail_window` names the window) and keeps them if one of them is the member name shown on the row.

## Initial Member Info window (opened from the Member tab with View)

- **Window:** `frmIniMemberInfo`, title "Initial Member Info", modal. The field AutomationIds are the same as the Director window's:

| Field | AutomationId |
|---|---|
| Name | `txtName` |
| New IC No (3 parts) | `txtICNo0`, `txtICNo1`, `txtICNo2` |
| Old IC No / Passport No | `txtOldICNo` / `txtPassportNo` |
| Address (multi-line) | `txtAddress` |
| Post code / Town / State / Country | `txtPostCode` / `txtTown` / `cbState` / `lupRCountry` |
| Email | `txtEmail` |
| HP No / Tel No (2 parts each) | `txtHPNo0`, `txtHPNo1` / `txtTelNo0`, `txtTelNo1` |
| Nationality / Race / Sex / Date of birth | `cbCountryResId` / `cbRace` / `cbIsMale` / `dtDateOfBirth` |
| Share info (this event) | `txtCertNo`, `txtEventNo`, `txtTotalUnitShare`, `txtConsiderAmt`, `dtDateIn`, `dtDateOut` |
| Close | `btnCancel` ("Cancel") |

- Some UIA **names** are mislabelled (for example `txtICNo0` is named "Nationality"). Use the AutomationIds and read values with the Value pattern.

### Reading the Master Listing grid (worker 0.7.0)

- **Each read covers only the grid:** `gridControl1` has its own window handle, so a read is quick. Its DataItems are named "<column> row <n>" with the absolute row number, and their Value is the full cell text.
- **Scroll buttons:** "Page Up", "Page Down", "Page Left" and "Page Right" are Buttons with Invoke inside the grid.
- **One set of columns at a time** (about 12 visible at 1366×768; 3 sets):
  1. Go to the top (Page Up), then Page Down until rows 0 … N-1 have all been seen.
  2. Press Page Right and continue only if new columns appeared.
- **The check:** the number of rows read must equal "N record(s) found."

## Personal Listing (Active) (Report → Personal Listing (Active); inspected 2026-10-15)

From `comsec-inspect` 0.9.0 on the AI PC, with the user's screenshots. Control names only.

- **Opening it:** Report menu → "Personal Listing (Active)". It opens inside the main window, like Master Listing. The same menu also has "Personal Listing" (all), "Beneficial Owner Listing", "Directorship & Shareholding Movement", "Secretary Listing", "Company Profile", "Dividend Listing", "Financial Statement Listing", "Pending Activities", "Posted Activities".
- **Filters:**
  - `txtName` (Name);
  - check boxes `chkIsDirector`, `chkIsAltDirector`, `chkIsMember`, `chkIsSecretary` (all on by default);
  - `chkMergeRow` ("Merge Row", on by default);
  - `chkIncludeHistory` ("Include Resign/Deceased/Removal etc", off).
- **Buttons:** `btnSearch` (Search; it takes about 2–3 minutes on the AI PC, with a progress bar and a Stop button), `btnPreview`, `btnColumnSelect` ("Show Columns Selector"), `btnClose`. They are the same ids as Master Listing, except the column selector.
- **Grid:** `gridControl1` (DevExpress). It is virtualized like Master Listing: only on-screen rows and columns exist, cells are named "<column> row <n>", and the grid's own scroll buttons are Page Up/Down/Left/Right.
  - **Columns, in order:** Person Name, ID Type, Identification Number, Nationality, Lodge By, Company Name, (C) Company No, (C) New Registration No, (C) Email, (H), Director, Alt Dir, Director Email, Member, Member Email, (H), Secretary, Secretary Email.
  - **Duplicate caption:** "(H)" appears twice (under Director and under Secretary), so cells must be matched to columns by position, not by name.
  - **Check-box columns** read "Checked" or "Unchecked" (Value / LegacyIAccessible value).
- **Merge Row:**
  - **On:** one person's companies share the person cells.
  - **Off:** one row per person per company.
- **Totals:** the status text reads "Total record(s) : N  Total Person(s) : M".
- **Hidden columns ("Show Columns Selector", screenshot 2026-10-15):** CustomID, CustomText, Director Fax No, Director H/P No, Director Tel No, ICNumber, PassportNo. There is no address. Not added: adding them would change the grid's saved layout.
- **While Search runs:** Search is disabled, a progress bar shows, and a **Stop** button replaces Preview.
- **After Search:** the Stop button stays in the window, hidden. Its text is still readable, so it cannot show that the search has finished. The Search button becoming enabled again does show it.
- **Export through Preview (inspected 2026-10-15; worker 0.12.0 uses it):**
  - **Preview window:** "Preview" (`PrintPreviewFormExBase`). It builds its pages first; the status bar shows "Page 1 of N" (54 pages for 802 rows).
  - **The toolbar's "Export Document..." button** (Button) has all its formats as MenuItem children, even while its drop-down is closed: PDF File, HTML File, MHT File, RTF File, DOCX File, XLS File, XLSX File, CSV File, Text File, Image File. The default format is marked with state 0x8 (PDF). The File menu's "Export Document..." has no items until hovered: that is what defeated worker 0.6.x.
  - **"XLS Export Options":**
    - Export mode (Single file), Page range, Sheet name ("Sheet"), Text export mode (Value);
    - check boxes Show grid lines, Export hyperlinks (ticked), Raw data mode;
    - `btnOK`, `btnCancel`.
  - **Save As:** Windows' standard dialog. The file name box is AutomationId `1001`, Save is button `1`, Cancel is `2`.
  - **"Export":** "Do you want to open this file?" with `&Yes` / `&No`.
  - **The XLS file:**
    - **Layout:** one sheet. The page header (Print date, Page), the title, the band row, then **one header row** (the same captions as the grid, with "(H)" twice). Then one row per person per company: 802.
    - **Tick boxes** read "Checked" / "Unchecked".
    - **Merge Row ticked:** the person columns are blank on a person's later rows.
    - **Raw data mode:** the same table, without one empty row.
- **How worker 0.11.0 reads it:**
  - It unticks Merge Row, presses Search, and waits until Search is enabled again (worker 0.11.1; up to 10 minutes).
  - It then pages the grid like Master Listing, naming the two "(H)" columns "Director (H)" and "Secretary (H)" by their neighbouring headers.
