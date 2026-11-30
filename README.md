# quality-notes

Track and compare code quality evolution (currently PHPUnit code coverage) in CI using native **Git notes** (`refs/notes/quality`) — with no third-party SaaS (no Codecov/Coveralls), no duplicate test runs, and no commit-history pollution.

## How It Works

1. On pushes to your default branch (e.g. `main`), `quality-notes record` parses PHPUnit's Clover XML (`coverage.xml`) into a compact JSON summary containing:
   - Project-wide statement totals and percentage
   - Per-class (and procedural file fallback) breakdown
2. It attaches that summary directly to the commit SHA using `git notes` under `refs/notes/quality` and pushes the notes ref to `origin`.
3. On pull requests or subsequent commits, `quality-notes compare` fetches `refs/notes/quality`, resolves the baseline commit (using `git merge-base` by default, with automatic ancestor walk-back if a commit skipped CI), and reports the exact coverage evolution.

Because Git stores notes outside `refs/heads/*` and `refs/tags/*`, normal `git clone`, `git pull`, and `git log` stay fast and clean, and branch protection rules on `main` do not block pushing notes.

## Requirements

- **PHP 8.4+** (`ext-json`, `ext-simplexml`)
- **Git**

## Installation

### Standalone PHAR (GitHub Releases)

