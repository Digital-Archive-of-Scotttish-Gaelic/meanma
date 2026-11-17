<?php

declare(strict_types=1);

namespace models;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use WeakMap;

final class textidentifier
{
    public const NOT_MIGRATED = 'Child text metadata is unavailable until the text ID migration.';

    private static ?WeakMap $childMetadataSupport = null;

    // These split documents predate independent child metadata. This list is
    // used explicitly for the installed numeric-only chronology protocol.
    private const LEGACY_192_SUFFIXES = [
        '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '11a',
        '12', '14', '15', '16', '17', '18', '19', '20', '21', '22',
    ];

    public static function parse(mixed $value): string
    {
        $id = is_int($value) ? (string)$value : $value;
        if (!is_string($id) || strlen($id) > 50 || !preg_match('/\A[1-9][0-9]*(?:-[1-9][0-9]*)?\z/', $id)) {
            throw new InvalidArgumentException('Invalid corpus text identifier.');
        }
        return $id;
    }

    public static function fromCorpusRef(mixed $value): string
    {
        if (is_string($value) && str_starts_with($value, '_')) {
            $value = substr($value, 1);
        }
        if (is_string($value) && self::legacyChronologyParent($value) !== null) {
            return $value;
        }
        return self::parse($value);
    }

    public static function legacyChronologyParent(string $id): ?string
    {
        return str_starts_with($id, '192-') && in_array(substr($id, 4), self::LEGACY_192_SUFFIXES, true)
            ? '192'
            : null;
    }

    /** @return list<string> */
    public static function legacyChronologyAliases(): array
    {
        return array_map(static fn(string $suffix): string => '192-' . $suffix, self::LEGACY_192_SUFFIXES);
    }

    public static function requireNumericMetadataId(mixed $value): string
    {
        $id = self::fromCorpusRef($value);
        if (str_contains($id, '-')) {
            throw new RuntimeException(self::NOT_MIGRATED, 409);
        }
        return $id;
    }

    public static function supportsChildMetadata(PDO $db): bool
    {
        self::$childMetadataSupport ??= new WeakMap();
        return self::$childMetadataSupport[$db] ??= $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && (bool)$db->query(
                "SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'text' AND column_name = 'id'
                   AND data_type = 'varchar' AND character_maximum_length = 50"
            )->fetchColumn();
    }

    public static function forMetadata(mixed $value, PDO $db): string
    {
        $id = self::fromCorpusRef($value);
        if (str_contains($id, '-') && !self::supportsChildMetadata($db)) {
            throw new RuntimeException(self::NOT_MIGRATED, 409);
        }
        return $id;
    }

    public static function existingMetadataId(mixed $value, database $db, bool $lock = false): string
    {
        $id = self::forMetadata($value, $db->getDatabaseHandle());
        $rows = $db->fetchAssoc('SELECT id FROM text WHERE id = ?' . ($lock ? ' FOR SHARE' : ''), [$id]);
        if (!isset($rows[0]) || (string)$rows[0]['id'] !== $id) {
            throw new RuntimeException('Text metadata not found.', 404);
        }
        return $id;
    }

    /** @return list<string> */
    public static function filterIds(string $filter): array
    {
        if ($filter === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $filter) as $ref) {
            $id = self::fromCorpusRef(trim($ref));
            $ids['_' . $id] = $id;
        }
        return array_values($ids);
    }

    public static function compare(string $left, string $right): int
    {
        [$leftBase, $leftSuffix] = array_pad(explode('-', $left, 2), 2, '');
        [$rightBase, $rightSuffix] = array_pad(explode('-', $right, 2), 2, '');
        $base = strlen($leftBase) <=> strlen($rightBase) ?: strcmp($leftBase, $rightBase);
        if ($base !== 0) {
            return $base;
        }
        if (ctype_digit($leftSuffix) && ctype_digit($rightSuffix)) {
            return strlen($leftSuffix) <=> strlen($rightSuffix) ?: strcmp($leftSuffix, $rightSuffix);
        }
        // The one documented alphabetic legacy suffix sorts after 192-11.
        return strnatcmp($leftSuffix, $rightSuffix) ?: strcmp($left, $right);
    }
}
