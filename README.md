# quality-notes

Track and compare code quality evolution (code coverage, CRAP index, cognitive & cyclomatic complexity, and explicit type coverage) in CI using native **Git notes** (`refs/notes/quality`) — with no third-party SaaS (no Codecov/Coveralls/SonarCloud), no duplicate test runs, and no commit-history pollution.

## How It Works

1. On pushes to your default branch (e.g. `main`), `quality-notes record` collects metrics from PHPUnit Clover XML (`--clover=coverage.xml`) and/or native PHP AST source analysis (`--source=src`) into a sectioned JSON snapshot containing:
   - `coverage`: project-wide and per-class statement totals, coverage percentage, and CRAP index (`max_crap`, `crap_hotspots > 30`) when present in Clover XML
   - `complexity`: project-wide and per-class cyclomatic & cognitive complexity (`total`, `avg`, `max`, and cognitive `hotspots > 15`), methods, and NCLOC
   - `types`: project-wide and per-class explicit PHP type-declaration coverage across parameters, return types, properties (including promoted), and class constants
2. It attaches that snapshot directly to the commit SHA using `git notes` under `refs/notes/quality` (merging sections automatically when recording onto an already-annotated commit) and pushes the notes ref to `origin`.
3. On pull requests or subsequent commits, `quality-notes compare` fetches `refs/notes/quality`, resolves the baseline commit per requested metric section (using `git merge-base` by default, with automatic ancestor walk-back if a commit skipped CI), and reports the exact evolution.

Because Git stores notes outside `refs/heads/*` and `refs/tags/*`, normal `git clone`, `git pull`, and `git log` stay fast and clean, and branch protection rules on `main` do not block pushing notes.

### Metric Definitions

- **Cognitive & Cyclomatic Complexity**: Scored per named method and function (including anonymous-class methods and nested named functions without double-counting inside enclosing bodies). Closures and arrow functions contribute to their enclosing method's complexity (with `+1` cognitive nesting per SonarSource rules) and are not counted as separate methods. Cognitive complexity follows SonarSource rules (`match` is scored like `switch`, direct recursion only, and braced `else { if }` increases nesting whereas `elseif` / unbraced `else if` does not).
- **Explicit Type Coverage**: Measures explicit native PHP type declarations across parameters, return types (excluding `__construct`, `__destruct`, and `__clone`), properties (including promoted properties), and class constants — including closure and arrow-function parameters and return types. Files or projects with `0` declarations report `100.00%` (consistent with `0`-statement coverage).
- **CRAP Index**: Extracted from PHPUnit Clover XML `<line type="method" crap="...">` attributes when present (`crap_hotspots` counts methods strictly above `30`).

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

Use the composite action directly in your workflow after running PHPUnit with `--coverage-clover=coverage.xml` (or with `source` alone for AST-only metrics):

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
          source: src
          base-branch: main
          max-drop: 0
          pr-comment: true
```

In the default `auto` mode, the action:
- Runs `compare` on every push and pull request (posting a Markdown report to the GitHub Actions Job Summary, optionally posting or updating a sticky PR comment when `pr-comment: true`, and printing the console report).
- Runs `record --push` when pushing to `base-branch`.

### Action Inputs

| Input | Default | Description |
| :--- | :--- | :--- |
| `mode` | `auto` | `auto`, `compare`, or `record` |
| `clover-file` | `''` | Path to the Clover XML coverage report (optional) |
| `source` | `''` | PHP source files or directories to analyze (comma- or newline-separated) |
| `base-branch` | `main` | Base branch name to compare against and record on in `auto` mode |
| `strategy` | `merge-base` | Baseline lookup strategy: `merge-base` or `direct` |
| `fail-under` | `''` | Minimum required overall coverage percentage |
| `max-drop` | `''` | Maximum allowed coverage drop compared to baseline |
| `max-cognitive-complexity` | `''` | Maximum allowed cognitive complexity for any method/function |
| `max-complexity-increase` | `''` | Maximum allowed increase in max cognitive complexity vs baseline |
| `min-type-coverage` | `''` | Minimum required overall type coverage percentage |
| `max-type-coverage-drop` | `''` | Maximum allowed type coverage drop vs baseline |
| `max-crap` | `''` | Maximum allowed CRAP index for any method |
| `new-file-coverage-threshold` | `''` | Minimum coverage percentage below which newly added files are highlighted as low coverage (default: `0`, flags `0%` files) |
| `ref` | `quality` | Git notes ref namespace (`refs/notes/<ref>`) |
| `remote` | `origin` | Git remote name |
| `push` | `true` | Push recorded notes back to the remote (`true` or `false`) |
| `pr-comment` | `false` | Post or update a sticky quality report comment on pull requests (`true` or `false`) |
| `github-token` | `${{ github.token }}` | GitHub token used to post or update pull request comments |

## GitLab CI Usage

### Repository & Token Setup

1. Ensure Git history is available in CI jobs by setting `GIT_DEPTH: 0` (required for `git merge-base` and baseline history lookup).
2. Grant CI permission to push `refs/notes/quality` on your default branch using either option:
   - **CI/CD Job Token (GitLab 17.2+):** Enable **Settings ➔ CI/CD ➔ Job token permissions ➔ Allow Git push requests to the repository** (no extra token variable needed for pushing notes).
   - **Project Access Token:** Create a Project Access Token with the **Maintainer** role and `write_repository` scope (or `api` scope if you also want sticky Merge Request comments), and store it as a masked CI/CD variable named `GITLAB_TOKEN`.

### `.gitlab-ci.yml` Configuration

Using a CI image with PHP 8.4+, Git, Composer, and a coverage driver (`pcov` or `xdebug`) preinstalled (or installing them in `before_script`), download the standalone PHAR (or run `vendor/bin/quality-notes` if installed via Composer), compare quality metrics on every pipeline (or pass `--source=src` alone for AST-only metrics), and record quality notes on pushes to the default branch:

```yaml
stages:
  - test

