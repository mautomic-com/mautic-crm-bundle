# Architecture

A Mautic 7 plugin that follows Mautic's own bundle structure: no custom framework, no changes to Mautic core.
The code is the reference for fields and mappings; this page explains how the pieces fit.

## Domain

```
Pipeline 1──* Stage                      (stage: order, probability 0–100, type open|won|lost)
Deal *──1 Pipeline, *──1 Stage           (both required)
Deal *──0..1 Contact (Lead), Company, Owner (User), Category
Deal *──0..1 LostReason                  (why it was lost; the list is managed in CRM settings)
Deal 1──* DealContact *──1 Contact       (the people on a deal, each with a role)
Deal 1──* DealFieldValue *──1 DealField  (custom deal properties, defined in CRM settings)
Task *──0..1 Deal, Contact; *──0..1 Owner
Deal 1──* DealStageChange                (one move to another stage: from, to, when and by whom)
Deal 1──* CampaignDeal                   (the contact this deal brought into a campaign)
DealView                                 (filters of the deal list saved under a name, private or shared)
Mailbox 1──* MailThread 1──* MailMessage (a shared mailbox, its conversations and their messages as text)
MailThread *──0..1 Owner (User), Contact, Deal
TaskQueue 1──* TaskQueueItem *──1 Task   (a saved, ordered list of tasks to work through)
Note *──0..1 Deal, Contact               (type: general, call, meeting, email)
```

The queues "Today" and "Overdue" are not saved as a `TaskQueue`. `Helper/MyTasks` reads them from the open tasks assigned to the
current user each time, with days in that user's time zone. The progress in focus mode is kept in the session. Tasks due earlier
today belong to "Today", not to "Overdue".

Won and lost stages are terminal: a deal in one of them is closed. Exactly one pipeline is the default, and a new
deal gets the default pipeline and its first stage (`DealModel::getEntity()`, enforced again in `saveEntity()`).

`Deal::$closeDate` is the planned date, `Deal::$closedAt` the day the deal was really won or lost.
`Deal::updateClosing()` runs on every save and makes `closedAt`, `lostReason` and `lostComment` match the stage: an
open deal has none of them. The dialog and the deal form ask for a reason; the API and campaigns may leave it out, and
such a deal shows "No reason given". Count won and lost deals by `closedAt`, not by the date of the last change.

`DealModel::saveEntity()` records every stage change as a `DealStageChange`, so always save a deal through the model. Use
these records for the time spent in a stage, not the audit log. They start with version 1.0.8. `Task::updateCompletion()`
does for the completion date of a task what `updateClosing()` does for a deal. `DealTimeline` puts it all in one list.

`Deal::$contact` is the primary contact, and `Deal::setContact()` also puts them among the people on the deal. To find
the deals of a contact, look at the people (`DealContactRepository::isOnDeal()`), not at `contact` alone.

`DealFilters` reads the filters of the board and the deal list from the page address, and `DealView::$filters` keeps the
same array. So a view has no state of its own: its tab is a link with its filters, and the tab is active when the list has
exactly these filters. An owner `me` stands for whoever looks at the list. Views never widen what a user may see.

`Deal::$stageSince` is when the deal came to its stage. `DealModel::saveEntity()` sets it and copies the old value to
`DealStageChange::$fromSince`, so the time in a stage needs no look at other changes. `Deal::isStuck()` and
`DealRepository::addStuckCondition()` must give the same answer.

`AccessKey` lets an assistant read the CRM as its user, see [mcp-server.md](mcp-server.md).

`Mail/MailboxSync` reads the inbox and the folder with sent messages of a `Mailbox`, always read-only, and remembers the last
message of each folder. The page of the inbox and the cron job both run it, so it takes a lock in the database. A message is
known by its Message-ID, also when it was sent from the CRM or the server numbers its messages anew. It belongs to the
conversation of the message it answers; `MailMessage::$rootHash`, the first message of a conversation, joins them when the
answer is read first. Only text is kept: `HtmlToText` drops the HTML, and attachments are read from the mailbox on demand.
`ImapClient` is our own, because PHP's imap extension is often missing and can't sign in with a token, which Microsoft needs.

`Mail/OAuth` signs in to mailboxes with Google and Microsoft. `Providers` has their addresses and mail servers. They are in the
code on purpose: a token never goes to a server from the form or the database. `SignIn` leads to their page and back (state and
PKCE, kept in the session and valid once), `TokenClient` talks to them, and `AccessTokens` renews the token of a `Mailbox` when
`MailConnection` needs one. The app of the company is in the CRM settings (`Apps`). Tests replace `Providers` and `TokenClient`
and use the mail server in `Tests/Fixtures`.

