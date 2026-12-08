<?php

namespace App\Models;

use App\Core\Model;
use PDO;

class RevoOrderHistory extends Model
{
    private string $submissionTable = 'revo_form_submission';

    public function getByUserIdPaginated(
        int $userId,
        int $page = 1,
        int $perPage = Pagination_Default_Subsmission_Per_Page,
        string $status = '',
        string $search = ''
    ): array {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $offset = ($page - 1) * $perPage;
        $status = $this->normalizeStatusFilter($status);
        $search = trim($search);

        $from = $this->orderFromSql();
        $where = 'WHERE s.user_id = :user_id';
        $params = [':user_id' => $userId];
        if ($search !== '') {
            $where .= ' AND (p.name LIKE :search OR b.brand_name LIKE :search OR f.form_name LIKE :search)';
            $params[':search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        $summary = $this->statusSummary($from, $where, $params);

        $listWhere = $where;
        $listParams = $params;
        $statusSql = $this->statusFilterSql($status);
        if ($statusSql !== '') {
            $listWhere .= ' AND ' . $statusSql;
        }

        $countSql = "SELECT COUNT(*) AS total {$from} {$listWhere}";
        $countStmt = $this->getDb()->prepare($countSql);
        $this->bindParams($countStmt, $listParams);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                    s.id AS submission_id,
                    s.form_id,
                    s.promote_id,
                    s.submission,
                    s.user_id,
                    s.order_amount,
                    s.`less` AS submission_less,
                    s.created_on AS submission_created_on,
                    s.updated_on AS submission_updated_on,
                    p.id AS product_id,
                    p.name AS product_name,
                    p.photo AS product_photo,
                    p.status AS product_status,
                    p.order_limit AS product_order_limit,
                    p.company_id AS product_company_id,
                    COALESCE(pc.company_name, pc.alias, '') AS company_name,
                    b.id AS brand_id,
                    b.brand_name,
                    f.form_name,
                    f.form_json,
                    pp.status AS promote_status,
                    pp.common_id AS promote_common_id,
                    COALESCE(pp.less, p.less) AS promote_less,
                    {$this->promoterSelectSql()},
                    rs.id AS refund_id,
                    rs.submission_text AS refund_submission_text,
                    rs.accept_status AS refund_accept_status,
                    rs.accept_reject_remark AS refund_remark,
                    rs.accept_reject_screenshot AS refund_image,
                    rs.created_on AS refund_created_on,
                    rs.updated_on AS refund_updated_on,
                    (
                        SELECT rf.form_json
                        FROM revo_forms AS rf
                        WHERE rf.product_id = p.id AND rf.status = 1 AND rf.form_type = 2
                        ORDER BY rf.id DESC
                        LIMIT 1
                    ) AS refund_form_json
                {$from}
                {$listWhere}
                ORDER BY s.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $this->bindParams($stmt, $listParams);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $data = array_map([$this, 'formatOrderHistoryRow'], $rows);

        return [
            'data' => $data,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
            'status_summary' => $summary,
        ];
    }

    public function getBySubmissionIdForUser(int $submissionId, int $userId): ?array
    {
        $sql = "SELECT
                    s.id AS submission_id,
                    s.form_id,
                    s.promote_id,
                    s.submission,
                    s.user_id,
                    s.order_amount,
                    s.`less` AS submission_less,
                    s.created_on AS submission_created_on,
                    s.updated_on AS submission_updated_on,
                    p.id AS product_id,
                    p.name AS product_name,
                    p.photo AS product_photo,
                    p.status AS product_status,
                    p.order_limit AS product_order_limit,
                    p.company_id AS product_company_id,
                    COALESCE(pc.company_name, pc.alias, '') AS company_name,
                    b.id AS brand_id,
                    b.brand_name,
                    f.form_name,
                    f.form_json,
                    pp.status AS promote_status,
                    pp.common_id AS promote_common_id,
                    COALESCE(pp.less, p.less) AS promote_less,
                    {$this->promoterSelectSql()},
                    rs.id AS refund_id,
                    rs.submission_text AS refund_submission_text,
                    rs.accept_status AS refund_accept_status,
                    rs.accept_reject_remark AS refund_remark,
                    rs.accept_reject_screenshot AS refund_image,
                    rs.created_on AS refund_created_on,
                    rs.updated_on AS refund_updated_on,
                    (
                        SELECT rf.form_json
                        FROM revo_forms AS rf
                        WHERE rf.product_id = p.id AND rf.status = 1 AND rf.form_type = 2
                        ORDER BY rf.id DESC
                        LIMIT 1
                    ) AS refund_form_json
                FROM {$this->submissionTable} AS s
                INNER JOIN revo_forms AS f ON s.form_id = f.id AND f.form_type = 1
                INNER JOIN revo_products AS p ON f.product_id = p.id
                LEFT JOIN revo_company AS pc ON pc.id = p.company_id
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
                {$this->promoterJoinSql()}
                LEFT JOIN revo_refund_submission AS rs ON rs.id = (
                    SELECT r2.id
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                    ORDER BY r2.id DESC
                    LIMIT 1
                )
                WHERE s.id = :submission_id AND s.user_id = :user_id
                LIMIT 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':submission_id', $submissionId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $this->formatOrderHistoryRow($row) : null;
    }

    private function promoterJoinSql(): string
    {
        return "LEFT JOIN revo_common_ids AS promoter_common ON promoter_common.unique_id = pp.common_id
                LEFT JOIN revo_company AS promoter_company
                    ON promoter_company.id = promoter_common.company_id AND promoter_common.company_id > 0
                LEFT JOIN revo_mediator AS promoter_mediator
                    ON promoter_mediator.id = promoter_common.mediator_id AND promoter_common.mediator_id > 0";
    }

    private function promoterSelectSql(): string
    {
        return "CASE
                    WHEN promoter_common.company_id > 0 THEN promoter_company.company_name
                    WHEN promoter_common.mediator_id > 0 THEN promoter_mediator.mediator_name
                    ELSE ''
                END AS promoted_by_name,
                CASE
                    WHEN promoter_common.company_id > 0 THEN 'company'
                    WHEN promoter_common.mediator_id > 0 THEN 'mediator'
                    ELSE ''
                END AS promoted_by_type";
    }

    private function orderFromSql(): string
    {
        return "FROM {$this->submissionTable} AS s
                INNER JOIN revo_forms AS f ON s.form_id = f.id AND f.form_type = 1
                INNER JOIN revo_products AS p ON f.product_id = p.id
                LEFT JOIN revo_company AS pc ON pc.id = p.company_id
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
                {$this->promoterJoinSql()}
                LEFT JOIN revo_refund_submission AS rs ON rs.id = (
                    SELECT r2.id
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                    ORDER BY r2.id DESC
                    LIMIT 1
                )";
    }

    private function normalizeStatusFilter(string $status): string
    {
        $status = strtolower(trim($status));
        $allowed = ['submitted', 'refund_pending', 'refund_accepted', 'refund_rejected'];
        return in_array($status, $allowed, true) ? $status : '';
    }

    private function statusFilterSql(string $status): string
    {
        return match ($status) {
            'submitted' => 'rs.id IS NULL',
            'refund_pending' => 'rs.id IS NOT NULL AND IFNULL(rs.accept_status, 0) NOT IN (1, 2)',
            'refund_accepted' => 'rs.accept_status = 1',
            'refund_rejected' => 'rs.accept_status = 2',
            default => '',
        };
    }

    private function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($key, $value, $type);
        }
    }

