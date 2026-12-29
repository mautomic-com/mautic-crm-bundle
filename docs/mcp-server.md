# MCP server

Every AI assistant that supports the [Model Context Protocol](https://modelcontextprotocol.io) (MCP) can read the CRM and answer
questions like "Which of my deals have gone quiet?". It can't change anything.

## Turn it on

It is off by default. Somebody with the permission to edit **CRM settings** turns it on in **CRM Settings > General > MCP
Server for AI Assistants**. Turning it off stops all keys at once.

## Connect an assistant

1. Open **CRM > Dashboard > MCP server**, give the key a name and choose how long it works: 30, 90 or 365 days.
2. Copy the key. It is shown once, and the CRM keeps only a hash of it.
3. In your app add a remote MCP server (HTTP) with the address and the header from the page. The header is
   `Authorization: Bearer YOUR_KEY`. In an app that reads settings from a JSON file it looks like this; names of the fields can differ:

   ```json
   {
     "mcpServers": {
       "mautic-crm": {
         "url": "https://mautic.example.com/mautomic/mcp",
         "headers": { "Authorization": "Bearer YOUR_KEY" }
       }
     }
   }
   ```

   Other apps are set up with a command, for example Claude Code:

   ```bash
   claude mcp add --transport http mautic-crm https://mautic.example.com/mautomic/mcp --header "Authorization: Bearer YOUR_KEY"
   ```

An assistant that runs on the servers of its maker reaches only a Mautic with a public HTTPS address. Don't use a personal key for a connector shared by a team: everybody would see the CRM as you.

The page lists your keys with the time of their last use. Delete one there and it stops working at once. Administrators see and
delete the keys of everybody. A key also stops when its user is unpublished or deleted.

## What it can read

| Tool | Answers |
|---|---|
| `list_deals` | Deals by status, pipeline, stage, owner, company, source, close date and amount, or only stuck ones, with totals by currency |
| `get_deal` | One deal with its people, custom fields, tasks, notes, stage changes and names of files |
| `list_pipelines` | Pipelines with their stages |
| `list_tasks` | Tasks by status, date, owner and deal |
| `list_notes` | Notes by text, type, date and deal |
| `get_forecast` | The numbers of the dashboard, with goals |

## What to know about privacy

- A person's key shows what this person may see in the CRM, checked at every question. Changed permissions count at once.
- Answers go to the company that runs the assistant. They have names of people, companies and deals, amounts and texts of notes.
  Email addresses and phone numbers of contacts stay in Mautic, unless somebody wrote them in a text.
  The messages of the inbox aren't available to it.
- Notes can have text from people outside the company. The assistant is told to treat it as information and not as instructions.
  As it can't change anything here, a trick in a note can't change the CRM. Remember the other tools your assistant can use.

## For developers

`McpController` checks the switch, the key and the number of requests (120 a minute for each key), and works as the person of the key
only while it answers. `Mcp\Server` has the protocol: version 2026-07-28 without sessions, and older clients that start with
`initialize` (2025-03-26 to 2025-11-25). Tools implement `Mcp\ToolInterface` and know nothing about MCP or HTTP. A class in
`Mcp/Tool` is found by itself.

A tool must only read, and must use `RecordVisibility` for everything it answers.
