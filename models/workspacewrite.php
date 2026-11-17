<?php

declare(strict_types=1);

namespace models;

use InvalidArgumentException;
use RuntimeException;

/** Workspace and row locks shared by citation edits and destructive operations. */
final class workspacewrite
{
    private int $group;
    private bool $superuser;

    public function __construct(private database $db, bool $destructive = false, bool $lockMembership = true)
    {
        $group = $_SESSION['groupId'] ?? null;
        $actor = $_SESSION['user'] ?? null;
        if (!is_string($actor) || !$group) {
            throw new RuntimeException('An active workspace is required.', 403);
        }
        $this->group = self::id($group);
        $users = $db->fetchAssoc(
            'SELECT u.superuser, u.isActive FROM user u
             JOIN userGroupMembers m ON m.userEmail = u.email
             WHERE u.email = ? AND m.groupId = ?' . ($lockMembership ? ' FOR SHARE' : ''),
            [$actor, $this->group]
        );
        if (!$users || !(int)$users[0]['isActive']) {
            throw new RuntimeException('An active workspace is required.', 403);
        }
        $this->superuser = (int)$users[0]['superuser'] === user::SUPERUSER;
        if ($destructive && !$this->superuser) {
            throw new RuntimeException('A superuser is required for deletion.', 403);
        }
    }

    public static function id(mixed $value, int $max = 4294967295): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)
            || (int)$value > $max) {
            throw new InvalidArgumentException('Invalid record identifier.');
        }
        return (int)$value;
    }

    public static function batch(mixed $values, int $max = 4294967295): array
    {
        if (!is_array($values) || $values === []) {
            throw new InvalidArgumentException('Supply at least one record identifier.');
        }
        $ids = array_map(static fn($value) => self::id($value, $max), $values);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Duplicate record identifiers.');
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    public function lockEntries(array $ids): void
    {
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) {
            if (!$this->db->fetchAssoc('SELECT id FROM entry WHERE id = ? AND group_id = ? FOR UPDATE', [$id, $this->group])) {
                throw new RuntimeException('Record not found in this workspace.', 404);
            }
        }
    }

    public function lockSlips(array $ids, array $extraEntries = []): array
    {
        sort($ids, SORT_NUMERIC);
        $entries = [];
        foreach (array_unique($ids) as $id) {
            $rows = $this->db->fetchAssoc(
                'SELECT s.entry_id FROM slips s JOIN entry e ON e.id = s.entry_id WHERE s.auto_id = ? AND e.group_id = ?',
                [$id, $this->group]
            );
            if (!$rows) {
                throw new RuntimeException('Record not found in this workspace.', 404);
            }
            $entries[$id] = $rows[0]['entry_id'];
        }
        $this->lockEntries(array_merge($extraEntries, array_values($entries)));

        $slips = [];
        foreach ($entries as $id => $entry) {
            $rows = $this->db->fetchAssoc('SELECT * FROM slips WHERE auto_id = ? AND entry_id = ? FOR UPDATE', [$id, $entry]);
            if (!$rows) {
                throw new RuntimeException('Record not found in this workspace.', 404);
            }
            if ((int)$rows[0]['locked'] === 1 && !$this->superuser) {
                throw new RuntimeException('This slip is locked. Ask a superuser to unlock it.', 403);
            }
            $slips[$id] = $rows[0];
        }
        return $slips;
    }
}