`Goal` is the goal of a person from one month on, until their next `Goal`. `SalesGoals` works out the goal of any period from
them and compares it with `ForecastModel::getWonByPerson()`.

All tables start with `mautomic_` (Mautic adds the instance's table prefix on top).

## Layers

Every entity uses the same stack as Mautic's own bundles; dependencies only point down:

```
Entity (loadMetadata() with ClassMetadataBuilder)  →  Repository (extends CommonRepository)
  →  Model (extends FormModel; ForecastModel is a read-only query service)
    →  Controller (extends AbstractStandardFormController; Api/ controllers for REST)
      →  Form/Type  →  Resources/views (Twig)
```

`harness/check-architecture.sh` enforces the structural part, and CI runs it.

## Integration with Mautic

| Where | What | Code |
|---|---|---|
| Campaign builder | "Create deal" action, with `{contactfield=…}` tokens in the deal name; the new owner gets a notification | `EventListener/CampaignSubscriber.php`, `Helper/DealNotifier.php` |
| Campaign builder | "Create task" and "Move deal" actions | `EventListener/CampaignDealActionSubscriber.php` |
| Campaign builder | "Deal stage changed" decision, for the primary contact or everyone on the deal | `EventListener/CampaignStageDecisionSubscriber.php` |
| Deal list | Import of a CSV file: `ImportRunner` reads it in parts, a `RecordImporter` for each kind of record checks and saves a row, `Records` finds what the rows refer to | `Import/`, `Controller/ImportController.php`, `Command/ImportCommand.php` |
| CRM settings | "Move from HubSpot": the same imports in the right order, marked with `ImportOptions::$isHubSpot` | `Controller/HubSpotController.php` |
| Pipeline settings | "Add to campaign" on a stage | `EventListener/StageCampaignSubscriber.php` |
| Contact page | **CRM** tab: deals, emails, open tasks, latest notes; the buttons open the forms with `?contactId=` | `EventListener/ContactTabSubscriber.php`, `Controller/PrefillTrait.php` |
| Company page (Mautic 7.3+) | **Deals** tab: totals per currency, open deals, won and lost deals; the button opens the form with `?companyId=` | `EventListener/CompanyTabSubscriber.php`, `Controller/PrefillTrait.php` |
| Segment builder | Contact filters: deal pipeline, deal stage, deal amount; they match everyone on the deal | `EventListener/SegmentSubscriber.php`, `Segment/DealFilterQueryBuilder.php` |
| Deleting a deal or a contact | Notes that no page would show any more go with it; `mautomic:notes:delete-lost` finds those from before 1.0.13 | `Model/DealModel.php`, `EventListener/ContactDeleteSubscriber.php`, `Command/DeleteLostNotesCommand.php` |
| Search at the top of Mautic | Deals and tasks | `EventListener/SearchSubscriber.php`, `Resources/views/Search/` |
| Mautic's selects that search while typing | Contacts, companies and deals in forms: use `RecordType`, never an `EntityType` with a limit, which refuses the records after it | `Form/Type/RecordType.php`, `Form/RecordChoices.php`, `Controller/AjaxController.php` |
| Audit log | Deal create/update entries | `EventListener/DealSubscriber.php` |
| Task list | "Add to queue" batch button | `EventListener/TaskButtonSubscriber.php` |
| Main dashboard | "My tasks" widget | `EventListener/DashboardSubscriber.php` |
| Reports | The data sources "Deals", "Won and lost deals" and "Stage changes of deals" | `EventListener/ReportSubscriber.php`, `Report/` |
| Notifications and email | Task reminders, sent by `mautomic:tasks:send-reminders` (cron) | `Command/SendTaskRemindersCommand.php`, `Helper/TaskReminder.php` |
| Plugin install and update | The list of lost reasons to start with | `EventListener/DefaultLostReasonsSubscriber.php` |
| Own events | Pre/post save and delete for each entity, `DEAL_STAGE_CHANGED` with the `DealStageChange`, and `DEAL_STAGE_ENTERED`, also for a new deal | `MautomicCrmEvents.php` |

The "Deal stage changed" decision runs campaigns while the deal is being saved, with its own `RealTimeExecutioner` and
`DealContactTracker` (see `Config/services.php`). Mautic's shared ones keep the current contact, so a deal moved by a campaign
would disturb the campaign that moved it. An error in a campaign is logged and does not stop the change of the stage.

`CampaignDealFinder` says which deal an action is about. The decision keeps the ID of its deal in the metadata of Mautic's
campaign log, and the actions below it look it up there. For a campaign started from a stage, `CampaignDeal` keeps the deal.
In other cases they use the contact's newest open deal.

`StageCampaignSubscriber` adds contacts as if by hand, otherwise `mautic:campaigns:rebuild` would remove those who are not in a
segment of the campaign. A deal saved by a campaign (`DealModel::saveByCampaign()`) never restarts a campaign for a contact who
has been in it, so campaigns can't keep starting each other.

Campaigns move deals with `DealModel::moveByCampaign()`. It records the campaign instead of the user in `DealStageChange`, and
refuses a move that a campaign has already made since a person last moved the deal. That is what ends a circle of campaigns,
also when cron runs them hours apart.

`Task` works out `reminderDate` from `reminderType` whenever one of them or the due date changes, so forms, the API and campaigns
follow the same rules. The cron job marks a reminder as sent before it sends it (`TaskRepository::claimReminder()`): with two jobs
at the same time nobody gets it twice. Whether a user wants emails is one of Mautic's user preferences. A snoozed task has a
later due date and `snoozedUntil`, which hides it from the queues also when both times are on the same day.

Reports need care, because Mautic checks who may open a report but not what is in it:

- `ReportVisibility` says whose deals a report may show. In the cron job for scheduled reports nobody is logged in, so the owner
  of the report counts, together with the person who saved it last. The owner alone isn't enough: whoever may edit a report can
  choose another one, or send the report of somebody else to their own address. It reads the permissions itself, because
  `CorePermissions::isGranted()` remembers its answers without the user, and the next report can be by somebody else.
- Mautic keeps the content of a dashboard widget in a cache which users share. `ReportSubscriber` adds the user to the parameters
  of a widget with deals, which are a part of the key.
- Mautic ignores the `formula` of a filter for "not equal", "empty" and "not empty", and fails on "contains" for numbers and days.
  `DealColumns` therefore uses real columns as keys, and lists the operators that work.
- A report that adds up `d.amount` is grouped by currency when it is saved, see `onReportPreSave()`. A column that is chosen and
  added up is removed from the chosen ones there, because the page of such a report fails in Mautic.
- `StageChangeColumns` joins the moves as a subquery with names and days ready. As formulas they would split groups, because
  Mautic groups also by the columns inside a formula.

Templates style themselves with Mautic's CSS custom properties (`--layer-01`, `--text-primary`, …) with fallbacks,
so they follow whatever admin theme is active. The plugin ships no CSS for other plugins and expects none.

## Routes, API, permissions

- UI under `/s/mautomic/…` (dashboard, pipelines, deals, tasks, task-queues, notes) and settings under
  `/s/mautomic-crm/settings`. Route names: `mautic_mautomic_crm_{entity}_index|action`; `routeBase` is
  `mautomic_crm_{entity}`.
- REST API under `/api/mautomic/…` for pipelines, deals, tasks, notes, task-queues and deal-fields (standard
  entity routes), plus `/api/mautomic/forecast`. An API controller's `entityNameMulti` must equal the route's
  `name` in `Config/config.php` (`mautomic_deals`, not `deals`).
- One permission class, `MautomicCrmPermissions` (`mautomic_crm`). Pipelines use standard permissions
  (view, create, edit, delete, publish); deals, tasks and notes use extended ones (adds viewown, editown,
  deleteown). Setting goals, the export of deals, the shared inbox and the CRM settings have their own permissions.
- Pages that aren't about one entity: inbox (`Controller/InboxController.php`), import, export, files, goals, settings, and the tick that completes a task
  (`Controller/TaskCompletionController.php`). The assistant answers at a public address with its own keys, see
  `docs/mcp-server.md`.
- `getPermissionUser()` of deals, tasks and task queues says whose record it is: its owner, or its creator when it has no
  owner. Mautic uses it for pages and the API. Queries do the same through `Helper/OwnRecordsTrait.php`, and other
  code asks `Helper/RecordVisibility.php`. Never compare `createdBy` yourself.

## Menu

A top-level "CRM" item with Dashboard, Inbox, Deals, Pipelines, Tasks and Task Queues, and CRM settings in the admin menu.
