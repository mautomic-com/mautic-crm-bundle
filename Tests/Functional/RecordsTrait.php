<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional;

use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\Task;

/**
 * CRM records for functional tests. They are saved with the next flush.
 */
trait RecordsTrait
{
    /**
     * A pipeline with the stages Lead (10%), Proposal (50%), Won and Lost.
     */
    private function createPipeline(string $name = 'Sales'): Pipeline
    {
        $pipeline = new Pipeline();
        $pipeline->setName($name);
        $pipeline->setIsPublished(true);
        foreach ([['Lead', 10, Stage::TYPE_OPEN], ['Proposal', 50, Stage::TYPE_OPEN], ['Won', 100, Stage::TYPE_WON], ['Lost', 0, Stage::TYPE_LOST]] as $order => [$stageName, $probability, $type]) {
            $stage = new Stage();
            $stage->setName($stageName);
            $stage->setOrder($order);
            $stage->setProbability($probability);
            $stage->setType($type);
            $stage->setPipeline($pipeline);
            $pipeline->addStage($stage);
        }
        $this->em->persist($pipeline);

        return $pipeline;
    }

    private function stage(Pipeline $pipeline, string $name): Stage
    {
        foreach ($pipeline->getStages() as $stage) {
            if ($name === $stage->getName()) {
                return $stage;
            }
        }

        throw new \LogicException('No stage '.$name);
    }

    private function createDeal(string $name, Pipeline $pipeline, string $stage = 'Lead', ?User $owner = null, ?string $amount = null, ?string $currency = 'EUR', ?User $creator = null): Deal
    {
        $deal = new Deal();
        $deal->setName($name);
        $deal->setPipeline($pipeline);
        $deal->setStage($this->stage($pipeline, $stage));
        $deal->setOwner($owner);
        $deal->setAmount($amount);
        $deal->setCurrency($currency);
        $deal->setIsPublished(true);
        $deal->setDateAdded(new \DateTime());
        $deal->setCreatedBy($creator);
        $this->em->persist($deal);

        return $deal;
    }

    private function createTask(string $title, ?User $owner = null, ?Deal $deal = null, ?Lead $contact = null): Task
    {
        $task = new Task();
        $task->setTitle($title);
        $task->setOwner($owner);
        $task->setDeal($deal);
        $task->setContact($contact);
        $task->setIsPublished(true);
        $task->setDateAdded(new \DateTime());
        $this->em->persist($task);

        return $task;
    }

    private function createNote(string $text, ?Deal $deal = null, ?User $creator = null, ?Lead $contact = null): Note
    {
        $note = new Note();
        $note->setText($text);
        $note->setDeal($deal);
        $note->setContact($contact);
        $note->setIsPublished(true);
        $note->setDateAdded(new \DateTime());
        $note->setCreatedBy($creator);
        $this->em->persist($note);

        return $note;
    }

    private function createContact(string $firstName, ?string $email = null): Lead
    {
        $contact = new Lead();
        $contact->setFirstname($firstName);
        $contact->setEmail($email ?? strtolower($firstName).'@example.com');
        $this->em->persist($contact);

        return $contact;
    }

    private function createCompany(string $name): Company
    {
        $company = new Company();
        $company->setName($name);
        $this->em->persist($company);

        return $company;
    }
}
