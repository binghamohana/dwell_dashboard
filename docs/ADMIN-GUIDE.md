# Admin guide

**Address:** `https://www.58dwell.com/dash/`. Sign in with your work email (or "Sign in with Google"
once it's set up). Sessions last 7 days per device.

## First-time setup

The quickest way in is the **setup workbook**: one Excel file with a sheet each for companies, legal
entities, properties, departments and people. The lists on the People sheet come from the other sheets,
so every person links to real records instead of free text.

1. **Settings:** check the celebration rules (February 29, anniversaries from the most recent hire,
   contractors, birth year) and the email schedule. Pick yourself as the **test-mode inbox**.
2. **Import → Download the template.** Fill in the sheets in order (the "Start here" sheet explains each
   column):
   - **Companies:** Dwell Communities and 58 Place are already there.
   - **Legal entities:** each employer of record, its type (Employer or Contractors (1099)) and company.
     Put spellings from payroll/HR exports in *Also known as* so later HR files match automatically. For
     the org chart: *Under the oversight of* (the entity it sits under) and *Overseen by* (who leads it).
   - **Properties:** every community, office and team, its company, address and **property manager**
     (the fallback when someone's supervisor isn't available). *Part of* puts a property inside a group
     run by one manager.
   - **Departments:** Leasing, Maintenance, and so on. *Part of* makes one a division of a legal entity,
     such as a construction division.
   - **People:** one row per current team member. Most important: **Supervisor** and **Work email** (they
     decide who gets each reminder). *Also reports to* is for joint leadership. Birthdays are month and
     day only.
3. **Import → upload the workbook → review.** The review shows the organization records to create or
   update, then every person, with notes for anything that looks wrong. **Apply** saves it all at once.
   Upload an updated copy any time: unchanged rows are skipped, blank cells never erase saved data,
   and verified records are protected.
4. **People records:** work through the "Needs" filters (*No supervisor*, *No work email*, birthdays to
   review). Tick **Verified** once a record is checked against HR; imports then can't change it without
   your approval.
5. **Users & access:** add executives and managers (see *Roles* below). Each manager must be linked to
   their own record so the app knows whose information they may see.
6. **Notifications → Preview a day:** pick the 1st of next month and read exactly what each supervisor
   would receive. Run today's check in test mode and look at the copies in your inbox.
7. When leadership approves: **Notifications → Live**, type `GO LIVE`.

The raw HR export (e.g. *Cross Company Employee Data*) can also be imported directly: choose its main
sheet, match each company/division spelling to a record (or create one), review and apply.

Please don't edit the tables in phpMyAdmin: the app keeps IDs, links between records, data checks and the
audit log consistent, and direct edits bypass all of them.

## Everyday tasks

| I want to… | Do this |
|---|---|
| See what's coming up | **Dashboard** (next 30 days, counts, data issues, email status) or **Celebrations** (month grid or list; filter by company, property, department, type, "without an owner") |
| Find someone | **Directory** (search, filter, group by property or company) or **Org chart** → *Find a person* |
| See the structure | **Org chart**: *Structure*, *Reporting lines* or *Locations* (see [The org chart](#the-org-chart)). Drag to move, scroll or pinch to zoom, click a group to open it, click a person for their profile. The round button on a card shows or hides what's under it; the side buttons zoom, fit, expand all or collapse all |
| Add or change a person | **People records → Add person**, or open a profile → **Edit** |
| Someone is leaving, or has left | **Past employees → Someone is leaving**, or their profile → **Leaving** (see [When someone leaves](#when-someone-leaves)) |
| Someone was rehired, or didn't leave after all | Their profile → **Back on the team** → *They were rehired* with the new start date, or *They never left*. Before their last day: **They're staying** (an import does the rehire automatically when it sees a later hire date) |
| See only employees, or only 1099 contractors | The *Everyone* filter in the directory, the org chart, People records and Past employees. Contractors carry a **1099** tag everywhere |
| Change who reminds someone | Set their **Supervisor**, or a **Celebration owner** for special cases. The profile shows who it is and why |
| Someone prefers no birthday fuss | Edit → untick *Celebrate their birthday* |
| Upload a photo | Edit → **Upload approved photo** (only with the person's OK; visible to signed-in staff only) |
| Add or change many people or properties at once | Update your setup workbook and **Import** it again |
| Re-import a newer HR file | **Import** again. Unchanged people show "No change"; verified records are protected; people missing from the file are listed but only move to Past employees if you tick them. A name that is nearly the same as a saved one asks whether it's the same person |
| Mark a celebration as done | Click it (dashboard or calendar) → **Planned / Celebrated / Skipped** |
| Check an email | **Notifications** → click a row to see the message exactly as sent, who it was for, and any error. **Retry** failed ones after fixing the mail settings |
| See who changed what | **Audit log**, or a profile → *View change history* |

## When someone leaves

**Past employees → Someone is leaving**, or open their profile → **Leaving**. Enter their last day:

- **Still ahead:** they stay on the team through that day, with a "Last day" tag, and move to Past
  employees by themselves the day after.
- **Already passed:** they move now.
- **Not known:** leave it blank. They move now and are marked **To confirm** until someone enters the
  date. Dwell Central never fills in a date by itself.

Nobody is deleted. The profile keeps their previous title, division, location, manager and start date, and
someone who comes back keeps the earlier period under *Earlier employment*. Only a record added by mistake
can be deleted, and only while it has no history.

**Why they left is confidential.** The separation type (*Resigned*, *Terminated*, *Contract completed*,
*Other*), the notes and the documents are shown only to people given access to **separation records**
(see [Roles](#roles)). With it: profile → **Separation record** for the type and notes, and *Documents* →
**Add a document** for letters and agreements (PDF, Word, Excel, image, email or text, up to 20 MB).
Opening or removing a document is recorded in the audit log; the type, the notes and document names never
appear there.

Three things are left for you to settle. If they have a sign-in account, the Past employees page shows
**Can still sign in**: turn the account off under **Users & access**. If they supervised people, the
dashboard counts who needs a new supervisor. If they ran a property or led a division, Organization shows
"has left" next to their name.

## The org chart

Three views of the same people:

- **Structure:** legal entities, the entities and divisions under each, then locations and people. A box
  says who leads it; two or more names mean they lead it together, as equals.
- **Reporting lines:** who reports to whom. People who report to the same leaders jointly are in one
  *Report jointly to* group.
- **Locations:** where people physically work.

Each card keeps four things apart: the **employer** and department, where the person **works**, who they
**report to**, and what they **oversee**.

| To change… | Do this |
|---|---|
| Who someone reports to | Their profile → **Edit** → **Supervisor** |
| Two or more people sharing that role | The same form → **Also reports to**. They see and look after that person exactly like the supervisor does |
| Who leads a company or division | **Organization** → Legal entities or Departments → **Overseen by**, with an optional part such as "Executive oversight" |
| Who runs a property | **Organization** → Properties → **Property manager** |
| Where an entity, division or property sits | **Organization** → *Under the oversight of* (entities) or *Part of* (departments and properties). This is about the chart only; ownership is under Entities |
| Someone whose place isn't clear yet | Their profile → **Edit** → **Placement to confirm**: write the open question. They stay flagged on the chart, the directory and the dashboard until you clear it |

## Roles

| Role | Sees | Can |
|---|---|---|
| **System administrator** | Everyone, every field | Everything: records, imports, organization, users, settings, email mode, audit log |
| **Executive leadership** | Everyone (read-only), including past employees | Dashboard, calendar, notification history, mark celebrations; opt in to the organization-wide monthly report |
| **Property manager / supervisor** | Current team only: themselves, everyone below them in the reporting chain (including people they manage jointly), their dotted-line reports, everyone at properties they manage (or are given under *Also sees everyone at*), and anyone they're the assigned owner for | Dashboard, calendar and directory for those people; mark celebrations |
| **Employee** (future) | Current team: name, title, property, department, supervisor, photo | Directory and org chart only |

Access is checked on the server for every request. Changing someone's role or email, or disabling them,
signs them out everywhere.

**Business entities** are a separate grant: nobody has it until you give it, administrators included.
Open the person in Users & access and set *Business entities* to *Can view* or *Can view and edit*
(only executives and system administrators can be given it). From the server:
`sudo -u www-data php bin/admin.php entities someone@yourdomain.com view` (or `edit`, or `none`).

**Separation records** (why someone left, notes and documents) work the same way: nobody has access until
you set *Separation records* for them, and only executives and system administrators can have it. Without
it, the Past employees page shows names, previous roles and dates only. From the server:
`sudo -u www-data php bin/admin.php separations someone@yourdomain.com view` (or `edit`, or `none`).

**Adding a user:** Users & access → Add user → name, email, role, linked record. Tick *Email them an
invitation* (or copy the link and send it yourself). Invitations work for 7 days; password-reset links
for 24 hours. With Google sign-in on, people can simply sign in with Google.

**Alerts:** tick *Send them "no celebration owner" and delivery-failure alerts* for the administrators who
should handle those (if nobody is ticked, every system administrator gets them).

## Business entities

The **Entities** page answers four questions about any entity: where it's registered, what's due next,
where to go to take care of it, and how to renew it.

| I want to… | Do this |
|---|---|
| Load or refresh the entity records | **Entities → Import workbook**, choose the entity workbook, read the preview, **Apply changes**. Safe to repeat: matching rows are updated, blank cells never erase anything, and a filing you've marked done keeps its newer date |
| See how everything fits together | **Map**. Drag to move, scroll to zoom; the side buttons fit, expand or collapse. Dashed lines aren't confirmed yet; dotted lines are additional owners. *People and outside owners* and *Closed entities* switch those on or off |
| Place an entity that has no owner yet | It's in *Not on the map*. Open it → **Owned by → Add owner**: another entity, or a person or outside party, with the share and role if known. **Confirm** once it's verified |
| Record that a filing was done | **Due dates** or the profile → **Mark done**. Yearly, quarterly and monthly filings move to their next date |
| Plan the renewal season | **How to renew** → the checklist at the top: what to gather, and every filing of the next 12 months in order |
| Renew one entity's license or registration | **Due dates** or the profile → **Steps**: the numbers you'll be asked for (click one to copy it), where to sign in, what to have ready, the steps and what to watch for. Then **Mark done** |
| Renew many at once | **How to renew** → the guide: every entity it covers, with its numbers, due date and fee |
| Correct a guide when an agency changes something | **How to renew** → the guide's pencil button. One item per line; web addresses become links. Update *Checked on* too |
| Give a filing its guide | Profile → the filing's pencil button → **How to renew it** |
| Change a due date, fee or link | Profile → the filing's pencil button |
| Work through the open questions | **Review** → read the next step → fix the record → **Resolve** with a short note (the note and your name are kept) |
| See an EIN | Profile → **Show** next to the masked number. Each look is recorded in the audit log |

The entity workbook contains EINs. Keep it off shared drives and email, and out of the code repository.

**No passwords in guides.** Everyone with entity access can read them, so a guide names the
password-manager item to use. Text like "Password: …" is refused, in the form and in the workbook.

## Celebration emails

| Mode | What happens |
|---|---|
| **Off** | Nothing is prepared or sent |
| **Test** (default) | Everything is prepared exactly as live, labelled `[TEST]`, and delivered only to the test-mode inbox (Settings), or just recorded if none is chosen |
| **Live** | Supervisors and owners receive their emails |

What goes out and when: [POLICIES.md](POLICIES.md#when-messages-go-out). The **Notifications** page shows
the mode, whether the background job is running, the mail server, and every message with its status
(*Sent*, *Queued*, *Failed*, *Recorded only*, *Cancelled*). **Preview a day** shows what any date would
produce without sending. **Run today's check now** runs it immediately (safe to repeat: nothing is
sent twice).

## Data quality checklist

The dashboard's **Data to tidy up** panel links to each list:

- **No celebration owner**: active people nobody will be reminded about. Add a supervisor (with a work
  email) or a property manager.
- **Placement to confirm**: someone wrote an open question about where they belong on the org chart.
- **Last day to confirm**: past employees whose last day nobody has entered yet.
- **Supervisor has left**: choose who they report to now.
- **No supervisor**: grouped under *No supervisor recorded* in the reporting lines. Expected for the top of
  the organization.
- **Birthday needs review / No birthday**: not celebrated until fixed.
- **No hire date**: no work anniversaries.
- **No work email**: they can't receive reminders as a supervisor.
- **Not yet verified**: records nobody has checked against HR yet.

## Troubleshooting

| Symptom | Check |
|---|---|
| Dashboard says background tasks haven't run | The cron job ([DEPLOYMENT.md](DEPLOYMENT.md) step 6). Run `sudo -u www-data php /var/www/dwell-central/bin/cron.php` by hand; see `storage/logs/cron.log` |
| Emails "Recorded only" | Test mode with no test inbox chosen (Settings), or that's intended |
| Emails go to the log instead of being sent | `mail.transport` in `config/config.php` is `log`; set `smtp` |
| Email failed | Notifications shows the server's reply (e.g. a wrong app password). Fix `config.php`, then **Retry**. `bin/check.php --send-test=you@…` tests from the server |
| A manager sees too much or too little | Users & access: their linked record and *Also sees everyone at*; then their reporting line in People records |
| Someone isn't on the org chart | Past employees and filtered-out companies/properties aren't shown; check the filters |
| Someone still shows after their last day | They move with the first page anyone opens after midnight (Eastern). Reload the page |
| A document won't upload | Check its type and size. If the form says "up to 2 MB", see *Room for documents* in [DEPLOYMENT.md](DEPLOYMENT.md) |
| An import says "something changed since you reviewed" | Someone edited a record meanwhile; the preview refreshes, review and apply again |
| "Dwell Central is temporarily unavailable" | Database or config problem: `sudo -u www-data php bin/check.php`; details in `storage/logs/php-error.log` |

## Ownership and costs

Everything runs on Dwell's server: code (also in the `binghamohana/dwell_dashboard` repository), the
MySQL database, staff photos and backups. Accounts live in the app's own database. Running cost: **$0**
beyond the existing server and email account. Google sign-in and calendar use a Dwell-owned Google Cloud
project (no cost at this scale).