test:
  stage: test
  # Ensure the image includes PHP 8.4+, git, composer, and pcov or xdebug
  image: php:8.4-cli
  variables:
    GIT_DEPTH: 0
    XDEBUG_MODE: coverage
  before_script:
    - composer install --no-interaction --prefer-dist
    - curl -fsSL -o /usr/local/bin/quality-notes https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar
    - chmod +x /usr/local/bin/quality-notes
  script:
    - vendor/bin/phpunit --coverage-clover=coverage.xml
    - BASE_BRANCH="${CI_MERGE_REQUEST_TARGET_BRANCH_NAME:-$CI_DEFAULT_BRANCH}"
    - git fetch origin "$BASE_BRANCH:refs/remotes/origin/$BASE_BRANCH"
    - quality-notes compare --clover=coverage.xml --source=src --base="origin/$BASE_BRANCH" --max-drop=0
    - |
      if [ "$CI_COMMIT_BRANCH" = "$CI_DEFAULT_BRANCH" ]; then
        git config user.name "gitlab-ci"
        git config user.email "ci@example.com"
        git remote set-url origin "https://gitlab-ci-token:${GITLAB_TOKEN:-$CI_JOB_TOKEN}@${CI_SERVER_HOST}/${CI_PROJECT_PATH}.git"
        quality-notes record --clover=coverage.xml --source=src --push
      fi
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
```

### Optional: Merge Request Quality Comment

To post or update a sticky quality summary comment on Merge Requests, add a masked `GITLAB_TOKEN` variable with `api` scope (`curl` and `jq` required), generate Markdown output before enforcing thresholds, and publish via the GitLab Notes API:

```yaml
  script:
    - vendor/bin/phpunit --coverage-clover=coverage.xml
    - BASE_BRANCH="${CI_MERGE_REQUEST_TARGET_BRANCH_NAME:-$CI_DEFAULT_BRANCH}"
    - git fetch origin "$BASE_BRANCH:refs/remotes/origin/$BASE_BRANCH"
    - quality-notes compare --clover=coverage.xml --source=src --base="origin/$BASE_BRANCH" --format=markdown > quality-report.md
    - |
      if [ -n "${CI_MERGE_REQUEST_IID:-}" ] && [ -n "${GITLAB_TOKEN:-}" ]; then
        NOTES_URL="${CI_API_V4_URL}/projects/${CI_PROJECT_ID}/merge_requests/${CI_MERGE_REQUEST_IID}/notes"
        BOT_USER_ID="$(curl -fsSL -H "PRIVATE-TOKEN: ${GITLAB_TOKEN}" "${CI_API_V4_URL}/user" | jq -r '.id')"
        NOTE_ID=""
        PAGE=1
        while :; do
          NOTES_PAGE="$(curl -fsSL -H "PRIVATE-TOKEN: ${GITLAB_TOKEN}" "${NOTES_URL}?per_page=100&sort=asc&page=${PAGE}")"
          NOTE_ID="$(
            printf '%s\n' "$NOTES_PAGE" \
              | jq -r --argjson uid "$BOT_USER_ID" '.[] | select(.author.id == $uid and ((.body // "") | startswith("<!-- quality-notes-report -->\n"))) | .id' \
              | head -n 1
          )"
          if [ -n "$NOTE_ID" ] || [ "$(printf '%s\n' "$NOTES_PAGE" | jq 'length')" -eq 0 ]; then
            break
          fi
          PAGE=$((PAGE + 1))
        done
        PAYLOAD="$(jq -Rs --arg marker '<!-- quality-notes-report -->' '{body: ($marker + "\n" + .)}' quality-report.md)"
        if [ -n "$NOTE_ID" ]; then
          curl -fsSL -X PUT -H "PRIVATE-TOKEN: ${GITLAB_TOKEN}" -H "Content-Type: application/json" -d "$PAYLOAD" "${NOTES_URL}/${NOTE_ID}" > /dev/null
        else
          curl -fsSL -X POST -H "PRIVATE-TOKEN: ${GITLAB_TOKEN}" -H "Content-Type: application/json" -d "$PAYLOAD" "$NOTES_URL" > /dev/null
        fi
      fi
    - quality-notes compare --clover=coverage.xml --source=src --base="origin/$BASE_BRANCH" --no-fetch --max-drop=0
    - |
      if [ "$CI_COMMIT_BRANCH" = "$CI_DEFAULT_BRANCH" ]; then
        git config user.name "gitlab-ci"
        git config user.email "ci@example.com"
        git remote set-url origin "https://gitlab-ci-token:${GITLAB_TOKEN:-$CI_JOB_TOKEN}@${CI_SERVER_HOST}/${CI_PROJECT_PATH}.git"
        quality-notes record --clover=coverage.xml --source=src --push
      fi
