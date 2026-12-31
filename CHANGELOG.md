# Changelog

All notable changes to this plugin are documented here.
Versions follow the git tags, which Packagist reads as releases.

## Unreleased

### Added
- **Sign in with Google** for the mailboxes of the inbox, without an app password. Your company creates its own app at Google once,
  see [docs/mailbox-sign-in.md](docs/mailbox-sign-in.md). Mailboxes with a password work as before (#131).
- **Microsoft 365 and Outlook.com mailboxes** in the inbox, by signing in with Microsoft. They need an app in Microsoft Entra (#132).

### Changed
- All columns of the pipeline board are as tall as the tallest one, and a deal can be dropped anywhere in a column (#129).

### Fixed
- **Move from HubSpot** made open deals of won and lost ones when HubSpot left their stage empty. It now reads **Is Closed Won** and
  **Is closed lost**, and puts them in the first won or lost stage of their pipeline. The preview counts only the deals that will
  be open. Deals that are already in Mautic stay where they are, so move those from an earlier import yourself (#130).
- Closed deals from HubSpot with neither a close date nor the day they came to their stage counted as closed on the day of the
  import. They now count on the day they were created.

## [1.0.15-beta] - 2026-12-31

### Added
- Deals in Mautic's **Reports**, as two data sources: **Deals**, by the day they were created, and **Won and lost deals**, by the
  day they were closed. With columns of the deal, custom fields, the primary contact and the company, filters, sums for each
  currency, five graphs, export, sending by email and widgets on Mautic's dashboard. Everybody sees only the deals they may see
  in the CRM, and a report sent by email has only deals that its owner and the person who saved it last may see (#121).
- A third data source for reports, **Stage changes of deals**, with a row for each move: from which stage, to which, when, by whom
  and after how many days. It answers how many deals came to a stage in a month, and where deals wait the longest (#122).

## [1.0.14-beta] - 2026-12-30

**After you update**
- If you moved from HubSpot with an earlier version, import the same files again: this corrects the days and the notes, and
  nothing is created twice. Changes made in Mautic since then to the same fields are replaced by what is in the files.

### Changed
- **Ask Claude** is now called **MCP server**, because it works with every assistant that supports MCP. The page with the keys
  shows the header to copy, too. Existing keys and the address of the server stay the same.
- The preview of an import has the options for the whole file first, then the columns that go to Mautic. Columns that are left
  out are folded, because an export from HubSpot can have hundreds of them (#118).
- The guide to [moving from HubSpot](docs/hubspot.md) says where to export notes, to clear the filters of tasks, and what isn't
  moved (#119).

### Added
- The import asks in which **time zone** the times in the file are, and suggests yours. Exports from HubSpot don't say it, so
  times could be a few hours off without a warning (#116).
- The preview says how many deals have no stage in the file. They become open deals in the first stage of their pipeline (#113).
- The preview of tasks and notes names contacts that aren't in Mautic. They used to be left out without a word (#117).

### Fixed
- The sales dashboard showed an error after choosing **All pipelines**, or another currency while all pipelines were shown.
- Imported deals seemed to have come to their stage on the day of the import, so nothing was stuck for weeks after a move. The
  import now reads **Date entered current stage** (#111).
- Closed deals without a close date counted as closed on the day of the import. They now count on the day they came to their
  stage, and the preview warns when the file doesn't have it either (#112).
- Notes from HubSpot lost their line breaks, and the end when they were long, because the import took "Body preview" instead of
  "Note body" (#114).
- Names with "ą" were cut in the import, and a person whose name was an email address got this one instead of their own (#115).
- Importing the files again in **Move from HubSpot** kept the days on which records were created and closed, even when they were
  wrong. It corrects them now (#111).

## [1.0.13-beta] - 2026-12-29

**Before you update**
- Deleting a deal now deletes its notes that aren't about a contact, and deleting a contact those that aren't on a deal. Until
  now they stayed in the database, where nobody could see them. The update doesn't touch notes left by earlier versions. To
  delete them, run `mautomic:notes:delete-lost`; it says how many there are and asks first.
- Required custom fields are now really required, also for new deals sent through the API.

### Added
- **Owner** in the campaign action **Create deal**: the owner of the contact, a chosen user or nobody. The new owner gets a
  notification. Campaigns you already have keep creating deals without an owner until you choose one (#105).

### Changed
- `is:mine` in the search of deals and tasks finds those you own, like **Only mine** and **Mine**. It used to find those you
  created (#107).
- A deal created through the API or by a campaign without a currency gets the one most deals have, as in the form. An empty
  currency sent on purpose stays empty (#102).
- The sales dashboard says which period **Win Rate**, **Avg Deal Size** and **Avg Sales Cycle** are about (#107).

### Fixed
- Saving a deal erased the value of a Select field when that option had been renamed or removed. The value stays now, marked as
  no longer on the list. The same goes for values that don't fit after the type of a field was changed (#99).
- A deal could be saved with an empty required custom field. Deals that already lack one can still be moved on the board, and
  the import only warns about it (#101).
- The columns of the pipeline board added up amounts in different currencies. Each currency has its own total now (#100).
- People whose role has only tasks didn't see **CRM** in the menu (#104).
- The timeline of a deal showed buttons for notes, and the task list showed queues, to people who may not change them (#104).
- The permission to export deals had the wrong name in the settings of a role (#104).
- Uploaded import files older than 30 days were deleted only when somebody uploaded another one. The command `mautomic:import`
  does it, too (#106).
- Choosing another pipeline or currency on the sales dashboard changed the period of the goals back to the month (#103).
- Yes/No fields showed 1 or 0 on the deal page, and lost reasons counted a slightly different year than the other charts (#107).

## [1.0.12-beta] - 2026-12-29

Versions 1.0.5 to 1.0.11 were never published, so this is the update from 1.0.4-beta.

**Before you update**
- Back up the database. After Composer, clear the cache and run `mautic:plugins:reload`, see
  [Updating](README.md#updating).
- Roles other than administrators need the new permissions: **CRM settings**, **Export of deals**, **Setting sales goals**
  and **Shared inbox**. Without the first one they can't change deal fields any more.
- Reminders by email, the inbox and imports in the background need cron jobs. The README has them.
- Files of deals are in `var/mautomic_crm/files`. Add this folder to your backups.

### Added
- **Inbox**: connect a mailbox of the team, such as sales@yourcompany.com, and all its messages come to **CRM > Inbox**. The
  team assigns conversations, answers them from the CRM with attachments, and marks them as done; an answer of the customer
  opens a conversation again. A message becomes a contact and a deal with two clicks, and the deal and the contact show their
  emails. It works with any provider that has IMAP and SMTP with a password, and with Gmail and Google Workspace through an
  app password. Microsoft 365 and Outlook.com don't accept passwords and can't be connected yet. Nothing is changed in the
  mailbox, except that answers are saved with the sent messages. Users need the new permission **Shared inbox**;
  administrators have it. New messages come while the page is open, and otherwise with the command `mautomic:mailboxes:sync`.
  See [docs/inbox.md](docs/inbox.md).
- Deals and tasks in Mautic's search at the top of every page, also by the name of the company or the contact. The search
  of the deal and task lists finds them the same way.
- Tasks are completed and opened again with one click, on the task list, on the deal page and on the contact page. The
  task list has the tabs **Open**, **Mine**, **Overdue** and **Completed**, and shows the deal, the contact and who it is
  assigned to.
- **New Deal** on the pipeline board, which starts in that pipeline. Cards show the company and the expected close date, and
  a date that has passed is red.
- **Ask Claude**: connect Claude, or another assistant that speaks MCP, and ask it about deals, tasks, notes and the forecast.
  It can only read, and only what the person who made the key may see. It is off by default; an administrator turns it on in
  the CRM settings, and turning it off stops all keys at once. Keys are personal, work for 30, 90 or 365 days and can be
  deleted. See [docs/mcp-server.md](docs/mcp-server.md) (#75).
- **Stuck deals**: cards on the board show how many days a deal has been in its stage. A stage can have a limit in days,
  and a deal that reaches it gets a warning on the board, on the list and on its page. The new filter **Stuck** of the
  board and the list finds these deals. The dashboard has the average time in each stage and the number of stuck deals.
  Won and lost deals are never stuck, and moving a deal starts the days again (#74).
- **Goals**: how much each person should win every month, quarter or year. The CRM dashboard shows what they and the whole
  team have won, how much is missing, and what the open deals planned for the period should still bring. It has this and the
  last month, quarter and year. A salesperson sees only their own goal. Deals in another currency than the goal are
  mentioned, but not added. Changing goals needs the new permission **Setting sales goals**; administrators have it (#73).
- **Move from HubSpot** in CRM settings: deals, people, tasks and notes, one step after another. HubSpot users are matched
  to users of Mautic, notes keep their author and date, completed tasks their completion date. Every step has a report with
  what was skipped and why, for example notes of deals that weren't imported. Doing a step again creates nothing twice. The
  guide is in `docs/hubspot.md` (#72).
- **Import** on the deal list: a CSV file from HubSpot, Excel or another CRM. The columns of HubSpot are recognised, others
  can be chosen. Before anything is saved, a preview shows how many deals are new, how many will be updated and which rows
  have errors; stages and people that aren't in Mautic can be matched there. People are found by email address and companies
  by name, or created. The ID from the other system is remembered, so importing a newer file updates the deals instead of
  creating them again. A large file is imported in parts with a progress bar, also in the background with the command
  `mautomic:import`, and the skipped rows can be downloaded with the reason (#71).
- **Export** on the deal list: a CSV file with exactly the deals that are on the list, with the chosen columns: also custom
  fields, people, source and lost reason. It opens correctly in Excel, also where the decimal separator is a comma, and no
  value is run as a formula. Users need the new permission **Export of deals**; administrators have it (#70).
- **Source** of a deal, filled in when the deal is created: the campaign that created it, otherwise the latest UTM source
  and medium of the primary contact. It can be changed in the deal form and nothing overwrites it. The dashboard shows
  **Won Deals by Source**, the deal list has a filter, and the API the field `source`. Existing deals start as
  "Unknown" (#69).
- **Files** on the deal page: drop them there or choose them from disk. Each has its name, size, author and date, and is
  on the timeline. Only people who may view the deal can download them, and they are deleted together with the deal. They are
  stored in `var/mautomic_crm/files` of your Mautic, or in the folder set as `mautomic_crm_files_dir` in
  `config/local.php`: add it to your backups (#68).
- **General** page in CRM settings with the allowed file types and the largest size.
- Permission **CRM settings**. It is needed for all CRM settings, also for deal fields and lost reasons, which everyone who
  could create deals was able to change and delete. Administrators have it; give it to other roles that manage the CRM.
- **Snooze** in focus mode: in 1 hour, tomorrow at 9:00, next Monday at 9:00 or a chosen date. The due date moves and the
  task leaves the queue until then (#67).
- Task reminders **when due**, **1 hour before** or **1 day before**. They move with the due date. A date chosen by hand
  still works, and it stays when the due date moves (#67).
- Task reminders by email, with a link to the task. Everyone turns them on for themselves in **Task Queues**; they are off
  at first (#67).
- **Today** and **Overdue**: two task queues that are always up to date with your open tasks, in your time zone. **Start**
  takes you through them one by one. **Task Queues** has its own item in the CRM menu (#66).
- **My tasks** widget for Mautic's main dashboard: overdue tasks, today's tasks and the next 7 days (#66).
- Several people on a deal, each with a role: decision maker, champion, finance, user or other. One of them is the
  primary contact. The deal is on the contact page of each of these people, and the segment filters include all of
  them. Existing deals keep their contact, now as the primary one. In the API, `contact` is the primary contact (#60).
- **Add new** next to it: paste an email address to add someone without leaving the deal. A contact with that address
  is reused, otherwise a new one is created. It needs the permission to create contacts (#82).
- Filters above the pipeline board: owner, company, expected close date and amount, and **Only mine** in one click. The
  number of deals and the total of each column follow the filters. The filters are in the page address, so a copied link
  opens the same view (#62).
- **Add to campaign** in the pipeline settings: when a deal reaches a stage, its primary contact, or everyone on the deal,
  is added to the chosen campaign at once. The contact stays in the campaign when the deal moves on, and the campaign's
  actions work with that deal. Deals that are already at the stage are not affected (#88).
- Campaign action **Create task**: title with contact fields, due in a number of days, priority and assignee. By default
  the task goes to the owner of the deal, or to the owner of the contact if there is none (#65).
- Campaign action **Move deal**: moves the deal whose change of stage started this part of the campaign, otherwise the
  contact's newest open deal in the pipeline of the chosen stage. If nothing was moved, the campaign continues and its
  log says why. Campaigns make the same move of a deal only once until a person moves it, so they can't move it back and
  forth forever. The timeline names the campaign that moved the deal (#65).
- Campaign decision **Deal stage changed**: choose the stage a deal moves to and, if you want, the stage it comes from.
  The contact continues on the "yes" path at once, whether the deal was moved on the board, in a form, through the API or
  by other code. It applies to the primary contact, or to all people on the deal. The contact has to be in the campaign
  already, for example through a segment of contacts with a deal (#52).
- **Timeline** on the deal page: notes, stage changes and completed tasks in one list, newest first, each with its author
  and date. It can be narrowed to one type. The task list next to it shows only open tasks. Stage changes are recorded
  from this version on, whether made on the board, in a form, through the API or in a campaign; earlier ones are not on
  the timeline. Tasks have a completion date, also in the API as `completedAt` and `completedByUser`, which is cleared
  when a task is reopened. Tasks completed earlier get the date of their last change (#64).
- The deal list has the filters of the board plus pipeline, stage, status and custom fields, and tabs above it: **My open
  deals**, **Closing this month** and **Overdue** are there from the start. **Save view** keeps the current filters as
  another tab, private or shared with the team. A shared view shows everyone only the deals they may view; its author or
  an admin can delete it (#63).
- Moving a deal to a lost stage asks for the reason, with an optional comment, on the board, on the deal page and in the
  deal form. The list of reasons is in CRM settings, **Lost Reasons**. The date when a deal was won or lost is saved
  automatically and cleared together with the reason when the deal is reopened. The dashboard shows the most common
  reasons. The API accepts a lost deal without a reason and has the new fields `lostReason`, `lostComment` and
  `closedAt` (#61).
- **CRM** tab on the contact page with the contact's deals, open tasks and latest notes, and buttons that
  start a new deal, task or note for that contact (#58).
- **Deals** tab on the company page with the totals of open and won deals per currency, the list of deals, and a
  button that starts a new deal for that company. It needs Mautic 7.3 (#59).

### Changed
- A contact, a company or a deal in a form is found by typing a part of its name or email address. Only records that the
  person may view are offered.
- The deal form shows only the stages of the chosen pipeline. A new deal has no expected close date until somebody enters
  it (it was today), starts in the default pipeline and has the currency that most deals have.
- The deal list shows company, stage with pipeline, close date, owner and contact.
- The order in the CRM menu: Dashboard, Deals, Pipelines, Tasks, Task Queues.
- Only one pipeline is the default one: choosing another turns the previous one off.
- The API answers with an error, and saves nothing, when the owner doesn't exist or a custom field has a wrong value. When
  only `stage` is sent, the pipeline follows it.
- "Own" deals, tasks and task queues are those you are the owner of, as with contacts in Mautic. A record without an
  owner belongs to whoever created it. Until now only the creator counted, so a salesperson couldn't see a deal that
  someone else had assigned to them. Notes still belong to their author.
- The pipeline board, the CRM dashboard and the forecast API cover only the deals the user may view. They showed the names
  and amounts of everyone's deals. On the board, only cards of deals the user may edit can be moved.
- The CRM dashboard no longer adds up different currencies: it shows the most used one, says which deals are left out and
  lets you choose another. In the API, `forecast` has the new parameter `currency` and the keys `currency` and
  `currencies`.
- New look of the CRM dashboard. Its charts no longer load a script from another server.
- A shared task queue can be used by everyone who may view tasks, others only by their owner or with "view other".
- Clearer deal page: amount, close date, owner, contact and company are always visible at the top, the stages are
  one progress bar with won and lost next to it, and people, description, custom fields and activity are in the
  right column. The "Details" toggle is gone, empty custom fields are not listed, and red is kept for overdue
  tasks (#79).

### Fixed
- The installation steps in the README left out clearing the cache. Without it Mautic didn't find the plugin.
- The questions before deleting a deal, a pipeline, a task, a task queue or a custom field showed a translation key.
- In focus mode an urgent task has a red label and a high one a yellow label. Urgent had the same blue label as normal.
- Contacts and companies after the first 200 could not be chosen for a deal, a task or a note, also through the API.
- A deal with a custom field of the type date could not be edited any more, nor one with a number typed with a comma.
- **Apply** in the deal form emptied the custom fields, and the next save lost their values.
- Editing a deal in an unpublished pipeline moved it to another pipeline. A stage of another pipeline left the deal on
  neither board.
- An alias of a custom field with spaces or accents broke every deal form. A pipeline or a stage that has deals can't be
  deleted any more, as the deals lost their place.
- The deal page shows only notes and tasks that the person may view, and only such tasks can be added to a queue.
- Focus mode follows the order chosen for the queue, and leaves out tasks completed elsewhere. A task is in a queue once.
- The reminder of a task that nobody has waits until somebody is assigned. It was lost.
- At-risk deals no longer include deals that close today for people west of Greenwich.
- The form of a pipeline accepted stages without a name, which ended in an error page, and probabilities over 100%.
- Pages of deals, tasks, pipelines and task queues failed with an error for everyone who isn't an administrator.
- **Clone** on a deal opened the list. It now opens a form with a copy of the deal, with its people and custom fields.
- Merging two contacts or two companies in Mautic moves the deals, tasks and notes to the one that stays. They lost their
  contact or company.
- Editing and deleting notes, and tasks opened from a deal, ignored permissions. A note can't be deleted by a link any more.
- The names of the CRM permissions on the role page showed translation keys.
- Changing a task through the API without sending its status or priority failed with an error.
- `mautomic:tasks:send-reminders` sends each reminder once. It sent the same notification again on every run.
- A reminder moved to a new date after it was sent comes again, and so does the reminder of a copied task.
- The due date in a reminder is in the time zone of the person who gets it.
- Focus mode asks for permission to view tasks, and **Done** and **Skip** for permission to edit them. It checked neither.
- **Add Stage** in the pipeline settings could overwrite an existing stage, and with it the stage of its deals.
- New deals keep the stage chosen in the campaign action **Create deal** or in the deal form. They always
  landed in the pipeline's first stage. A stage of another pipeline still falls back to the first one.
- Segment filters **Deal Pipeline** and **Deal Stage** list the pipelines and stages to choose from, and
  offer only the operators that fit a list (#51).
- Task queue focus mode: **Done** and **Skip** save the progress and show the next task. They opened a page
  of raw JSON and the queue never moved on.
- Messages after adding tasks to a queue and after changing a deal's stage showed a translation key.
- Queue names with quotes or tags broke the "Add to Queue" confirmation.
- Editing a deal, task or note cleared its contact when that contact was not among the first 200 on the list.
  The same went for a deal's company.
- The number of deals and the total of a column on the pipeline board change as soon as a card is moved. They were
  right only after a page reload.
- The new note form ignored the "create notes" permission.
- The CRM dashboard failed in a Mautic with a table prefix.
- The CRM dashboard counted won and lost deals by the date of their last change. It now uses the date when they were
  closed. For deals closed before this version, the date of the last stage change is used.

### Development
- CI updates a Mautic with version 1.0.4-beta, with and without a table prefix, and compares its tables with the entities.
- Browser tests for campaigns, segments, the pipeline board and task queues, and an E2E workflow in GitHub Actions.

## [1.0.4-beta] - 2026-12-21

### Changed
- Requires Mautic 7.2 or newer (`mautic/core-lib: ^7.2`).
- Pipeline board follows the active Mautic theme (design tokens instead of hard-coded colours).
- Package metadata prepared for Packagist (homepage, support links, no package-level `minimum-stability`).

### Fixed
- Compatibility with Mautic 7.3: services are injected through `#[Required]` autowire methods,
  controllers no longer call `getModel()` with strings, and all PHPStan rules of Mautic 7.3 pass (#46).
- Contact and owner icons on the pipeline board were invisible (FontAwesome is not loaded in Mautic 7).
- Contact ID was appended to every contact name on the pipeline board.

## [1.0.3-beta] - 2026-04-07

### Added
- Campaign action **Create deal** with contact field tokens in the deal name (#42).

### Fixed
- Removed broken campaign code that the action replaces.

## [1.0.2-beta] - 2026-03-12

### Added
- Sales dashboard with revenue forecasting, KPI cards and charts (#23).
- Task queues, focus mode and task reminders (#22), with an "Add to Queue" bulk action.
- CRM settings page with tab navigation; Deal Fields moved there (#27).
- Task link on the deal detail page (#38).

### Fixed
- Missing translation and form option for the "urgent" task priority (#30).
- Deprecated `Application::add()` replaced with `addCommand()`.

## [1.0.1-beta] - 2026-03-06

### Added
- Drag-and-drop of deals between stages on the pipeline board (#16).
- Contact and company on the deal form and detail view (#17).
- GPL-3.0-or-later license file.

### Changed
- Board view is the default tab on the pipeline detail page (#15).
- Recent activity removed from the pipeline view (#14).

## [1.0.0-beta] - 2026-03-03

First release: deals, pipelines and stages, tasks, notes with an activity timeline,
custom deal fields, pipeline board view, campaign and segment integration, permissions,
REST API and E2E tests.

[1.0.15-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.14-beta...1.0.15-beta
[1.0.14-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.13-beta...1.0.14-beta
[1.0.13-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.12-beta...1.0.13-beta
[1.0.12-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.4-beta...1.0.12-beta
[1.0.4-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.3-beta...1.0.4-beta
[1.0.3-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.2-beta...1.0.3-beta
[1.0.2-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.1-beta...1.0.2-beta
[1.0.1-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.0-beta...1.0.1-beta
[1.0.0-beta]: https://github.com/mautomic-com/mautic-crm-bundle/releases/tag/1.0.0-beta
