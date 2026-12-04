<?php

namespace App\Models;

use App\Core\Model;
use PDO;
use PDOException;

class RevoProductPromote extends Model
{
    private string $table = 'revo_products_promote';

    public function getAllByMediator(int $mediatorId): array
    {
        $sql = "SELECT
                    id,
                    product_id,
                    common_id,
                    status,
                    less,
                    googlesheet_url,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                FROM {$this->table}
                WHERE common_id = :common_id
                ORDER BY id DESC";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':common_id', $mediatorId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function getById(int $id): ?array
    {
        $sql = "SELECT
                    id,
                    product_id,
                    common_id,
                    status,
                    less,
                    googlesheet_url,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                FROM {$this->table}
                WHERE id = :id
                LIMIT 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    public function create(array $data): array
    {
        $required = ['product_id', 'common_id', 'status', 'created_by'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                return [
                    'status' => false,
                    'error' => 400,
                    'message' => "Field {$field} is required",
                ];
            }
        }

        $lessProvided = array_key_exists('less', $data);
        $less = $lessProvided ? $this->normalizeLess($data['less']) : null;
        $sheetUrl = trim((string)($data['googlesheet_url'] ?? ''));
        if ($sheetUrl === '') {
            // Company promote only: inherit the sheet saved on the product at create.
            // Mediator promote stays empty until the mediator adds their own sheet.
            $commonStmt = $this->getDb()->prepare(
                'SELECT mediator_id FROM revo_common_ids WHERE unique_id = :id LIMIT 1'
            );
            $commonStmt->bindValue(':id', (int)$data['common_id'], PDO::PARAM_INT);
            $commonStmt->execute();
            $commonRow = $commonStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if ((int)($commonRow['mediator_id'] ?? 0) === -1) {
                $productStmt = $this->getDb()->prepare(
                    'SELECT googlesheet_url FROM revo_products WHERE id = :id LIMIT 1'
                );
                $productStmt->bindValue(':id', (int)$data['product_id'], PDO::PARAM_INT);
                $productStmt->execute();
                $productRow = $productStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $sheetUrl = trim((string)($productRow['googlesheet_url'] ?? ''));
            }
        }

        $sql = "SELECT * FROM {$this->table} WHERE product_id = :product_id AND common_id = :common_id LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':product_id', (int)$data['product_id'], PDO::PARAM_INT);
        $stmt->bindValue(':common_id', (int)$data['common_id'], PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $setLess = $lessProvided ? ', less = :less' : '';
            $setSheet = '';
            $existingSheet = trim((string)($row['googlesheet_url'] ?? ''));
            if ($existingSheet === '' && $sheetUrl !== '') {
                $setSheet = ', googlesheet_url = :googlesheet_url';
            }
            $sql = "UPDATE {$this->table}
                    SET status = :status{$setLess}{$setSheet},
                        updated_by = :updated_by,
                        updated_on = :updated_on
                    WHERE product_id = :product_id AND common_id = :common_id";
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':status', (int)$data['status'], PDO::PARAM_INT);
            if ($lessProvided) {
                if ($less === null) {
                    $stmt->bindValue(':less', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':less', $less);
                }
            }
            if ($setSheet !== '') {
                $stmt->bindValue(':googlesheet_url', $sheetUrl, PDO::PARAM_STR);
            }
            $stmt->bindValue(':updated_by', (int)($data['updated_by'] ?? $data['created_by']), PDO::PARAM_INT);
            $stmt->bindValue(':updated_on', date('Y-m-d H:i:s'), PDO::PARAM_STR);
            $stmt->bindValue(':product_id', (int)$data['product_id'], PDO::PARAM_INT);
            $stmt->bindValue(':common_id', (int)$data['common_id'], PDO::PARAM_INT);
            $stmt->execute();
            return [
                'status' => true,
                'error' => 200,
                'id' => (int)$row['id'],
                'message' => 'Product promotion updated',
            ];
        }

        $now = date('Y-m-d H:i:s');
        $updatedBy = $data['updated_by'] ?? $data['created_by'];

        $sql = "INSERT INTO {$this->table} (
                    product_id,
                    common_id,
                    status,
                    less,
                    googlesheet_url,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                ) VALUES (
                    :product_id,
                    :common_id,
                    :status,
                    :less,
                    :googlesheet_url,
                    :updated_on,
                    :updated_by,
                    :created_on,
                    :created_by
                )";

