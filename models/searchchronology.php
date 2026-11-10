<?php

declare(strict_types=1);

namespace models;

use PDO;
use RuntimeException;

final class searchchronology
{
    public function __construct(private PDO $database)
    {
    }

    public function orderedTextIds(string $textFilter = ''): array
    {
        return $this->projection($textFilter)['chronology'];
    }

    public function projection(string $textFilter = ''): array
    {
        $restrictedIds = self::databaseIdsFromTextFilter($textFilter);
        $parameters = [];

        if ($restrictedIds !== []) {
            $placeholders = implode(',', array_fill(0, count($restrictedIds), '?'));
            $sql = "SELECT id, date FROM text WHERE id IN ($placeholders) ORDER BY date IS NULL ASC, date ASC, id ASC";
            $parameters = $restrictedIds;
        } else {
            $sql = "SELECT id, date FROM text ORDER BY date IS NULL ASC, date ASC, id ASC";
        }

        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $foundIds = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $missingIds = $restrictedIds !== []
            ? array_values(array_diff($restrictedIds, $foundIds))
            : [];

        $datedIds = [];
        $undatedIds = $missingIds;
        foreach ($rows as $row) {
            if ($row['date'] === null) {
                $undatedIds[] = (int)$row['id'];
            } else {
                $datedIds[] = (int)$row['id'];
            }
        }

        sort($undatedIds, SORT_NUMERIC);

        $formatIds = static fn(array $ids): array => array_map(
            static fn(int $id): string => '_' . $id,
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

        foreach (explode(',', $textFilter) as $textId) {
            $textId = trim($textId);
            if ($textId === '') {
                continue;
            }

            if (!preg_match('/^_?(\d+)(?:-.+)?$/', $textId, $matches)) {
                throw new RuntimeException('Invalid corpus text identifier: ' . $textId);
            }

            $ids[(int)$matches[1]] = true;
        }

        return array_keys($ids);
    }
}
