# Personal ChatGPT / Claude Code bridge

This Mac worker polls `AdrianOsoro/belbur-aqua` every 30 seconds. ChatGPT can queue
an owner-authored GitHub issue; Claude Code processes its initial title/body and
posts its findings back. ChatGPT can read those results when you ask it to check.
Posting a result does **not** automatically wake or resume a ChatGPT conversation.

## Install and start on Adrian's Mac

Requires Python 3.9+, Git, authenticated GitHub CLI, and Claude Code signed into a
Claude subscription. The source repository must be `/Users/adrianosoro/belbur-aqua`
or supplied with `--repo`. Git commits require configured `user.name`/`user.email`.

Download the worker without switching your project branch:

```bash
mkdir -p "$HOME/.local/share/belbur-bridge"
gh api -H 'Accept: application/vnd.github.raw+json' 'repos/AdrianOsoro/belbur-aqua/contents/tools/belbur-bridge/worker.py?ref=setup/claude-github-bridge' > "$HOME/.local/share/belbur-bridge/worker.py"
caffeinate -i python3 "$HOME/.local/share/belbur-bridge/worker.py" --repo "$HOME/belbur-aqua"
```

Keep that terminal open. `Ctrl+C` stops the worker and active Claude run. Closing
the Mac lid may suspend work despite `caffeinate`. `--once` checks the queue once.
No launch agent, background daemon, tunnel, or paid cloud service is installed.
Download success does not mean the worker is running: look for `Watching ...`.

## Task protocol

Only **open issues authored by AdrianOsoro** with these exact title prefixes run:

| Prefix | Behaviour |
| --- | --- |
| `[Claude: review]` | Read and search code; post findings. No edit or shell tools. |
| `[Claude: implement]` | Validate the idea, edit code, run permitted checks, push a task branch, open a draft PR, post findings. |

Example: `[Claude: review] Check connection and describe the billing entry points`.
Each issue runs once. Comments and edits do not start another run. Use a new issue
for a follow-up, refinement, retry, or implementation after a review. The worker
does not independently generate features or submit implementation tasks.

All tasks start from fetched `origin/main`, not uncommitted/local-only work.
Worktrees, state, and raw Claude logs are stored under
`~/.local/share/belbur-bridge/`. Your existing checkout stays on its current branch.
Worktrees are retained for inspection. Failed/interrupted tasks are recorded and
never automatically retried, including after restart. A failure while reporting
may happen after a branch or draft PR has already been created; check GitHub and
the retained worktree before making a retry issue. One worker can run at a time.

## Subscription and permissions

The worker checks `claude auth status` for `claude.ai` login and refuses common API
key/provider overrides in the shell. It uses normal `claude -p`, not `--bare`, and
does not call an OpenAI API. Usage counts against the Claude subscription when
Claude uses that subscription login. It prints the plan reported by Claude; a
reported Pro plan should be corrected in Claude login if Max is expected. These
checks are not a billing guarantee against later credential/configuration changes.

Implementation runs approve file editing and a limited list of commands for Git
inspection, PHP linting, test runners, Composer validation, and npm tests/builds.
No permission-bypass flag is used. Missing/denied tools stop the task and preserve
partial work. Existing Claude configuration, hooks, and MCP connections can still
load in normal mode. Tool permissions and prompt instructions are **not an OS
sandbox**. Use only your own trusted repository and tasks. The wrapper publishes
commits and draft PRs; it never merges them. Obvious secret filenames and newly
created symlinks block publishing, but that is not a general secret scanner.

## Testing limitations

Separate worktrees do not contain ignored `vendor`, `node_modules`, or `.env`
files. This worker does not install dependencies or copy your application's
environment. Claude must report checks that could not run. Worktrees can be set
up with dedicated test dependencies/configuration locally after inspection; never
point tests at a live database. PHP syntax checks can run without dependencies.
Application CI on draft PRs may provide additional validation if configured.

Worker checks can be run from this directory:

```bash
python3 -m unittest -v test_worker.py
```

These checks use a fake Claude executable and local temporary Git repositories;
they do not spend AI credits. The first queued review issue is the live connection
test and consumes a small amount of subscription usage.
