# Changelog

All notable changes to this plugin are documented here.
Versions follow the git tags, which Packagist reads as releases.

## [Unreleased] (planned as 1.0.4-beta)

### Added
- **CRM** tab on the contact page with the contact's deals, open tasks and latest notes, and buttons that
  start a new deal, task or note for that contact (#58).

### Changed
- Requires Mautic 7.2 or newer (`mautic/core-lib: ^7.2`).
- Pipeline board follows the active Mautic theme (design tokens instead of hard-coded colours).
- Package metadata prepared for Packagist (homepage, support links, no package-level `minimum-stability`).

### Fixed
- Compatibility with Mautic 7.3: services are injected through `#[Required]` autowire methods,
  controllers no longer call `getModel()` with strings, and all PHPStan rules of Mautic 7.3 pass (#46).
- Contact and owner icons on the pipeline board were invisible (FontAwesome is not loaded in Mautic 7).
- Contact ID was appended to every contact name on the pipeline board.
- Editing a deal, task or note cleared its contact when that contact was not among the first 200 on the list.
- The new note form ignored the "create notes" permission.

## [1.0.3-beta] - 2026-04-07

### Added
- Campaign action **Create Deal** with contact field tokens in the deal name (#42).

### Fixed
- Removed broken campaign code that the action replaces.

## [1.0.2-beta] - 2026-03-12

### Added
- Sales dashboard with revenue forecasting, KPI cards and charts (#23).
- Task queues, focus mode and task reminders (#22), with an "Add to Queue" bulk action.
- CRM settings page with tab navigation; Deal Fields moved there (#27).
- Task link on the deal detail page (#38).

### Fixed
- Missing translation and form option for the "urgent" task priority (#30).
- Deprecated `Application::add()` replaced with `addCommand()`.

## [1.0.1-beta] - 2026-03-06

### Added
- Drag-and-drop of deals between stages on the pipeline board (#16).
- Contact and company on the deal form and detail view (#17).
- GPL-3.0-or-later license file.

### Changed
- Board view is the default tab on the pipeline detail page (#15).
- Recent activity removed from the pipeline view (#14).

## [1.0.0-beta] - 2026-03-03

First release: deals, pipelines and stages, tasks, notes with an activity timeline,
custom deal fields, pipeline board view, campaign and segment integration, permissions,
REST API and E2E tests.

[Unreleased]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.3-beta...HEAD
[1.0.3-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.2-beta...1.0.3-beta
[1.0.2-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.1-beta...1.0.2-beta
[1.0.1-beta]: https://github.com/mautomic-com/mautic-crm-bundle/compare/1.0.0-beta...1.0.1-beta
[1.0.0-beta]: https://github.com/mautomic-com/mautic-crm-bundle/releases/tag/1.0.0-beta
