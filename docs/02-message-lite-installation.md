# Installing Message Lite

Message Lite installs like any other Magna CMS plugin. It has no dependencies on
other plugins. You usually install it because another plugin you use needs it;
on its own it adds no screens to your site.

## Install from the admin panel

1. In the admin panel, open **Plugins**.
2. Open the **Add New Plugin** tab. It lists the official plugin catalog.
3. Find **Message Lite** and click **Install**. The install runs in the
   background; you do not need a terminal.
4. When it finishes, open the **Installed Plugins** tab and click **Enable** on
   Message Lite.

Enabling runs the plugin's database migrations, which create four tables:

| Table | Holds |
|---|---|
| `message_lite_conversations` | Threads: context, subject, status, time of the last message |
| `message_lite_participants` | Who is in each thread, their role, last read time and mute state |
| `message_lite_messages` | Message text, sender, reply target, sent and edited times |
| `message_lite_attachments` | A pointer to each attached file on the private disk, with its name, type, size and checksum |

Current published version: see the plugin catalog in your admin panel.

## Install from the command line (optional)

If you manage your site with Composer, you can install and enable it from the
root of your Magna CMS installation instead:

```bash
composer require magna-cms/message-lite
php artisan magna:plugin:enable magna-cms/message-lite
```

## Permissions

Message Lite declares one permission. Grant it to a role in the admin panel under
**Roles**.

| Permission | What it allows |
|---|---|
| `message-lite.threads.oversee` | See the **Message attachments** entry in the media library: the number of attachments and each file's name, type, size and upload date. It does not let anyone open, download or delete those files, and it does not give access to any conversation. |

Reading and writing conversations is not controlled by roles. It is decided per
thread: by default, a person can read a thread they are a participant in, and
write to it while it is open. A host plugin can replace that rule — see
[Developer integration](/docs/message-lite-developer-integration).

## API access

The JSON API needs a Magna user API token with **management** scope; see
[API reference](/docs/message-lite-api-reference) (section "Authentication"). No extra
setup is needed in the plugin itself.

## Disabling and uninstalling

- **Disable** (Installed Plugins tab) stops the API and the media library entry.
  All conversations stay in the database.
- **Uninstall** deletes the plugin's files. The database tables and their data
  are kept, so reinstalling picks them up again.
- **Purge** deletes the plugin's files and drops all four tables listed above,
  with every conversation and message in them. This cannot be undone.

> **Note:** Attachment files live on the plugin's own storage disk (by default
> `storage/app/message-lite`). Purging drops the database tables; check that
> folder afterwards and remove it yourself if you no longer need the files.

If another enabled plugin requires Message Lite, Magna refuses to disable it
until that plugin is disabled first.
