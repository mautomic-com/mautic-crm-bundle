<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Import;

use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Contracts\Service\Attribute\Required;

final class DealImporter extends RecordImporter
{
    private const FIELD_PREFIX = 'cf_';

    /** Columns that only "Move from HubSpot" reads, and the type of stage they mean. */
    private const CLOSED_IN_HUBSPOT = ['is_lost' => Stage::TYPE_LOST, 'is_won' => Stage::TYPE_WON];

    private DealModel $dealModel;

    private DealFieldRepository $dealFields;

    private DealFieldValueRepository $fieldValues;

    private LostReasonRepository $lostReasons;

    /** @var array<string, DealField>|null */
    private ?array $customFields = null;

    /** @var array<string, string>|null */
    private ?array $fields = null;

    #[Required]
    public function autowireDealImporter(DealModel $dealModel, DealFieldRepository $dealFields, DealFieldValueRepository $fieldValues, LostReasonRepository $lostReasons): void
    {
        $this->dealModel   = $dealModel;
        $this->dealFields  = $dealFields;
        $this->fieldValues = $fieldValues;
        $this->lostReasons = $lostReasons;
    }

    public function reset(): void
    {
        $this->customFields = null;
        $this->fields       = null;
    }

    public function getType(): string
    {
        return 'deals';
    }

    public function getFields(bool $isHubSpot = false): array
    {
        $this->fields ??= $this->findFields();

        return $isHubSpot ? $this->fields : array_diff_key($this->fields, self::CLOSED_IN_HUBSPOT);
    }

    /**
     * @return array<string, string>
     */
    private function findFields(): array
    {
        $names = [
            'external_id'   => 'mautomic_crm.import.field.external_id',
            'name'          => 'mautomic_crm.deal.name',
            'pipeline'      => 'mautomic_crm.deal.pipeline',
            'stage'         => 'mautomic_crm.deal.stage',
            'is_won'        => 'mautomic_crm.import.field.is_won',
            'is_lost'       => 'mautomic_crm.import.field.is_lost',
            'amount'        => 'mautomic_crm.deal.amount',
            'currency'      => 'mautomic_crm.deal.currency',
            'close_date'    => 'mautomic_crm.deal.close_date',
            'closed_at'     => 'mautomic_crm.export.closed_at',
            'stage_since'   => 'mautomic_crm.import.field.stage_since',
            'owner'         => 'mautomic_crm.deal.owner',
            'company'       => 'mautomic_crm.deal.company',
            'contact'       => 'mautomic_crm.deal.contact',
            'contact_email' => 'mautomic_crm.export.contact_email',
            'people'        => 'mautomic_crm.import.field.people',
            'source'        => 'mautomic_crm.deal.source',
            'lost_reason'   => 'mautomic_crm.deal.lost_reason',
            'lost_comment'  => 'mautomic_crm.export.lost_comment',
            'description'   => 'mautic.core.description',
            'created'       => 'mautic.core.created',
            'id'            => 'mautomic_crm.export.id',
        ];

        $fields = array_map($this->translator->trans(...), $names);
        foreach ($this->getCustomFields() as $key => $field) {
            $fields[$key] = (string) $field->getLabel();
        }

        return $fields;
    }

    public function getRequiredFields(): array
    {
        return ['name'];
    }

    protected function getAliases(): array
    {
        return [
            'external_id'   => ['record id', 'deal id', 'external id', 'hs object id', 'hubspot id'],
            'name'          => ['deal name', 'name', 'dealname', 'title', 'opportunity name'],
            'stage'         => ['deal stage', 'dealstage'],
            'is_won'        => ['is closed won', 'hs is closed won'],
            'is_lost'       => ['is closed lost', 'hs is closed lost'],
            'amount'        => ['value', 'deal amount', 'deal value'],
            'currency'      => ['deal currency code', 'currency code'],
            'close_date'    => ['close date', 'closedate'],
            'stage_since'   => ['date entered current stage', 'hs v2 date entered current stage'],
            'owner'         => ['deal owner', 'hubspot owner'],
            'company'       => ['associated company', 'associated company primary', 'primary associated company', 'company name', 'organization'],
            'contact_email' => ['email', 'contact email'],
            'people'        => ['other people', 'associated contact', 'associated contacts', 'associated contact emails', 'contacts', 'people'],
            'source'        => ['deal source', 'original source', 'original traffic source', 'original source type'],
            'lost_comment'  => ['closed lost reason'],
            'description'   => ['deal description'],
            'created'       => ['create date', 'createdate', 'created', 'date created'],
        ];
    }

