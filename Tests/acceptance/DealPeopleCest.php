<?php

declare(strict_types=1);

namespace MautomicCrmTests;

use MautomicCrmTests\Step\Acceptance\DealStep;

class DealPeopleCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function addNewPersonByEmail(AcceptanceTester $I, DealStep $deal): void
    {
        $I->wantTo('Add someone who is not in Mautic to a deal without leaving its page');

        $name = $I->uniqueName('DealPeople');
        $deal->createDeal($name, 'E2E Default Pipeline', 'Qualified');
        $I->waitForText($name, 15);
        $I->hideDebugToolbar();
        $email = strtolower($I->uniqueName('person')).'@example.com';

        // A deal without people shows the form right away
        $I->click('[data-person-new]');
        $I->fillField('#deal_new_person_email', $email);
        $I->waitForText('No contact with this address yet.', 10, '#deal-person-new');
        $I->fillField('#deal_new_person_firstname', 'Anna');
        $I->fillField('#deal_new_person_lastname', 'Nowak');
        $I->selectChosenOption('#deal_new_person_role', 'Finance');
        $I->click('Create and add', '#deal-person-new');

        // waitForText() fails at once when the element isn't on the page yet
        $I->waitForElement('#deal-people li', 15);
        $I->waitForText('Anna Nowak', 15, '#deal-people li');
        $I->see('Primary', '#deal-people li');
        $I->see('Finance', '#deal-people li');

        // The same address again: no second contact
        $I->hideDebugToolbar();
        $I->click('#deal-people > details > summary');
        $I->click('[data-person-new]');
        $I->fillField('#deal_new_person_email', $email);
        $I->waitForText('Anna Nowak is already on this deal.', 10, '#deal-person-new');
        $I->takeNamedScreenshot('deal_new_person');
    }
}
