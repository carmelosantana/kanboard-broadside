# Changelog

## 1.5.0 — 2026-12-25

- **For apps that show artifacts.** `artifactListState(project_id)` returns a short text that changes whenever `artifactList` would answer something else. An app can ask often and call `artifactList` only when it differs.
- `artifactList` also returns each artifact's `task_id`, or null.
- Broadside announces itself to Beige Code through ModMenu 1.14 (`beige:addons`). Nothing changes without it.
- An artifact names its linked task only while the task is in the artifact's project. After a move to another
  project, `task_id` is null in the JSON-RPC and MCP answers.

## 1.4.0 — 2026-12-19

- **An MCP tool for reading.** `broadside_artifacts` lists a project's artifacts with a title search and a task filter, reads a page or an older version, lists versions with their authors, and reads comments and poll or form answers. Read-only tokens can use it. It needs McpServer 0.7.0.
- **Bounded answers.** The tool returns long pages in parts of 64 KiB, and comments and answers in pages of at most 256 KiB, and says where to continue.
- Publishing, importing, replying and sharing stay in McpServer's `artifact` tool. The JSON-RPC procedures are unchanged, and Broadside works the same without McpServer.

## 1.3.1 — 2026-12-11

- Quieter back link, share row and comment details in the viewer.

## 1.3.0 — 2026-11-30

- **Purser attribution.** Import rewrites are attributed for Purser as the `broadside.rewrite` feature with the import's project. The AiConnector recommendation asks for 1.7.0; AiConnector 1.4–1.6 still rewrites, without Purser attribution.

## 1.2.0 — 2026-11-30

- Move comment sidebar spacing, long-text wrapping, and quote formatting into the artifact viewer stylesheet.

## 1.1.0 — 2026-11-27

- **Model routing.** Import rewriting uses AiConnector 1.4.0 model routing as the `broadside.rewrite` feature ("Rewrite imports"): the admin or project profile decides the model, and the rewrite is skipped when none is available. Requires AiConnector 1.4.0 for AI rewriting.

## 1.0.0 — 2026-11-25

- **Artifacts in a project.** An Artifacts tab lists the project's published pages with type, publisher and version. The viewer shows a page next to its comments and a version picker. An artifact can be linked to a task, which then lists it in its sidebar.
- **Any agent can publish.** JSON-RPC procedures `artifactPublish`, `artifactGet`, `artifactList`, `artifactGetContract`, `artifactImport`, `artifactCommentList`, `artifactCommentCreate`, `artifactSubmissionList`, `artifactShare` and `artifactRemove`, all under the caller's own project role. Every publish keeps an immutable version.
- **Two types.** HTML pages, and Markdown docs rendered on the server, which save agents tokens on prose.
- **Sandboxed.** Pages are served with a `sandbox` CSP header inside a sandboxed iframe with no same-origin access, so they get no cookies and make no network calls. Scripts and stylesheets load only from an allowlist of CDNs.
- **One look.** Harbor's theme tokens and a small base sheet are injected into every page, which follows the viewer's light or dark theme live. A neutral fallback applies without Harbor. `CONTRACT.md` is the agent-facing guide.
- **Polls and forms.** `broadside.submit()` and `broadside.results()` go through the parent page as the signed-in viewer, who confirms each submission there, with CSRF and role checks, an optional one-per-viewer `once`, and row caps.
- **Comments.** Threaded comments per version can quote selected text. `artifactCommentList(project_id, since_id)` is a stable cursor for agents and the chat poller.
- **Share links.** A manager can mint and revoke a read-only public link.
- **Import.** A page that already follows the contract imports as-is. Other content is rewritten onto the contract through AiConnector when it is installed, and otherwise published as-is with lint warnings.
- **Security.** A submission with circular data now gets an error reply instead of leaving the viewer unable to confirm any later submission until reload.
