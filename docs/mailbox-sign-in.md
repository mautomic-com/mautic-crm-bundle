# Sign in to mailboxes with Google or Microsoft

People connect a mailbox by signing in on the page of Google or Microsoft. The CRM never sees a password, and the access can be
withdrawn there at any time.

Mautic runs on your own server, so there is no shared app that Google or Microsoft would know. Your company creates its own app
once. It takes about ten minutes and is free. For a single Gmail mailbox an [app password](inbox.md#connect-gmail-or-google-workspace)
is quicker; Microsoft accepts no passwords, so it always needs an app.

## Before you start

- Open Mautic with **https**. Google and Microsoft don't send people back to an address without it, except to `localhost`.
- In Mautic open **CRM Settings > Mailboxes > Google and Microsoft sign-in** and copy the **redirect address**. It must be the same
  in the app, letter by letter. When the address of your Mautic changes, change it in the app, too.

## Google

You need a project in [Google Cloud](https://console.cloud.google.com/). For Google Workspace create it with an account of your
organization.

1. Open **Google Auth Platform > Branding** and click **Get Started**. Enter a name, such as "CRM", and an email address.
2. Choose the **Audience**:
   - **Internal** for Google Workspace. Only people of your organization can sign in, and Google has nothing to verify.
   - **External** for gmail.com. Then click **Publish app** under **Audience**. While the status is **Testing**, Google ends the
     access after 7 days, and somebody has to sign in every week.
3. Under **Data Access** click **Add or Remove Scopes**, enter `https://mail.google.com/` and save. It is the only permission with
   which Google lets programs read over IMAP and send over SMTP.
4. Under **Clients** click **Create Client** and choose **Web application**. Paste the redirect address under **Authorized redirect
   URIs**.
5. Copy the client ID and the client secret to the CRM and save. Google shows the secret only once.

With an **External** app that Google hasn't verified, people see a warning when they sign in, and at most 100 can do it. That is
fine for your own mailboxes: check that the name is the one of your app and go on.

## Microsoft

You need an account that may register apps in your organization.

1. In the [Microsoft Entra admin center](https://entra.microsoft.com/) open **App registrations** and click **New registration**.
2. Choose the **supported account types**. For mailboxes of your company take the single tenant. For Outlook.com, Hotmail or Live
   take the one with personal Microsoft accounts.
3. Add the redirect address with the platform **Web** and register the app.
4. Copy the **Application (client) ID** to the CRM. For a single tenant copy the **Directory (tenant) ID**, too; otherwise leave
   that field empty.
5. Under **Certificates & secrets** click **New client secret**. Copy its **value**, not its ID, to the CRM and save. Microsoft
   shows it only once.

**The secret runs out**, after 24 months at the latest. Put the day in your calendar. When it has passed, the mailboxes say that the
secret is wrong or has expired: create a new one and enter it in the CRM. Nobody has to sign in again.

The CRM asks for `IMAP.AccessAsUser.All` and `SMTP.Send` when somebody signs in. In many organizations an administrator has to
approve that first; Microsoft's page then says so.

**Authenticated SMTP** has to be on for the mailbox, or the CRM can read but not answer. An administrator turns it on in the
Microsoft 365 admin center: **Users > Active users**, the user, **Mail > Manage email apps**.

For a **shared mailbox** enter its address as the email address and as the user name, and sign in as a person who may open it and send as it.

## Connect the mailbox

1. Open **CRM Settings > Mailboxes > New**, enter the address and a name, and choose **Google** or **Microsoft** under
   **Sign in with**.
2. **Save**, then click **Sign in with Google** or **Sign in with Microsoft**.
3. Sign in as this mailbox and allow the access. Back in Mautic the CRM checks reading and sending, and tells you what is wrong if
   one of them doesn't work.

A mailbox that has a password today changes in the same way. Its conversations stay, and the saved password is deleted.

## When the access ends

The mailbox says **its access has ended** when somebody withdrew it, changed the password of the Google account, or nobody used it
for some months. Open the mailbox and sign in again. The conversations stay, and the messages since then come in.

To withdraw it yourself, open [your Google account](https://myaccount.google.com/connections) or
[your Microsoft account](https://myapplications.microsoft.com/). Deleting the mailbox in the CRM deletes the saved access, but
not the permission in your account.

## Good to know

- The client secret and the access are encrypted with the key of your Mautic. With another key, for example after moving without
  `config/local.php`, enter the secret and sign in again.
- The CRM sends the access only to the servers of Google or Microsoft, whatever is entered in the form.
- This is only for the shared inbox. Mautic sends campaigns as before.
