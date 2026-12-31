# Inbox

One mailbox for the whole team, such as `sales@yourcompany.com`, inside the CRM. All its messages come to **CRM > Inbox**, and the
team handles them conversation by conversation.

## Connect Gmail or Google Workspace

There are two ways. **Sign in with Google** needs no password, but your company creates its own app at Google first:
[how to do it](mailbox-sign-in.md). It is the better one for Google Workspace and for several mailboxes.

The other one is quicker for a single mailbox. Google doesn't accept your usual password from other programs, so it needs an
**app password**:

1. Sign in to Google as the mailbox you want to connect.
2. Turn on [2-Step Verification](https://myaccount.google.com/signinoptions/two-step-verification) if it is off.
3. Create an [app password](https://myaccount.google.com/apppasswords), for example named "CRM". Google shows 16 letters once.
4. In Mautic open **CRM Settings > Mailboxes > New**. Enter the address, paste the 16 letters as the password and click **Use Gmail
   or Google Workspace**.
5. **Save**. Mautic signs in to both servers first, and tells you what is wrong if it can't.

In Google Workspace an administrator can turn off app passwords or IMAP. If the page with app passwords doesn't open or the login
is refused, ask them. An address that is only an alias or a group has no mailbox: connect the account that gets its messages.

## Connect another mailbox

It works with every provider that has IMAP and SMTP with a password, which is nearly every web hosting. You need the names of both
servers from the help of the provider. We suggest `imap.` and `smtp.` with your domain; the usual ports are 993 and 465 with SSL/TLS,
or 143 and 587 with STARTTLS.

## Connect Microsoft 365 or Outlook.com

They don't accept passwords any more, only signing in on a page of Microsoft. Your company creates its own app for that once:
[how to do it](mailbox-sign-in.md).

## Work with the inbox

- **Open**, **Mine**, **Unassigned** and **Done** show conversations; the search looks in all of them.
- **Assigned to** says who handles a conversation. They get a notification. Whoever answers an unassigned one takes it over.
- **Send and mark as done** answers and puts the conversation away. When the customer writes again, it is open again.
- **Add to contacts** creates a contact from the sender. **New Deal** does that, too, and opens the form of a deal with the subject
  as its name. The conversation belongs to the deal from then on.
- New conversations of a known contact are linked to them. If they have exactly one open deal, the conversation is linked to it.
- Emails of a deal are on its timeline, and those of a contact on the **CRM** tab.

When you connect a mailbox, it brings the messages of the last 30 days, or since the day you choose. Of the older ones, only unanswered
messages from the last week are open.

## Who sees the messages

- Everybody with the permission **Shared inbox** reads all messages of all connected mailboxes. Don't connect a private one.
- Whoever may open a deal also reads the emails linked to it.
- Everybody else sees nothing. Connecting mailboxes needs the permission for the CRM settings.

## Good to know

- The CRM changes nothing in the mailbox: messages stay unread there, and nothing is moved or deleted. Only answers are added to the
  sent messages.
- It reads the inbox and the sent messages. What a filter moves to another folder, or spam, doesn't come.
- Messages are shown as text, without pictures, so a sender can't see that you opened them.
- Attachments stay in the mailbox. When a message is deleted there, its text stays in the CRM, but its attachments are gone.
- The password, or the access from Google or Microsoft, is encrypted with the key of your Mautic.
- Deleting a mailbox in the CRM deletes its conversations in the CRM, not the messages in the mailbox.
- Answers go out through the server of the mailbox, not through the one Mautic sends campaigns with.

New messages come within a minute while the inbox is open. For the rest of the time add a cron job:

```bash
*/5 * * * * php /path/to/mautic/bin/console mautomic:mailboxes:sync
```
