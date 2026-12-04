# Model Context Protocol server

The Panel is itself an MCP (Model Context Protocol) server. There is no
separate process, no extra port and nothing to reverse proxy: an MCP client
talks to the same domain and the same web server as everything else on the
Panel, at a single route.

```
POST https://<panel>/mcp
```

The endpoint is stateless Streamable HTTP: one JSON-RPC request in, one JSON-RPC
response out, no `Mcp-Session-Id` and no server-initiated event stream. A tool
call is dispatched internally through the Panel's own HTTP kernel, so it
traverses the identical routing, authentication, permission and validation
stack a normal REST API request does. MCP can never grant what the REST API
would deny.

## Installation

There is none, beyond installing the Panel itself. The endpoint exists as soon
as this code is deployed - nothing to build, run or supervise separately.

Installations that cache their routes need to run `php artisan route:cache`
again after upgrading, since the `/mcp` route and the discovery routes below
are captured when the cache is built.

## Connecting a client

Point the client at `https://<panel>/mcp` and authenticate with a bearer
token:

```json
{
  "mcpServers": {
    "pterodactyl": {
      "url": "https://panel.example.com/mcp",
      "headers": {
        "Authorization": "Bearer ptlc_xxxxxxxxxxxxxxxxxxxxxxxx"
      }
    }
  }
}
```

Two kinds of bearer token work here:

* **A Pterodactyl API key.** A `ptlc_...` client key from the account page, or
  a `ptla_...` application key from the admin area. Simplest option: it is a
  permanent, unscoped credential tied to one account, with no separate setup.
  Good for a personal assistant or a script that already has a key.
* **An OAuth 2.1 access token.** Expiring, scoped to exactly the operations it
  was consented for, and revocable independently of any password change. Good
  for a shared or third-party MCP host acting on a user's behalf rather than
  under an operator's own key. See [`OAUTH.md`](OAUTH.md) for how to register a
  client and obtain a token; nothing about that flow is specific to MCP.

## stdio clients

