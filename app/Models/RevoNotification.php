<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class RevoNotification extends Model
{
    private string $table = 'revo_notifications';

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);
        $this->ensureTable();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFor(int $userId, int $role): array
    {
        $sql = "SELECT id, kind, title, body, route, read_on, created_on
                FROM {$this->table}
                WHERE user_id = :user_id AND role = :role
                ORDER BY id DESC
                LIMIT 100";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'kind' => (string)$row['kind'],
                'title' => (string)$row['title'],
                'body' => (string)$row['body'],
                'route' => (string)$row['route'],
                'read' => !empty($row['read_on']),
                'at' => str_replace(' ', 'T', (string)$row['created_on']),
            ];
        }, $rows);
    }

    public function markRead(int $userId, int $role, int $id): void
    {
        $sql = "UPDATE {$this->table}
                SET read_on = :read_on
                WHERE id = :id AND user_id = :user_id AND role = :role AND read_on IS NULL";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':read_on', date('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function markAllRead(int $userId, int $role): void
    {
        $sql = "UPDATE {$this->table}
                SET read_on = :read_on
                WHERE user_id = :user_id AND role = :role AND read_on IS NULL";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':read_on', date('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function clear(int $userId, int $role): void
    {
        $sql = "DELETE FROM {$this->table} WHERE user_id = :user_id AND role = :role";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function onSubmission(int $promoteId, int $memberUserId): void
    {
        $this->safely(function () use ($promoteId, $memberUserId): void {
            $context = $this->promoteContext($promoteId);
            if (!$context) {
                return;
            }
            $member = $this->userName($memberUserId);
            $who = $member !== '' ? $member : 'A member';
            $this->notifyPromoter(
                $context,
                'submission',
                'New submission',
                "{$who} submitted {$context['product_name']}.",
                '/submissions',
                '/partner-submissions'
            );
        });
    }

    public function onRefundRequest(int $submissionId): void
    {
        $this->safely(function () use ($submissionId): void {
            $submission = $this->submissionContext($submissionId);
            if (!$submission) {
                return;
            }
            $who = $submission['member_name'] !== '' ? $submission['member_name'] : 'A member';
            $this->notifyPromoter(
                $submission,
                'payout',
                'Refund requested',
                "{$who} requested a refund for {$submission['product_name']}.",
                '/refunds',
                '/partner-submissions'
            );
        });
    }

    public function onRefundDecision(int $submissionId, int $status): void
    {
        $this->safely(function () use ($submissionId, $status): void {
            if ($status !== 1 && $status !== 2) {
                return;
            }
            $submission = $this->submissionContext($submissionId);
            if (!$submission || $submission['member_user_id'] <= 0) {
                return;
            }
            $accepted = $status === 1;
            $this->add(
                $submission['member_user_id'],
                4,
                'payout',
                $accepted ? 'Refund accepted' : 'Refund rejected',
                ($accepted ? 'Your refund for ' : 'Your refund for ') . $submission['product_name'] . ($accepted ? ' was accepted.' : ' was rejected.'),
                '/order-history'
            );
        });
    }

    public function onMessage(
        int $senderRole,
        int $senderUserId,
        int $memberUserId,
        string $partyType,
        int $partyId,
        string $body
    ): void {
        $this->safely(function () use ($senderRole, $senderUserId, $memberUserId, $partyType, $partyId, $body): void {
            $preview = $this->preview($body);
            if ($senderRole === 4) {
                $party = $this->partyUser($partyType, $partyId);
                if (!$party) {
                    return;
                }
                $who = $this->userName($senderUserId);
                $this->add(
                    $party['user_id'],
                    $party['role'],
                    'message',
                    'New message from ' . ($who !== '' ? $who : 'a member'),
                    $preview,
                    '/messages'
                );
                return;
            }

            $who = $partyType === 'mediator' ? $this->mediatorName($partyId) : $this->companyName($partyId);
            $this->add(
                $memberUserId,
                4,
                'message',
                'New message from ' . ($who !== '' ? $who : 'your partner'),
                $preview,
                '/messages'
            );
        });
    }

    public function onConnectCreated(int $actorRole, int $actorUserId, int $companyId, int $mediatorId): void
    {
        $this->safely(function () use ($actorRole, $actorUserId, $companyId, $mediatorId): void {
            if ($actorRole === 3 && $companyId > 0) {
                $companyUserId = $this->companyUserId($companyId);
                $name = $this->mediatorName($mediatorId);
                if ($companyUserId > 0) {
                    $this->add(
                        $companyUserId,
                        2,
                        'system',
                        'Connection request',
                        ($name !== '' ? $name : 'A mediator') . ' requested to connect.',
                        '/mediators'
                    );
                }
                return;
            }

            if ($actorRole !== 4) {
                return;
            }
            $member = $this->userName($actorUserId);
            $who = $member !== '' ? $member : 'A member';
            if ($companyId > 0) {
                $companyUserId = $this->companyUserId($companyId);
                if ($companyUserId > 0) {
                    $this->add($companyUserId, 2, 'system', 'New member', "{$who} connected with your company.", '/messages');
                }
            }
            if ($mediatorId > 0) {
                $mediatorUserId = $this->mediatorUserId($mediatorId);
                if ($mediatorUserId > 0) {
                    $this->add($mediatorUserId, 3, 'system', 'New member', "{$who} connected with you.", '/messages');
                }
            }
        });
    }

    public function onMediatorVerified(int $companyId, int $mediatorId, int $status): void
    {
        $this->safely(function () use ($companyId, $mediatorId, $status): void {
            $mediatorUserId = $this->mediatorUserId($mediatorId);
            if ($mediatorUserId <= 0) {
                return;
            }
            $company = $this->companyName($companyId);
            $name = $company !== '' ? $company : 'A company';
            $status = (int)$status;
            if ($status === 1) {
                $title = 'Connection active';
                $body = "{$name} activated your connection.";
            } elseif ($status === 3) {
                $title = 'Connection paused';
                $body = "{$name} paused your connection. Their promoted products are hidden until resumed.";
            } elseif ($status === 2) {
                $title = 'Connection removed';
                $body = "{$name} removed your connection.";
            } else {
                $title = 'Connection updated';
                $body = "{$name} updated your connection request.";
            }
            $this->add(
                $mediatorUserId,
                3,
                'system',
                $title,
                $body,
                '/companies'
            );
        });
    }

    public function onCompanyPromotion(int $companyId, int $productId, int $status): void
    {
        $this->safely(function () use ($companyId, $productId, $status): void {
            $product = $this->productName($productId);
            $company = $this->companyName($companyId);
            $promoted = (int)$status === 1;
            $title = $promoted ? 'Product promoted' : 'Product demoted';
            $body = ($company !== '' ? $company : 'A company') . ($promoted ? ' promoted ' : ' demoted ') . $product . '.';
            foreach ($this->connectedMediatorUsers($companyId) as $userId) {
                $this->add($userId, 3, 'system', $title, $body, '/partner-campaigns');
            }
        });
    }

    public function onMediatorPromotion(int $mediatorUserId, int $productId, int $status): void
    {
        $this->safely(function () use ($mediatorUserId, $productId, $status): void {
            $product = $this->productContext($productId);
            if (!$product || $product['company_user_id'] <= 0) {
                return;
            }
            $mediatorId = $this->mediatorIdForUser($mediatorUserId);
            $name = $mediatorId > 0 ? $this->mediatorName($mediatorId) : '';
            $who = $name !== '' ? $name : 'A mediator';
            $promoted = (int)$status === 1;
            $this->add(
                $product['company_user_id'],
                2,
                'system',
                $promoted ? 'Product promoted' : 'Product demoted',
                $who . ($promoted ? ' promoted ' : ' demoted ') . $product['name'] . '.',
                '/campaigns'
            );
        });
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function notifyPromoter(array $context, string $kind, string $title, string $body, string $companyRoute, string $mediatorRoute): void
    {
        if ((int)$context['mediator_user_id'] > 0) {
            $this->add((int)$context['mediator_user_id'], 3, $kind, $title, $body, $mediatorRoute);
            return;
        }
        if ((int)$context['company_user_id'] > 0) {
            $this->add((int)$context['company_user_id'], 2, $kind, $title, $body, $companyRoute);
        }
    }

    private function add(int $userId, int $role, string $kind, string $title, string $body, string $route): void
    {
        if ($userId <= 0 || !in_array($role, [2, 3, 4], true)) {
            return;
        }
        $sql = "INSERT INTO {$this->table}
                    (user_id, role, kind, title, body, route, created_on)
                VALUES
                    (:user_id, :role, :kind, :title, :body, :route, :created_on)";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_INT);
        $stmt->bindValue(':kind', $kind, PDO::PARAM_STR);
        $stmt->bindValue(':title', mb_substr($title, 0, 160), PDO::PARAM_STR);
        $stmt->bindValue(':body', mb_substr($body, 0, 500), PDO::PARAM_STR);
        $stmt->bindValue(':route', $route, PDO::PARAM_STR);
        $stmt->bindValue(':created_on', date('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->execute();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function promoteContext(int $promoteId): ?array
    {
        if ($promoteId <= 0) {
            return null;
        }
        $sql = "SELECT p.name AS product_name,
                       co.company_id,
                       co.mediator_id,
                       c.revo_user_id AS company_user_id,
                       m.revo_user_id AS mediator_user_id
                FROM revo_products_promote pp
                INNER JOIN revo_products p ON p.id = pp.product_id
                INNER JOIN revo_common_ids co ON co.unique_id = pp.common_id
                LEFT JOIN revo_company c ON c.id = co.company_id AND co.company_id > 0
                LEFT JOIN revo_mediator m ON m.id = co.mediator_id AND co.mediator_id > 0
                WHERE pp.id = :promote_id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':promote_id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['product_name'] = trim((string)($row['product_name'] ?: 'a product'));
        $row['company_user_id'] = (int)($row['company_user_id'] ?? 0);
        $row['mediator_user_id'] = (int)($row['mediator_user_id'] ?? 0);
        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function submissionContext(int $submissionId): ?array
    {
        $sql = "SELECT user_id, promote_id FROM revo_form_submission WHERE id = :id LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $submissionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $context = $this->promoteContext((int)$row['promote_id']);
        if (!$context) {
            return null;
        }
        $context['member_user_id'] = (int)$row['user_id'];
        $context['member_name'] = $this->userName((int)$row['user_id']);
        return $context;
    }

    /**
     * @return array{user_id: int, role: int}|null
     */
    private function partyUser(string $partyType, int $partyId): ?array
    {
        if ($partyType === 'company') {
            $userId = $this->companyUserId($partyId);
            return $userId > 0 ? ['user_id' => $userId, 'role' => 2] : null;
        }
        if ($partyType === 'mediator') {
            $userId = $this->mediatorUserId($partyId);
            return $userId > 0 ? ['user_id' => $userId, 'role' => 3] : null;
        }
        return null;
    }

    /**
     * @return array<int, int>
     */
    private function connectedMediatorUsers(int $companyId): array
    {
        $sql = "SELECT DISTINCT m.revo_user_id
                FROM revo_connects c
                INNER JOIN revo_mediator m ON m.id = c.mediator_id
                WHERE c.company_id = :company_id
                  AND c.mediator_id > 0
                  AND c.user_id = -1
                  AND c.status = 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $stmt->execute();
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            if ((int)$id > 0) {
                $ids[] = (int)$id;
            }
        }
        return $ids;
    }

    /**
     * @return array{name: string, company_user_id: int}|null
     */
    private function productContext(int $productId): ?array
    {
        $sql = "SELECT p.name, c.revo_user_id AS company_user_id
                FROM revo_products p
                LEFT JOIN revo_company c ON c.id = p.company_id
                WHERE p.id = :id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'name' => trim((string)($row['name'] ?: 'a product')),
            'company_user_id' => (int)($row['company_user_id'] ?? 0),
        ];
    }

    private function productName(int $productId): string
    {
        $context = $this->productContext($productId);
        return $context['name'] ?? 'a product';
    }

    private function companyUserId(int $companyId): int
    {
        return $this->intColumn('SELECT revo_user_id FROM revo_company WHERE id = :id LIMIT 1', $companyId);
    }

    private function mediatorUserId(int $mediatorId): int
    {
        return $this->intColumn('SELECT revo_user_id FROM revo_mediator WHERE id = :id LIMIT 1', $mediatorId);
    }

    private function mediatorIdForUser(int $userId): int
    {
        return $this->intColumn('SELECT id FROM revo_mediator WHERE revo_user_id = :id LIMIT 1', $userId);
    }

    private function companyName(int $companyId): string
    {
        return $this->stringColumn('SELECT company_name FROM revo_company WHERE id = :id LIMIT 1', $companyId);
    }

    private function mediatorName(int $mediatorId): string
    {
        return $this->stringColumn('SELECT mediator_name FROM revo_mediator WHERE id = :id LIMIT 1', $mediatorId);
    }

    private function userName(int $userId): string
    {
        return $this->stringColumn('SELECT revo_user_name FROM revo_users WHERE revo_user_id = :id LIMIT 1', $userId);
    }

    private function intColumn(string $sql, int $id): int
    {
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetchColumn() ?: 0);
    }

    private function stringColumn(string $sql, int $id): string
    {
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return trim((string)($stmt->fetchColumn() ?: ''));
    }

    private function preview(string $body): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $body) ?? '');
        if ($text === '') {
            return 'Open Messages to read it.';
        }
        return mb_strlen($text) > 140 ? mb_substr($text, 0, 137) . '...' : $text;
    }

    private function ensureTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    role TINYINT NOT NULL,
                    kind VARCHAR(32) NOT NULL,
                    title VARCHAR(160) NOT NULL,
                    body VARCHAR(500) NOT NULL,
                    route VARCHAR(160) NOT NULL,
                    read_on DATETIME NULL,
                    created_on DATETIME NOT NULL,
                    KEY idx_user_role (user_id, role, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $this->getDb()->exec($sql);
    }
}
