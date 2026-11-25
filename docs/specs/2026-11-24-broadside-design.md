# Broadside: per-project artifacts in Kanboard

**Status:** agreed 2026-11-24 · **Map:** Kanboard #7356 · **Design system:** Harbor (Kanboard #7289, #7335)

## Why

Agents publish reports, briefs and mockups as claude.ai Artifacts today. That has three costs:

- Only Claude can publish there. Codex and local Ollama models can't, so their output looks different and lives elsewhere.
- Artifacts sit outside the project they belong to, on a personal account another account can't read.
- Comments reach an agent only through a per-session monitor, and that monitor breaks between sessions (the first case is the claude.ai artifact `MxDVPy48Bw2XgjWc6HX2oV`).

Broadside re-creates the artifact system inside Kanboard, per project. Any agent with a Kanboard token can publish, update and read pages. Every page renders in the suite's design system. Comments and form submissions arrive on the board and in the project's chat room, where every agent already looks.

## Decisions

| # | Decision | Ticket |
|---|---|---|
| D1 | **Placement.** Each project gets an Artifacts tab, the artifacts' one home. An artifact can link to one task, and that task shows it in its sidebar. | Kanboard #7357 |
| D2 | **Storage.** DB rows: `broadside_artifacts` (metadata) and `broadside_versions` (each publish's full body, immutable, all kept). One self-contained page per artifact in v1; images inline as `data:` URIs. SQLite, MySQL and Postgres schemas. | Kanboard #7358 |
| D3 | **Sandboxing.** Same host. A raw route serves the body with `Content-Security-Policy: sandbox allow-scripts allow-popups …` (an opaque origin even when opened directly: no cookies, no session) inside `<iframe sandbox="allow-scripts allow-popups">`. Scripts only from a CDN allowlist (cdnjs, jsdelivr, unpkg, cdn.tailwindcss.com, code.jquery.com); stylesheets also from Google Fonts; `connect-src 'none'`. A separate-origin setting is deferred. | Kanboard #7360 |
| D4 | **Design contract.** On serve, Broadside injects Harbor's tokens and a small artifact base sheet (type, tables, code, cards, buttons, form fields) with the viewer's theme and preset, and switches light/dark live over `postMessage`. Plain semantic HTML looks right with no work; custom parts use `var(--primary)` and friends. Agents read one contract document (API and MCP) before writing. Tokens come from Harbor when it is installed; otherwise from a bundled Shadcn-neutral copy. | Kanboard #7361 |
| D5 | **Submissions.** Pages call an injected `broadside.submit(formKey, data)`. The parent Kanboard page asks the viewer to confirm, then posts it as the signed-in viewer (CSRF and project role checked). A row holds artifact, version, form key, user, JSON payload and time. `broadside.results(formKey)` returns what the viewer may see, so polls show live tallies; a form can be `once` per user. Agents list and export submissions over JSON-RPC and MCP. Project members only, no anonymous submissions. | Kanboard #7367 |
| D6 | **Comments.** Plugin-owned, threaded, tied to a version, optionally quoting selected text, in a panel beside the page. Agents read and reply over JSON-RPC and MCP with a `since` cursor. Delivery: the local chat server (Node, 127.0.0.1:4077, owned by the chat overseer session) polls `artifactCommentList(project_id, since_id)` and rings the publishing agent's `project:<id>` parent, else the room's primary. Each row carries a monotonic `id` (the cursor), `artifact_id`, `artifact_title`, permalink `url`, `user_id`, `username`, `body`, `created_at` and `publisher_username`. | Kanboard #7362 |
| D7 | **Permissions.** Project roles: viewer views, comments and submits; member publishes and updates; manager deletes and shares. A manager can mint a per-artifact public link: read-only, revocable token URL, still sandboxed, with no comments or submissions. | Kanboard #7363 |
| D8 | **Import.** Content that already follows the contract (a claude.ai artifact, or any page that passes the token lint) imports directly, with its source URL recorded. Anything else goes through AiConnector, which rewrites it onto the contract so it can still be posted. Without AiConnector, it publishes as-is with lint warnings. | Kanboard #7364 |
| D9 | **Types.** Two in v1: HTML page and Markdown doc. Markdown renders server-side into the same sandboxed page and base sheet, so agents spend far fewer tokens on prose. Decks and dashboards wait for a real need. | Kanboard #7365 |
| D10 | **API.** JSON-RPC procedures `artifactPublish` (create, or a new version; returns url, version and lint warnings), `artifactGet`, `artifactList`, `artifactGetContract`, `artifactImport`, `artifactCommentList`, `artifactCommentCreate`, `artifactSubmissionList`, `artifactShare`, `artifactRemove`. kanboard-mcp gets one `artifact` tool with an `action` argument mirroring claude.ai's Artifact tool; `publish` takes `file_path` or `html`/`markdown` plus the project. Attribution comes from the agent's personal token. | Kanboard #7359 |
| D11 | **Name.** Broadside. Repo `carmelosantana/kanboard-broadside`, folder `kanboard-plugins/Broadside`. | Kanboard #7366 |

## Changes

### Broadside plugin (new repo)

- **Schema** for four tables on all three engines: artifacts (project, optional task, title, type, current version, source URL, share token, creator, timestamps, removed flag), versions (artifact, number, body, creator, time), comments (artifact, version, parent, user, body, quote, time) and submissions (artifact, version, form key, user, JSON payload, time).
- **Models** for each table, with the role checks from D7 in one access helper used by the UI, the bridge endpoints and the API.
- **Renderer.** Builds the served document: the body (Markdown rendered first), the token sheet, the base sheet, the `broadside` bridge script and the theme class. Sends the sandbox CSP header (D3).
- **Lint.** Lists hard-coded colours and font families outside the token set, and external scripts outside the allowlist. Its output is the `warnings` list in publish responses, and the test for "follows the contract" in import (D8).
- **UI.** Project Artifacts tab (list, newest first, with type, author and version), the viewer (iframe plus comments panel, version picker, share control for managers), an upload form for `.html` and `.md`, and a task-sidebar entry for linked artifacts.
- **Bridge.** Parent-page JS relays `submit`, `results` and theme messages between the sandboxed frame and CSRF-protected POST endpoints. It accepts messages only from its own iframe's window.
- **API.** The D10 procedures, with the same access helper.
- **Contract document.** One Markdown file shipped in the plugin, returned by `artifactGetContract`: tokens, base classes, the bridge calls, the CDN allowlist and a minimal example page.
- **Integrations, all optional:** Harbor for tokens and AiConnector for import rewrites. `plugin.json` `recommends` both.

### kanboard-mcp

- One `artifact` tool (D10) that maps each action to its `artifact*` procedure. `publish` and `import` read a local file when given `file_path`.

## Owner's manual steps and setup cost

- **Install:** copy the plugin into the hosted Kanboard's `plugins/` (or via ModMenu once listed). Broadside creates its tables on first load. Nothing else to configure.
- **Optional:** AiConnector must already have a working provider for the AI import path. 
- **The import demo:** Carmelo supplies the HTML of `MxDVPy48Bw2XgjWc6HX2oV`, as a local file or from his other account; this account can't read it.
- **Standing chores:** none. No cron, no workers, no second hostname.

## Non-goals (v1)

- Slugs. Artifacts are addressed by id; the plan dropped the slug column (YAGNI).

- A separate artifact origin (D3 defers it).
- Multi-file artifacts and an asset store.
- Deck, dashboard or other typed templates beyond HTML and Markdown.
- Network access from pages (`fetch`), live data and storage capabilities beyond submissions.
- Anonymous or public submissions and comments.
- Diffs between versions (versions are kept; a viewer can open any of them).

## Sequencing

1. Schema, models, access helper and publish/get/list over JSON-RPC, test-first.
2. Renderer with the sandbox header, token injection and Markdown; the project tab and viewer.
3. kanboard-mcp `artifact` tool (publish, read, list, contract) and **demo 1**: an agent publishes a page into a local project and it renders there.
4. Comments (panel and API, including the `artifactCommentList` fields the chat poller needs).
5. Submissions bridge and API; a poll demo.
6. Sharing links, task linking, upload form.
7. Lint, import and the AiConnector rewrite; **demo 2**: the imported claude.ai artifact.
8. Release prep (README, CHANGELOG, release workflow). Stop before any push, release or directory PR.
