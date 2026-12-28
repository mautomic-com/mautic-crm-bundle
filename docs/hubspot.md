# Move from HubSpot

**CRM Settings > Move from HubSpot** moves your deals together with their tasks and notes. It works with CSV files that you
export from HubSpot, so it needs no access to your HubSpot account.

Not moved: emails, attachments and automations. To move contacts with all their fields, import them first in
**Contacts > Import**, then the deals find them by email address.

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
[valid for 30 days](https://knowledge.hubspot.com/import-and-export/export-records). A large export comes as a ZIP file;
unpack it first.

In Mautic click **Import a file** in step 1. Check the preview:

- **Record ID** must be mapped. Tasks and notes find their deals with it, and importing the file again updates the deals.
- **Match stages** lists the stages that aren't in Mautic.
- **Match users** lists the owners who aren't users of Mautic.
- People come to a deal only if the file has their email address. Otherwise the preview lists the names that are left out.
- Look at one date and one amount, and choose whether 03/04/2027 is in March or April.

A won or lost deal gets its close date from HubSpot as the day it was closed, so your charts per month are right.

## 2. People

All owners from the files, and who they are in Mautic. The tasks and notes use it too. If you change something here after the
deals were imported, import the file with deals again.

## 3. Tasks

In HubSpot open **CRM > Tasks**, choose the view with all tasks and
[export it](https://knowledge.hubspot.com/tasks/export-tasks) as CSV with the associated records. A task whose deal isn't in
Mautic is skipped and listed in the report.

## 4. Notes

HubSpot has no export button for notes. Create a custom report about activities and export it as CSV with these columns:

| Column | What for |
|---|---|
| Note body | the text; formatting is removed |
| Activity date | the original date |
| Activity created by | the author; without a Mautic user the name stays with the note |
| Record ID of the deal (or the deal name) | finds the deal |
| Record ID of the note, if the report offers it | recognises the note when you import again |

If your plan has no custom reports, somebody technical can get the same columns from the HubSpot API. A deal name is
enough only when no other deal has the same name.

## Compare

Open three deals in both systems and compare amount, stage, people, and the timeline. The report of each step has the number
of created, updated and skipped rows, and a file with the skipped rows and the reason. You can correct that file and import it.

## Large files

The import runs while its page is open, and goes on when you open it again. To finish it without the page, add the cron job
from the [README](../README.md#import-of-deals).