    public function load(array $rows, ImportOptions $options): void
    {
        $values = static fn (string $field): array => array_values(array_filter(
            array_map(static fn (ImportRow $row): string => $row->get($field), $rows),
            static fn (string $value): bool => '' !== $value
        ));
        $this->records->loadDeals('id', $values('id'));
        $this->records->loadDeals('externalId', $values('external_id'));
        $this->records->loadCompanies(array_map(self::getCompanyName(...), $values('company')));
        $this->loadContacts($rows, ['contact', 'contact_email', 'people']);
    }

    public function check(ImportRow $row, ImportOptions $options): void
    {
        $row->key = $row->has('external_id') ? ImportOptions::key($row->get('external_id')) : null;
        $this->findRecord($row);
        if (null === $row->recordId && !$row->has('name')) {
            $row->errors[] = $this->trans('error.no_name');
        }

        $this->findStage($row, $options);
        $this->parse($row, 'amount', static fn (): ?string => ValueParser::amount($row->get('amount')));
        foreach (['closed_at', 'stage_since', 'created'] as $field) {
            $this->parseDate($row, $field, $options);
        }
        // The expected close date is a day: the one in the file, in every time zone. A closed deal was closed at that moment.
        $this->parse($row, 'close_date', static fn (): ?\DateTime => ValueParser::date($row->get('close_date'), $options->isDayFirst));
        if (isset($row->data['close_date'])) {
            $row->data['closed_on'] = ValueParser::date($row->get('close_date'), $options->isDayFirst, $options->getTimeZone());
        }

        $isClosed = in_array($row->data['type'] ?? null, [Stage::TYPE_WON, Stage::TYPE_LOST], true);
        if ($isClosed && null === $row->recordId && [] === $row->errors && null === ($row->data['closed_at'] ?? $row->data['closed_on'] ?? $row->data['stage_since'] ?? ($row->isHubSpot ? $row->data['created'] : null))) {
            $row->warnings[] = $this->trans('warning.closed_today');
        }

        $currency = strtoupper($row->get('currency') ?: (null === $row->recordId || $row->has('amount') ? (string) $options->currency : ''));
        if ('' !== $currency && 1 !== preg_match('/^[A-Z]{3}$/', $currency)) {
            $row->errors[] = $this->trans('error.currency', ['%value%' => $currency]);
        }
        $row->data['currency'] = $currency;

        $this->findUser($row, 'owner', $options);
        $this->findPeople($row);

        $company = self::getCompanyName($row->get('company'));
        if ('' !== $company && !$this->records->hasCompany($company) && !$this->records->canCreateContacts()) {
            $row->warnings[] = $this->trans('warning.company', ['%name%' => $company]);
        }
        $row->data['company'] = $company;

        foreach ($this->getCustomFields() as $key => $field) {
            if ($row->has($key)) {
                $this->parse($row, $key, fn (): string => $this->parseCustomValue($field, $row->get($key), $options));
            } elseif (null === $row->recordId && $field->getIsRequired()) {
                $row->warnings[] = $this->trans('warning.required', ['%name%' => (string) $field->getLabel()]);
            }
        }
    }

    public function save(ImportRow $row): int
    {
        $data = $row->data;
        $deal = null === $row->recordId ? new Deal() : $this->dealModel->getEntity($row->recordId);
        if (null === $deal) {
            throw new \RuntimeException('The deal was deleted in the meantime.');
        }

        if (null === $row->recordId) {
            $deal->setIsPublished(true);
            $deal->setDateAdded($data['created'] ?? new \DateTime());
        } elseif ($row->isHubSpot && null !== $data['created']) {
            $deal->setDateAdded($data['created']);
        }

        if ($row->has('external_id')) {
            $deal->setExternalId($row->get('external_id'));
        }
        if ($row->has('name')) {
            $deal->setName(mb_substr($row->get('name'), 0, 191));
        }

        $stage = isset($data['stage']) ? $this->records->getStage($data['stage']) : null;
        if (null !== $stage) {
            $deal->setPipeline($stage->getPipeline());
            $deal->setStage($stage);
        }

        if (null !== $data['amount']) {
            $deal->setAmount($data['amount']);
        }
        // The currency chosen for the file is for deals without one
        if ('' !== $data['currency'] && (null === $row->recordId || $row->has('currency') || null === $deal->getCurrency())) {
            $deal->setCurrency($data['currency']);
        }
        if (null !== $data['close_date']) {
            $deal->setCloseDate($data['close_date']);
        }
        if (isset($data['owner'])) {
            $deal->setOwner($this->records->getUser($data['owner']));
        }
        if ($row->has('source')) {
            $deal->setSource(mb_substr($row->get('source'), 0, 191));
        }
        if ($row->has('description')) {
            $deal->setDescription($row->get('description'));
        }

        $this->setClosing($deal, $row);

        $company = '' === $data['company'] ? null : $this->records->getCompany($data['company']);
        if (null !== $company) {
            $deal->setCompany($company);
        }
        $this->addPeople($deal, $data['people']);

        $this->dealModel->saveImported($deal, null === $stage ? null : $data['stage_since']);

        $customValues = [];
        foreach ($this->getCustomFields() as $key => $field) {
            if ($row->has($key)) {
                $customValues[(string) $field->getAlias()] = $data[$key];
            }
        }
        $this->fieldValues->saveValues($deal, $customValues);

        if ($row->has('external_id')) {
            $this->records->addDeal($row->get('external_id'), (int) $deal->getId());
        }

        return (int) $deal->getId();
    }