```

## CLI Usage

### `record`

Collect quality metrics and attach the sectioned JSON snapshot to a commit:

```bash
bin/quality-notes record --clover=coverage.xml --source=src --push
```

Options:
- `--clover=CLOVER` — Path to the Clover XML file generated by PHPUnit
- `--source=SOURCE` — PHP source file or directory to analyze for complexity and type coverage (repeatable)
- `-c, --commit=COMMIT` — Target commit ref to annotate (default: `HEAD`)
- `-w, --workspace=WORKSPACE` — Root path to strip from relative file paths (default: current working directory)
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before recording (default: `--fetch`)
- `-p, --push` — Merge with remote notes and push `refs/notes/<ref>`
- `--dry-run` — Output the generated JSON note without writing to Git

### `compare`

Compare current quality metrics against the baseline note:

```bash
bin/quality-notes compare --clover=coverage.xml --source=src --base=origin/main --max-drop=0
```

Options:
- `--clover=CLOVER` — Path to the current Clover XML file generated by PHPUnit
- `--source=SOURCE` — PHP source file or directory to analyze for complexity and type coverage (repeatable)
- `-b, --base=BASE` — Base branch or commit reference (default: `origin/main`)
- `-s, --strategy=STRATEGY` — `merge-base` (default) or `direct`
- `-w, --workspace=WORKSPACE` — Workspace root path (default: current working directory)
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before comparing (default: `--fetch`)
- `-f, --format=FORMAT` — Output format: `console` (default), `markdown`, or `json`
- `--fail-under=PERCENT` — Exit with code `1` if overall coverage is below this percentage
- `--max-drop=PERCENT` — Exit with code `1` if coverage drops by more than this percentage vs baseline
- `--max-cognitive-complexity=MAX` — Exit with code `1` if max cognitive complexity exceeds this threshold
- `--max-complexity-increase=DELTA` — Exit with code `1` if max cognitive complexity increases by more than this amount vs baseline
- `--min-type-coverage=PERCENT` — Exit with code `1` if overall type coverage is below this percentage
- `--max-type-coverage-drop=PERCENT` — Exit with code `1` if type coverage drops by more than this percentage vs baseline
- `--max-crap=MAX` — Exit with code `1` if max CRAP index exceeds this threshold
- `--new-file-coverage-threshold=PERCENT` — Highlight newly added files with coverage below this percentage (default: `0`, flags `0%` files)

Example multi-metric Markdown output:

```markdown
### 📊 Quality Summary

Compared against `a1b2c3d`

| Metric | Baseline | Current | Change |
| :--- | ---: | ---: | :--- |
| Coverage | 80.00% | 85.00% (85/100) | 🟢 **+5.00%** |
| Max CRAP | 18.00 | 12.00 | 🟢 **-6.00** |
| Cognitive Complexity | max 14 · avg 2.40 | max 10 · avg 1.95 | 🟢 **max -4 · avg -0.45** |
| Cyclomatic Complexity | max 12 · avg 2.20 | max 10 · avg 2.00 | 🟢 **max -2 · avg -0.20** |
| Type Coverage | 88.00% | 92.50% (148/160) | 🟢 **+4.50%** |
```

### `history`

Inspect recent commits or a double-/triple-dot Git commit range along with their quality evolution (each commit computes per-section deltas against the nearest preceding note containing that section along its first-parent chain, walking up to 50 first-parent commits back outside the displayed commits):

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

Populate missing quality notes on recent commits or a double-/triple-dot commit range by checking out each commit in a temporary `git worktree` (without touching your working directory). Pass `--source=src` without `--command` for fast AST-only historical backfilling without running PHPUnit:

```bash
bin/quality-notes backfill --limit=10 --push
bin/quality-notes backfill --source=src --limit=50 --push
bin/quality-notes backfill v0.1.0..v0.2.0 --command='XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml' --clover=coverage.xml --source=src --push
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.2.0`, `main..HEAD`, `main...feature`; cannot be combined with `--branch`)

Options:
- `-l, --limit=LIMIT` — Maximum number of commits to inspect (default: `10` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit reference to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `--source=SOURCE` — PHP source file or directory to analyze without running tests (repeatable)
- `-c, --command=COMMAND` — Shell command to generate the Clover XML file in the worktree (defaults to PHPUnit when `--source` is not used)
- `--clover=CLOVER` — Relative path to the Clover XML file generated inside the worktree (default: `coverage.xml`)
- `-f, --force` — Recompute and overwrite commits that already have the requested quality sections
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch quality notes before backfilling (default: `--fetch`)
- `-p, --push` — Push updated notes back to the remote after backfilling

## License

MIT — see [LICENSE](LICENSE).
