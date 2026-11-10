<?php

declare(strict_types=1);

namespace models;

use RuntimeException;

final class dictionaryorder
{
    public static function normalize($order): string
    {
        return in_array($order, ['desc', 'asc', 'chronological'], true) ? $order : 'desc';
    }

    public static function sort(array $forms, string $order, array $projection = []): array
    {
        $forms = array_values($forms);
        $undated = array_fill_keys($projection['undated'] ?? [], true);
        $datedRanks = [];
        foreach ($projection['chronology'] ?? [] as $position => $textId) {
            if (!isset($undated[$textId])) {
                $datedRanks[$textId] = $position;
            }
        }

        $entries = [];
        foreach ($forms as $position => $form) {
            $key = [1, PHP_INT_MAX];
            if ($order === 'chronological') {
                if (!array_key_exists('text-ids', $form)) {
                    throw new RuntimeException('Dictionary chronology requires the updated Elemental text summaries');
                }
                foreach (searchchronology::databaseIdsFromTextFilter((string)$form['text-ids']) as $textId) {
                    $candidate = isset($datedRanks['_' . $textId])
                        ? [0, $datedRanks['_' . $textId]]
                        : [1, $textId];
                    if ($candidate < $key) {
                        $key = $candidate;
                    }
                }
            }
            $entries[] = ['form' => $form, 'position' => $position, 'key' => $key];
        }

        usort($entries, static function (array $left, array $right) use ($order): int {
            if ($order === 'chronological') {
                $comparison = $left['key'] <=> $right['key'];
            } else {
                $comparison = (int)($left['form']['count'] ?? 0) <=> (int)($right['form']['count'] ?? 0);
                if ($order !== 'asc') {
                    $comparison = -$comparison;
                }
            }

            return $comparison ?: ($left['position'] <=> $right['position']);
        });

        return array_column($entries, 'form');
    }
}
