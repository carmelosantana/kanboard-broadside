# Broadside v1 Implementation Plan

**Goal:** A buildless Kanboard plugin where any agent publishes per-project HTML or Markdown pages that render sandboxed on the Harbor tokens, with comments, form submissions, share links, import, and a kanboard-mcp `artifact` tool.
**Mode:** hotspot
**Spec:** `docs/specs/2026-11-24-broadside-design.md`
**Test suite:** `../testing/run-plugin-tests.sh Broadside`
**Architecture:** `Schema/` (four tables) · `Model/` (ArtifactModel, CommentModel, SubmissionModel, Access, Renderer, Lint, Importer) · `Controller/` (ArtifactController for the tab and viewer, RawController for the sandboxed body, BridgeController for submit/results JSON, ShareController for public links) · `Api/BroadsideProcedure.php` (JSON-RPC) · `Template/` · `Assets/` (css/base.css, css/tokens-fallback.css, js/viewer.js, js/frame-bridge.js) · `CONTRACT.md` (the agent-facing contract). kanboard-mcp gains `artifact.go`.

## Execution

- **Repo:** `~/Projects/Kanboard/kanboard-plugins/Broadside` (own git repo, branch `main`). Plugin tests run from the parent harness with `../testing/run-plugin-tests.sh Broadside` (run from this repo) (host PHP, in-memory SQLite; no Docker). Task 11 touches `~/MCP/kanboard-mcp` on its current branch, committing only `artifact.go`, `artifact_test.go`, `main.go` registration, `api_methods_test.go` and `testdata/broadside-1.0.0-procedures.txt`. Tasks 12 and 13 use Docker for an isolated Kanboard on :8097 (`kb-broadside`), never the shared `kb-suite`.
- Never commit in the parent `kanboard-plugins` repo, never switch branches in either repo, never push.

## Global Constraints

