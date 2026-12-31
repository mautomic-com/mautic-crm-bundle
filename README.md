# Mautic CRM Plugin (by Mautomic)

HubSpot-style CRM plugin for [Mautic](https://mautic.org/) 7 — deals, pipelines, tasks, and notes.

## Screenshots

![Pipeline board with deals in stages](docs/images/pipeline.png)
*Pipeline board: drag deals between stages, see their days in the stage, and spot the stuck ones*

![Sales dashboard with goals and charts](docs/images/dashboard.png)
*Dashboard: goals of the team, open pipeline by stage, won deals per month, top deals, and why deals were lost*

![Deal page with tasks, files, people and timeline](docs/images/deal.png)
*Deal page: stages, tasks, files, people with their roles, and one timeline with emails, notes and stage changes*

![Shared inbox of the team](docs/images/inbox.png)
*Inbox: the mailbox of your team, with the deal and the owner of every conversation*

![Conversation with a customer](docs/images/inbox-conversation.png)
*Conversation: read and answer emails next to the deal they belong to*

![Task list](docs/images/tasks.png)
*Tasks: completed with one click, with the deal and the person they are about*

The screenshots show Mautic in its default look. The people, companies and amounts in them are made up.

## Features

- **Sales Dashboard**: open deals, weighted forecast, win rate, average deal size and sales cycle, open pipeline by stage, won deals per month, at-risk and top deals, and why deals were lost — by pipeline and currency
- **Pipelines & Stages**: Configurable sales pipelines with ordered stages, probabilities, and win/loss types — includes Kanban board view with filters by owner, company, close date and amount
- **Deals**: Track revenue opportunities linked to a company, a pipeline stage, and several contacts, each with a role, and why they were lost; the list has filters, also by custom fields, and saves them as views, private or shared with the team
- **Timeline**: Notes, emails, stage changes, completed tasks and files of a deal in one list, with who and when
- **Source**: Every new deal knows the campaign or the UTM tags it came from, and the dashboard shows which sources bring won deals
- **Inbox**: The mailbox of your team in the CRM: assign, answer, and turn messages into deals ([how to connect](docs/inbox.md))
- **MCP server**: Your AI assistant can answer questions about your CRM, without changing anything ([how to connect](docs/mcp-server.md))
- **Stuck deals**: Days in the stage on every card, a limit for each stage and a warning when a deal reaches it
- **Goals**: What each person should win in a month, quarter or year, and how much is missing
- **Import**: Deals from a CSV file of HubSpot, Excel or another CRM, with a preview before anything is saved
- **Move from HubSpot**: Deals, tasks and notes with their authors and dates; see the [guide](docs/hubspot.md)
- **Export**: The deal list, a filtered one or a saved view, as a CSV file for Excel
- **Reports**: Deals in Mautic's reports, with filters, sums, graphs, export and sending by email ([more](#reports-about-deals))
- **Files**: Quotes and contracts attached to a deal, visible only to people who may view it
- **Tasks**: Action items with due dates, priorities, and user assignment, completed with one click
- **Search**: Deals and tasks in Mautic's search, also by company and contact
- **Notes**: Log calls, meetings, and general notes on deals and contacts
- **Campaign Integration**: Create deals automatically from Mautic campaign workflows, and react when a deal moves to a chosen stage
- **Permissions**: Full role-based access control. A deal, task or task queue belongs to its owner, or to its creator when nobody owns it
- **REST API**: Full CRUD API for deals, pipelines, tasks, and forecast data

## Campaign Integration: Create deal

The plugin adds a **Create deal** action to Mautic's campaign builder. When a contact reaches this action in a campaign flow, a new deal is automatically created and linked to that contact.

### Setting Up a Campaign with Deal Creation

1. **Create a segment** to define which contacts will enter the campaign (e.g. "New Leads", "Enterprise Prospects")
2. **Create a new campaign** and select the segment as the contact source
3. **Add the "Create deal" action** from the action menu in the campaign builder

![Campaign Builder](docs/images/campaign-builder.png)
*A campaign that creates a deal for webinar guests, then gives a different task when the deal reaches a stage and when it does not*

### Configuring the Create deal action

The action form lets you configure all deal properties:

![Form of the Create deal action](docs/images/campaign-create-deal-form.png)
*The form of the Create deal action*

| Field | Required | Description |
|-------|----------|-------------|
| **Deal Name** | Yes | Name for the created deal. Supports contact field tokens (see below). |
| **Description** | No | Optional description for the deal. |
| **Amount** | No | Deal value. Leave empty if not applicable. |
| **Currency** | No | Three-letter currency code (e.g. `USD`, `EUR`, `GBP`). When it is empty, the deal gets the currency that most deals have. |
| **Owner** | No | The owner of the contact, nobody, or a user you choose. |
| **Pipeline** | Yes | Which sales pipeline to create the deal in. |
| **Stage** | No | Starting stage within the pipeline. Defaults to the first stage if not specified or if it belongs to another pipeline. |

The new owner gets a notification in Mautic, one for all deals of the same run. When the contact has no owner, the deal has none
either, and people who may view only their own deals don't see it. The same goes for campaigns made before version 1.0.13: they
keep creating deals without an owner until you choose one.

### Contact Field Tokens

The **Deal Name** field supports `{contactfield=X}` tokens that are replaced with the contact's actual field values when the deal is created. This allows each deal to be uniquely named per contact.

**Examples:**

| Template | Result |
|----------|--------|
| `Deal - {contactfield=firstname} {contactfield=lastname}` | Deal - John Doe |
| `{contactfield=company} - Enterprise License` | Acme Corp - Enterprise License |
| `Onboarding - {contactfield=email}` | Onboarding - john@example.com |

**Supported tokens include:** `firstname`, `lastname`, `email`, `company`, `city`, `country`, `phone`, and any custom contact field alias.

### Running the Campaign

After publishing the campaign, deals are created when the campaign cron jobs run:

```bash
# Rebuild segment membership
php bin/console mautic:segments:update

# Add contacts to campaigns based on segments
php bin/console mautic:campaigns:rebuild

# Run the campaign events that are due (including deal creation)
php bin/console mautic:campaigns:trigger
```

In production, these commands should be scheduled via cron (typically every 1-5 minutes).

## Campaign Integration: Deal Stage Changed

The **Deal stage changed** decision continues a campaign when a deal moves to the stage you choose, for example to send
an email three days after a deal reaches "Proposal".

- **Moved to** is the stage, listed as "Pipeline > Stage". **From** is optional.
- It applies to the primary contact of the deal. Turn on **All people on the deal** to include the others.
- It reacts at once, wherever the deal is moved: on the board, in a form, through the API, or by a campaign.
- The contact has to be in the campaign before the deal moves, for example through a segment with the "Has deal in pipeline" filter.

## My Tasks for Today

**CRM > Task Queues** has two queues that are always up to date: **Today** and **Overdue**. They hold your own open tasks, those
where you are in **Assigned To**, and days follow the time zone in your Mautic account. **Start** shows the tasks one by one.
**Done** completes a task. **Skip** leaves it open: it comes back the next time you start **Today** or **Overdue**. In a queue you
made yourself it stays skipped until you add it again.

To see your tasks when you open Mautic, add the **My tasks** widget to the main dashboard: **Add widget**, then **CRM Widgets >
My tasks**.

## Snooze and Reminders

**Snooze** in focus mode moves the due date of a task: in 1 hour, tomorrow at 9:00, next Monday at 9:00, or a date you choose.
The task leaves the queue and comes back at that time.

**Reminder** on a task can be **When due**, **1 hour before**, **1 day before** or a date you pick. The first three follow the due
date when it changes. If the time has already passed when you set the reminder, it comes when the task is due.

The person in **Assigned To** gets a notification in Mautic. To get an email too, tick **Also send me an email with each task
reminder** in **CRM > Task Queues**. It is a personal setting, and it is off at first.

A cron job sends the reminders. A reminder is as punctual as the job is frequent, so run it every 5 minutes or more often:

```
*/5 * * * * php /path/to/mautic/bin/console mautomic:tasks:send-reminders
```

The links in emails use **Site URL** from Mautic's configuration.

## Campaign Integration: Start a Campaign from a Stage

In the pipeline settings, choose **Add to campaign** for a stage. When a deal reaches that stage, its primary contact is
added to the campaign at once, or everyone on the deal if you choose so. The first steps of the campaign run with the next
`mautic:campaigns:trigger` cron job.

- It works the same on the board, in a form, through the API and for a new deal that starts at the stage.
- The contact stays in the campaign when the deal moves on.
- Contacts who have already been in the campaign start over only if the campaign allows it, and only when a person moves the
  deal. Campaigns don't restart each other. Someone you removed from the campaign by hand isn't added back.
- Deals that are already at the stage when you choose the campaign are not affected.
- Mautic asks for a contact source in every campaign. If only the stage should start it, choose an empty segment.

## Campaign Integration: Create Task and Move Deal

Two more actions work with a deal of the contact:

- After the decision **Deal stage changed**, or in a campaign started from a stage, it is that deal, also days later.
- Otherwise it is the contact's **newest open deal**.


- **Create task** adds a task to the deal, for example "Call {contactfield=firstname} about the proposal". It is due at the
  end of the day, the chosen number of days after this step. It goes to the owner of the deal unless you choose someone.
  If there is no deal, the task is still created, assigned to the owner of the contact.
- **Move deal** moves the deal to the chosen stage. The deal must be open and in the pipeline of that stage. If there is
  none, the campaign continues and its log says why nothing was moved.

Together with **Deal stage changed**, a deal can go through several stages on its own. Campaigns make the same move of a deal
(for example from "Proposal" to "Negotiation") only once until a person moves the deal, so they can't move it in circles.

## Files on Deals

On the deal page, drop files on **Files** or choose them from disk. Only users who may view the deal can download them, and
there is no public address. **CRM Settings > General** has the allowed file types and the largest size.

Files are kept in `var/mautomic_crm/files` in the folder of your Mautic. Add it to your backups. If this folder doesn't survive
an update, as in a container without a volume there, choose another one in `config/local.php`, outside the public folder:

```php
'mautomic_crm_files_dir' => '/srv/crm-files',
```

## Stuck Deals

Every card on the board shows how many days the deal has been in its stage. In the form of the pipeline each stage can have a
**limit in days**. A deal that has been there for as many days gets a warning, and the filter **Stuck** on the board and the deal
list finds it. Days change at midnight in the user's time zone. Moving the deal to another stage starts them again; editing it
doesn't. Won and lost deals have no days.

The dashboard shows the average time in each stage, from the deals that left it in the last 12 months.

The days are counted from what is known: a deal from a file came to its stage on the day in the column "In this stage since"
("Date entered current stage" in HubSpot), or without it on the day of the import. A deal that hasn't moved since version 1.0.8,
the first one to record stage changes, came there on the day it was added.

## Sales Goals

**CRM > Dashboard > Set goals** (the permission **Setting sales goals**) has one goal for each person: an amount for every month,
quarter or year. A new goal starts in the current month, and earlier months keep the goal they had. The first goal of a person
also counts for the months before it, so that a quarter or a year is complete.

The dashboard compares it with the deals won in the chosen period, by the day they were won:

- A deal counts for its owner, or for its creator when nobody owns it.
- **Expected from open deals** is the value of open deals with a close date before the end of the period, including late ones,
  each weighted by the probability of its stage.
- A quarter has three monthly goals, and a month a third of a quarterly one.
- Deals in another currency than the goal are mentioned, but not added.
- Whoever may view only their own deals sees only their own goal.

## Reports About Deals

**Reports > New** has three data sources in the group **CRM**. The dates at the top of a report mean something else in each:

| Data source | A row for each | The dates are about |
|---|---|---|
| **Deals** | published deal | the day a deal was created |
| **Won and lost deals** | closed deal | the day a deal was won or lost |
| **Stage changes of deals** | move of a deal to another stage | the day of the move |

So for "won value by source this quarter" choose **Won and lost deals**, filter by **Outcome** = Won, group by **Source** and add up
**Amount**. The columns are those of the deal, your custom fields, the primary contact and the company. Graphs show created deals,
deals by stage, the value of won deals, won and lost deals, and reasons for losing. They can be widgets on Mautic's dashboard, too.

**Stage changes of deals** also has the stages a deal moved from and to, when, by whom, and the days it spent in the stage it left.
For "how many deals came to Proposal last month" filter by **To stage**. For "where do deals wait the longest" group by **From stage**
and choose the average of **Days in the previous stage**.

- The history starts with version 1.0.8. An import adds no moves for new deals, so after moving from another CRM the report fills up
  as you work.
- A deal that comes to the same stage twice has two rows, so its amount is added up twice, too.
- The other columns show the deal as it is now. A deleted stage keeps the name it had; find such moves with **From stage** or
  **To stage** "empty".
- The row **Totals** has the average of the rows above it, not of all moves.

About all three:

- **Who sees what:** everybody sees in a report only the deals they may see in the CRM, also on Mautic's dashboard. A report sent by
  email has the deals that both its **Owner** and the person who saved it last may see, whoever gets it. It is empty when the owner
  was deleted or can't sign in any more. To export, a user needs Mautic's own permission for exporting reports, not the one for the export of deals.
- **Currencies:** a report that adds up amounts gets a row for each currency when you save it, unless it has a filter by one
  currency. Mautic's row **Totals** still adds everything up, so ignore it when there is more than one currency. The page of the
  report warns about it, an exported file doesn't.
- In exported files Mautic writes sums without cents.
- A report that is too big for an email is kept in Mautic as a file. Whoever may view the report can download it, with the deals of
  the person it was made for. So give the permission to view reports of others only to people who may see these deals.

## Inbox

**CRM > Inbox** has all messages of the mailboxes connected in **CRM Settings > Mailboxes**. [docs/inbox.md](docs/inbox.md)
explains how to connect Gmail, Google Workspace, Microsoft 365 and others, with a password or by
[signing in with Google or Microsoft](docs/mailbox-sign-in.md), and who sees what. A cron job reads the mailboxes also when nobody
has the inbox open:

```bash
*/5 * * * * php /path/to/mautic/bin/console mautomic:mailboxes:sync
```

## Import of Deals

**CRM > Deals > Import** takes a CSV file. Its first row has the names of the columns; the names HubSpot uses are recognised,
and for others you choose what they are. Then you see a preview:

- **New**, **To update** and **Errors**, with the reason for every row that can't be imported.
- **Match stages** and **Match users**: for names that don't exist in Mautic. The choices are remembered for the next files.
- **The whole file**: pipeline, currency, the order of day and month, and the time zone of the times in the file. Your own time
  zone is suggested.
- **Columns**: what goes where. Columns that are left out are folded.
- **Update preview** after a change. Nothing is saved until you click **Import**.

Good to know:

- Map the ID of the deals ("Record ID" in HubSpot). With it, importing the file again updates the deals; without it, they
  are created again. A file from **Export** has the "Mautic deal ID", so you can change deals in Excel and import them back.
- A new deal needs a name, so the file needs the column **Deal Name**.
- An empty cell never deletes a value.
- A new deal without a value in a required custom field is imported, with a warning in the preview.
- People are matched by email address and companies by name. Missing ones are created if you may create contacts.
- A won or lost deal is closed on "Closed on", on its close date, or on the day it came to its stage. The preview warns when the
  file has none of them, because the deal then counts as closed today. Campaigns don't start for imported deals.
- A deal without a stage goes to the first stage of its pipeline. The preview says how many there are. **Move from HubSpot** also
  knows which of them were won or lost, see [the guide](docs/hubspot.md).
- Rows with errors are skipped and can be downloaded with the reason, corrected and imported.

The import runs while its page is open. A cron job finishes imports whose page was closed, and deletes uploaded files after 30
days:

```bash
*/5 * * * * php /path/to/mautic/bin/console mautomic:import
```

## Requirements

- Mautic 7.2+ (tested on 7.3); the **Deals** tab on the company page needs 7.3
- PHP 8.2+

## Installation

### Via Composer (recommended)

Run in the root of a Composer-based Mautic installation:

```bash
composer require mautomic/mautic-crm-bundle:^1.0@beta
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

Releases are still tagged as beta, so the `@beta` flag is needed until a stable 1.0.0 is out.

The last command should say that a new plugin was installed. If it says `0 new plugins were installed`, clear the cache and run
it again: Mautic finds new plugins only after its cache is cleared.

### Manual

1. Download a release from [GitHub Releases](https://github.com/mautomic-com/mautic-crm-bundle/releases) and extract it to `plugins/MautomicCrmBundle/`
2. Clear the cache: `php bin/console cache:clear`
3. Run `php bin/console mautic:plugins:reload`

### Updating

Back up the database first. Then run:

```bash
composer update mautomic/mautic-crm-bundle
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

The last command also updates the tables of the plugin. It should say that 1 plugin was updated. Without Composer, delete
`plugins/MautomicCrmBundle/`, extract the new release there and run the last two commands.

## Development

The plugin must sit physically at `plugins/MautomicCrmBundle` in a Mautic 7.x checkout (not as a symlink). With [DDEV](https://ddev.com/):

```bash
git clone --branch 7.x https://github.com/mautic/mautic.git mautic
git clone https://github.com/mautomic-com/mautic-crm-bundle.git mautic/plugins/MautomicCrmBundle
cd mautic && ddev start

# Reinstall Mautic with the plugin and demo data (wipes the local database)
plugins/MautomicCrmBundle/harness/reset.sh

# Run everything CI checks
plugins/MautomicCrmBundle/harness/check.sh
```

See [docs/development.md](docs/development.md) for the full setup, daily commands and releasing, and [AGENTS.md](AGENTS.md) for the contribution workflow, whether you work by hand or with an AI agent.

## License

GPL-3.0-or-later
