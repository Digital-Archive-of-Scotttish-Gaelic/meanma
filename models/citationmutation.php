<?php

declare(strict_types=1);

namespace models;

use InvalidArgumentException;
use RuntimeException;

/** Coordinates citation and dependent writes on a single connection. */
final class citationmutation
{
    public function __construct(private database $db)
    {
    }

    public function saveCitation(array $input, bool $create): array
    {
        if ($create && array_key_exists('id', $input)) {
            throw new InvalidArgumentException('An existing citation cannot be supplied for creation.');
        }
        $id = $create ? null : workspacewrite::id($input['id'] ?? null);
        $slipId = isset($input['slipId']) || $create
            ? workspacewrite::id($input['slipId'] ?? null, 2147483647) : null;
        $type = self::choice($input['type'] ?? null, citation::$types);
        $pre = self::scope($input['preScope'] ?? null);
        $post = self::scope($input['postScope'] ?? null);
        $preText = self::text($input['preContextString'] ?? '');
        $postText = self::text($input['postContextString'] ?? '');

        return $this->db->transaction(function () use ($id, $slipId, $type, $pre, $post, $preText, $postText) {
            $access = new workspacewrite($this->db);
            if ($id === null) {
                $slips = $access->lockSlips([$slipId]);
                self::source($slips[$slipId]);
                $citation = new citation($this->db);
                $citation->attachToSlip($slipId);
            } else {
                $slips = $this->lockCitations([$id], $access);
                if ($slipId !== null && !isset($slips[$slipId])) {
                    throw new RuntimeException('Citation not found on this slip.', 404);
                }
                $selected = $slipId ?? array_key_first($slips);
                $citation = new citation($this->db, $id, collection::getSlipBySlipId($selected, $this->db));
            }
            $citation->setType($type);
            $citation->setPreContextScope($pre);
            $citation->setPostContextScope($post);
            $citation->setPreContextString($preText);
            $citation->setPostContextString($postText);
            $context = $citation->getContext(false);
            $citation->save();
            return ['id' => (int)$citation->getId(), 'type' => $type, 'context' => $context];
        });
    }

    public function attach(mixed $id, mixed $source, mixed $destination): array
    {
        $id = workspacewrite::id($id);
        $source = workspacewrite::id($source, 2147483647);
        $destination = workspacewrite::id($destination, 2147483647);

        return $this->db->transaction(function () use ($id, $source, $destination) {
            $access = new workspacewrite($this->db);
            $slips = $this->lockCitations([$id], $access, [$destination]);
            if (!in_array($source, $this->citationSlipIds($id, true), true)) {
                throw new RuntimeException('Citation not found on this slip.', 404);
            }
            if ($source !== $destination) {
                $origin = $slips[$source];
                $target = $slips[$destination];
                if ($origin['filename'] === '' || $origin['filename'] !== $target['filename']
                    || $origin['id'] !== $target['id'] || self::source($origin) !== self::source($target)) {
                    throw new InvalidArgumentException('Both slips must identify the same corpus occurrence.');
                }
                (new citation($this->db, $id))->attachToSlip($destination);
            }
            return ['id' => $id];
        });
    }

    public function deleteCitation(mixed $id): void
    {
        $id = workspacewrite::id($id);
        $this->db->transaction(function () use ($id) {
            $this->lockCitations([$id], new workspacewrite($this->db, true));
            citation::delete($id, $this->db);
        });
    }