Download `quality-notes.phar` (and optionally verify its checksum with `quality-notes.phar.sha256`) from the [Releases](https://github.com/sebb/quality-notes/releases) page:

```bash
curl -fsSLO https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar
curl -fsSLO https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar.sha256
sha256sum -c quality-notes.phar.sha256
chmod +x quality-notes.phar
mv quality-notes.phar /usr/local/bin/quality-notes
```

### Composer

```bash
composer require --dev sebb/quality-notes
```

### Build PHAR from Source

With [`humbug/box`](https://github.com/box-project/box) installed:

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
composer build:phar
```

This outputs `build/quality-notes.phar`.

## GitHub Actions Usage

Use the composite action directly in your workflow after running PHPUnit with `--coverage-clover=coverage.xml`:

```yaml
permissions:
  contents: write # Required to push refs/notes/quality on main
  pull-requests: write # Required when pr-comment is enabled

jobs:
  tests:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v6
        with:
          fetch-depth: 0 # Required so merge-base and baseline history are available

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          coverage: pcov

      - run: composer install --no-interaction --prefer-dist
      - run: vendor/bin/phpunit --coverage-clover=coverage.xml

      - uses: sebb/quality-notes@v0.3.1
        with:
          clover-file: coverage.xml
          base-branch: main
          max-drop: 0
          pr-comment: true
```

In the default `auto` mode, the action:
- Runs `compare` on every push and pull request (posting a Markdown table to the GitHub Actions Job Summary, optionally posting or updating a sticky PR comment when `pr-comment: true`, and printing the console report).
- Runs `record --push` when pushing to `base-branch`.

### Action Inputs

| Input | Default | Description |
| :--- | :--- | :--- |
| `mode` | `auto` | `auto`, `compare`, or `record` |
| `clover-file` | `coverage.xml` | Path to the Clover XML coverage report |
| `base-branch` | `main` | Base branch name to compare against and record on in `auto` mode |
| `strategy` | `merge-base` | Baseline lookup strategy: `merge-base` or `direct` |
| `fail-under` | `''` | Minimum required overall coverage percentage |
| `max-drop` | `''` | Maximum allowed coverage drop compared to baseline |
| `ref` | `quality` | Git notes ref namespace (`refs/notes/<ref>`) |
| `remote` | `origin` | Git remote name |
| `push` | `true` | Push recorded notes back to the remote (`true` or `false`) |
| `pr-comment` | `false` | Post or update a sticky quality report comment on pull requests (`true` or `false`) |
| `github-token` | `${{ github.token }}` | GitHub token used to post or update pull request comments |

## CLI Usage

### `record`

Parse a Clover XML file and attach the JSON summary to a commit:

```bash
bin/quality-notes record coverage.xml --push
```

Options:
- `-c, --commit=COMMIT` — Target commit ref to annotate (default: `HEAD`)
- `-w, --workspace=WORKSPACE` — Root path to strip from relative file paths (default: current working directory)
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before recording (default: `--fetch`)
- `-p, --push` — Merge with remote notes and push `refs/notes/<ref>`
- `--dry-run` — Output the generated JSON note without writing to Git

### `compare`

Compare a Clover XML file against the baseline note:

```bash
bin/quality-notes compare coverage.xml --base=origin/main --max-drop=0
```

Options:
- `-b, --base=BASE` — Base branch or commit reference (default: `origin/main`)
- `-s, --strategy=STRATEGY` — `merge-base` (default) or `direct`
- `-w, --workspace=WORKSPACE` — Workspace root path (default: current working directory)
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before comparing (default: `--fetch`)
- `-f, --format=FORMAT` — Output format: `console` (default), `markdown`, or `json`
- `--fail-under=PERCENT` — Exit with code `1` if overall coverage is below this percentage
- `--max-drop=PERCENT` — Exit with code `1` if coverage drops by more than this percentage vs baseline

Example Markdown output:

```markdown
### 🟢 Coverage: 85.00% (+5.00%)

Up from 80.00% vs `a1b2c3d` · 85/100 statements

| Class / File | Coverage | Change | Statements |
| :--- | ---: | :--- | ---: |
| `App\Validator\CouponValidator` | 100.00% | 🆕 New | 20/20 |
| `App\Service\PaymentService` | 90.00% | 🟢 **+10.00%** | 45/50 |
| ~~`App\Legacy\OldHelper`~~ | ~~100.00%~~ | 🗑️ Removed | ~~20/20~~ |
```

### `history`

Inspect recent commits or a double-/triple-dot Git commit range along with their coverage evolution (each commit with a note computes its delta against the nearest preceding quality note along its first-parent chain, walking up to 50 first-parent commits back outside the displayed commits):

```bash
bin/quality-notes history --limit=10
bin/quality-notes history v0.1.0..v0.2.0
bin/quality-notes history main..HEAD
bin/quality-notes history main...feature
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.2.0`, `main..HEAD`, `main...feature`; cannot be combined with `--branch`)

Options:
- `-l, --limit=LIMIT` — Maximum number of commits to display (default: `10` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit ref to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before reading history (default: `--fetch`)

You can also view quality notes directly with native Git commands:

```bash
git fetch origin refs/notes/quality:refs/notes/quality
git log --show-notes=quality -n 5
```

### `backfill`

Populate missing quality notes on recent commits or a double-/triple-dot commit range by checking out each commit in a temporary `git worktree` (without touching your working directory):

```bash
bin/quality-notes backfill --limit=10 --push
bin/quality-notes backfill v0.1.0..v0.2.0 --push
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.2.0`, `main..HEAD`, `main...feature`; cannot be combined with `--branch`)

Options:
- `-l, --limit=LIMIT` — Maximum number of commits to inspect (default: `10` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit reference to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `-c, --command=COMMAND` — Shell command to generate the Clover XML file in the worktree (default: `XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml`)
- `--clover-file=CLOVER-FILE` — Relative path to the Clover XML file generated inside the worktree (default: `coverage.xml`)
- `-f, --force` — Recompute and overwrite commits that already have a quality note
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch quality notes before backfilling (default: `--fetch`)
- `-p, --push` — Push updated notes back to the remote after backfilling

## GitLab CI Example

```yaml
test:
  stage: test
  variables:
    GIT_DEPTH: 0
  script:
    - vendor/bin/phpunit --coverage-clover=coverage.xml
    - quality-notes compare coverage.xml --base=origin/main --max-drop=0
    - |
      if [ "$CI_COMMIT_BRANCH" = "$CI_DEFAULT_BRANCH" ]; then
        git config user.name "gitlab-ci"
        git config user.email "ci@example.com"
        quality-notes record coverage.xml --push
      fi
```

## License

MIT — see [LICENSE](LICENSE).
