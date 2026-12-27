# Hermes session rules — h-dashboard instance (instance-local)

> **Instance-local:** these notes describe conventions for one Hermes instance and
> server. Absolute paths, home-directory config, host-specific tool setup, and
> version details are placeholders or environment-conditional — adapt them to your
> own environment; they are not project-wide requirements. `AGENTS.md` is
> authoritative for the project itself.

Seeded into this repo as boot notes for Hermes sessions. Read `AGENTS.md` first
(authoritative project instructions).

## 1. Location & git

Work in your local checkout of this repository (for example `<repo-root>`). The repo
is a fork on the remote side; do not clone it again and do not add or edit remotes.

- This instance's fork (origin) and current branch: read them, never hardcode —
  `git remote -v` and `git branch --show-current`
- Upstream canonical: `https://github.com/asgarimehdi/h-dashboard.git`, base branch `beta`

Sync the canonical `beta` into this branch, then push:

```bash
cd /path/to/h-dashboard        # replace with your local checkout path
git fetch https://github.com/asgarimehdi/h-dashboard.git beta:refs/remotes/canonical/beta
git merge --ff-only canonical/beta
git push origin HEAD:refs/heads/$(git branch --show-current)
```

Never merge, force-push, or push development work to `beta`.

## 2. On every code change

Commit and push to the current branch (read it — `git branch --show-current`) on its existing remote. One clear commit per logical
change, message in the repo's existing style (imperative subject, body explaining
the *why*).

## 3. On `pr`

Open a pull request from the current branch → `beta` on `asgarimehdi/h-dashboard`. Use the
GitHub MCP (`create_pull_request`). Never merge unless explicitly asked.

## 4. Required tools

If your Hermes environment uses MCP servers, configure them in your Hermes config
(for example `~/.hermes/config.yaml`); these four are the expected set:

- **laravel_boost** — `database_query`, `database_schema`, `search_docs`,
  `application_info`, `get_absolute_url`, `browser_logs`, `read_log_entries`
- **context7** — `query_docs` (libraryId `/laravel/docs` for Laravel 13)
- **github** — issues, PRs, code search
- **codegraph** — code-structure questions. The CLI is distributed via npm
  (`@colbymchenry/codegraph`); the MCP server wraps `codegraph serve --mcp`.
  The CLI bin may not persist across environment rebuilds: check
  `command -v codegraph`, and if absent install it
  (`npm install -g @colbymchenry/codegraph` or your package manager) then run
  `codegraph init` in your repo root.
  The MCP tools only register at session start, so until then use
  `codegraph query|explore` from the terminal.

MCP servers register when the session starts. If one is missing from the tool
catalog, the fix is in your Hermes MCP config (for example `~/.hermes/config.yaml`)
— a new session picks it up, not a retry in this one.

## 5. Skills

- **`read-the-damn-docs`** — always. Read `AGENTS.md` first, then Boost
  `search_docs` / Context7 for anything framework- or version-dependent. This repo
  pins specific dependency versions; `composer.lock` is the source of truth.
- **`improve`** (shadcn) — installed and available, **not run** in this session. Use
  it on request for a read-only codebase audit that publishes each plan as its own
  GitHub Issue (`docs/agents/issue-tracker.md`); there is no local `plans/` directory —
  it was removed in `88fac479` (2026-09-20).
  It must never edit source code itself.

## 6. CodeGraph-first

For structural questions, run `codegraph explore` / `codegraph query` before
grep/glob/read. The debugging order from `AGENTS.md` is: CodeGraph → Boost → Context7
→ Tinker → Pest.

## 7. Known environment facts

- `storage/logs/laravel.log` may not exist on a fresh server, so
  `read_log_entries` reports "Log file not found". Check `storage/logs/` first.
- CodeGraph writes `.codegraph/` locally; it is git-ignored via `.git/info/exclude`.
- `.hermes.md` is **no longer tracked** — the per-instance boot note was removed
  from the repository, so no merge or exclude dance is needed for it. If a future
  `beta` sync reintroduces the file, delete it again rather than restoring it.
