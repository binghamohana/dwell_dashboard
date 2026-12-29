# Dwell Central: architecture and implementation plan

Phase 1 (AIDEN Job #002): the **Administration foundation** and the **Employees module**, built so
the later modules (Entities, Properties, Projects, Resources) plug into the same sign-in, permissions,
records, audit log and notification system.

## 1. Approach

| Decision | Choice | Why |
|---|---|---|
| Platform | PHP 8.1+, MySQL/MariaDB, jQuery, Apache: Dwell's existing Ubuntu 22.04 LAMP server | Matches the server and the team's preferred stack; no new hosting cost |
| Structure | One application, organized in modules (`src/Core`, `src/Org`, `src/Employees`, `src/Celebrations`, `src/Notifications`, `src/Import`) | Simple to deploy and back up; modules share one database, one permission system and one audit log |
| Address | `https://www.58dwell.com/dash/` | A folder of the existing site, like `/book/`; no DNS changes |
| Code location | `/var/www/dwell-central`, with only `public/` linked into the web root | Configuration, source code, logs, photos and backups are never reachable from the web |
| Front end | One page drawn by jQuery from a JSON API; d3 (vendored) for the org chart | No build step; every file is in the repository; no third-party scripts, fonts or trackers |
| Email | PHPMailer (bundled) through Dwell's SMTP account, via an outbox table | Retries, history and "test mode" without extra services |
| Background work | One cron job every 5 minutes (`bin/cron.php`) | Daily celebration check at 8:00 AM Eastern, retries, housekeeping |

## 2. Modules

```
Administration (built)    sign-in, roles & scopes, users, settings, audit log, notifications, imports, health
Organization (built)      companies (brands), legal entities, properties/offices, departments, who leads each: shared by every module
Employees (built)         records, directory, profiles, org chart, past employees and separation records, celebrations and their emails
Entities (built)          legal details, registrations, filing deadlines, how to renew, ownership, property links, review list
Properties (Phase 3)      builds on `properties` (units, addresses, managers, vendors)
Projects, Resources       new tables linked to the same records, users and permissions
```

A future module adds its tables, a `src/<Module>` folder, its API actions to `src/Api/Router.php`
(each with a permission) and its screens to `public/assets/js`. Sign-in, permissions, the audit log,
the outbox and the organization records are reused, not rebuilt.

## 3. Data model

```mermaid
erDiagram
  brands ||--o{ entities : "default brand"
  brands ||--o{ properties : "brand"
  entities ||--o{ employees : "employs"
  properties ||--o{ employees : "primary property"
  properties ||--o{ employee_properties : "additional"
  employees ||--o{ employee_properties : ""
  departments ||--o{ employees : ""
  employees ||--o{ employees : "supervisor / dotted line / celebration owner"
  employees ||--o{ employee_managers : "also reports to (joint leadership)"
  employees ||--o{ employee_separations : "why they left; earlier periods"
  employees ||--o{ employee_documents : "letters, agreements"
  employees ||--o{ org_overseers : "oversees an entity or department"
  entities |o--o{ entities : "under the oversight of"
  entities |o--o{ departments : "division of"
  properties |o--o{ properties : "part of (group)"
  employees |o--o{ properties : "property manager"
  employees |o--o| users : "linked account"
  users ||--o{ user_scopes : "extra properties / entities"
  notifications ||--o{ notification_items : "celebrations covered"
  employees ||--o{ celebration_status : "planned / completed"
```

**Employee record** (`employees`): stable Dwell Central ID (`DC-00042`, never reused) and optional HR ID;
legal first/last name and the name they go by; work email; job title; department; legal employing entity
and affiliated brand; primary property plus additional properties; direct supervisor; optional dotted-line
manager; optional joint managers, who share the supervisor's role as equals; optional celebration owner
override; most recent hire date and original hire date (rehires); last day; birthday month/day (the **year
only if a setting allows it**, off by default) with a status (`ok` / `needs_review` / `missing`); hire-date
status; employment status (active, on leave, past); a note while their place on the org chart is waiting to
be confirmed; celebration preferences; approved photo; internal notes; "verified against HR" timestamp.

**Leaving.** The last day (`employees.term_date`) decides everything: someone is on the team through that
day and a past employee from the day after. `Separations::settle()` applies it on every signed-in request
(and in the cron job), so nothing depends on a button or a background job. A last day nobody knows stays
blank and is flagged, never filled in. Past employees are archived, not deleted: their record keeps the
last title, employer, department, location and manager, and `employee_separations` holds the confidential
part (type and notes). When someone comes back, that period's details are copied there as history.

**How the organization fits together.** An entity can sit under the oversight of another
(`oversight_entity_id`), a department can be a division of one entity, a property can be part of a group,
and `org_overseers` names who leads an entity or department, each with an optional part such as "Executive
oversight". This describes the org chart only: ownership of entities is recorded in the Entities module.

Linked records, not free text: company, entity, property and department are IDs into shared tables.
Each shared record keeps the spellings seen in HR files ("also known as"), so `EastGAte`, `750.0` or
`DWELL COMMUNITIES, LLC` match the right record on the next import.

Service years are calculated, never stored. Calendar dates are plain dates in the America/New_York
time zone; timestamps are stored in UTC.

**Business entity records** (the Entities module) hang off the same `entities` rows the employee side
uses, so an employer of record and a holding LLC are one kind of record:

```mermaid
erDiagram
  entities ||--o| entity_profiles : "legal details, EIN"
  entities ||--o{ entity_registrations : "home state, other states, local licenses"
  entities ||--o{ entity_obligations : "filings and payments"
  entity_registrations |o--o{ entity_obligations : "for"
  entity_guides |o--o{ entity_obligations : "how to renew"
  entities ||--o{ entity_relationships : "owned (child)"
  entities |o--o{ entity_relationships : "owner (entity)"
  entity_owners |o--o{ entity_relationships : "owner (person or outside party)"
  entities ||--o{ entity_property_links : "owns / operates"
  properties |o--o{ entity_property_links : ""
  entities |o--o{ entity_reviews : "flags to review"
```

Each filing or payment (`entity_obligations`) keeps its own next due date, filing window, amount (and
whether it was verified), the official file/pay and rule links, a reminder lead time (30 days unless
changed) and an empty `calendar_event_id`, so calendar reminders can be added later without reshaping
the data. *Mark done* records the date and rolls annual, quarterly and monthly items forward. Its guide
(`entity_guides`) is shared by every entity with the same filing, so a changed form or address is
corrected once; a guide without a jurisdiction is a checklist for every renewal. Guides name the
password-manager item to sign in with, and text that looks like a password is refused. Ownership
links carry an optional percentage and a status (pending until someone confirms them); loops are
refused. A property link holds the property's ID when the property is in Dwell Central, or its name
until the property dashboard adds it. Entities kept only as business records (type "other", added under
Entities, nobody employed) are left out of the organization lists of people without entity access.

## 4. Security and privacy

This is a private personnel application. Controls:

- **Server-enforced access.** Every API action is listed once in `src/Api/Router.php` with the
  permission it needs; the check runs before the handler. Queries that return people are also filtered
  by `Access::visibleIds()`, so changing an ID in a URL returns "not found". Photos are served by
  `photo.php` and employee documents by `document.php`, with the same checks. The test suite calls every
  action as a signed-out visitor and as a manager to prove it.
- **Roles.**

  | | System administrator | Executive leadership | Property manager / supervisor | Employee (future) |
  |---|---|---|---|---|
  | Who they see | Everyone, incl. past employees | Everyone, incl. past employees | Current team: their reporting line (joint reports too), properties they manage or are given, people they're the owner for | Current team |
  | Upcoming last days, open placement questions, who oversees what | ✓ | ✓ | — | — |
  | Fields | All, incl. internal notes, HR ID, birth year (if kept) | Celebration dates, owners | Celebration dates, owners | Name, title, property, department, supervisor, photo |
  | Dashboard, calendar | ✓ | ✓ | ✓ (their people) | — |
  | Notification history | ✓ manage | ✓ view | — | — |
  | Edit, import, users, settings, audit | ✓ | — | — | — |
  | Separation type, notes, employee documents | ✓ with separation-record access | ✓ with separation-record access | — | — |
  | Business entities | ✓ with entity access | ✓ with entity access | — | — |

- **Separation records.** Why someone left, the notes and their documents are a separate grant (none, view,
  or view and edit) that only executives and system administrators can hold; administrators need it too.
  Without it, the API leaves those fields out and `document.php` answers "not found". The audit log records
  that a separation record changed or a document was added, opened or removed, never the values or file
  names, because administrators without the grant can read the log. Documents are stored under random names
  outside the web folder, checked by type and first bytes, and only ever sent as downloads.
- **Business entities.** A separate grant (none, view, or view and edit) that only executives and system
  administrators can hold; administrators need it too. EINs are masked everywhere: showing the full
  number is a deliberate click that is written to the audit log, and EINs never appear in audit details
  or import previews. The entity workbook is read and deleted within the same request.
- **Sign-in.** Google Workspace sign-in when approved (OpenID Connect; restricted to Dwell's domain),
  otherwise email + password (bcrypt). Accounts exist only when an administrator creates them; knowing an
  email address grants nothing. Signed HttpOnly cookie scoped to `/dash/`, 7-day sessions; changing a
  password, role or email signs out everywhere. Rate-limited sign-in, CSRF token on every change, strict
  Content-Security-Policy, no third-party scripts.
- **Data minimization.** Birth year off by default: imports use it only to catch impossible dates and
  then discard it; turning the setting off erases stored years. No year of birth or age appears in any
  email, chart, calendar or export. Past employees are not imported unless they are already on record or an
  administrator ticks the box to add them.
  Uploaded spreadsheets are deleted immediately after reading; their rows are held in the database only
  until the import is applied or discarded.
- **Protected stores.** `config/config.php` (credentials) is outside the web root and ignored by Git;
  photos, documents, logs and backups live in `storage/` (outside the web root, backups owner-only). The audit log
  is visible to system administrators only and records birthday changes as "changed" without values.
- **No personnel data in Git.** `.xlsx`/`.csv` files are ignored; demo data is fictional
  (`tests/seed-demo.php`).

## 5. Org chart

`public/assets/js/orgchart.js` uses d3's tree layout with pan, zoom and animated expand/collapse.
Three views of the same people, each person appearing once:

- **Structure**: legal entities, with the entities and divisions under each, then locations and people.
  Contractors employed through the 1099 record are shown where they work, with a 1099 tag. Someone whose
  location is a property group is shown with the group; the group's own properties are named on its box.
- **Reporting lines**: the supervisor hierarchy. People who report to the same leaders jointly share one
  "Report jointly to" group beside those leaders, so shared leadership isn't drawn as extra levels. People
  without a supervisor are grouped by location under "No supervisor recorded".
- **Locations**: every property, office and team → the people who physically work there.

Cards show photo or initials, name and title, then four separate lines: employer · department, where they
work, who they report to, and what they oversee. Tags mark 1099 contractors, a last day coming up and a
placement waiting to be confirmed. Clicking a person opens the profile panel; clicking a group expands it.
The chart opens with the outline showing and the people folded. Search centers and highlights a person;
filters narrow by employer, location, department and employees or contractors. The directory, people table
and celebrations calendar use the same data and permissions.

## 6. Spreadsheet import

`src/Import/SpreadsheetReader.php` reads `.xlsx` with PHP's zip + XML extensions (no libraries) or
`.csv`. Two kinds of file are accepted: the **setup workbook** downloaded from the Import page
(`public/assets/templates/Dwell-Central-template.xlsx`: Companies, Legal entities, Properties,
Departments and People sheets, with drop-down lists linking them), and raw HR exports. For the setup
workbook, `src/Import/OrgSheets.php` matches each organization row by name or "also known as"
spelling, plans creates and updates (blank cells never erase), and the People sheet's choices resolve to
those records automatically; property managers, overseers, supervisors, joint and dotted-line managers are
linked by name or work email once everyone is known. `src/Import/Importer.php`:

1. Detects the header row and maps columns by name (`Employee Name`, `Client Hire Date`, `Birth`,
   `Division`, `Supervisor`…); unrecognized columns are listed and ignored.
2. Normalizes: ALL-CAPS names, nicknames in quotes or brackets → preferred name, extra spaces, Excel
   date serials, `750.0` → `750`, classification and status words.
3. Validates: birth date after hire date, under 14 at hire, in the future, or over 100 → birthday
   **needs review** (not celebrated); active with a last day already past, hire dates far in the future or
   before 1950, unreadable values → noted. A last day still ahead keeps the person on the team until then.
4. Matches each row to a saved person by HR ID, then work email, then name (legal or preferred).
   Duplicate rows in the file and names matching several saved people need a decision, and so does a new
   name that is nearly a saved one (a letter or two different, a second last name on one side only).
5. Compares with the saved record. Blank cells never erase data. Records marked **verified** are
   protected: their changes are listed but only applied when an administrator ticks "Approve changes".
   A file with an earlier hire date than the saved one is flagged as a possibly older copy.
6. Lists current team members missing from the file; they only move to Past employees if ticked, with
   their last day left to confirm.
7. Applies only the plan the administrator reviewed (checked by a hash), in one transaction, with an
   audit entry for every record.

## 7. Celebrations and notifications

Rules are in [POLICIES.md](POLICIES.md). The daily job (`src/Notifications/Notifier.php`) runs at the
configured time (default 8:00 AM America/New_York):

| Message | When | To |
|---|---|---|
| Monthly summary ("October Employee Celebrations - Dwell Communities") | 1st of the month (catches up for 3 days if the server was down) | Each celebration owner, listing only the people they're responsible for; optional "no celebrations" note |
| Organization-wide report | 1st of the month | Executives and administrators who opted in |
| Advance reminder | 3 days before (configurable) | The owner (and dotted-line manager if enabled) |
| Day-of ("Today Is Maria's Birthday!") | The day | Same |
| No-owner alert | When a celebration without a valid owner enters the reminder window | Designated administrators, once per celebration |
| Delivery-failure alert | After 5 failed attempts | Designated administrators, once per failure |

Reliability: every message has an idempotency key (mode + kind + celebration + recipient) stored with a
unique index, and the daily run claims a `job_runs` row, so re-running a day never sends twice.
Failures retry with back-off (5 attempts) and are visible in Notifications with the server's error.
Owners are worked out at send time, so changing a supervisor changes routing immediately.

**Test mode is the default.** Messages are built exactly as in live mode, labelled `[TEST]`, and
delivered only to a chosen system administrator's inbox (or just recorded). "Preview a day" renders
what any date would produce without queueing anything. Switching to **live** requires a system
administrator to type `GO LIVE`; it is audited and shows a readiness checklist first.

Optional follow-through: owners and executives can mark a celebration *Planned*, *Celebrated* or
*Skipped*; email delivery is never treated as proof that anyone celebrated.

## 8. Google integration

See [GOOGLE.md](GOOGLE.md). Google sign-in is implemented and switches on when an OAuth client from a
Dwell-owned Google Cloud project is added to `config.php`. Google Calendar is designed but not built
until approved: the recommendation is a dedicated, Dwell-owned shared calendar written by a service
account that can access only that calendar.

## 9. Business entities

The **Entities** page (shown only to people with entity access) has five views:

- **Map:** an ownership tree drawn like the org chart: people and outside owners on the left, then the
  entities they own. An entity's largest owner places it; other owners are dotted lines. Card colors
  show standing and deadlines (overdue or not in good standing, due within 30 days or needing
  follow-up, in good standing, not verified, closed). Entities with no owner recorded, and closed ones,
  wait in a *Not on the map* tray, so every entity stays one click away while its placement is pending.
- **List**, **Due dates** (overdue, 30 and 90 days, 12 months, follow-up; grouped by month, with the
  steps and the file/pay link) and **Review** (conflicts between the spreadsheet and the registries, and
  open questions; resolving one keeps the decision and who made it).
- **How to renew:** a guide for each kind of filing (where to start and sign in, what to have ready, the
  steps, what to watch for, who to ask, the official source and when it was last checked), followed by
  the entities it covers with the numbers each agency asks for. The every-renewal checklist ends with the
  next 12 months in order. **Steps** on any filing opens the same guide with that entity's own numbers,
  ready to copy.
- **Profile** (click any entity): first the four answers (where it's registered and its standing in
  each place, what's due next, the links to file, pay or see the official record, and how to renew it),
  then legal details, registrations, filings, owners, what it owns, properties, review items and change
  history.

**Entity workbook import** (Entities → Import workbook): sheets *Entities, Registrations, Guides,
Deadlines, Ownership, Properties, Review*; a file with only some of them updates only those. Rows match
existing records by name (and also-known-as spellings) and registrations also by number; deadlines name
their guide; blank cells never erase data; a filing already marked done in the app
keeps its later due date; ownership loops are refused; nothing changes until the previewed plan is
applied, and a plan that no longer matches is refused.

## 10. Stages

| Stage | Status |
|---|---|
| 1. Discovery: source review, data-quality report, architecture, decisions | Done. Data review delivered separately (it names people, so it is not in Git); decisions in [DECISIONS.md](DECISIONS.md) |
| 2. Foundation: database, sign-in, roles and scopes, settings, audit, outbox, cron, health check | Done |
| 3. Visualization and import: org chart, directory, profiles, people records, import with preview/approval | Done |
| 4. Celebrations dashboard: KPIs, calendar with filters, upcoming list with notification status, follow-through | Done |
| 5. Notifications: monthly/advance/day-of/alerts, test mode, preview, history, retries | Done, in test mode until approved |
| 6. Google Calendar | Designed; waiting for approval (Google Cloud project, service account, calendar owner) |
| 7. Testing and deployment | 274 automated acceptance tests (the 133 Phase 1 tests also on PHP 8.1 and 8.3; all 274 on PHP 8.4 with MySQL 8.4); deployment and admin guides; live at `/dash` |
| 8. Business entities: ownership map, profiles, registrations, deadlines, how to renew, review list, workbook import | Built and tested; the entity data loads through Entities → Import workbook. Calendar reminders follow once the dates are confirmed |
| 9. Roster audit and org chart: past employees, separation records and documents, joint leadership, divisions, property groups, chart by structure, reporting line and location | Built and tested; the audited roster loads through Import |

## 11. Acceptance tests (brief §Acceptance → `tests/run.php`)

| Brief requirement | Covered by |
|---|---|
| Correct birthday and service-year calculations | "Birthday, anniversary and service-year rules" |
| Supervisor-only vs executive views | "Access: server-enforced, per role" |
| Inactive employees excluded | "Past employees and people on leave are excluded" |
| Supervisor reassignment updates routing | "Changing the supervisor changes the owner", "Reassignment updates email routing" |
| Missing owner alerts the admin | "Celebrations without an owner alert the designated administrator" (+ not repeated) |
| Missing dates never invent events | "Missing birthday and hire date never create an event", "needs review" |
| Repeated runs never duplicate; failures logged and retried | "A second run…", "A forced re-run creates no duplicates", failure/retry/alert tests |
| Leap-day and rehire rules | Feb 29 tests, "Rehire: anniversary counts from…" |
| Calendar sync without duplicates | Deferred with Stage 6 (stable event IDs designed in GOOGLE.md) |
| Unauthorized URL/API access blocked | Every action as signed-out and as manager; ID-in-URL test; CSRF test |
| Import cannot silently overwrite validated data | Verified-record protection, stale-plan hash, blank-cell tests |
| People who leave are archived, with their history | "Past employees can’t be deleted", "The earlier period stays as history, with where they worked", "Someone with employment history can’t be deleted" |
| Separations take effect on their dates; unknown dates are flagged, never made up | "An upcoming last day keeps someone on the team", "The day after, the first request by anyone moves them to Past employees", "An unknown last day stays blank and is flagged, never filled in with a date" |
| Separation information restricted to authorized people | "Administrators need separation access too", "Managers can’t hold separation access", "The audit log records that it changed, not what it says", "Document titles stay out of the audit log" |
| Employees and 1099 contractors told apart | "Joint managers, the placement note and 1099 status come in", and the type filter |
| Shared leadership, divisions and property groups | "Someone managing jointly sees the person and everyone below them", "A division can have several overseers, each with their own role", "Filtering by a property group includes the properties in it" |
| Unclear placements flagged | "An unclear placement is flagged for leadership" |
| Entity section restricted to authorized executives | "Business entities…": no grant refused, administrators need it too, other roles can't hold it, view can't edit, hidden from organization lists |
| EINs protected | "EINs are masked in the overview", "Each look at an EIN is logged", "EINs never reach the audit log" |
| Ownership easy to revise but consistent | "Ownership loops are refused", "An entity can’t own itself" |
| Deadlines roll forward with reminders | "Marking an annual filing done moves it to next year", "The reminder date is 30 days before the due date" |
| Renewal guides never hold a password | "Refused in a guide…", "A password in the workbook is left out, and never shown in the preview", "No password reached the audit log" |
| Updating keeps existing records | "An older database is brought up to date without losing records", "Running the update again changes nothing" |
| Entity workbook import is safe to repeat | "Applying without a matching preview is refused", "Importing the same workbook again changes nothing" |

Run them with `DC_DB_NAME=dwell_test php tests/run.php` (a separate, disposable database).