An MCP host that only speaks stdio, not Streamable HTTP, cannot connect
directly. Bridge it with [`mcp-remote`](https://www.npmjs.com/package/mcp-remote):

```
npx mcp-remote https://panel.example.com/mcp --header "Authorization: Bearer ptlc_xxxxxxxxxxxxxxxxxxxxxxxx"
```

Earlier revisions of this feature bundled a standalone stdio server that
shipped its own copy of the endpoint table. That server has been removed:
keeping the same mapping of REST endpoint to tool (117 rows at the time) in
both TypeScript and PHP would only ever drift the two apart. The mapping now
lives only in PHP, in `app/Services/Mcp/endpoints.php`. `mcp-remote` is the standard
bridge for exactly this situation and needs no code of the Panel's own to
maintain.

That server also had a `PANEL_MCP_READ_ONLY` switch, which is gone with it. An
OAuth token granted only `client:read` and `admin:read` gets a read-only tool
set and is the replacement. That set does not read file contents, download
links, console output or startup variables, which need `client:write` (see
[`OAUTH.md`](OAUTH.md)). There is no equivalent for an API key: a key is
unscoped, so a caller holding one gets every tool the account can reach.

## What tools you get

Every caller gets the 71 client tools, named `panel_client_*`, covering the
same ground as the Client API: the servers the account can reach, console
access, power control, backups, files, databases, schedules, subusers and the
account's own settings. See [Controlling a server](#controlling-a-server) for
the ones an agent needs to run a server day to day.

An account that is a root administrator additionally gets the 49 application
tools, named `panel_admin_*`, covering the Application API: users, nodes,
locations, servers, backups and nests/eggs panel-wide. This is checked on
every request, the same as it is for the REST Application API itself, so
demoting an administrator immediately removes their access to these tools.
The admin backup and orphaned-backup tools are authorized under the servers
ACL resource rather than a backups-specific one, since a backup is server
data and the Application API has never split the two.

An OAuth access token narrows this further by its granted scopes: `client:read`
and `client:write` gate the client tools by whether they read or write (reading
file contents, signed download links, console output and startup variables count
as writes, and the read tools withhold variable values and recorded commands
from a read-only token),
`admin:read` and `admin:write` do the same for the admin tools (with
`admin:read` alone, a server's startup command and environment values come back
as `[hidden]`), and the two admin scopes are unavailable to a token issued to a
non-administrator to begin with. See the scopes table in [`OAUTH.md`](OAUTH.md).

Regardless of scope, an OAuth token can never reach the tools backed by
account-credential routes - creating or revoking API keys, adding or removing
SSH keys, two-factor setup, or changing an email address or password. A
limited, expiring token must not be usable to mint a permanent, unlimited one
underneath it. Those tools remain available to API keys.

## Controlling a server

These are the tools an agent uses to operate a server rather than configure
it. Each needs the subuser permission the Panel itself would ask for; the
server owner and administrators have all of them.

| Tool | What it does | OAuth scope | Annotation |
| ---- | ------------ | ----------- | ---------- |
| `panel_client_servers_power` | Sends `start`, `stop`, `restart` or `kill`. Returns as soon as the daemon accepts the signal; the action runs asynchronously. Needs `control.start`, `control.stop` or `control.restart` (`kill` falls under `control.stop`). | `client:write` | destructive |
| `panel_client_servers_resources` | Current power state (`attributes.current_state`: `offline`, `starting`, `running`, `stopping`) and resource usage, cached for up to 20 seconds. Use it to see a power action through. | `client:read` | read-only |
| `panel_client_servers_command` | Sends one console command. The output is not returned; the server must be running. Needs `control.console`. | `client:write` | destructive |
| `panel_client_servers_console_logs` | The most recent console lines (1 to 100, default 100), raw with ANSI colour codes. Read it after sending a command to see the answer. Needs `websocket.connect`, the same permission opening the console in the browser needs. | `client:write` | destructive |
| `panel_client_servers_files_download` | Signs a single-use download URL for a file, or with `directory: true` for a folder, and returns it with its `expires_at` (15 minutes). Needs `file.read-content`. | `client:write` | destructive |
| `panel_client_servers_files_fetch` | Looks a path up, then returns its type, size and a signed download URL with `expires_at`. With `include_content`, also returns a UTF-8 text file inline when it is no larger than `max_bytes` (default 64 KiB, at most 1 MiB, and never more than the Panel's own edit size limit). Otherwise `content_omitted` says why. Needs `file.read` and `file.read-content`. | `client:write` and `client:read` | destructive |
| `panel_client_servers_files_compress` | Compresses files and folders into a new archive on the server and returns its file object. | `client:write` | destructive |
| `panel_client_servers_files_archive` | Compresses files and folders, then signs a download URL for the new archive, in one call. Returns the archive's name, path and size and the URL with `expires_at`. Needs `file.archive`, and `file.read-content` for the URL. | `client:write` | destructive |

Some things worth knowing before relying on them:

* **Archives are `.tar.gz`, not zip.** Wings writes
  `archive-<timestamp>.tar.gz` into the directory the files came from, and a
  folder download is streamed as a tar.gz built on the fly. There is no zip
  option on the daemon. An archive made with `compress` or `archive` stays on the
  server and counts against its disk until it is deleted.
* **Folder downloads need a recent Wings.** A folder can only be downloaded from
  a node whose Wings advertises the fork's `folder-download` feature. Any other
  node is refused with a message naming it. To get a folder off such a node,
  archive it and download the archive instead.
* **Download URLs work once.** Wings refuses a second request with the same
  token even before it expires, so fetch the URL once and keep the file.
* **Console output arrives after the command.** The command tool returns as soon
  as Wings has passed the line to the server, not when the server has answered.
  Give the server a moment before reading the console.
* **Paths stay inside the server.** Wings confines every file operation to the
  server's own directory: it opens every path relative to that directory and
  refuses to resolve one that leaves it, symlinks included. That is what
  actually keeps a path in. On top of it, `files_fetch` and `files_archive`
  refuse a `..` segment (percent-encoded or not) or a NUL byte as a bad
  argument, so a model that produced one hears about it straight away.

`files_fetch` and `files_archive` are composite tools. Each one makes two or
three ordinary Client API requests in order, through the same HTTP kernel and
the same permission checks as every other tool, and it can only make the
requests its row in the table declares. An OAuth token needs every scope those
requests need, the same as it would making them one by one: `files_fetch`
lists a directory (a read) and then signs a link (a write), so it needs both
`client:read` and `client:write`, while `files_archive` compresses and signs a
link, both writes, so `client:write` alone is enough. If a later request is refused after
an earlier one already changed something, the result says so instead of
reporting a plain failure. For example, an archive that was created but whose
download link was refused comes back with `download: null` and a
`download_error`, rather than as an error that would tempt a model to compress
again.

## Security notes

* Every tool call runs through the exact same authorization the REST API
  applies to the request it is built from - the same guards, the same
  permission checks, the same validation. There is no path through MCP that
  bypasses what a direct API call would be refused for.
* Tool annotations mark every tool that needs the write scope as destructive,
  so a client that respects those hints asks for confirmation before calling
  it. That covers every non-`GET` request, the `GET` routes that hand out
  capability or what a server holds (the upload URL, the websocket token, file
  contents, file and backup download links, console output and startup
  variables; see
  [`OAUTH.md`](OAUTH.md)), and any composite tool with such a request among its
  steps. A tool that only reads a file or the console is marked destructive for
  that reason, not because it changes anything.
* The endpoint has its own rate limit bucket, keyed to the calling account so
  that switching IP address does not get around it, separate from the bucket
  the REST API itself draws from for the same account.

## Discovery

An unauthenticated or expired request gets back a 401 carrying a
`WWW-Authenticate` header that points at the resource metadata document:

```
GET /.well-known/oauth-protected-resource
GET /.well-known/oauth-protected-resource/mcp
```

This is the RFC 9728 protected-resource metadata for `/mcp`, served at both
the well-known path and, since `/mcp` is itself a path, the path-inserted form
some clients look for first. It names the Panel as the authorization server, so
a client that only holds this URL can still find its way to
`/.well-known/oauth-authorization-server` (RFC 8414, described in
[`OAUTH.md`](OAUTH.md)) without being told about it up front.

## Limitations

* No server-initiated notifications. This endpoint answers one request with
  one response and keeps no connection open, so `GET`/`DELETE /mcp` - the
  methods a Streamable HTTP client would use to open a stream or close a
  session - are refused with `405 Method Not Allowed`.
* No dynamic client registration for OAuth. See [`OAUTH.md`](OAUTH.md).
* No tools exist for anything the REST API itself does not expose. That
  includes panel-wide settings, database hosts and mounts, and creating or
  updating nests and eggs - the Application API only lists and reads those,
  so there is nothing for a tool to call.
