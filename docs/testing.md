# Testing

Every change ships with tests, and every bug found becomes a regression test.
Run them with `harness/test.sh` (see [development.md](development.md)).

## Kinds of tests

| Kind | Where | Base class | Use it for |
|---|---|---|---|
| Unit | `Tests/Unit/` | `PHPUnit\Framework\TestCase` | Entities, models' pure logic, subscribers, helpers. No database, no HTTP. |
| Functional | `Tests/Functional/` | `Mautic\CoreBundle\Test\MauticMysqlTestCase` | Controllers, forms, persistence, permissions, API endpoints. `$this->em` and `$this->client` are ready. |
| Acceptance | `Tests/acceptance/` | Codeception Cest | Whole UI flows in a real browser (`harness/e2e-run.sh`). |

File names mirror the class under test: `Tests/Unit/Entity/DealTest.php` for `Entity/Deal.php`.

## Minimum per change

| You add or change | Test at least |
|---|---|
| Entity | Table name, required fields, relations |
| Model | Permission base, route base, save/delete behaviour |
| Controller action | Response code for index, new, edit, view, delete; what the page shows |
| API endpoint | List, get, create, update, delete, and the JSON shape |
| Form type | Builds, validates required fields |
| Campaign or segment integration | The event registers the action/filter; the effect after `mautic:campaigns:trigger` or `mautic:segments:update` |
| Main user flow (what a salesperson does every day) | An acceptance test of its basic steps |

## Acceptance tests

They cover the basic steps of each main flow, once. Edge cases, permissions and validation belong in functional tests,
which are faster and more precise.

- `*Cest.php` tells the story, `_support/Step` holds reusable steps, `_support/Page` holds URLs and selectors.
- Name everything with `$I->uniqueName()`. The deal form lists the stages of all pipelines, so give stages unique
  names too when a test picks one there.
- After a click, wait for something only the new page has, such as `waitForText($name, 15, 'h1.page-header-title')`.
  Links load over AJAX, so `waitForPageLoad()` also passes on the old page.
- `$I->runMauticCommand('mautic:campaigns:trigger')` does what cron does on a real site.

## Things that look like broken tests but aren't

- Functional tests need `-c app/phpunit.xml.dist` (the script passes it), or they fail on a missing `KERNEL_CLASS`.
- The test schema is cached: after an entity change you get `Base table or view not found` or `Unknown column`
  until you run `harness/test.sh --fresh`. Don't create the schema inside a test.
- Tables are prefixed with `test_` under test. Raw SQL takes the name from
  `$this->em->getClassMetadata(Deal::class)->getTableName()`.
- Mautic 7.3 made its event classes `final`: build real instances (`new CampaignBuilderEvent($translator)`) and
  assert on their state instead of mocking them.
- The test HTTP client is a mock that answers 200 with an empty body: nothing reaches an external service.
- `flush()` saves only entities passed to `persist()`, also when they were loaded from the database: Mautic's
  entities use Doctrine's explicit change tracking.
- `Lead` uses lowercase field names in DQL (`firstname`, `lastname`).

## Example

```php
final class PipelineApiControllerTest extends MauticMysqlTestCase
{
    public function testListReturnsPipelines(): void
    {
        $pipeline = new Pipeline();
        $pipeline->setName('API Test Pipeline');
        $pipeline->setIsDefault(true);
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);
        $this->em->flush();

        $this->client->request('GET', '/api/mautomic/pipelines');

        $this->assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertNotEmpty($response['pipelines']);
    }
}
```

Deals need a pipeline and a stage first; see the existing tests in `Tests/Functional/` for fixtures to copy.
