<?php

declare(strict_types=1);

namespace models;

use PDO;

final class searchchronology
{
    public function __construct(private PDO $database, private bool $stringMetadataIds = false)
    {
    }

    public function orderedTextIds(string $textFilter = ''): array
    {
        return $this->projection($textFilter)['chronology'];
    }

    public function projection(string $textFilter = ''): array
    {
        $restrictedIds = $this->stringMetadataIds
            ? textidentifier::filterIds($textFilter)
            : self::databaseIdsFromTextFilter($textFilter);
        $lookupIds = $restrictedIds;
        if ($this->stringMetadataIds) {
            foreach ($restrictedIds as $id) {
                $parent = textidentifier::legacyChronologyParent($id);
                if ($parent !== null && !in_array($parent, $lookupIds, true)) {
                    $lookupIds[] = $parent;
                }
            }
        }
        $sql = 'SELECT id, date FROM text';
        $parameters = $lookupIds;
        if ($lookupIds !== []) {
            $placeholders = implode(',', array_fill(0, count($lookupIds), '?'));
            $sql .= " WHERE id IN ($placeholders)";
            if ($this->stringMetadataIds) {
                // An exact comparison also protects against enabling the search
                // contract against the old integer schema by mistake.
                $sql .= " AND CAST(id AS CHAR) IN ($placeholders)";
                $parameters = array_merge($lookupIds, $lookupIds);
            }
        }
        $statement = $this->database->prepare($sql . ' ORDER BY date IS NULL ASC, date ASC');
        $statement->execute($parameters);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $dated = [];
        $undatedIds = [];
        $foundIds = [];
        foreach ($rows as $row) {
            $id = textidentifier::fromCorpusRef($row['id']);
            $foundIds[] = $id;
            if ($row['date'] === null) {
                $undatedIds[] = $id;
            } else {
                // Keep the order and decimal precision from MySQL.
                $dated['date:' . $row['date']][] = $id;
            }
        }

        $datedIds = [];
        foreach ($dated as $ids) {
            usort($ids, [textidentifier::class, 'compare']);
            array_push($datedIds, ...$ids);
        }
        foreach (array_diff($restrictedIds, $foundIds) as $id) {
            if (!in_array(textidentifier::legacyChronologyParent($id), $foundIds, true)) {
                $undatedIds[] = $id;
            }
        }
        usort($undatedIds, [textidentifier::class, 'compare']);
        $formatIds = static fn(array $ids): array => array_map(
            static fn(string $id): string => '_' . $id,
            $ids
        );
        $undatedTextIds = $formatIds($undatedIds);

        return [
            'chronology' => array_merge($formatIds($datedIds), $undatedTextIds),
            'undated' => $undatedTextIds,
        ];
    }

    public static function databaseIdsFromTextFilter(string $textFilter): array
    {
        $ids = [];

        foreach (textidentifier::filterIds($textFilter) as $id) {
            $numericId = textidentifier::legacyChronologyParent($id) ?? textidentifier::requireNumericMetadataId($id);
            $ids['_' . $numericId] = $numericId;
        }
        return array_values($ids);
    }
}