    private function findRecord(ImportRow $row): void
    {
        [$field, $value] = $row->has('id') ? ['id', $row->get('id')] : ['externalId', $row->get('external_id')];
        if ('' === $value) {
            return;
        }

        $found = 'id' === $field && !ctype_digit($value) ? null : $this->records->findDeal($field, $value, 'edit');
        if (is_int($found)) {
            $row->recordId = $found;
        } elseif (false === $found) {
            $row->errors[] = $this->trans('error.no_access');
        } elseif ('id' === $field) {
            $row->errors[] = $this->trans('error.no_record', ['%id%' => $value]);
        }
    }

    private function findStage(ImportRow $row, ImportOptions $options): void
    {
        $pipeline = $row->get('pipeline');
        $stage    = $row->get('stage');
        if (null !== $row->recordId && '' === $pipeline && '' === $stage) {
            return;
        }

        if (null !== $row->recordId && '' === $stage) {
            // Only the pipeline, as in an export with a few columns: the deal stays in its stage
            if (ImportOptions::key($pipeline) !== ImportOptions::key($this->records->getPipelineOfDeal($row->recordId))) {
                $row->errors[] = $this->trans('error.stage_needed', ['%name%' => $pipeline]);
            }

            return;
        }

        $name  = trim($stage.('' === $pipeline ? '' : " ({$pipeline})"));
        $id    = $options->stages[ImportOptions::key($name)] ?? null;
        $found = null === $id ? null : $this->records->getStage($id);
        if (null !== $found) {
            $row->choices['stage'] = ['name' => $name, 'id' => $id];
        }
        $found ??= $this->records->findStage($pipeline, $stage, $options->pipeline);
        if ($found instanceof Stage) {
            $closing             = '' === $stage ? $this->findClosingStage($row, $found) : null;
            $row->isStageMissing = '' === $stage && null === $closing;
            $found               = $closing ?? $found;
            $row->data['stage']  = (int) $found->getId();
            $row->data['type']   = $found->getType();

            return;
        }

        if ('' === $name) {
            $row->errors[] = $this->trans('error.no_pipeline');

            return;
        }

        $row->choices['stage'] = ['name' => $name, 'id' => null];
        $row->errors[]         = $this->trans('error.stage', ['%name%' => $name]);
    }

