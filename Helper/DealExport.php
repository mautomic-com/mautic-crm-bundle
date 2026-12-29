<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Deals as a CSV file for a spreadsheet.
 */
class DealExport
{
    /**
     * What can be chosen, and the headers of its columns in the file.
     */
    private const COLUMNS = [
        'id'          => ['mautomic_crm.export.id'],
        'name'        => ['mautomic_crm.deal.name'],
        'pipeline'    => ['mautomic_crm.deal.pipeline'],
        'stage'       => ['mautomic_crm.deal.stage'],
        'amount'      => ['mautomic_crm.deal.amount', 'mautomic_crm.deal.currency'],
        'close_date'  => ['mautomic_crm.deal.close_date'],
        'closed_at'   => ['mautomic_crm.export.closed_at'],
        'owner'       => ['mautomic_crm.deal.owner'],
        'company'     => ['mautomic_crm.deal.company'],
        'people'      => ['mautomic_crm.deal.contact', 'mautomic_crm.export.contact_email', 'mautomic_crm.export.other_people'],
        'source'      => ['mautomic_crm.deal.source'],
        'lost_reason' => ['mautomic_crm.deal.lost_reason', 'mautomic_crm.export.lost_comment'],
        'description' => ['mautic.core.description'],
        'created'     => ['mautic.core.created'],
    ];

    private const FIELD_PREFIX = 'cf_';

    private const BATCH = 200;

    public function __construct(
        private readonly DealRepository $deals,
        private readonly DealFieldRepository $fields,
        private readonly DealFieldValueRepository $values,
        private readonly CorePermissions $security,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, string> key => name of everything that can be exported, custom fields last
     */
    public function getChoices(): array
    {
        $choices = [];
        foreach (self::COLUMNS as $key => $headers) {
            $choices[$key] = $this->translator->trans('people' === $key ? 'mautomic_crm.deal.people' : $headers[0]);
        }
        foreach ($this->fields->getPublishedFields() as $field) {
            $choices[self::FIELD_PREFIX.$field->getAlias()] = (string) $field->getLabel();
        }

        return $choices;
    }

    /**
     * @param resource $file
     * @param int[]    $dealIds       in the order of the file
     * @param string[] $chosen        keys of getChoices()
     * @param bool     $withSemicolon semicolons between values and a comma in amounts, as Excel has it where a comma is
     *                                the decimal separator
     */
    public function write($file, array $dealIds, array $chosen, bool $withSemicolon): void
    {
        $chosen = array_values(array_intersect(array_keys($this->getChoices()), $chosen));
        $fields = [];
        foreach ($this->fields->getPublishedFields() as $field) {
            $fields[self::FIELD_PREFIX.$field->getAlias()] = $field;
        }

        // Without the byte order mark Excel doesn't read UTF-8
        fwrite($file, "\xEF\xBB\xBF");

        $header = [];
        foreach ($chosen as $key) {
            array_push($header, ...isset($fields[$key])
                ? [(string) $fields[$key]->getLabel()]
                : array_map(fn (string $name): string => $this->translator->trans($name), self::COLUMNS[$key]));
        }
        $this->writeRow($file, $header, $withSemicolon);

        foreach (array_chunk($dealIds, self::BATCH) as $ids) {
            $deals  = $this->deals->findForExport($ids);
            $values = $this->values->getValuesForDeals($ids);
            foreach ($ids as $id) {
                if (!isset($deals[$id])) {
                    continue;
                }

                $row = [];
                foreach ($chosen as $key) {
                    array_push($row, ...isset($fields[$key])
                        ? [$this->getFieldValue($fields[$key], $values[$id][$fields[$key]->getAlias()] ?? null)]
                        : $this->getValues($key, $deals[$id]));
                }
                $this->writeRow($file, $row, $withSemicolon);
            }
            $this->deals->detachAll();
        }
    }

    /**
     * @return array<int, string|float|null> one value for each header of the column
     */
    private function getValues(string $key, Deal $deal): array
    {
        return match ($key) {
            'id'          => [(string) $deal->getId()],
            'name'        => [$deal->getName()],
            'pipeline'    => [$deal->getPipeline()?->getName()],
            'stage'       => [$deal->getStage()?->getName()],
            'amount'      => [null === $deal->getAmount() ? null : (float) $deal->getAmount(), $deal->getCurrency()],
            'close_date'  => [$deal->getCloseDate()?->format('Y-m-d')],
            'closed_at'   => [$deal->getClosedAt()?->format('Y-m-d H:i')],
            'owner'       => [$deal->getOwner()?->getName()],
            'company'     => [$deal->getCompany()?->getName()],
            'people'      => $this->getPeople($deal),
            'source'      => [$deal->getSource()],
            'lost_reason' => [$deal->getLostReason()?->getName(), $deal->getLostComment()],
            'description' => [null === $deal->getDescription() ? null : trim(html_entity_decode(strip_tags($deal->getDescription()), ENT_QUOTES | ENT_HTML5))],
            'created'     => [$deal->getDateAdded()?->format('Y-m-d H:i')],
            default       => throw new \LogicException('Unknown column '.$key),
        };
    }

    /**
     * @return array{?string, ?string, string}
     */
    private function getPeople(Deal $deal): array
    {
        $contact = $deal->getContact();
        $others  = [];
        foreach ($deal->getPeople() as $person) {
            /** @var DealContact $person */
            if (!$person->isPrimary()) {
                $email    = $this->getEmail($person->getContact());
                $others[] = $this->getContactName($person->getContact()).('' === $email ? '' : " <{$email}>");
            }
        }

        return [
            null === $contact ? null : $this->getContactName($contact),
            null === $contact ? null : $this->getEmail($contact),
            implode('; ', $others),
        ];
    }

    private function getContactName(Lead $contact): string
    {
        return trim((string) $contact->getName()) ?: 'Contact #'.$contact->getId();
    }

    /**
     * Deals show names only, so the address is for those who may see the contact.
     */
    private function getEmail(Lead $contact): string
    {
        return $this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $contact->getPermissionUser())
            ? (string) $contact->getEmail()
            : '';
    }

    private function getFieldValue(DealField $field, ?string $value): string|float|null
    {
        return match (true) {
            null === $value || '' === $value => null,
            'boolean' === $field->getType() && \in_array($value, ['0', '1'], true) => $this->translator->trans('1' === $value ? 'mautic.core.form.yes' : 'mautic.core.form.no'),
            'number' === $field->getType()   => is_numeric($value) ? (float) $value : $value,
            default                          => $value,
        };
    }

    /**
     * @param resource                      $file
     * @param array<int, string|float|null> $row
     */
    private function writeRow($file, array $row, bool $withSemicolon): void
    {
        $cells = array_map(static function (string|float|null $value) use ($withSemicolon): string {
            if (is_float($value)) {
                $number = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

                return $withSemicolon ? str_replace('.', ',', $number) : $number;
            }

            return self::escapeFormula((string) $value);
        }, $row);

        fputcsv($file, $cells, $withSemicolon ? ';' : ',', '"', '', "\r\n");
    }

    /**
     * A spreadsheet runs a value that starts like a formula, and anybody who fills in a form can enter one.
     */
    public static function escapeFormula(string $value): string
    {
        return 1 === preg_match('/^\s*[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
