<?php

declare(strict_types=1);

namespace models;

use InvalidArgumentException;
use PDO;

final class corpussearchscope
{
    public function __construct(private PDO $database, private bool $stringMetadataIds = false)
    {
    }

    /**
     * Null means the entire corpus, an empty list means no matching texts.
     * A metadata-only parent with exact child documents searches its children.
     *
     * @return ?list<string> Elemental references
     */
    public function resolve(mixed $text, mixed $dateRange, bool $parentIsContainer = false): ?array
    {
        $dates = self::parseDateRange($dateRange);
        $ids = $text === '0' ? null : $this->textIds(textidentifier::fromCorpusRef($text), $parentIsContainer);
        $datedIds = null;
        if ($dates !== null) {
            $statement = $this->database->prepare('SELECT id FROM text WHERE date >= ? AND date <= ?');
            $statement->execute($dates);
            $datedIds = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($this->stringMetadataIds && (in_array('192', $ids ?? [], true) || in_array('192', $datedIds ?? [], true))) {
            // Materialise legacy aliases in the request scope so every
            // Elemental endpoint can use the same exact filter.
            $aliases = $this->legacyAliasesWithoutMetadata();
            if ($ids !== null && in_array('192', $ids, true)) {
                $ids = array_values(array_unique(array_merge($ids, $aliases)));
            }
            if ($datedIds !== null && in_array('192', $datedIds, true)) {
                $datedIds = array_merge($datedIds, $aliases);
            }
        }
        if ($datedIds !== null) {
            $ids = $ids === null ? $datedIds : array_values(array_intersect($ids, $datedIds));
        }

        return $ids === null ? null : array_map(static fn(string $id): string => '_' . $id, $ids);
    }

    /** @return ?array{string, string} */
    public static function parseDateRange(mixed $range): ?array
    {
        if ($range === null || $range === '') {
            return null;
        }
        if (!is_string($range)
            || !preg_match('/\A(-?[0-9]{1,4}(?:\.[0-9])?)-(-?[0-9]{1,4}(?:\.[0-9])?)\z/', $range, $matches)
            || $matches[1] > $matches[2]) {
            throw new InvalidArgumentException('Invalid corpus date range.');
        }
        return [$matches[1], $matches[2]];
    }

    private function textIds(string $id, bool $parentIsContainer): array
    {
        // A hyphenated document can already be queried in Elemental.
        // Keep it out of SQL while text.id is an integer.
        if (!$this->stringMetadataIds && str_contains($id, '-')) {
            return [$id];
        }
        $sql = 'SELECT id, partOf FROM text WHERE id = ?';
        $parameters = [$id];
        if ($this->stringMetadataIds && str_contains($id, '-')) {
            $sql .= ' AND CAST(id AS CHAR) = ?';
            $parameters[] = $id;
        }
        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['id'] !== $id || !in_array($row['partOf'], [null, '', '0'], true)) {
            return [$id];
        }

        $statement = $this->database->prepare('SELECT id, partOf FROM text WHERE partOf = ?');
        $statement->execute([$id]);
        $children = [];
        $hasExactChild = false;
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['partOf'] === $id && (string)$row['id'] !== $id) {
                $childId = textidentifier::fromCorpusRef($row['id']);
                $children[] = $childId;
                $hasExactChild = $hasExactChild || str_starts_with($childId, $id . '-');
            }
        }
        usort($children, [textidentifier::class, 'compare']);
        // An absent filepath marks a container in the exact child workflow.
        // Keep legacy numeric relationships and standalone search scopes as before.
        if (!$parentIsContainer && $this->stringMetadataIds && $hasExactChild) {
            $statement = $this->database->prepare('SELECT filepath FROM text WHERE id = ?');
            $statement->execute([$id]);
            $filepath = $statement->fetchColumn();
            $parentIsContainer = $filepath === null || $filepath === '';
        }
        return $parentIsContainer && $children !== [] ? $children : array_merge([$id], $children);
    }

    private function legacyAliasesWithoutMetadata(): array
    {
        $aliases = textidentifier::legacyChronologyAliases();
        $placeholders = implode(',', array_fill(0, count($aliases), '?'));
        $statement = $this->database->prepare("SELECT id FROM text WHERE id IN ($placeholders) AND CAST(id AS CHAR) IN ($placeholders)");
        $statement->execute(array_merge($aliases, $aliases));
        return array_values(array_diff($aliases, $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
