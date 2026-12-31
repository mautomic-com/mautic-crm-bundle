# Move from HubSpot

**CRM Settings > Move from HubSpot** moves your deals together with their tasks and notes. It works with CSV files that you
export from HubSpot, so it needs no access to your HubSpot account.

Not moved: emails, calls, meetings, attachments and automations. People without an email address are left out, and a task that
is only about a company comes without it. The previews say what is missing.

Tasks and notes find contacts that are already in Mautic, by email address, and only the import of deals creates new ones. To
move contacts with all their fields, import them first in **Contacts > Import**.

## Before you start

1. Create your pipelines in **CRM > Pipelines**. Stages with the same names as in HubSpot are matched by themselves; for the
   others you choose where their deals go.
2. Create the Mautic users of your team. They are matched by email address or full name.
3. If you have custom properties you want to keep, add them in **CRM Settings > Deal Fields**. The preview offers them.
4. Do the move as an administrator. Others can only import what their role allows.

Try it with a few deals first: make a HubSpot view with ten deals and export only that one. Importing the full file later
updates these ten.

## 1. Deals

In HubSpot open **CRM > Deals**, choose the view with all deals and click **Export**. Choose CSV, all properties, and include
the associated records. HubSpot sends a link by email, which is
[valid for 30 days](https://knowledge.hubspot.com/import-and-export/export-records). The file also waits in
**Settings > Import & Export**. A large export comes as a ZIP file; unpack it first.

In Mautic click **Import a file** in step 1. Check the preview:

- **Record ID** must be mapped. Tasks and notes find their deals with it, and importing the file again updates the deals.
- **Match stages** lists the stages that aren't in Mautic.
- **Match users** lists the owners who aren't users of Mautic. HubSpot adds "(Deactivated User)" to the names of people who left;
  choose who gets their deals, or nobody. The choice is remembered for the next files.
- HubSpot can leave the stage of a deal empty. When **Is Closed Won** or **Is closed lost** says `true`, the deal goes to the
  first won or lost stage of its pipeline, or of the pipeline chosen in the options when the file doesn't name one.
- The other deals without a stage are counted above the options. They become open deals in the first stage of their pipeline.
  So do closed ones when the pipeline has no won or lost stage; add it first.
- People come to a deal only if the file has their email address. Otherwise the preview lists the names that are left out.
- Look at one date and one amount, and choose whether 03/04/2027 is in March or April.
- **Times in the file are in** the time zone of your HubSpot account. The files don't say which one it is. Yours is suggested;
  choose another one if the account has a different one.
- Only the columns that go to Mautic are shown. The others are in **columns are left out**, and you can map them there.

A won or lost deal gets its close date from HubSpot as the day it was closed, so your charts per month are right. Without a
close date it is the day the deal came to its stage, and without that one the day it was created. **Date entered current stage**
also tells how long an open deal has been waiting, so stuck deals are found right after the move.

## 2. People

All owners from the files, and who they are in Mautic. The tasks and notes use it too. If you change something here after the
deals were imported, import the file with deals again.

## 3. Tasks

In HubSpot open **CRM > Tasks**, choose the view with all tasks and
[export it](https://knowledge.hubspot.com/tasks/export-tasks) as CSV with all properties and the associated records. Clear the
filters first: the list starts with open tasks assigned to you, and the file has only what the list shows.

A task whose deal isn't in Mautic is skipped and listed in the report. The preview names contacts that aren't in Mautic; their
tasks are imported without them.

## 4. Notes

The menu of HubSpot has no list of notes, but the list exists. Open this address with the number of your account, which is in
the address of every page in HubSpot:

```
https://app.hubspot.com/contacts/<account>/objects/0-46/views/all/list
```

Accounts in the EU use `app-eu1.hubspot.com`. Click **Export** and choose CSV, all properties, and the associated records. These
columns are used:

| Column | What for |
|---|---|
| Note body | the text; formatting is removed |
| Activity date | the original date |
| Activity assigned to | the author, as on the timeline in HubSpot; without a Mautic user the name stays with the note |
| Associated Deal IDs | finds the deal |
| Associated Contact | finds the contact |
| Record ID | recognises the note when you import again |

A note without text, or with neither a deal nor a contact that is in Mautic, is skipped and listed in the report.

## Import again

Every step can be done again, for example with another time zone. HubSpot's data then replaces what is in Mautic, also the days
on which deals were created and closed, and nothing is created twice. An empty cell doesn't delete anything, and a deal whose
stage is empty in the file stays in the stage it has in Mautic. If your team already works in Mautic, their changes to the same
fields are lost, so do it before they start.

## Compare

Open three deals in both systems and compare amount, stage, people, and the timeline. The report of each step has the number
of created, updated and skipped rows, and a file with the skipped rows and the reason. You can correct that file and import it.

## Large files

The import runs while its page is open, and goes on when you open it again. To finish it without the page, add the cron job
from the [README](../README.md#import-of-deals).
