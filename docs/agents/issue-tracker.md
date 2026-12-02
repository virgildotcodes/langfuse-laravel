# Issue tracker

Issues for this repository live on GitHub at
[virgildotcodes/langfuse-laravel](https://github.com/virgildotcodes/langfuse-laravel/issues).
Access them with the `gh` CLI:

```bash
gh issue list --repo virgildotcodes/langfuse-laravel
gh issue create --repo virgildotcodes/langfuse-laravel --label deferred-review --title "..." --body "..."
```

## Deferred review findings

Findings from a merge-blocker review that are valid but do not block the merge are
filed as GitHub issues, one issue per finding, with the label `deferred-review`.

Before filing, search for an existing issue covering the same finding
(`gh issue list --repo virgildotcodes/langfuse-laravel --label deferred-review --search "<keywords>"`)
and comment there instead of opening a duplicate.

Each issue states:

- **Location** - `file:line` citations for the code involved.
- **Failure scenario** - the concrete input or sequence that goes wrong, and what happens.
- **Suggested fix** - the change that would resolve it.
- **Branch** - the branch (and commit, where useful) the finding was made on.
