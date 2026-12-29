# Local development

How to run Mautic 7 with this plugin locally, check a change the way CI does, reset the data, and cut a release.
Everything here works without any particular editor or AI tool.

## Layout

The plugin must live **physically** in the Mautic installation, at `plugins/MautomicCrmBundle`:

```
mautic/                                # Mautic 7.x clone, also the DDEV project
└── plugins/
    └── MautomicCrmBundle/             # this repository (its own .git)
```

Not as a symlink to a folder outside Mautic: the DDEV container only sees the project directory, and the harness
scripts find the Mautic root two levels above themselves (set `MAUTIC_ROOT` if yours is elsewhere).

Mautic autoloads `MauticPlugin\MautomicCrmBundle` from that folder, so tests and PHPStan always run against that
checkout. A git worktree of this repository somewhere else is fine for editing, but check it by bringing the branch
into `plugins/MautomicCrmBundle`; the scripts refuse to run from anywhere else.

## First-time setup (DDEV)

```bash
git clone --branch 7.x https://github.com/mautic/mautic.git mautic
git clone https://github.com/mautomic-com/mautic-crm-bundle.git mautic/plugins/MautomicCrmBundle
cd mautic
ddev start            # first start: composer install, mautic:install, plugin install
plugins/MautomicCrmBundle/harness/reset.sh
```

Login: `admin` with Mautic's DDEV default password (printed by `ddev start`, and by `reset.sh`'s defaults).
Mailpit runs at `https://<project>.ddev.site:8026`.

If `composer install` fails on a missing `ext-imap` (`php-imap`: `undefined symbol: smart_str_ferealloc`), the PHP
packages in the web image are older than the `php-imap` build: copy `harness/ddev/Dockerfile.php-upgrade` into the
Mautic `.ddev/web-build/` and `ddev restart`. Keep such local DDEV files untracked; they are not part of Mautic.

Without DDEV, the scripts run commands directly in the Mautic root, so they also work in a container or on a
plain PHP + MySQL setup (pass `MAUTIC_URL` and the `MAUTIC_DB_*` variables to `reset.sh`).

## Daily loop

Run the scripts from anywhere; paths below are relative to this repository.

| Command | What it does |
|---|---|
| `harness/check.sh` | Every check CI requires: architecture, PHPStan + CS, unit + functional tests |
| `harness/test.sh [unit\|functional\|all] [FILTER]` | PHPUnit; `--fresh` first clears the cached test schema |
| `harness/lint.sh [--fix]` | PHPStan level 6 + PHP CS Fixer, plugin only, with Mautic's config |
| `harness/check-architecture.sh` | Structural rules from [architecture.md](architecture.md) |
| `harness/reset.sh [--no-seed]` | Drop the DB, reinstall Mautic, install the plugin, load demo data |
| `harness/e2e-run.sh [Cest]` | Codeception + Selenium acceptance tests (see below) |

Caches, from the Mautic root:

- After changing entities, services, constructors or `#[Required]` methods: `ddev exec rm -rf var/cache`.
- After changing `Config/config.php` or adding entities: `ddev exec php bin/console mautic:plugins:reload`.
- The functional test schema is built once and cached: after an entity change, `harness/test.sh --fresh`.

## End-to-end tests

`harness/e2e-run.sh` runs the Codeception suite in `Tests/acceptance` against the dev site, with the Selenium
Chrome that Mautic's DDEV configuration provides. Watch the browser at `https://<project>.ddev.site:7900` (noVNC).
To serve the HTML report at `https://<project>.ddev.site:8090/report.html`, copy
`harness/ddev/docker-compose.e2e-report.yaml` into the Mautic `.ddev/` folder (untracked) and `ddev restart`.

Run the lint checks after the E2E suite, not during it: Codeception's generated classes are in the tree while it runs.

In CI the suite runs in its own workflow, `.github/workflows/e2e.yml`, on every pull request. It isn't a required
check yet, so a red run doesn't block merging. When it fails, download `e2e-output` from the run: it has a screenshot
and the HTML of the page for each failed test.

E2E writes to the dev database: run `harness/reset.sh` afterwards for a clean state.

## Rebuilding from scratch

| Level | Command (from the Mautic root) |
|---|---|
| Data only | `plugins/MautomicCrmBundle/harness/reset.sh` |
| Whole environment (containers, DB, vendor) | `ddev delete -Oy && rm -f .ddev/mautic-preference config/local.php .env.local .env.test.local && ddev start` |
| Newer Mautic | `git pull`, then `ddev exec composer install && ddev exec rm -rf var/cache` |

## Releasing

Releases are git tags on `main` plus a GitHub release; Packagist picks up the tags.

1. CI green on `main`, `CHANGELOG.md` updated.
2. Bump `'version'` in `Config/config.php` (shown in Mautic's plugin list, and what triggers plugin migrations).
3. Tag and release:

   ```bash
   git checkout main && git pull
   git tag <version> && git push origin <version>
   gh release create <version> --notes-file <file> --title "<version>"
   ```

4. Test the tag as a user would: a fresh Mautic, the tag checked out in `plugins/MautomicCrmBundle`,
   `cache:clear`, `mautic:plugins:reload`, smoke test.

## Changing the tables

Mautic creates the tables of a new installation from the entities, and updates existing ones with the files in `Migrations/`.
So every change of an entity needs both.

- Extend `Database/AbstractCrmMigration`. It knows the table prefix also when it is set only in `config/local.php`.
- Mautic runs all migrations on every update, in the order of the file names. Write the last number with two digits
  (`Version_1_0_05`), otherwise 1.0.10 runs before 1.0.5.
- Give keys and indexes the names that Doctrine would, with the prefix. The CI job "Update from 1.0.4-beta" fails when the
  tables differ from the entities.
