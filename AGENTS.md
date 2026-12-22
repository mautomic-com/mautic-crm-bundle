# AGENTS.md: Mautic CRM plugin (MautomicCrmBundle)

Instructions for anyone changing this plugin, human or AI agent, in any editor or tool.
This file is the map: the details live in `docs/`, the checks in `harness/`, and CI runs the same checks.

## Golden rule

**Never modify Mautic itself.** Change only files in this repository. Mautic is infrastructure: CI clones it from
`mautic/mautic` (branch `7.x`), so anything you patch in your local Mautic is missing there. No core patches, no
custom Mautic config, no files the plugin needs outside this folder.

## Where things are

| What | Where |
|---|---|
| Local setup, daily commands, releasing | [docs/development.md](docs/development.md) |
| Domain model, layers, integration points | [docs/architecture.md](docs/architecture.md) |
| What to test and how | [docs/testing.md](docs/testing.md) |
| Checking UI changes in a browser | [docs/browser-testing.md](docs/browser-testing.md) |
| What to build next | [GitHub issues](https://github.com/mautomic-com/mautic-crm-bundle/issues) (each issue is the spec) |
| Mautic core pitfalls (PHPStan rules, migrations, test container) | Mautic's own guide: `../../AGENTS.md` and `../../.agents/skills/mautic-dev/SKILL.md` in your Mautic checkout |

Optional: the `mautic-plugin-dev` skill from [mautomic-com/agent-skills](https://github.com/mautomic-com/agent-skills)
adds general knowledge about building Mautic plugins. Nothing here depends on it.

## Commands

The plugin must sit at `<mautic>/plugins/MautomicCrmBundle`. The scripts find Mautic from there and use DDEV when
it is installed.

```bash
harness/check.sh                 # everything CI runs: architecture, PHPStan + CS, unit + functional tests
harness/test.sh [unit|functional|all] [FILTER]   # --fresh first after entity changes
harness/lint.sh [--fix]          # PHPStan level 6 + PHP CS Fixer, plugin only
harness/reset.sh                 # reinstall Mautic with the plugin and demo data (before browser checks)
harness/e2e-run.sh [Cest]        # Codeception acceptance tests
```

## Workflow for a change

1. **Read the issue**: `gh issue view <NUMBER> --repo mautomic-com/mautic-crm-bundle`. Ask if anything is unclear.
2. **Branch** from an up-to-date `main`: `feature/<issue>-short-name` or `fix/...`.
3. **Build it with tests.** Follow Mautic's patterns (copy from the nearest class in this plugin or from
   `app/bundles/LeadBundle`, `plugins/MauticFocusBundle`). See [docs/testing.md](docs/testing.md) for the minimum.
4. **Run `harness/check.sh`** until it passes.
5. **Check the UI** if you touched it: `harness/reset.sh`, then go through the issue's browser checks
   ([docs/browser-testing.md](docs/browser-testing.md)).
6. **Open a PR** with: what changed, test results, each browser check with its result, decisions you made.
   Update `CHANGELOG.md` under "Unreleased" for anything a user would notice.
7. **Wait for CI to pass** before reporting the work as done.

## Principles

1. Follow Mautic 7 patterns exactly; don't invent conventions. Entities map with `loadMetadata()` and
   `ClassMetadataBuilder`, models extend `FormModel`, CRUD controllers extend `AbstractStandardFormController`.
2. A rule that matters is enforced by a script, a linter or a test, not only written down. Error messages say
   what to do (see `harness/check-architecture.sh`).
3. Every bug fixed gets a regression test.
4. Every user-facing string goes through translations (`Translations/en_US/*.ini`), keys `mautomic_crm.{entity}.{context}`.
5. Templates use Mautic's CSS custom properties, so they follow any admin theme; never rely on a specific theme.
6. Small PRs that do one thing.

## Known pitfalls

| Situation | What to do |
|---|---|
| Dependencies in controllers and models (Mautic 7.3+) | Never `$this->getModel('…')`, `$em->getRepository(X::class)` or `$container->get('…')`: Mautic's PHPStan rules reject them. Add typed private properties set by a `#[Required] public function autowire<ShortClassName>(…)` method (e.g. `autowireDealController()`); don't redeclare the parent constructor. |
| API controllers | Constructor injection, not `initialize()`; set the model via `ModelFactory`. `entityNameMulti` must equal the API route's `name` in `Config/config.php` (`mautomic_pipelines`). |
| Detail view buttons | Put `close` in the `preHeader` block and edit/delete in the `actions` block: `close` in the same include hides the others. |
| `UserListType` on an entity field | Add `IdToEntityModelTransformer` and `multiple: false`: the raw type returns an array, the setter expects a `User`. |
| Nullable int form fields | If the field can be submitted empty, the setter takes `?int` (with `??= 0` where the column is NOT NULL). |
| Pipeline and stage on a deal | Columns are NOT NULL: defaults in `DealModel::getEntity()`, enforced in `saveEntity()`. |
| Mautic 7.3 `final` event classes in tests | Build real events and assert on their state; don't mock them. |
| `Lead` fields in DQL | Lowercase: `firstname`, `lastname`. |
| Entity or service changes don't show up | `ddev exec rm -rf var/cache`; after `Config/config.php` changes also `mautic:plugins:reload`. |
| PHPStan: container XML does not exist | `harness/lint.sh` builds it; if it persists, remove `var/cache/test` and rerun. |

## Coding standards

PHP 8.2+, `declare(strict_types=1)`, Mautic's PHP CS Fixer config (`harness/lint.sh --fix`), PHPStan level 6,
explicit types, DocBlocks only where types or behaviour aren't obvious. Tables `mautomic_{plural}`, columns
`snake_case`, routes `mautic_mautomic_crm_{entity}_{action}`, permissions `mautomic_crm:{group}:{action}`.
