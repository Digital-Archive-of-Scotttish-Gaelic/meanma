<?php

declare(strict_types=1);

namespace models;

final class displaydate
{
    public static function html(?string $value): string
    {
        // Keep tag attributes and comments together so emphasis inside them stays text.
        $parts = preg_split(
            '~(<!--.*?(?:-->|\z)|</?[A-Za-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>)~s',
            $value ?? '',
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        ) ?: [$value ?? ''];
        $open = [];
        $allowed = [];
        foreach ($parts as $index => $part) {
            if ($part === '<em>') {
                $open[] = $index;
            } elseif ($part === '</em>' && $open !== []) {
                $allowed[array_pop($open)] = true;
                $allowed[$index] = true;
            }
        }
        foreach ($parts as $index => $part) {
            if (!isset($allowed[$index])) {
                $parts[$index] = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
            }
        }
        return implode('', $parts);
    }
}
