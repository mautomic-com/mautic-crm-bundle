# Checking a change in the browser

Automated tests don't show whether a screen looks and behaves right. Before opening a pull request that touches
the UI, reset the data and walk through the change in a browser: by hand, with Playwright, with the acceptance
suite, or with whatever browser tool your editor or agent has.

```bash
harness/reset.sh     # clean install + demo data; login admin
```

## Direct URLs

Go straight to a page instead of clicking through menus (Mautic loads pages over AJAX, so element references
taken before a click are stale after it).

| Page | URL |
|---|---|
| Dashboard | `/s/mautomic/dashboard` |
| Pipelines | `/s/mautomic/pipelines`, `/s/mautomic/pipelines/view/{id}` (board), `…/edit/{id}`, `…/new` |
| Deals | `/s/mautomic/deals`, `/s/mautomic/deals/view/{id}`, `…/edit/{id}`, `…/new` |
| Tasks | `/s/mautomic/tasks`, `/s/mautomic/tasks/view/{id}`, `…/new` |
| Task queues | `/s/mautomic/task-queues` |
| CRM settings | `/s/mautomic-crm/settings` |

## Things that get in the way

| Problem | What to do |
|---|---|
| The Symfony debug toolbar covers the bottom of the page and catches clicks | Hide it after each page load: `document.querySelector('.sf-toolbar')?.style.setProperty('display', 'none')` |
| "Save & Close" sits in a dropdown whose element goes stale | Submit the form with `document.querySelector('form').submit()`, or click "Apply" |
| Short viewports make elements overlap | Use at least 1280×1024 |
| Dropdown items (Options → Delete) disappear before the click | Open the dropdown, then look up the item again before clicking it |
| Text in tables is missing from accessibility snapshots | Take a screenshot to check what is on screen |
| An admin theme changes the look | Check with the theme off as well: Mautic's own look must keep working |

## What to report in the pull request

Each flow you checked, with the result, and screenshots of anything that changed visually.
