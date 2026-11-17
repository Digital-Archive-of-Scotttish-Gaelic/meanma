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
        $known = array_fill_keys($projection['chronology'] ?? [], true);
        $datedRanks = [];
        foreach ($projection['chronology'] ?? [] as $position => $textId) {
            if (!isset($undated[$textId])) {
                $datedRanks[$textId] = $position;
            }
        }

        $entries = [];
        foreach ($forms as $position => $form) {
            $key = [2, null];
            if ($order === 'chronological') {
                if (!array_key_exists('text-ids', $form)) {
                    throw new RuntimeException('Dictionary chronology requires the updated Elemental text summaries');
                }
                foreach (textidentifier::filterIds((string)$form['text-ids']) as $textId) {
                    $dateRef = '_' . $textId;
                    if (!isset($known[$dateRef])) {
                        $parent = textidentifier::legacyChronologyParent($textId);
                        if ($parent !== null && isset($known['_' . $parent])) {
                            $dateRef = '_' . $parent;
                        }
                    }
                    $candidate = isset($datedRanks[$dateRef])
                        ? [0, $datedRanks[$dateRef], $textId]
                        : [1, $textId];
                    if (self::compareChronology($candidate, $key) < 0) {
                        $key = $candidate;
                    }
                }
            }
            $entries[] = ['form' => $form, 'position' => $position, 'key' => $key];
        }

        usort($entries, static function (array $left, array $right) use ($order): int {
            if ($order === 'chronological') {
                $comparison = self::compareChronology($left['key'], $right['key']);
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

    private static function compareChronology(array $left, array $right): int
    {
        $group = $left[0] <=> $right[0];
        if ($group !== 0) {
            return $group;
        }
        if ($left[0] === 1) {
            return textidentifier::compare($left[1], $right[1]);
        }
        if ($left[0] === 0) {
            return $left[1] <=> $right[1] ?: textidentifier::compare($left[2], $right[2]);
        }
        return 0;
    }
}
