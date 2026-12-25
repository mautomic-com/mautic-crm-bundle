<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Finds what rows of a file refer to: stages, users, contacts, companies and deals. Contacts, companies and deals are
 * looked up for many rows at once, see load…(), because a query for each row takes too long.
 */
class Records implements ResetInterface
{
    /** @var array<string, int>|null */
    private ?array $users = null;

    /** @var list<Stage>|null */
    private ?array $stages = null;

    /** @var array<string, list<array{id: int, user: int}>> contacts by address in small letters, and whose they are */
    private array $contacts = [];

    /** @var array<string, int> companies by name in small letters */
    private array $companies = [];

    /** @var array<string, array<array-key, list<array{id: int, user: int}>>> deals by field and value */
    private array $deals = [];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly StageRepository $stageRepository,
        private readonly PipelineRepository $pipelineRepository,
        private readonly LeadRepository $contactRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly DealRepository $dealRepository,
        private readonly LeadModel $contactModel,
        private readonly CompanyModel $companyModel,
        private readonly CorePermissions $security,
        private readonly RecordVisibility $visibility,
        private readonly UserHelper $userHelper,
    ) {
    }

    public function reset(): void
    {
        $this->users     = null;
        $this->stages    = null;
        $this->contacts  = [];
        $this->companies = [];
        $this->deals     = [];
    }

    /**
     * @return int|null the user with this address, login or full name; null when there is none, or more than one
     */
    public function findUser(string $name): ?int
    {
        if (null === $this->users) {
            $this->users = [];
            $sameName    = [];
            foreach ($this->userRepository->findBy(['isPublished' => true]) as $user) {
                /** @var User $user */
                $fullName                                                         = ImportOptions::key((string) $user->getName());
                $sameName[$fullName][]                                            = (int) $user->getId();
                $this->users[ImportOptions::key((string) $user->getEmail())]      = (int) $user->getId();
                $this->users[ImportOptions::key((string) $user->getUserIdentifier())] = (int) $user->getId();
            }
            foreach ($sameName as $fullName => $ids) {
                if (1 === count($ids)) {
                    $this->users[(string) $fullName] ??= $ids[0];
                }
            }
        }

        $key = ImportOptions::key($name);
        if (isset($this->users[$key])) {
            return $this->users[$key];
        }

        // "Jane Doe (jane@example.com)"
        $email = array_key_first(ValueParser::people($name)['people']);

        return null === $email ? null : $this->users[$email] ?? null;
    }

    public function getUser(int $id): ?User
    {
        return $this->userRepository->find($id);
    }

    /**
     * The user of the session was forgotten by Doctrine with the first rows, see ImportRunner.
     */
    private function getCurrentUser(): ?User
    {
        $id = $this->userHelper->getUser()?->getId();

        return null === $id ? null : $this->getUser((int) $id);
    }

    /**
     * @return list<Stage> all stages, pipeline by pipeline
     */
    public function getStages(): array
    {
        if (null === $this->stages) {
            $this->stages = [];
            foreach ($this->pipelineRepository->findBy(['isPublished' => true], ['name' => 'ASC']) as $pipeline) {
                array_push($this->stages, ...array_values($pipeline->getStages()->toArray()));
            }
        }

        return $this->stages;
    }

    public function getStage(int $id): ?Stage
    {
        return $this->stageRepository->find($id);
    }

    /**
     * HubSpot can write a stage as "Contract sent (Sales pipeline)".
     *
     * @param string   $pipeline   name from the file, or empty
     * @param string   $stage      name from the file, or empty for the first stage
     * @param int|null $pipelineId the pipeline to look in when the file names none
     */
    public function findStage(string $pipeline, string $stage, ?int $pipelineId): ?Stage
    {
        if ('' === $pipeline && 1 === preg_match('/^(.+)\s\(([^()]+)\)$/', $stage, $match)) {
            $found = $this->findStage($match[2], $match[1], null);
            if (null !== $found) {
                return $found;
            }
        }

        $isIn = static fn (Stage $candidate): bool => '' === $pipeline
            ? $pipelineId === $candidate->getPipeline()?->getId()
            : ImportOptions::key($pipeline) === ImportOptions::key((string) $candidate->getPipeline()?->getName());
        $here = array_values(array_filter($this->getStages(), $isIn));
        if ('' === $stage) {
            return $here[0] ?? null;
        }

        $hasName = static fn (Stage $candidate): bool => ImportOptions::key($stage) === ImportOptions::key((string) $candidate->getName());
        $found   = array_values(array_filter($here, $hasName));
        if ([] === $found && '' === $pipeline) {
            $found = array_values(array_filter($this->getStages(), $hasName));
            $found = 1 === count($found) ? $found : [];
        }

        return $found[0] ?? null;
    }

    /**
     * @param string[] $emails
     */
    public function loadContacts(array $emails): void
    {
        $missing = array_values(array_diff(array_unique(array_map(mb_strtolower(...), $emails)), array_map(strval(...), array_keys($this->contacts))));
        if ([] === $missing) {
            return;
        }

        $this->contacts += array_fill_keys($missing, []);
        $rows = $this->contactRepository->createQueryBuilder('l')
            ->select('l.id', 'l.email', 'COALESCE(IDENTITY(l.owner), l.createdBy) AS user')
            ->where('l.email IN (:emails)')
            ->setParameter('emails', $missing)
            ->orderBy('l.id')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $this->contacts[mb_strtolower($row['email'])][] = ['id' => (int) $row['id'], 'user' => (int) $row['user']];
        }
    }

    /**
     * @return Lead|false|null null when nobody has this address, false when the user may not see who has it
     */
    public function findContact(string $email): Lead|false|null
    {
        $id = $this->findContactId($email);

        return is_int($id) ? $this->contactModel->getEntity($id) : $id;
    }

    /**
     * @return int|false|null null when nobody has this address, false when the user may not see who has it
     */
    public function findContactId(string $email): int|false|null
    {
        $this->loadContacts([$email]);
        $contacts = $this->contacts[mb_strtolower($email)];
        foreach ($contacts as ['id' => $id, 'user' => $user]) {
            if ($this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $user)) {
                return $id;
            }
        }

        return [] === $contacts ? null : false;
    }

    public function canCreateContacts(): bool
    {
        return (bool) $this->security->isGranted('lead:leads:create');
    }

    public function createContact(string $email, string $name, ?Company $company): Lead
    {
        $user    = $this->getCurrentUser();
        $contact = new Lead();
        $contact->setOwner($user);
        $contact->setManipulator(new LeadManipulator('lead', 'lead', null, $user?->getName()));
        $parts = preg_split('/\s+/', $name, 2) ?: [];
        $this->contactModel->setFieldValues($contact, array_filter([
            'email'     => $email,
            'firstname' => $parts[0] ?? '',
            'lastname'  => $parts[1] ?? '',
        ]), true, false);
        $this->contactModel->saveEntity($contact);
        if (null !== $company) {
            $this->companyModel->addLeadToCompany($company, $contact);
        }
        $this->contacts[mb_strtolower($email)] = [['id' => (int) $contact->getId(), 'user' => (int) $user?->getId()]];

        return $contact;
    }

    /**
     * @param string[] $names
     */
    public function loadCompanies(array $names): void
    {
        $missing = array_values(array_diff(array_unique(array_map(ImportOptions::key(...), $names)), array_map(strval(...), array_keys($this->companies))));
        if ([] === $missing) {
            return;
        }

        $this->companies += array_fill_keys($missing, 0);
        $rows = $this->companyRepository->createQueryBuilder('c')
            ->select('c.id', 'c.name')
            ->where('c.name IN (:names)')
            ->setParameter('names', $missing)
            ->orderBy('c.id', 'DESC')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $this->companies[ImportOptions::key($row['name'])] = (int) $row['id'];
        }
    }

    public function hasCompany(string $name): bool
    {
        $this->loadCompanies([$name]);

        return $this->companies[ImportOptions::key($name)] > 0;
    }

    public function getCompany(string $name): ?Company
    {
        if ($this->hasCompany($name)) {
            return $this->companyModel->getEntity($this->companies[ImportOptions::key($name)]);
        }

        if (!$this->canCreateContacts()) {
            return null;
        }

        $company = new Company();
        $company->setOwner($this->getCurrentUser());
        $this->companyModel->setFieldValues($company, ['companyname' => $name], true);
        $this->companyModel->saveEntity($company);
        $this->companies[ImportOptions::key($name)] = (int) $company->getId();

        return $company;
    }

    /**
     * @param string   $field  id, externalId or name
     * @param string[] $values
     */
    public function loadDeals(string $field, array $values): void
    {
        $known   = $this->deals[$field] ?? [];
        $missing = array_values(array_diff(array_unique(array_map(ImportOptions::key(...), $values)), array_map(strval(...), array_keys($known))));
        if ([] !== $missing) {
            $this->deals[$field] = $known + $this->dealRepository->findImported($field, $missing) + array_fill_keys($missing, []);
        }
    }

    /**
     * @param string $field  id, externalId or name
     * @param string $action whether the user may open or change the deal
     *
     * @return int|false|null null when there is no such deal, false when the user may not, or when the name isn't enough
     */
    public function findDeal(string $field, string $value, string $action): int|false|null
    {
        $this->loadDeals($field, [$value]);
        $deals = $this->deals[$field][ImportOptions::key($value)];
        if ([] === $deals) {
            return null;
        }

        $deals = array_values(array_filter($deals, fn (array $deal): bool => $this->visibility->isAllowed($action, 'deals', $deal['user'])));

        return [] === $deals || ('name' === $field && count($deals) > 1) ? false : $deals[0]['id'];
    }

    /**
     * @return string its name
     */
    public function getPipelineOfDeal(int $dealId): string
    {
        return $this->dealRepository->getPipelineName($dealId);
    }

    public function addDeal(string $externalId, int $id): void
    {
        $this->deals['externalId'][ImportOptions::key($externalId)] = [['id' => $id, 'user' => (int) $this->userHelper->getUser()?->getId()]];
    }
}