    public function translation(string $action, array $input): array
    {
        $create = $action === 'createTranslation';
        $delete = $action === 'deleteTranslation';
        $id = $create ? null : workspacewrite::id($input[$delete ? 'id' : 'translationId'] ?? null);
        $parent = $delete ? null : workspacewrite::id($input['citationId'] ?? null);
        if ($create && (array_key_exists('translationId', $input) || array_key_exists('id', $input))) {
            throw new InvalidArgumentException('An existing translation cannot be supplied for creation.');
        }

        $type = $delete ? '' : self::choice($input['type'] ?? ($create ? 'working' : null), translation::$types);
        $content = $delete ? '' : self::text($input['content'] ?? '');
        $token = $create ? ($input['creationToken'] ?? null) : null;
        if ($token !== null && (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token))) {
            throw new InvalidArgumentException('Invalid translation creation token.');
        }
        $receipt = $token === null ? null : ($_SESSION['translationCreations'][$token] ?? null);
        $request = [$parent, $_SESSION['user'] ?? null, hash('sha256', serialize([$type, $content]))];
        if ($receipt !== null && $receipt['request'] !== $request) {
            throw new RuntimeException('This translation creation token is already in use.', 409);
        }

        $result = $this->db->transaction(function () use ($create, $delete, $id, $parent, $type, $content, $receipt) {
            $access = new workspacewrite($this->db, $delete);
            $parents = $create ? [$parent] : $this->translationParents($id);
            $this->lockCitations($parents, $access);
            if (!$create) {
                $this->lockRecord('translation', $id);
                if ($parents !== $this->translationParents($id, true)) {
                    throw new RuntimeException('Translation attachment changed. Retry the edit.', 409);
                }
                if ($parent !== null && !in_array($parent, $parents, true)) {
                    throw new RuntimeException('Translation not found on this citation.', 404);
                }
            }
            if ($delete) {
                translation::delete($id, $this->db);
                return ['id' => $id];
            }
            if ($receipt !== null) {
                $id = $receipt['id'];
                $this->lockRecord('translation', $id);
                if (!in_array($parent, $this->translationParents($id, true), true)) {
                    throw new RuntimeException('Translation not found on this citation.', 404);
                }
                $record = new translation($this->db, $id);
            } elseif ($create) {
                $record = new translation($this->db, null, $parent, $content, $type);
            } else {
                $record = new translation($this->db, $id);
                $record->setType($type);
                $record->setContent($content);
                $record->save();
            }
            return [
                'id' => (int)$record->getId(),
                'type' => $record->getType(),
                'content' => $record->getContentHtml(),
                'translationCount' => count($record->getCitation()->getTranslations()),
            ];
        });
        if ($token !== null && $receipt === null) {
            // The browser session stays locked until the request completes. Record only committed creates.
            $_SESSION['translationCreations'][$token] = ['request' => $request, 'id' => $result['id']];
            $_SESSION['translationCreations'] = array_slice($_SESSION['translationCreations'], -64, null, true);
        }
        return $result;
    }

    public function annotation(string $action, array $input): array
    {
        $table = str_ends_with($action, 'Emendation') ? 'emendation' : 'deletion';
        $create = str_starts_with($action, 'create');
        $remove = str_starts_with($action, 'delete');
        $id = $create ? null : workspacewrite::id($input['id'] ?? null);
        $citationId = isset($input['cid']) || $create ? workspacewrite::id($input['cid'] ?? null) : null;
        if ($create && array_key_exists('id', $input)) {
            throw new InvalidArgumentException('An existing annotation cannot be supplied for creation.');
        }

        return $this->db->transaction(function () use ($table, $create, $remove, $id, $citationId, $input) {
            $access = new workspacewrite($this->db);
            $parent = $create ? $citationId : (int)$this->lockRecord($table, $id, false)['citation_id'];
            $slips = $this->lockCitations([$parent], $access);
            if ($citationId !== null && $citationId !== $parent) {
                throw new RuntimeException('Annotation not found on this citation.', 404);
            }
            $stored = $create ? null : $this->lockRecord($table, $id);
            if ($stored !== null && (int)$stored['citation_id'] !== $parent) {
                throw new RuntimeException('Annotation attachment changed. Retry the edit.', 409);
            }
            if ($remove) {
                ($table === 'emendation' ? emendation::class : deletion::class)::delete($id, $this->db);
                return ['id' => $id];
            }

            $citation = $this->lockRecord('citation', $parent);
            if ($table === 'emendation') {
                $token = $create ? ($input['tid'] ?? null) : $stored['token_id'];
                $this->validateTokens($slips, $citation, [$token]);
                $type = $create ? self::choice($input['type'] ?? null, emendation::$types) : $stored['type'];
                $position = $create ? self::choice($input['pos'] ?? null, ['before', 'after']) : $stored['position'];
                $content = self::text($input['content'] ?? '');
                $record = new emendation($this->db, $id, $parent);
                $record->setType($type);
                $record->setPosition($position);
                $record->setContent($content);
                $record->setTokenId($token);
            } else {
                $start = $create ? ($input['tid'] ?? null) : ($input['startId'] ?? $stored['token_id_start']);
                $end = $create ? null : ($input['tid'] ?? null);
                [$start, $end] = $this->validateTokens($slips, $citation, $create ? [$start] : [$start, $end]);
                $record = new deletion($this->db, $id, $parent);
                $record->setTokenIdStart($start);
                $record->setTokenIdEnd($end ?? '0');
            }
            $record->save();
            return ['id' => (int)$record->getId()];
        });
    }

    public function deleteBatch(mixed $input, bool $entries = false): array
    {
        $ids = workspacewrite::batch($input, $entries ? 4294967295 : 2147483647);
        return $this->db->transaction(function () use ($ids, $entries) {
            $access = new workspacewrite($this->db, true);
            $entrySlips = 'SELECT auto_id AS id FROM slips WHERE entry_id = ?';
            $slipIds = $entries ? $this->relatedIds($entrySlips, $ids) : $ids;
            $slipCitations = 'SELECT citation_id AS id FROM slip_citation WHERE slip_id = ?';
            $citations = $this->relatedIds($slipCitations, $slipIds);
            $locked = $this->lockCitations($citations, $access, $slipIds, $entries ? $ids : []);
            if (($entries && $this->relatedIds($entrySlips . ' FOR UPDATE', $ids) !== $slipIds)
                || $this->relatedIds($slipCitations . ' FOR UPDATE', $slipIds) !== $citations) {
                throw new RuntimeException('The records changed. Retry the deletion.', 409);
            }
            $slips = array_intersect_key($locked, array_flip($slipIds));
            foreach ($slips as $id => $slip) {
                $this->db->exec('DELETE FROM slip_citation WHERE slip_id = ?', [$id]);
                $this->db->exec('DELETE FROM slipMorph WHERE slip_id = ?', [$id]);
                pilecategories::deletePilesForSlip($id, $this->db);
            }
            foreach ($citations as $id) {
                if (!$this->citationSlipIds($id, true)) {
                    citation::delete($id, $this->db);
                }
            }
            foreach ($slips as $id => $slip) {
                $this->db->exec('DELETE FROM slips WHERE auto_id = ?', [$id]);
            }
            $entryIds = $entries ? $ids : array_unique(array_column($slips, 'entry_id'));
            foreach ($entryIds as $id) {
                if (!$this->db->fetchAssoc('SELECT auto_id FROM slips WHERE entry_id = ? LIMIT 1 FOR UPDATE', [$id])) {
                    entries::deleteEntry($id, $this->db);
                }
            }
            return $slipIds;
        });
    }

    /** Acquire entry and slip locks first, then lock and recheck the citation links. */
    private function lockCitations(array $ids, workspacewrite $access, array $extraSlips = [], array $extraEntries = []): array
    {
        sort($ids, SORT_NUMERIC);
        $links = [];
        foreach ($ids as $id) {
            $links[$id] = $this->citationSlipIds($id);
            if (!$links[$id]) {
                throw new RuntimeException('Citation not found in this workspace.', 404);
            }
        }
        $slips = $access->lockSlips(array_merge($extraSlips, ...array_values($links)), $extraEntries);
        foreach ($links as $id => $expected) {
            $this->lockRecord('citation', $id);
            if ($this->citationSlipIds($id, true) !== $expected) {
                throw new RuntimeException('Citation attachment changed. Retry the edit.', 409);
            }
        }
        return $slips;
    }

    private function relatedIds(string $sql, array $ids): array
    {
        $related = [];
        foreach ($ids as $id) {
            foreach ($this->db->fetchAssoc($sql, [$id]) as $row) {
                $related[(int)$row['id']] = true;
            }
        }
        $result = array_keys($related);
        sort($result, SORT_NUMERIC);
        return $result;
    }

    private function citationSlipIds(int $id, bool $lock = false): array
    {
        return $this->relatedIds('SELECT slip_id AS id FROM slip_citation WHERE citation_id = ?'
            . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    private function translationParents(int $id, bool $lock = false): array
    {
        $parents = $this->relatedIds('SELECT citation_id AS id FROM citation_translation WHERE translation_id = ?'
            . ($lock ? ' FOR UPDATE' : ''), [$id]);
        if (!$parents) {
            throw new RuntimeException('Translation not found in this workspace.', 404);
        }
        return $parents;
    }

    private function lockRecord(string $table, int $id, bool $lock = true): array
    {
        $rows = $this->db->fetchAssoc("SELECT * FROM `$table` WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id]);
        if (!$rows) {
            throw new RuntimeException('Record not found in this workspace.', 404);
        }
        return $rows[0];
    }

    private function validateTokens(array $slips, array $citation, array $tokens): array
    {
        foreach ($tokens as $token) {
            if (!is_string($token) || !preg_match('/\A(?:word_0|(?:pre|post)_[1-9][0-9]{0,3})\z/', $token)) {
                throw new InvalidArgumentException('Invalid citation token identifier.');
            }
        }
        $reverse = null;
        foreach ($slips as $slip) {
            if ($slip['filename'] === '') {
                throw new InvalidArgumentException('Annotations require a corpus citation.');
            }
            $file = new xmlfilehandler($slip['filename']);
            self::source($slip, $file);
            $context = $file->getContext($slip['id'], (int)$citation['preContextScope'],
                (int)$citation['postContextScope'], includeAnnotationTokens: true);
            $positions = array_flip(array_keys($context['annotationTokens']));
            foreach ($tokens as $token) {
                if (!($context['annotationTokens'][$token] ?? false)) {
                    throw new InvalidArgumentException('The selected token is outside the exact citation source.');
                }
            }
            if (count($tokens) === 2) {
                $first = $positions[$tokens[0]];
                $last = $positions[$tokens[1]];
                $between = array_slice($context['annotationTokens'], min($first, $last), abs($first - $last) + 1);
                if (in_array(false, $between, true) || ($reverse !== null && $reverse !== ($first > $last))) {
                    throw new InvalidArgumentException('The selected range crosses an unrelated text.');
                }
                $reverse = $first > $last;
            }
        }
        return $reverse ? array_reverse($tokens) : [$tokens[0], $tokens[1] ?? null];
    }

    private static function source(array $slip, ?xmlfilehandler $file = null): ?string
    {
        if ($slip['filename'] === '') {
            return null;
        }
        $file ??= new xmlfilehandler($slip['filename']);
        $wid = xmlfilehandler::validateWordId($slip['id']);
        $references = $file->getXml()->xpath("//dasg:w[@wid='$wid']/ancestor::dasg:text[1]/@ref");
        $words = $file->getXml()->xpath("//dasg:w[@wid='$wid']");
        if (count($words) !== 1 || count($references) !== 1
            || textidentifier::fromCorpusRef((string)$references[0]) !== (string)$slip['text_id']) {
            throw new RuntimeException('The slip does not identify an exact corpus occurrence.', 409);
        }
        return (string)$references[0];
    }

    public static function scope(mixed $value): int
    {
        return $value === '0' || $value === 0 ? 0 : workspacewrite::id($value, 32767);
    }

    public static function choice(mixed $value, array $allowed): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('Invalid citation, translation or annotation option.');
        }
        return $value;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || strlen($value) > 65535) {
            throw new InvalidArgumentException('Invalid citation, translation or annotation text.');
        }
        return $value;
    }
}
