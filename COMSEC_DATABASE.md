# Reading ComSec's database (route A, D-032)

The office chose to read ComSec's data straight from its SQL Server database, **read-only**, instead of only through ComSec's screens (user, 2026-10-20). It is much faster and gives every company, member, share event, director and secretary at once.

## What we know (2026-10-20)

- **Server:** the ComSec server PC `COMSEC-SERVER` (ComSec connects to `192.168.1.10\SPC`): Microsoft SQL Server, instance **SPC**.
- **Database files:** `\\COMSEC-SERVER\spc\ComSec Server\Database\Secretary_data_000.mdf` (about 268 MB) and `Secretary_log_000.ldf`.
- **Checked from the AI PC (2026-10-20):**
  - **The server:** `COMSEC-SERVER\SPC`, Microsoft SQL Server.
  - **The database:** **`Secretary`**.
  - **Logins:** SQL logins are allowed.
- **These are the live files.** Never open, copy, move or delete them: SQL Server has them open, and a copy is inconsistent.

## 1. On the server: a read-only login (whoever administers the SQL Server)

This needs administrator rights on the SQL Server (sysadmin). With an administrator account it can be done from the AI PC in PowerShell, with a script that asks for the password without showing it and then checks the login can only read. Otherwise use SQL Server Management Studio on `COMSEC-SERVER`, or Superior's support.

**First, check the database name and how logins work:**

```sql
SELECT name FROM sys.databases;                         -- ComSec's database, e.g. Secretary
SELECT SERVERPROPERTY('ProductVersion') AS version,
       SERVERPROPERTY('IsIntegratedSecurityOnly') AS windows_only;  -- 0 = SQL logins allowed
```

If `windows_only` is 1, SQL Server logins are switched off. Ask the administrator to allow "SQL Server and Windows Authentication mode" before going on.

**Then create the login.** Choose a strong password and type it only on the server and later in the AI PC's `.env`. Use the database name from the check above in place of `Secretary`:

```sql
CREATE LOGIN officeai_reader WITH PASSWORD = '<a strong password>', CHECK_POLICY = ON;
USE [Secretary];
CREATE USER officeai_reader FOR LOGIN officeai_reader;
EXEC sp_addrolemember 'db_datareader', 'officeai_reader';         -- read every table (SQL Server 2008 has no ALTER ROLE … ADD MEMBER)
DENY INSERT, UPDATE, DELETE, EXECUTE, ALTER ON DATABASE::[Secretary] TO officeai_reader;  -- and nothing else
```

The login can only read. It cannot change, add or delete anything in ComSec.

## 2. On the AI PC

1. Add the details to the backend folder's `.env`:
   ```
   COMSEC_DB_SERVER=192.168.1.10\SPC
   COMSEC_DB_DATABASE=Secretary
   COMSEC_DB_USERNAME=officeai_reader
   COMSEC_DB_PASSWORD=<the password>
   ```
2. Tell the developer, who then adds the reader and maps the tables (step 3).

## 2a. Block the password columns (done from the AI PC)

ComSec keeps some passwords in its tables: `Company.Password`, `Personal.MyCoIDPassword`, `Personal.EbosPassword`, `EmailSetting.LogonPassword`, `SuperiorTaxCompServerName.SQLPassword` and `User.Password`. `resources/scripts/protect-comsec-secrets.ps1` denies the read-only login SELECT on exactly those columns and checks it. The reader never asks for them; with the deny it could not read them even by mistake. Run it again if ComSec adds such a column.

## Layout (2026-10-20, `resources/scripts/comsec-schema.ps1`)

