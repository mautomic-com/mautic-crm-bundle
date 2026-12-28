<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

/**
 * For repositories of records that can come from another system and keep their ID from there.
 */
trait ImportedRecordsTrait
{
    /**
     * @param string       $field  id, externalId or another field to look in
     * @param list<string> $values
     *
     * @return array<array-key, list<array{id: int, user: int}>> records by the value in small letters, and whose they are,
     *                                                           see getPermissionUser() of the entity
     */
    public function findImported(string $field, array $values): array
    {
        $alias = $this->getTableAlias();
        $user  = $this->getClassMetadata()->hasAssociation('owner') ? "COALESCE(IDENTITY({$alias}.owner), {$alias}.createdBy)" : "{$alias}.createdBy";
        $found = [];
        foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
            $rows = $this->createQueryBuilder($alias)
                ->select("{$alias}.id", "{$alias}.{$field} AS value", "{$user} AS user")
                ->where("{$alias}.{$field} IN (:values)")
                ->setParameter('values', $chunk)
                ->orderBy("{$alias}.id")
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $found[mb_strtolower((string) $row['value'])][] = ['id' => (int) $row['id'], 'user' => (int) $row['user']];
            }
        }

        return $found;
    }
}