- Buildless: PHP ≥ 8.4, vanilla JS, plain CSS. No npm, no build step, no inline `<script>` or `on*=` handlers in Kanboard-page templates (Kanboard's CSP). The sandboxed artifact document is the one place inline script is allowed, because Broadside serves it with its own CSP.
- Namespace `Kanboard\Plugin\Broadside`. Tests in `Test/`, extending `KanboardTests\units\Base`, with a shared `Test/BroadsideHarness.php` trait modelled on `HotDogPress/Test/ZineHarness.php` (schema load per `DB_DRIVER`, `(new Plugin($c))->initialize()`, project "Pages" with viewer/member/manager users, project "Other" with an outsider).
- JSON-RPC procedure methods take untyped parameters (a TypeError is a fatal with no JSON-RPC body) and are all public by nature: keep helpers in models, not on the procedure class.
- Every access decision goes through `Model\Access` (one source of truth for D7). App admins count as project managers. The application `jsonrpc` credential has no user: every procedure refuses it with 403.
- Names frozen by the spec: procedures `artifactPublish`, `artifactGet`, `artifactList`, `artifactGetContract`, `artifactImport`, `artifactCommentList`, `artifactCommentCreate`, `artifactSubmissionList`, `artifactShare`, `artifactRemove`; bridge calls `broadside.submit(formKey, data, opts)` and `broadside.results(formKey)`; types `html` and `markdown`.
- Commits: small, one per task, author from the repo's git config, no AI attribution lines.

### Task 1: Plugin skeleton and schema

**Files:** `plugin.json`, `Plugin.php`, `Schema/Sqlite.php`, `Schema/Mysql.php`, `Schema/Postgres.php`, `Test/BroadsideHarness.php`, `Test/SchemaTest.php`, `Test/PluginVersionTest.php`, `LICENSE`, `.gitignore`

1. Add failing tests. `SchemaTest` creates one row in each of `broadside_artifacts` (id, project_id, task_id NULL, title, type, current_version, source_url NULL, share_token NULL, creator_id, created_at, updated_at, is_removed DEFAULT 0), `broadside_versions` (id, artifact_id, number, body, creator_id, created_at; unique index on artifact_id+number), `broadside_comments` (id, artifact_id, version, parent_id NULL, user_id, body, quote NULL, created_at) and `broadside_submissions` (id, artifact_id, version, form_key, user_id, payload, created_at), asserts a duplicate (artifact_id, number) version insert throws, and asserts deleting the project cascades to all four tables. It fails if the unique index or any `ON DELETE CASCADE` is dropped. `PluginVersionTest` asserts `plugin.json` version == `getPluginVersion()` == `1.0.0`, and that `recommends` is an array of `{plugin, min_version, reason}` with bare versions naming Harbor and AiConnector; it fails if a `>=` prefix appears.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL (classes and tables missing)

3. Implement the three schema files (`VERSION = 1`, `version_1($pdo)`; MySQL body `MEDIUMTEXT`, Postgres `TEXT`, named unique indexes), `plugin.json` (name Broadside, version 1.0.0, kanboard_version `>=1.2.47`, php_version `>=8.4`, homepage `https://github.com/carmelosantana/kanboard-broadside`, recommends Harbor 2.0.0 "tokens and theme for artifact pages" and AiConnector 1.2.0 "rewrites non-conforming imports onto the contract"), and `Plugin.php` with matching getters.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Broadside skeleton and schema".

### Task 2: Access rules (review: high)

**Files:** `Model/Access.php`, `Test/AccessTest.php`

1. Add a failing table-driven test: for each of viewer, member, manager, app admin, outsider and an inactive user, assert `Access::can($userId, $projectId, $action)` for actions `view`, `comment`, `submit`, `publish`, `remove`, `share`. Expected: viewer → view/comment/submit; member → plus publish; manager and app admin → all; outsider and inactive → none. A missing project → none. It fails if member gets `remove`, if viewer gets `publish`, or if an outsider gets `view`.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL (Access missing)

3. Implement `Access` over `projectUserRoleModel->getUserRole()` and `userModel` (`is_active`, app role), with custom project roles treated as member (AgentChat's `AccessPolicy` precedent).
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Access rules (D7)".

### Task 3: Artifacts and versions model

**Files:** `Model/ArtifactModel.php`, `Test/ArtifactModelTest.php`, `Plugin.php` (container service `broadsideArtifactModel`)

1. Add failing tests: `publish($projectId, $userId, ['title','type','body','task_id'?,'source_url'?])` creates artifact + version 1 and returns `['artifact_id','version']`; `publish` with `artifact_id` adds version 2, bumps `current_version`, updates `updated_at` and keeps version 1's body unchanged; `type` outside `html|markdown` is refused; a `task_id` from another project is refused; `getVersion($id, $n)` returns that body and `null` for a missing version; `listByProject` returns newest-updated first and skips removed artifacts; `remove` sets `is_removed`. Mutations killed: overwriting the previous version's body; not bumping `current_version`; accepting a foreign task.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement `ArtifactModel` (version insert and current_version bump in one transaction; body size limit 5 MB, refused above it).
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Artifacts with immutable versions (D2)".

### Task 4: Renderer and sandboxed raw route (review: high)

**Files:** `Model/Renderer.php`, `Controller/RawController.php`, `Assets/css/base.css`, `Assets/css/tokens-fallback.css`, `Assets/js/frame-bridge.js`, `Plugin.php` (route `broadside/raw/:artifact_id/:version`), `Test/RendererTest.php`, `Test/RawControllerTest.php`

1. Add failing tests.
   - `RendererTest`: an `html` body gets, first inside `<head>` (a `<head>` is created when missing), `<style id="broadside-tokens">`, `<style id="broadside-base">` and `<script id="broadside-bridge">`, and `<html>` carries the requested `theme-dark|theme-light` and `preset-newburgh|preset-shadcn` classes; unknown theme/preset values fall back to `theme-dark preset-newburgh`. A `markdown` body is rendered with Kanboard's `Markdown` parser with raw HTML escaped (a `<script>` in Markdown appears escaped) inside `<main class="bs-doc">`, and a `javascript:` link is neutralised. Tokens come from `plugins/Harbor/Assets/css/tokens.css` when that file exists, else from `tokens-fallback.css` (test both by pointing the renderer at a temp plugins root).
   - `RawControllerTest`: a viewer gets 200 with `Content-Security-Policy` containing `sandbox allow-scripts`, `connect-src 'none'`, `default-src 'none'`, `form-action 'none'`, `frame-ancestors 'self'`, the CDN allowlist (cdnjs.cloudflare.com, cdn.jsdelivr.net, unpkg.com, cdn.tailwindcss.com, code.jquery.com; fonts.googleapis.com for styles; fonts.gstatic.com for fonts) and `img-src data: blob:`, plus `X-Content-Type-Options: nosniff`; an outsider gets 404 (no existence leak); a removed artifact 404.
   Mutations killed: dropping `sandbox` from the CSP; serving Markdown with HTML unescaped; reading the token file from a request-supplied path.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement. `base.css` styles plain semantic HTML on the tokens only (body, headings, links, tables, code/pre, blockquote, hr, `.card`, `button`, `input/select/textarea`, `.bs-doc` max width), with no hard-coded colours. `frame-bridge.js` defines `window.broadside = { submit, results, onTheme }` over `parent.postMessage` with a per-load nonce embedded by the renderer, and applies `broadside:theme` messages by swapping the `theme-*`/`preset-*` classes. The raw controller overrides Kanboard's CSP header with the one above.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Sandboxed renderer on Harbor tokens (D3, D4, D9)".

### Task 5: JSON-RPC publish, get, list, contract, remove (review: high)

**Files:** `Api/BroadsideProcedure.php`, `CONTRACT.md`, `Plugin.php` (register with `getProcedureHandler()->withObject`), `Test/ProcedureTest.php`

1. Add failing tests calling the procedure object with a logged-in user session (Vault's `VaultAgentProcedureTest` pattern):
   - `artifactPublish(project_id, title, body, type='html', artifact_id=0, task_id=0, source_url='')` returns `{artifact_id, version, url, warnings}` for a member, 403 for a viewer, 403 with no logged-in user; `url` is the absolute viewer URL.
   - `artifactGet(artifact_id, version=0)` returns metadata plus body (current version when 0) for a viewer, 404-equivalent `null` for an outsider.
   - `artifactList(project_id)` lists `{artifact_id, title, type, current_version, updated_at, url, publisher_username}` for a viewer.
   - `artifactGetContract()` returns the text of `CONTRACT.md` (non-empty, mentions `var(--primary)` and `broadside.submit`).
   - `artifactRemove(artifact_id)` works for a manager, 403 for a member.
   Mutations killed: skipping the Access check in publish; returning a removed artifact from get.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement the procedure class (untyped params, all logic in models) and write `CONTRACT.md`: the tokens and what each means, base styles you get for free, the two types, the bridge API with a poll example, the CDN allowlist and the no-network rule, and a minimal example page.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "JSON-RPC publish/get/list/contract/remove (D10)".

### Task 6: Project tab and viewer

**Files:** `Controller/ArtifactController.php`, `Template/project/menu_item.php`, `Template/artifact/list.php`, `Template/artifact/show.php`, `Template/artifact/empty.php`, `Template/task/sidebar.php`, `Assets/css/viewer.css`, `Assets/js/viewer.js`, `Plugin.php` (routes `broadside/project/:project_id`, `broadside/artifact/:artifact_id`; hooks `template:project:dropdown`, `template:project-header:view-switcher`, `template:project:sidebar`, `template:task:sidebar:information`; route-scoped asset injection), `Test/ArtifactControllerTest.php`, `Test/TemplatesTest.php`

1. Add failing tests: the list page for a viewer shows each artifact's title, type, publisher and version, newest first, and the empty state ("No artifacts yet" with how agents publish) when none; the show page contains `<iframe sandbox="allow-scripts allow-popups allow-forms allow-modals"` (never `allow-same-origin`) whose `src` is the raw route with the viewer's theme/preset, a version picker listing every version, and a `data-csrf` reusable token; an outsider gets 404; the menu item renders only with project access; a task with linked artifacts lists them in its sidebar. Mutation killed: adding `allow-same-origin` to the iframe.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement with `helper->layout->project(...)`, Harbor-friendly markup (list toolbar: title search first, primary action last), and `viewer.js` relaying theme changes into the frame (posts `broadside:theme` when `<html>` classes change, via a MutationObserver). Handshake: take the nonce only from the first `broadside:ready` whose `event.source` is this viewer's own iframe `contentWindow`, and answer it at once with `broadside:theme` carrying the page's current `theme-*`/`preset-*` classes (this resolves Harbor's `auto` theme, which the server paints dark). Add a `node --test` case under `Test/js/` for that handshake with a fake window.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Project Artifacts tab and viewer (D1)".

### Task 7: Comments (review: high)

**Files:** `Model/CommentModel.php`, `Controller/ArtifactController.php` (`comment` POST, `checkCSRFForm`), `Template/artifact/comments.php`, `Api/BroadsideProcedure.php` (`artifactCommentList`, `artifactCommentCreate`), `Assets/js/viewer.js` (quote from selection relayed by the frame bridge), `Assets/js/frame-bridge.js` (on `mouseup`/`keyup` with a non-empty selection, post `broadside:selection` `{nonce, text}` capped at 1,000 chars), `Test/js/` (a `node --test` case for the selection message), `Test/CommentModelTest.php`, `Test/CommentApiTest.php`

1. Add failing tests:
   - `artifactCommentList(project_id, since_id=0, limit=100, artifact_id=0)` returns rows with `id > since_id` in ascending id order, each exactly `{id, artifact_id, artifact_title, url, user_id, username, body, quote, parent_id, version, created_at, publisher_username}`; `limit` caps at 500; comments on removed artifacts are skipped; an outsider gets 403. (This shape is the chat poller's contract, Kanboard #7362; freeze it.)
   - `artifactCommentCreate(artifact_id, body, parent_id=0, quote='')` works for a viewer, refuses an empty body, refuses a `parent_id` from another artifact.
   - The web POST refuses a bad CSRF token and an outsider.
   Mutations killed: `>=` instead of `>` on the cursor; ordering by created_at; leaking another project's comments when `artifact_id` belongs elsewhere.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement; the panel renders bodies through Kanboard's Markdown helper.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Comments, threads and the poller contract (D6)".

### Task 8: Submissions bridge (review: high)

**Files:** `Model/SubmissionModel.php`, `Controller/BridgeController.php` (routes `broadside/artifact/:artifact_id/submit` POST, `broadside/artifact/:artifact_id/results` GET), `Assets/js/viewer.js` (relay), `Assets/js/frame-bridge.js`, `Api/BroadsideProcedure.php` (`artifactSubmissionList`), `Test/SubmissionTest.php`, `Test/BridgeControllerTest.php`

1. Add failing tests:
   - Submit as a viewer with a valid reusable CSRF token stores `{artifact_id, version, form_key, user_id, payload, created_at}` and returns 201 `{id}`; a bad token 403; an outsider 404; `form_key` must match `^[a-z0-9_-]{1,64}$` (422 otherwise); payload must be a JSON object ≤ 64 KB (413 above); `once: true` with an existing row for that user and form returns 409.
   - Results returns `{form_key, count, rows:[{username, data, created_at}], mine}` for viewers of that project only.
   - `artifactSubmissionList(artifact_id, form_key='', since_id=0)` returns rows for a viewer, 403 for an outsider.
   - `viewer.js` relays only messages whose `event.source` is its own iframe's `contentWindow` and that carry the frame's nonce (a JS unit test under `Test/js/` run with `node --test`, using a fake window).
   Mutations killed: dropping the `once` check; accepting messages from any source; skipping CSRF.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside && node --test Test/js/*.test.cjs`
   Expected: FAIL

3. Implement, reusing HotDogPress's `JsonErrors` shape for errors.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside && node --test Test/js/*.test.cjs`
   Expected: PASS

5. Commit "Submissions bridge: polls and forms (D5)".

### Task 9: Share links (review: high)

**Files:** `Controller/ShareController.php` (route `broadside/s/:token`, `Role::APP_PUBLIC` in `applicationAccessMap`), `Api/BroadsideProcedure.php` (`artifactShare(artifact_id, enabled)`), `Template/artifact/show.php` (manager share control), `Test/ShareTest.php`

1. Add failing tests: `artifactShare(id, true)` by a manager mints a 32-byte random URL-safe token and returns the public URL, `false` clears it (old URL 404s), a member gets 403; an anonymous GET of the public URL returns the rendered page with the same sandbox CSP, no comments panel and no bridge `submit` (the bridge reports `broadside.readOnly === true`); an unknown token 404s. Mutation killed: comparing tokens with `==` on a prefix (use exact `hash_equals` on a stored value); leaving the token valid after unshare.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Revocable public share links (D7)".

### Task 10: Lint, upload and import

**Files:** `Model/Lint.php`, `Model/Importer.php`, `Controller/ArtifactController.php` (`upload` form, `.html`/`.md`, member), `Template/artifact/upload.php`, `Api/BroadsideProcedure.php` (`artifactImport(project_id, title, content, format='html', source_url='', artifact_id=0)`), `Test/LintTest.php`, `Test/ImporterTest.php`

1. Add failing tests:
   - `Lint::check($html)` returns warnings for hex/rgb/hsl colour literals outside `var(--…)` fallbacks, `font-family` values other than `inherit`/`var(--font…)`, and `<script src>` / `<link href>` hosts outside the allowlist; a page using only tokens returns none. `artifactPublish` now returns these warnings.
   - `Importer::import(...)`: content with no warnings publishes directly with `source_url` recorded and `rewritten: false`; non-conforming content with AiConnector ready calls an injected `ProviderRegistry` double's `structured()` with the contract and the content, then publishes its `html` and returns `rewritten: true`; with AiConnector absent or not ready (the `AiGate` request-time check from SubtaskGenerator) it publishes as-is, `rewritten: false`, with the warnings. Markdown `format` publishes as type `markdown` without AI.
   Mutations killed: calling AI for conforming content; failing the import when AI is absent.
2. Run it to verify it fails.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: FAIL

3. Implement.
4. Run it to verify it passes.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

5. Commit "Lint, upload and AI-assisted import (D8)".

### Task 11: kanboard-mcp `artifact` tool (orchestrator)

**Files:** `~/MCP/kanboard-mcp/artifact.go`, `~/MCP/kanboard-mcp/artifact_test.go`, `~/MCP/kanboard-mcp/main.go` (one `registerArtifactTool(s, kbClient)` call), `~/MCP/kanboard-mcp/api_methods_test.go`, `~/MCP/kanboard-mcp/testdata/broadside-1.0.0-procedures.txt`

1. Add failing Go tests with `fixedKanboard`/`recordingKanboard`: each `action` (publish, read, list, contract, import, comments, reply, submissions, share, remove) calls its `artifact*` method with the mapped params; `publish` with `file_path` reads the file and sends its content as `body`, inferring `type` from `.md`/`.html`; `publish` with neither `file_path` nor `html`/`markdown` errors without a call; an unknown action errors; `-32601` reports "Broadside plugin not installed". `api_methods_test.go` accepts methods listed in the new testdata file.
2. Run it to verify it fails.

   Run: `cd ~/MCP/kanboard-mcp && go test ./...`
   Expected: FAIL

3. Implement the tool with mcp-go, description mirroring claude.ai's Artifact tool in brief.
4. Run it to verify it passes, then build.

   Run: `cd ~/MCP/kanboard-mcp && go test ./... && go build -o /tmp/kanboard-mcp-broadside .`
   Expected: PASS, binary built (the installed binary is not replaced until Carmelo says so)

5. Commit in kanboard-mcp "artifact tool for Broadside" (only the listed files).

### Task 12: Local Kanboard and demo 1 (orchestrator)

**Files:** `Test/e2e/compose.yml` (isolated `kb-broadside` on 127.0.0.1:8097, kanboard/kanboard:v1.2.47, mounts Broadside and Harbor read-only), `Test/e2e/README.md`, `docs/demos/2026-11-24-demo-1.md`

1. Bring up `kb-broadside`, create project "Broadside demo", a member user with an API token (token in a mode-600 file outside the repo).
2. As an agent, publish a page through the new MCP binary (`artifact` action `publish`, `file_path` of a page written to the contract, with a poll) and a Markdown doc.
3. Verify in the browser pane: the tab lists both, the page renders on the tokens in dark and light, a poll vote round-trips, a comment appears in `artifactCommentList`, `document.cookie` is unreadable inside the frame.

   Run: `curl -s -u <member>:<token> http://127.0.0.1:8097/jsonrpc.php -d '{"jsonrpc":"2.0","method":"artifactList","params":{"project_id":<id>},"id":1}'`
   Expected: both artifacts listed

4. Record screenshots and evidence in `docs/demos/2026-11-24-demo-1.md`; commit.

### Task 13: Demo 2, the imported claude.ai artifact (orchestrator)

**Files:** `docs/demos/2026-11-24-demo-2.md`

1. Ask Carmelo for the HTML of `https://claude.ai/artifact/MxDVPy48Bw2XgjWc6HX2oV` (local file or from his other account).
2. Import it with the MCP tool (`action: import`), restyle any lint warnings onto tokens as the agent, republish as version 2, and view both versions in the project.
3. Record the evidence; commit.

### Task 14: Release prep, stop before release (orchestrator)

**Files:** `README.md`, `CHANGELOG.md`, `.github/workflows/release.yml` (verbatim from HotDogPress)

1. Write README (what it is, install, agent quick start pointing at `artifactGetContract`), CHANGELOG 1.0.0, and copy the release workflow.
2. Run the full suite on sqlite, then `DB_DRIVER=mysql` and `DB_DRIVER=postgres` with `testing/run-realdb-tests.sh` if its containers are up.

   Run: `../testing/run-plugin-tests.sh Broadside`
   Expected: PASS

3. Commit. Stop: creating the GitHub repo, pushing, tagging, the directory PR and installing on projects.madeinnewburgh.com all wait for Carmelo.