- **Size:** 340 tables, 11 views, 424 links (`comsec-schema.txt`, names and counts only).
- **Companies:** `Company`, 523 rows. Name, `ReferenceNo`, old number (`BusRegisterNo0`/`1`), `NewBusRegisterNumber`, registered, business, books and financial-records addresses, `DateIncorporate`, account and annual-return dates, `ArticleNo` (constitution clause), tax and employer numbers, email and phones.
- **People and corporate members:** `Personal`, 1,440 rows. Name, IC parts, passport, **`PassportNoExpiryDate`** (not shown on ComSec's screens), date of birth, race, sex, nationality, email and phones. Addresses are in `PersonalAddress`.
- **Officers:** `CompanyDirector` and `CompanySecretary`, with appointment and resignation dates and the details as filed.
- **Shares:** `MemberActivity` (3,590 share events), with `UnitShareCash`, `UnitShareOtherwise`, `ConsiderAmt`, nominal and paid amounts, certificate numbers and corporate representatives; `CompanyShareInfo` holds the share events per company.
- **Not needed:** 6 binary columns (stored report templates and files).

## 3. The copy (built 2026-10-20)

The goal (user, 2026-10-20): **ComSec need not be opened at all.** The assistant, reminders and forms read a copy of its database instead of its screens.

1. **The copy:** every table as ComSec has it, with the same names and every row, except the password and stored-file columns. It is a SQLite file in the data folder (`…\credentials\comsec\comsec-<date>.sqlite`; never Dropbox or git). Each refresh builds a new file and switches to it when complete; if ComSec cannot be read, the last copy stays. Two older copies are kept.
2. **The refresh:** `resources/scripts/comsec-export.ps1` reads every table with the read-only login (passed in environment variables), and `App\Comsec\ComsecMirror` builds the copy. It runs with every scan (9 am, 12 pm, 5 pm, and at start-up when one was missed), from **Dashboard → Home → Database copy → Copy now**, or with `C:\php\php.exe artisan comsec:mirror`. Each refresh is logged in Activity.
3. **The translation layer (built 2026-10-20, `App\Comsec\ComsecData`):** a company's whole record in plain terms, using ComSec's own code tables and these meanings (from `comsec:profile`, counts only):
   - `Company.CompanyStatusId` 0 = Active (215, the same as the Master Listing).
   - `CompanyDirector.IsRRRR` 0 = in office; otherwise resigned or removed on `RRRRDate`. `CompanySecretary.IsRR` 0 = in office.
   - **Holdings come from `CompanyCertificate`:** a certificate with no `DateOut` is in force, with `UnitShareCash` / `UnitShareOtherwise` (cash / otherwise) and `ConsiderAmt` shared between them by units. Not `MemberActivity`, the event log: it keeps a transferred certificate's issuing row without a `DateOut` (the cancellation is a separate row). Reading it there counted transferred shares twice and showed former members as current (comsec:compare, 2026-10-20: database units about double the screens', and about 210 extra "members").
   - Codes: Race, Country (its Adjective gives the nationality), CompanyStatus, ShareCategory (2 = Ordinary).
   - **Forms** (D-030) are filled from it first, including the passport expiry date; the screen-read record is the fallback.
   - **Master Listing columns** (`ComsecData::listing`): Y/E from the last accounts date (`LastAccMadeDate`, as "Jun-2025"), the first secretary in office, Tel and H/P, Type Of Shares from the categories of the certificates in force (joined with " & "; with no certificate in force, from the share capital entries `CompanyShareInfo`, then the share events; with no share records at all, Ordinary, as ComSec's listing shows), and Details Of Shares from their cash / otherwise units ("Cash", "Otherwise" or "Cash/ Otherwise").
   - **The check:** `comsec:compare` compares it with what the screens gave (Master Listing and each of its columns, Personal Listing, full records). It writes only counts, ID shapes and ComSec's internal company numbers, to `comsec-compare.txt` in Dropbox. Where 5 or fewer companies differ on a check, their names are shown on the AI PC's screen only, so the office can look them up in ComSec.

   Earlier plan for this step: ComSec's codes and share events become companies, officers, members and holdings, checked against ComSec's screens for a few companies.
4. **Switching to it, one part at a time** (the screen-reading worker stays as a backup until the end, then is retired):
   - **Form filling** reads it first (2026-10-20).
   - **The assistant's company lookups** answer from it (D-033, 2026-10-20): every company of every status, the whole record at once. "Refresh" makes a new copy (about a minute) instead of reading the screens.
   - **The Master and Personal Listings** are built from it at every scan (D-034, 2026-10-20), so scans no longer open ComSec. `comsec:columns` found which database columns give each listing column, and `comsec:compare` checked the result against the last screen reads.
   - **The AR/BO reminders** take directors and members (with addresses) from it (2026-10-20).
   - **Now:** nothing routine opens ComSec. The screen-reading worker remains as the fallback when the database cannot be read.

Nothing is ever written to ComSec's database (D-003); changes are made in ComSec by staff.