    private function statusSummary(string $from, string $where, array $params): array
    {
        $sql = "SELECT
                    SUM(CASE WHEN rs.id IS NULL THEN 1 ELSE 0 END) AS submitted,
                    SUM(CASE WHEN rs.id IS NOT NULL AND IFNULL(rs.accept_status, 0) NOT IN (1, 2) THEN 1 ELSE 0 END) AS refund_pending,
                    SUM(CASE WHEN rs.accept_status = 1 THEN 1 ELSE 0 END) AS refund_accepted,
                    SUM(CASE WHEN rs.accept_status = 2 THEN 1 ELSE 0 END) AS refund_rejected
                {$from}
                {$where}";
        $stmt = $this->getDb()->prepare($sql);
        $this->bindParams($stmt, $params);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            ['key' => 'submitted', 'label' => 'Submitted', 'count' => (int)($row['submitted'] ?? 0)],
            ['key' => 'refund_pending', 'label' => 'Refund pending', 'count' => (int)($row['refund_pending'] ?? 0)],
            ['key' => 'refund_accepted', 'label' => 'Refund accepted', 'count' => (int)($row['refund_accepted'] ?? 0)],
            ['key' => 'refund_rejected', 'label' => 'Refund rejected', 'count' => (int)($row['refund_rejected'] ?? 0)],
        ];
    }

    private function formatOrderHistoryRow(array $row): array
    {
        $hasRefund = !empty($row['refund_id']);
        $refundAcceptStatus = $hasRefund ? (int)$row['refund_accept_status'] : null;
        $status = $this->resolveOrderStatus($hasRefund, $refundAcceptStatus);

        $productPhoto = (string)($row['product_photo'] ?? '');
        $refundImage = (string)($row['refund_image'] ?? '');
        $imageUrl = $this->submissionImageUrl((string)($row['submission'] ?? ''));

        $productPrice = $this->numericAmount($row['order_amount'] ?? null);
        $lessAmount = $this->numericAmount($row['submission_less'] ?? $row['promote_less'] ?? null);
        $expectedPrice = $productPrice !== null
            ? round($productPrice - ($lessAmount ?? 0), 2)
            : null;

        $formatted = [
            'id' => (int)$row['submission_id'],
            'submission_id' => (int)$row['submission_id'],
            'status' => $status['label'],
            'status_code' => $status['code'],
            'image' => $imageUrl,
            'image_url' => $imageUrl,
            'logo' => $imageUrl,
            'product_id' => (int)$row['product_id'],
            'product_name' => (string)($row['product_name'] ?? ''),
            'company_name' => (string)($row['company_name'] ?? ''),
            'promoted_by' => (string)($row['promoted_by_name'] ?? ''),
            'promoter_type' => (string)($row['promoted_by_type'] ?? ''),
            'submission_channel' => ((string)($row['promoted_by_type'] ?? '') === 'mediator') ? 'Mediator' : 'Direct',
            'created_on' => (string)($row['submission_created_on'] ?? ''),
            'updated_on' => (string)($row['submission_updated_on'] ?? ''),
            'submission' => $row['submission'] ?? null,
            'form_json' => $row['form_json'] ?? '[]',
            'refund_form_json' => $row['refund_form_json'] ?? '[]',
            'product_price' => $productPrice,
            'less' => $lessAmount,
            'expected_price' => $expectedPrice,
            'product' => [
                'id' => (int)$row['product_id'],
                'name' => $row['product_name'],
                'photo' => $productPhoto,
                'photo_url' => $imageUrl !== '' ? $imageUrl : ($productPhoto !== '' ? PRODUCT_UPLOAD_URL . $productPhoto : ''),
                'image' => $imageUrl,
                'image_url' => $imageUrl,
                'status' => (int)$row['product_status'],
                'order_limit' => (int)$row['product_order_limit'],
                'brand_id' => (int)$row['brand_id'],
                'brand_name' => $row['brand_name'],
                'company_name' => (string)($row['company_name'] ?? ''),
                'promoted_by_name' => (string)($row['promoted_by_name'] ?? ''),
                'promoted_by_type' => (string)($row['promoted_by_type'] ?? ''),
            ],
            'form_submission' => [
                'id' => (int)$row['submission_id'],
                'form_id' => (int)$row['form_id'],
                'promote_id' => (int)$row['promote_id'],
                'form_name' => $row['form_name'],
                'form_json' => $row['form_json'] ?? '[]',
                'submission' => $row['submission'],
                'promote_status' => isset($row['promote_status']) ? (int)$row['promote_status'] : 0,
                'promote_common_id' => isset($row['promote_common_id']) ? (int)$row['promote_common_id'] : 0,
                'created_on' => $row['submission_created_on'],
                'updated_on' => $row['submission_updated_on'],
            ],
            'refund_submission' => null,
            'refund_submission_id' => null,
            'refund_remark' => '',
            'refund_image' => '',
            'refund_image_url' => '',
        ];

        if ($hasRefund) {
            $formatted['refund_submission'] = [
                'id' => (int)$row['refund_id'],
                'submission_id' => (int)$row['submission_id'],
                'submission_text' => $row['refund_submission_text'],
                'submission' => $row['refund_submission_text'],
                'accept_status' => $refundAcceptStatus,
                'accept_reject_remark' => $row['refund_remark'],
                'accept_reject_screenshot' => $row['refund_image'],
                'created_on' => $row['refund_created_on'],
                'updated_on' => $row['refund_updated_on'],
            ];
            $formatted['refund_submission_id'] = (int)$row['refund_id'];
            $formatted['refund_submission_count'] = 1;
            $formatted['refund_accept_status'] = $refundAcceptStatus;
            $formatted['refund_accept_reject_remark'] = (string)($row['refund_remark'] ?? '');
            $formatted['refund_remark'] = (string)($row['refund_remark'] ?? '');
            $formatted['refund_image'] = $refundImage;
            $formatted['refund_screenshot'] = $refundImage;
            $formatted['refund_accept_reject_screenshot'] = $refundImage;
            $formatted['refund_image_url'] = $refundImage !== ''
                ? (preg_match('#^https?://#i', $refundImage) ? $refundImage : rtrim(UPLOAD_URL, '/') . '/refunds/' . ltrim($refundImage, '/'))
                : '';
        } else {
            $formatted['refund_submission_count'] = 0;
            $formatted['refund_accept_status'] = null;
        }

        return $formatted;
    }

    private function numericAmount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float)$value;
        }
        $normalized = preg_replace('/[^0-9.\-]/', '', (string)$value);
        if ($normalized === null || $normalized === '' || !is_numeric($normalized)) {
            return null;
        }
        return (float)$normalized;
    }

    private function submissionImageUrl(string $submissionJson): string
    {
        $data = json_decode($submissionJson, true);
        if (!is_array($data)) {
            return '';
        }

        foreach ($data as $key => $field) {
            $key = (string)$key;
            if (!str_starts_with($key, 'image_upload') && !str_contains($key, 'image')) {
                continue;
            }
            $value = is_array($field) ? trim((string)($field['value'] ?? '')) : trim((string)$field);
            if ($value === '') {
                continue;
            }
            if (preg_match('#^https?://#i', $value)) {
                return $value;
            }
            return rtrim(FORM_IMAGE_URL, '/') . '/' . ltrim($value, '/');
        }

        return '';
    }

    private function resolveOrderStatus(bool $hasRefund, ?int $refundAcceptStatus): array
    {
        if (!$hasRefund) {
            return ['label' => 'submitted', 'code' => 0];
        }

        return match ($refundAcceptStatus) {
            1 => ['label' => 'refund_accepted', 'code' => 2],
            2 => ['label' => 'refund_rejected', 'code' => 3],
            default => ['label' => 'refund_pending', 'code' => 1],
        };
    }
}