        try {
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':product_id', (int)$data['product_id'], PDO::PARAM_INT);
            $stmt->bindValue(':common_id', (int)$data['common_id'], PDO::PARAM_INT);
            $stmt->bindValue(':status', (int)$data['status'], PDO::PARAM_INT);
            if ($less === null) {
                $stmt->bindValue(':less', null, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue(':less', $less);
            }
            $stmt->bindValue(':googlesheet_url', $sheetUrl, PDO::PARAM_STR);
            $stmt->bindValue(':updated_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':updated_by', (int)$updatedBy, PDO::PARAM_INT);
            $stmt->bindValue(':created_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':created_by', (int)$data['created_by'], PDO::PARAM_INT);
            $stmt->execute();

            return [
                'status' => true,
                'error' => 201,
                'id' => (int)$this->getDb()->lastInsertId(),
            ];
        } catch (PDOException $e) {
            $code = $e->getCode() === '23000' ? 409 : 500;
            return [
                'status' => false,
                'error' => $code,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function getByProductIdByMediator(int $productId, int $commonId): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE product_id = :product_id AND common_id = :common_id LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':common_id', $commonId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function update(int $id, array $data): bool
    {
        $fields = [];
        $params = [':id' => $id];
        $updatable = ['product_id', 'common_id', 'status', 'less', 'googlesheet_url', 'updated_by'];

        foreach ($updatable as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $fields[] = "{$field} = :{$field}";
            if ($field === 'less') {
                $params[":{$field}"] = $this->normalizeLess($data[$field]);
            } else {
                $params[":{$field}"] = $data[$field];
            }
        }

        if (empty($fields)) {
            return false;
        }

        $fields[] = "updated_on = :updated_on";
        $params[':updated_on'] = date('Y-m-d H:i:s');

        $sql = "UPDATE {$this->table} SET " . implode(', ', $fields) . " WHERE id = :id";
        $stmt = $this->getDb()->prepare($sql);
        return $stmt->execute($params);
    }

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM {$this->table} WHERE id = :id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function getPromotedProducts(int $mediatorId): array
    {
        $sql = "SELECT * FROM {$this->table} WHERE common_id = :common_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':common_id', $mediatorId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Store the sheet on this promotion. Creates a not-promoted row when none exists.
     */
    public function saveSheetUrl(int $productId, int $commonId, string $url, int $userId): array
    {
        $url = trim($url);
        $existing = $this->getByProductIdByMediator($productId, $commonId);
        if ($existing) {
            $ok = $this->update((int)$existing['id'], [
                'googlesheet_url' => $url,
                'updated_by' => $userId,
            ]);
            return [
                'status' => $ok,
                'id' => (int)$existing['id'],
                'googlesheet_url' => $url,
            ];
        }

        $created = $this->create([
            'product_id' => $productId,
            'common_id' => $commonId,
            'status' => 0,
            'created_by' => $userId,
            'updated_by' => $userId,
            'googlesheet_url' => $url,
        ]);
        if (empty($created['status'])) {
            return $created;
        }

        return [
            'status' => true,
            'id' => (int)($created['id'] ?? 0),
            'googlesheet_url' => $url,
        ];
    }

    public function saveSheetForCompany(int $productId, int $companyId, string $url, int $userId): array
    {
        $commonIdModel = new RevoCommonId($this->getDb());
        $commonRow = $commonIdModel->ensureForCompany($companyId, $userId);
        $commonId = (int)($commonRow['unique_id'] ?? 0);
        if ($commonId <= 0) {
            return ['status' => false, 'error' => 404, 'message' => 'Company promotion id not found'];
        }

        $saved = $this->saveSheetUrl($productId, $commonId, $url, $userId);
        if (!empty($saved['status'])) {
            $productSql = "UPDATE revo_products SET googlesheet_url = :url WHERE id = :id AND company_id = :company_id";
            $productStmt = $this->getDb()->prepare($productSql);
            $productStmt->bindValue(':url', trim($url), PDO::PARAM_STR);
            $productStmt->bindValue(':id', $productId, PDO::PARAM_INT);
            $productStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
            $productStmt->execute();
        }

        return $saved;
    }

    public function saveSheetForMediator(int $productId, int $mediatorId, string $url, int $userId): array
    {
        $sql = "SELECT p.id
                FROM revo_products AS p
                INNER JOIN revo_connects AS c
                    ON c.company_id = p.company_id
                    AND c.mediator_id = :mediator_id
                    AND c.user_id = -1
                    AND c.status = 1
                WHERE p.id = :product_id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            return ['status' => false, 'error' => 403, 'message' => 'You are not connected to this product'];
        }

        // Ensure mediator common_id exists (may be missing if never created on signup).
        $commonIdModel = new RevoCommonId($this->getDb());
        $commonRow = $commonIdModel->getByMediatorId($mediatorId);
        if (!$commonRow || (int)($commonRow['unique_id'] ?? 0) <= 0) {
            $created = $commonIdModel->create([
                'company_id' => -1,
                'mediator_id' => $mediatorId,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            if (empty($created['status'])) {
                return [
                    'status' => false,
                    'error' => (int)($created['error'] ?? 500),
                    'message' => $created['message'] ?? 'Failed to create mediator promotion id',
                ];
            }
            $commonRow = $commonIdModel->getByMediatorId($mediatorId);
        }

        $commonId = (int)($commonRow['unique_id'] ?? 0);
        if ($commonId <= 0) {
            return ['status' => false, 'error' => 404, 'message' => 'Mediator promotion id not found'];
        }

        // Creates a not-promoted promote row when the mediator has not promoted yet.
        return $this->saveSheetUrl($productId, $commonId, $url, $userId);
    }

    private function normalizeLess(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        return round((float)$value, 2);
    }
}