    /**
     * HubSpot can leave out the stage of a deal, and still say in other columns that it was won or lost.
     *
     * @param Stage $stage where the deal would go as an open one
     *
     * @return Stage|null the first won or lost stage of the same pipeline; null when the deal is open, or there is no such stage
     */
    private function findClosingStage(ImportRow $row, Stage $stage): ?Stage
    {
        if (!$row->isHubSpot) {
            return null;
        }

        foreach (self::CLOSED_IN_HUBSPOT as $field => $type) {
            if (!ValueParser::isYes($row->get($field))) {
                continue;
            }
            if ($type === $stage->getType()) {
                return $stage;
            }
            foreach ($stage->getPipeline()?->getStages() ?? [] as $candidate) {
                if ($type === $candidate->getType()) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * The primary contact first. HubSpot names the people of a deal in one column.
     */
    private function findPeople(ImportRow $row): void
    {
        $primary = ValueParser::people($row->get('contact'));
        $emails  = ValueParser::people($row->get('contact_email'));
        $others  = ValueParser::people($row->get('people'));
        // The name is in one column and the address in the next one
        if ([] === $primary['people'] && [] !== $emails['people'] && 1 === count($primary['unknown'])) {
            $emails['people'][array_key_first($emails['people'])] = $primary['unknown'][0];
            $primary['unknown']                                   = [];
        }

        $people = [];
        foreach ($primary['people'] + $emails['people'] + $others['people'] as $email => $name) {
            $known = $this->records->findContactId((string) $email);
            if (false === $known || (null === $known && !$this->records->canCreateContacts())) {
                $row->warnings[] = $this->trans('warning.hidden', ['%name%' => $name ?: (string) $email]);
            } else {
                $people[(string) $email] = $name;
            }
        }

        foreach ([...$primary['unknown'], ...$emails['unknown'], ...$others['unknown']] as $name) {
            $row->warnings[] = $this->trans('warning.no_email', ['%name%' => $name]);
        }

        $row->data['people'] = $people;
    }

    /**
     * @param array<string, string> $people name by address
     */
    private function addPeople(Deal $deal, array $people): void
    {
        foreach ($people as $email => $name) {
            $contact = $this->records->findContact((string) $email);
            if (false === $contact) {
                continue;
            }

            $contact ??= $this->records->createContact((string) $email, $name, $deal->getCompany());
            if (!$this->isOnDeal($deal, $contact)) {
                $deal->addPerson($contact, null);
            }
            if (null === $deal->getContact()) {
                $deal->setContact($contact);
            }
        }
    }

    private function isOnDeal(Deal $deal, Lead $contact): bool
    {
        foreach ($deal->getPeople() as $person) {
            if ($person->isFor($contact)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A deal that is already won or lost was closed on its close date, or without one when it came to its stage, not today.
     * When HubSpot knows neither, the day it was created is closer than today, but never replaces a day that is known here.
     */
    private function setClosing(Deal $deal, ImportRow $row): void
    {
        $type = $deal->getStage()?->getType();
        if (Stage::TYPE_WON !== $type && Stage::TYPE_LOST !== $type) {
            return;
        }

        // The expected date is only a guess for deals this file closes, others know their day. In HubSpot it is the day of closing.
        $isClosedByFile = null === $deal->getClosedAt() || ($row->isHubSpot && isset($row->data['stage']));
        $closedAt       = $row->data['closed_at'] ?? ($isClosedByFile ? $row->data['closed_on'] ?? $row->data['stage_since'] ?? null : null);
        if ($row->isHubSpot && null === $deal->getClosedAt()) {
            $closedAt ??= $row->data['created'] ?? null;
        }
        if ($closedAt instanceof \DateTime) {
            $deal->setClosedAt(min(clone $closedAt, new \DateTime()));
        }

        if (Stage::TYPE_LOST !== $type) {
            return;
        }

        $comment = [];
        if ($row->has('lost_reason')) {
            $reason = $this->lostReasons->findOneBy(['name' => $row->get('lost_reason')]);
            if ($reason instanceof LostReason) {
                $deal->setLostReason($reason);
            } else {
                $comment[] = $row->get('lost_reason');
            }
        }
        if ($row->has('lost_comment')) {
            $comment[] = $row->get('lost_comment');
        }
        if ([] !== $comment) {
            $deal->setLostComment(implode("\n", $comment));
        }
    }

    /**
     * Several companies are separated by semicolons; a deal has one.
     */
    private static function getCompanyName(string $value): string
    {
        return mb_substr(trim(explode(';', $value)[0]), 0, 191);
    }

    /**
     * @return array<string, DealField> by the key of the column
     */
    private function getCustomFields(): array
    {
        if (null === $this->customFields) {
            $this->customFields = [];
            foreach ($this->dealFields->getPublishedFields() as $field) {
                $this->customFields[self::FIELD_PREFIX.$field->getAlias()] = $field;
            }
        }

        return $this->customFields;
    }

    /**
     * The same text as the deal form saves.
     */
    private function parseCustomValue(DealField $field, string $value, ImportOptions $options): string
    {
        switch ($field->getType()) {
            case 'number':
                try {
                    return (string) ValueParser::number($value, true);
                } catch (ImportException) {
                    throw new ImportException('mautomic_crm.import.error.number', ['%value%' => $value]);
                }
            case 'date':
                return (string) ValueParser::date($value, $options->isDayFirst)?->format('Y-m-d');
            case 'boolean':
                return ValueParser::isYes($value) || $value === $this->translator->trans('mautic.core.form.yes') ? '1' : '0';
            case 'select':
                foreach ($field->getSelectOptions() as $option) {
                    if (ImportOptions::key($value) === ImportOptions::key($option)) {
                        return $option;
                    }
                }

                throw new ImportException('mautomic_crm.import.error.option', ['%value%' => $value]);
            default:
                return $value;
        }
    }
}
