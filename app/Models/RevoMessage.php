<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class RevoMessage extends Model
{
    private string $table = 'revo_messages';

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);
        $this->ensureTable();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function threadsForUser(int $userId): array
    {
        $contacts = $this->contactsForUser($userId);
        $messages = $this->messagesForUser($userId);
        $grouped = $this->groupMessages($messages);

        $threads = [];
        foreach ($contacts as $contact) {
            $key = $contact['party_type'] . ':' . $contact['party_id'];
            $rows = $grouped[$key] ?? [];
            $threads[] = $this->presentThread($contact, $rows, 4, $userId);
        }

        usort($threads, [$this, 'sortThreads']);
        return $threads;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function threadsForParty(string $partyType, int $partyId, int $viewerRole): array
    {
        $messages = $this->messagesForParty($partyType, $partyId);
        $grouped = [];
        foreach ($messages as $row) {
            $grouped[(int)$row['user_id']][] = $row;
        }

        $threads = [];
        foreach ($grouped as $memberId => $rows) {
            $name = $this->userName((int)$memberId);
            $contact = [
                'party_type' => $partyType,
                'party_id' => $partyId,
                'name' => $name !== '' ? $name : 'Member',
                'subtitle' => 'Member',
                'user_id' => (int)$memberId,
            ];
            $threads[] = $this->presentThread($contact, $rows, $viewerRole, (int)$memberId);
        }

        usort($threads, [$this, 'sortThreads']);
        return $threads;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function threadForUser(int $userId, string $partyType, int $partyId): array
    {
        $this->markRead($userId, $partyType, $partyId, 4);
        return $this->presentMessages($this->threadRows($userId, $partyType, $partyId), 4);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function threadForParty(string $partyType, int $partyId, int $memberId, int $viewerRole): array
    {
        $this->markRead($memberId, $partyType, $partyId, $viewerRole);
        return $this->presentMessages($this->threadRows($memberId, $partyType, $partyId), $viewerRole);
    }

    public function userCanMessage(int $userId, string $partyType, int $partyId): bool
    {
        if ($partyId <= 0 || !in_array($partyType, ['company', 'mediator'], true)) {
            return false;
        }

        if ($partyType === 'company') {
            $sql = "SELECT 1 FROM revo_connects
                    WHERE user_id = :user_id AND company_id = :party_id AND status = 1
                    LIMIT 1";
        } else {
            $sql = "SELECT 1 FROM revo_connects
                    WHERE user_id = :user_id AND mediator_id = :party_id AND status = 1
                    LIMIT 1";
        }

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->execute();
        if (!$stmt->fetchColumn()) {
            return false;
        }

        return $partyType === 'company'
            ? $this->companyName($partyId) !== ''
            : $this->mediatorName($partyId) !== '';
    }

    public function threadExists(int $userId, string $partyType, int $partyId): bool
    {
        $sql = "SELECT 1 FROM {$this->table}
                WHERE user_id = :user_id AND party_type = :party_type AND party_id = :party_id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':party_type', $partyType, PDO::PARAM_STR);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->execute();
        return (bool)$stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function create(
        int $userId,
        string $partyType,
        int $partyId,
        int $senderRole,
        string $body,
        int $viewerRole
    ): ?array {
        $now = date('Y-m-d H:i:s');
        $sql = "INSERT INTO {$this->table}
                    (user_id, party_type, party_id, sender_role, body, created_on)
                VALUES
                    (:user_id, :party_type, :party_id, :sender_role, :body, :created_on)";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':party_type', $partyType, PDO::PARAM_STR);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->bindValue(':sender_role', $senderRole, PDO::PARAM_INT);
        $stmt->bindValue(':body', $body, PDO::PARAM_STR);
        $stmt->bindValue(':created_on', $now, PDO::PARAM_STR);
        $stmt->execute();

        return [
            'id' => (int)$this->getDb()->lastInsertId(),
            'from' => 'me',
            'text' => $body,
            'at' => str_replace(' ', 'T', $now),
            'sender_role' => $viewerRole,
        ];
    }

    private function ensureTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    party_type VARCHAR(16) NOT NULL,
                    party_id INT NOT NULL,
                    sender_role TINYINT NOT NULL,
                    body VARCHAR(1000) NOT NULL,
                    created_on DATETIME NOT NULL,
                    read_on DATETIME NULL,
                    KEY idx_thread (user_id, party_type, party_id),
                    KEY idx_party (party_type, party_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $this->getDb()->exec($sql);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function contactsForUser(int $userId): array
    {
        $sql = "SELECT company_id, mediator_id
                FROM revo_connects
                WHERE user_id = :user_id AND status = 1
                  AND (company_id > 0 OR mediator_id > 0)";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $contacts = [];
        foreach ($rows as $row) {
            $companyId = (int)($row['company_id'] ?? 0);
            $mediatorId = (int)($row['mediator_id'] ?? 0);
            if ($companyId > 0) {
                $name = $this->companyName($companyId);
                if ($name === '') {
                    continue;
                }
                $contacts['company:' . $companyId] = [
                    'party_type' => 'company',
                    'party_id' => $companyId,
                    'name' => $name,
                    'subtitle' => 'Company',
                    'user_id' => $userId,
                ];
            }
            if ($mediatorId > 0) {
                $name = $this->mediatorName($mediatorId);
                if ($name === '') {
                    continue;
                }
                $contacts['mediator:' . $mediatorId] = [
                    'party_type' => 'mediator',
                    'party_id' => $mediatorId,
                    'name' => $name,
                    'subtitle' => 'Mediator',
                    'user_id' => $userId,
                ];
            }
        }

        return array_values($contacts);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function messagesForUser(int $userId): array
    {
        $sql = "SELECT id, user_id, party_type, party_id, sender_role, body, created_on, read_on
                FROM {$this->table}
                WHERE user_id = :user_id
                ORDER BY id ASC";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function messagesForParty(string $partyType, int $partyId): array
    {
        $sql = "SELECT id, user_id, party_type, party_id, sender_role, body, created_on, read_on
                FROM {$this->table}
                WHERE party_type = :party_type AND party_id = :party_id
                ORDER BY id ASC";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':party_type', $partyType, PDO::PARAM_STR);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function groupMessages(array $messages): array
    {
        $grouped = [];
        foreach ($messages as $row) {
            $key = $row['party_type'] . ':' . $row['party_id'];
            $grouped[$key][] = $row;
        }
        return $grouped;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function threadRows(int $userId, string $partyType, int $partyId): array
    {
        $sql = "SELECT id, sender_role, body, created_on
                FROM {$this->table}
                WHERE user_id = :user_id AND party_type = :party_type AND party_id = :party_id
                ORDER BY id ASC";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':party_type', $partyType, PDO::PARAM_STR);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function markRead(int $userId, string $partyType, int $partyId, int $viewerRole): void
    {
        $sql = "UPDATE {$this->table}
                SET read_on = :read_on
                WHERE user_id = :user_id AND party_type = :party_type AND party_id = :party_id
                  AND sender_role <> :viewer_role AND read_on IS NULL";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':read_on', date('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':party_type', $partyType, PDO::PARAM_STR);
        $stmt->bindValue(':party_id', $partyId, PDO::PARAM_INT);
        $stmt->bindValue(':viewer_role', $viewerRole, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * @param array<string, mixed> $contact
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function presentThread(array $contact, array $rows, int $viewerRole, int $memberId): array
    {
        $last = $rows ? $rows[count($rows) - 1] : null;
        $unread = 0;
        foreach ($rows as $row) {
            if ((int)$row['sender_role'] !== $viewerRole && empty($row['read_on'])) {
                $unread++;
            }
        }

        return [
            'id' => $contact['party_type'] . '-' . $contact['party_id'] . '-' . $memberId,
            'name' => $contact['name'],
            'subtitle' => $contact['subtitle'],
            'user_id' => $memberId,
            'party_type' => $contact['party_type'],
            'party_id' => (int)$contact['party_id'],
            'unread' => $unread,
            'last' => $last ? $this->presentMessage($last, $viewerRole) : null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function presentMessages(array $rows, int $viewerRole): array
    {
        return array_map(fn(array $row) => $this->presentMessage($row, $viewerRole), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentMessage(array $row, int $viewerRole): array
    {
        return [
            'id' => (int)$row['id'],
            'from' => (int)$row['sender_role'] === $viewerRole ? 'me' : 'them',
            'text' => (string)$row['body'],
            'at' => str_replace(' ', 'T', (string)$row['created_on']),
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function sortThreads(array $a, array $b): int
    {
        $aTime = $a['last']['at'] ?? '';
        $bTime = $b['last']['at'] ?? '';
        if ($aTime !== $bTime) {
            return $aTime < $bTime ? 1 : -1;
        }
        return strcmp((string)$a['name'], (string)$b['name']);
    }

    private function companyName(int $companyId): string
    {
        $stmt = $this->getDb()->prepare('SELECT company_name FROM revo_company WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $companyId, PDO::PARAM_INT);
        $stmt->execute();
        return trim((string)($stmt->fetchColumn() ?: ''));
    }

    private function mediatorName(int $mediatorId): string
    {
        $stmt = $this->getDb()->prepare('SELECT mediator_name FROM revo_mediator WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $mediatorId, PDO::PARAM_INT);
        $stmt->execute();
        return trim((string)($stmt->fetchColumn() ?: ''));
    }

    private function userName(int $userId): string
    {
        $stmt = $this->getDb()->prepare('SELECT revo_user_name FROM revo_users WHERE revo_user_id = :id LIMIT 1');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return trim((string)($stmt->fetchColumn() ?: ''));
    }
}
