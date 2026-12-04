<?php

namespace App\Models;

use App\Core\Model;
use App\Services\GoogleSheetsService;
use PDO;
use PDOException;

class RevoFormSubmission extends Model
{
    private string $table = 'revo_form_submission';
    private int $paginationPerPage = Pagination_Default_Subsmission_Per_Page;

    public function getAllByForm(int $formId): array
    {
        $sql = "SELECT
                    id,
                    form_id,
                    promote_id,
                    submission,
                    order_id,
                    order_amount,
                    reviewer_name,
                    deal_type,
                    `less`,
                    user_id,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                FROM {$this->table}
                WHERE form_id = :form_id
                ORDER BY id ASC";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    
    public function getAllByFormSubmissions(
        int $userId,
        int $company_id,
        int $mediator_id,
        int $promote_id
    ): array {
        return $this->getAllByFormSubmissionsPaginated(
            $userId,
            $company_id,
            $mediator_id,
            $promote_id,
            1,
            9999
        )['data'];
    }

    public function getAllByFormSubmissionsPaginated(
        int $userId,
        int $company_id,
        int $mediator_id,
        int $promote_id,
        int $page = 1,
        int $perPage = Pagination_Default_Subsmission_Per_Page,
        string $orderId = '',
        string $promotedBy = ''
    ): array {
        $page = max(1, $page);
        $perPage = max($this->paginationPerPage, $perPage);
        $offset = ($page - 1) * $perPage;
        $orderId = trim($orderId);
        if (strlen($orderId) > 80) {
            $orderId = substr($orderId, 0, 80);
        }
        $promotedBy = trim($promotedBy);
        if (strlen($promotedBy) > 80) {
            $promotedBy = substr($promotedBy, 0, 80);
        }

        // Access is enforced via product ownership (company) or connection (mediator).
        // Always join the latest refund row so accept/reject targets the active request.
        $refundJoin = "LEFT JOIN revo_refund_submission AS rs
                ON rs.submission_id = s.id
                AND rs.id = (
                    SELECT MAX(r2.id)
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                )";

        if ($company_id != -1) {
            $access_join = "INNER JOIN revo_products_promote AS access_pp ON access_pp.id = s.promote_id
                INNER JOIN revo_products AS access_p ON access_p.id = access_pp.product_id AND access_p.company_id = {$company_id}
                {$refundJoin}";
        } elseif ($mediator_id != -1) {
            $access_join = "INNER JOIN revo_products_promote AS access_pp ON access_pp.id = s.promote_id
                INNER JOIN revo_products AS access_p ON access_p.id = access_pp.product_id
                INNER JOIN revo_connects AS access_c
                    ON access_c.company_id = access_p.company_id
                    AND access_c.mediator_id = {$mediator_id}
                    AND access_c.user_id = -1
                    AND access_c.status = 1
                {$refundJoin}";
        } else {
            $access_join = "INNER JOIN revo_products_promote AS access_pp ON access_pp.id = s.promote_id
                INNER JOIN revo_products AS access_p ON access_p.id = access_pp.product_id
                {$refundJoin}";
        }

        // Company: all promotes for this product (company + mediator).
        // Mediator/user: only the requested promote_id.
        $promoteScope = $company_id != -1
            ? "access_pp.product_id = (
                    SELECT seed_pp.product_id
                    FROM revo_products_promote AS seed_pp
                    WHERE seed_pp.id = :promote_id
                    LIMIT 1
               )"
            : "s.promote_id = :promote_id";

        $fromWhere = "FROM revo_form_submission AS s
                INNER JOIN revo_users AS u ON s.user_id = u.revo_user_id
                INNER JOIN revo_forms AS f ON f.id = s.form_id
                {$access_join}
                LEFT JOIN revo_products_promote AS promoter_pp ON promoter_pp.id = s.promote_id
                LEFT JOIN revo_common_ids AS promoter_ci ON promoter_ci.unique_id = promoter_pp.common_id
                LEFT JOIN revo_company AS promoter_company
                    ON promoter_company.id = promoter_ci.company_id AND promoter_ci.company_id > 0
                LEFT JOIN revo_mediator AS promoter_mediator
                    ON promoter_mediator.id = promoter_ci.mediator_id AND promoter_ci.mediator_id > 0
                WHERE {$promoteScope}";

        if ($orderId !== '') {
            $fromWhere .= " AND LOWER(TRIM(COALESCE(s.order_id, ''))) LIKE :order_id";
        }
        if ($promotedBy !== '') {
            $fromWhere .= " AND LOWER(TRIM(
                CASE
                    WHEN promoter_ci.company_id > 0 THEN COALESCE(NULLIF(promoter_company.company_name, ''), promoter_company.alias, '')
                    WHEN promoter_ci.mediator_id > 0 THEN COALESCE(NULLIF(promoter_mediator.mediator_name, ''), promoter_mediator.alias, '')
                    ELSE ''
                END
            )) LIKE :promoted_by";
        }

        $countSql = "SELECT COUNT(*) AS total {$fromWhere}"; 
        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':promote_id', $promote_id, PDO::PARAM_INT);
        $this->bindOrderIdFilter($countStmt, $orderId);
        $this->bindPromotedByFilter($countStmt, $promotedBy);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                    s.id,
                    s.form_id,
                    s.promote_id,
                    s.user_id,
                    s.submission,
                    (SELECT product_id FROM revo_forms WHERE id = s.form_id LIMIT 1) as product_id,
                    (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) as refund_submission_count,
                    rs.id AS refund_submission_id,
                    rs.submission_text as refund_submission_text,
                    COALESCE(rs.accept_status, 0) as refund_accept_status,
                    COALESCE(rs.accept_reject_remark, '') as refund_accept_reject_remark,
                    COALESCE(rs.accept_reject_screenshot, '') as refund_accept_reject_screenshot,
                    COALESCE((SELECT form_json FROM revo_forms WHERE id = s.form_id AND status = 1 AND form_type = 1 LIMIT 1), '[]') as form_heads,
                    COALESCE((SELECT form_json FROM revo_forms WHERE product_id = (SELECT product_id FROM revo_forms WHERE id = s.form_id LIMIT 1) AND status = 1 AND form_type = 2 LIMIT 1), '[]') as form_submission_heads,
                    s.updated_on,
                    s.updated_by,
                    s.created_on,
                    s.created_by,
                    u.revo_user_name,
                    u.revo_user_email,
                    u.revo_user_phone,
                    CASE
                        WHEN promoter_ci.company_id > 0 THEN COALESCE(NULLIF(promoter_company.company_name, ''), promoter_company.alias, '')
                        WHEN promoter_ci.mediator_id > 0 THEN COALESCE(NULLIF(promoter_mediator.mediator_name, ''), promoter_mediator.alias, '')
                        ELSE ''
                    END AS promoted_by,
                    CASE
                        WHEN promoter_ci.company_id > 0 THEN 'Company'
                        WHEN promoter_ci.mediator_id > 0 THEN 'Mediator'
                        ELSE ''
                    END AS promoter_type,
                    CASE
                        WHEN promoter_ci.mediator_id > 0 THEN 'Via Mediator'
                        WHEN promoter_ci.company_id > 0 THEN 'Direct'
                        ELSE ''
                    END AS submission_channel
                {$fromWhere}

                ORDER BY s.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':promote_id', $promote_id, PDO::PARAM_INT);
        $this->bindOrderIdFilter($stmt, $orderId);
        $this->bindPromotedByFilter($stmt, $promotedBy);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'data' => $data,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    /**
     * Super-admin submissions for one company product (includes rows without promote join).
     *
     * @return array{data:list<array>,counts:array,pagination:array}
     */
    public function getAdminProductSubmissionsPaginated(
        int $companyId,
        int $productId,
        int $page = 1,
        int $perPage = 20,
        string $status = 'all',
        string $search = ''
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $search = trim($search);
        if (strlen($search) > 80) {
            $search = substr($search, 0, 80);
        }

        $allowedStatus = ['all', 'action', 'submitted', 'under_review', 'approved', 'rejected', 'paid'];
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'all';
        }

        $fromWhere = "FROM revo_form_submission AS s
            INNER JOIN revo_forms AS f ON f.id = s.form_id AND f.form_type = 1
            INNER JOIN revo_products AS p ON p.id = f.product_id
            INNER JOIN revo_company AS c ON c.id = p.company_id
            INNER JOIN revo_users AS u ON u.revo_user_id = s.user_id
            LEFT JOIN revo_products_promote AS pp ON pp.id = s.promote_id
            LEFT JOIN revo_common_ids AS promoter_ci ON promoter_ci.unique_id = pp.common_id
            LEFT JOIN revo_company AS promoter_company
                ON promoter_company.id = promoter_ci.company_id AND promoter_ci.company_id > 0
            LEFT JOIN revo_mediator AS promoter_mediator
                ON promoter_mediator.id = promoter_ci.mediator_id AND promoter_ci.mediator_id > 0
            LEFT JOIN revo_refund_submission AS rs
                ON rs.submission_id = s.id
                AND rs.id = (
                    SELECT MAX(r2.id)
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                )
            WHERE p.company_id = :company_id
              AND p.id = :product_id";

        $summarySql = "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN rs.id IS NULL THEN 1 ELSE 0 END) AS submitted,
                SUM(CASE WHEN rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0 THEN 1 ELSE 0 END) AS under_review,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 2 THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 1 THEN 1 ELSE 0 END) AS paid
            {$fromWhere}";
        $summaryStmt = $this->getDb()->prepare($summarySql);
        $summaryStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $summaryStmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $summaryStmt->execute();
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $statusClause = match ($status) {
            'submitted' => ' AND rs.id IS NULL',
            'under_review', 'action' => ' AND rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0',
            'rejected' => ' AND COALESCE(rs.accept_status, 0) = 2',
            'paid' => ' AND COALESCE(rs.accept_status, 0) = 1',
            'approved' => ' AND 1 = 0',
            default => '',
        };
        $searchClause = $search !== ''
            ? ' AND (CAST(s.id AS CHAR) LIKE :q_id OR u.revo_user_name LIKE :q_member OR s.order_id LIKE :q_order OR u.revo_user_email LIKE :q_email)'
            : '';

        $filteredWhere = $fromWhere . $statusClause . $searchClause;
        $countStmt = $this->getDb()->prepare("SELECT COUNT(*) AS total {$filteredWhere}");
        $countStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $countStmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $countStmt->bindValue(':q_id', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':q_member', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':q_order', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':q_email', $like, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                s.id,
                s.form_id,
                s.promote_id,
                s.user_id,
                s.submission,
                s.order_id,
                s.order_amount AS product_price,
                s.`less` AS less,
                f.form_json,
                s.created_on,
                s.updated_on,
                p.id AS product_id,
                p.name AS product_name,
                c.company_name,
                u.revo_user_name,
                u.revo_user_email,
                (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) AS refund_submission_count,
                rs.id AS refund_submission_id,
                rs.submission_text AS refund_submission,
                COALESCE(rs.accept_status, 0) AS refund_accept_status,
                COALESCE(rs.accept_reject_remark, '') AS refund_accept_reject_remark,
                COALESCE(rs.accept_reject_screenshot, '') AS refund_screenshot,
                CASE
                    WHEN rs.id IS NULL THEN 'submitted'
                    WHEN COALESCE(rs.accept_status, 0) = 1 THEN 'paid'
                    WHEN COALESCE(rs.accept_status, 0) = 2 THEN 'rejected'
                    ELSE 'under_review'
                END AS status,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN COALESCE(NULLIF(promoter_company.company_name, ''), promoter_company.alias, '')
                    WHEN promoter_ci.mediator_id > 0 THEN COALESCE(NULLIF(promoter_mediator.mediator_name, ''), promoter_mediator.alias, '')
                    ELSE ''
                END AS promoted_by,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN 'Company'
                    WHEN promoter_ci.mediator_id > 0 THEN 'Mediator'
                    ELSE ''
                END AS promoter_type
            {$filteredWhere}
            ORDER BY COALESCE(s.updated_on, s.created_on) DESC, s.id DESC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':q_id', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_member', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_order', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_email', $like, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'data' => $data,
            'counts' => [
                'submitted' => (int)($summary['submitted'] ?? 0),
                'under_review' => (int)($summary['under_review'] ?? 0),
                'approved' => 0,
                'rejected' => (int)($summary['rejected'] ?? 0),
                'paid' => (int)($summary['paid'] ?? 0),
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    /**
     * All product-form submissions for one company, with refund status.
     */
    public function getCompanySubmissionsPaginated(
        int $companyId,
        int $page = 1,
        int $perPage = 10,
        int $productId = 0,
        string $status = 'all',
        string $search = '',
        int $userId = 0,
        int $submissionId = 0
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $search = trim($search);
        if (strlen($search) > 80) {
            $search = substr($search, 0, 80);
        }
        $submissionId = max(0, $submissionId);

        $allowedStatus = ['all', 'action', 'submitted', 'under_review', 'approved', 'rejected', 'paid'];
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'all';
        }

        $productClause = $productId > 0 ? ' AND p.id = :product_id' : '';
        $userClause = $userId > 0 ? ' AND s.user_id = :user_id' : '';
        $fromWhere = "FROM revo_form_submission AS s
            INNER JOIN revo_forms AS f ON f.id = s.form_id AND f.form_type = 1
            INNER JOIN revo_products AS p ON p.id = f.product_id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
            INNER JOIN revo_company AS c ON c.id = p.company_id
            INNER JOIN revo_users AS u ON u.revo_user_id = s.user_id
            LEFT JOIN revo_common_ids AS promoter_ci ON promoter_ci.unique_id = pp.common_id
            LEFT JOIN revo_company AS promoter_company
                ON promoter_company.id = promoter_ci.company_id AND promoter_ci.company_id > 0
            LEFT JOIN revo_mediator AS promoter_mediator
                ON promoter_mediator.id = promoter_ci.mediator_id AND promoter_ci.mediator_id > 0
            LEFT JOIN revo_refund_submission AS rs
                ON rs.submission_id = s.id
                AND rs.id = (
                    SELECT MAX(r2.id)
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                )
            WHERE p.company_id = :company_id{$productClause}{$userClause}";

        $summarySql = "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN rs.id IS NULL THEN 1 ELSE 0 END) AS submitted,
                SUM(CASE WHEN rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0 THEN 1 ELSE 0 END) AS under_review,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 2 THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 1 THEN 1 ELSE 0 END) AS paid
            {$fromWhere}";
        $summaryStmt = $this->getDb()->prepare($summarySql);
        $this->bindCompanySubmissionFilters($summaryStmt, $companyId, $productId, '', $userId, 0);
        $summaryStmt->execute();
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $statusClause = match ($status) {
            'submitted' => ' AND rs.id IS NULL',
            'under_review', 'action' => ' AND rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0',
            'rejected' => ' AND COALESCE(rs.accept_status, 0) = 2',
            'paid' => ' AND COALESCE(rs.accept_status, 0) = 1',
            'approved' => ' AND 1 = 0',
            default => '',
        };
        $searchClause = $search !== ''
            ? ' AND (CAST(s.id AS CHAR) LIKE :q_id OR u.revo_user_name LIKE :q_member OR p.name LIKE :q_product OR c.company_name LIKE :q_company OR s.order_id LIKE :q_order)'
            : '';
        $idClause = $submissionId > 0 ? ' AND s.id = :submission_id' : '';

        $filteredWhere = $fromWhere . $statusClause . $searchClause . $idClause;
        $countStmt = $this->getDb()->prepare("SELECT COUNT(*) AS total {$filteredWhere}");
        $this->bindCompanySubmissionFilters($countStmt, $companyId, $productId, $search, $userId, $submissionId);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                s.id,
                s.form_id,
                s.promote_id,
                s.user_id,
                s.submission,
                s.order_id,
                s.order_amount AS product_price,
                s.`less` AS less,
                f.form_json,
                s.created_on,
                s.updated_on,
                p.id AS product_id,
                p.name AS product_name,
                c.company_name,
                u.revo_user_name,
                u.revo_user_email,
                (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) AS refund_submission_count,
                rs.id AS refund_submission_id,
                rs.submission_text AS refund_submission,
                COALESCE(rs.accept_status, 0) AS refund_accept_status,
                COALESCE(rs.accept_reject_remark, '') AS refund_accept_reject_remark,
                COALESCE(rs.accept_reject_screenshot, '') AS refund_screenshot,
                (
                    SELECT rf.form_json
                    FROM revo_forms AS rf
                    WHERE rf.product_id = p.id AND rf.form_type = 2 AND rf.status = 1
                    ORDER BY rf.id DESC
                    LIMIT 1
                ) AS refund_form_json,
                CASE
                    WHEN rs.id IS NULL THEN 'submitted'
                    WHEN COALESCE(rs.accept_status, 0) = 1 THEN 'paid'
                    WHEN COALESCE(rs.accept_status, 0) = 2 THEN 'rejected'
                    ELSE 'under_review'
                END AS status,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN COALESCE(NULLIF(promoter_company.company_name, ''), promoter_company.alias, '')
                    WHEN promoter_ci.mediator_id > 0 THEN COALESCE(NULLIF(promoter_mediator.mediator_name, ''), promoter_mediator.alias, '')
                    ELSE ''
                END AS promoted_by,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN 'Company'
                    WHEN promoter_ci.mediator_id > 0 THEN 'Mediator'
                    ELSE ''
                END AS promoter_type,
                CASE
                    WHEN promoter_ci.mediator_id > 0 THEN 'Via Mediator'
                    WHEN promoter_ci.company_id > 0 THEN 'Direct'
                    ELSE ''
                END AS submission_channel
            {$filteredWhere}
            ORDER BY COALESCE(s.updated_on, s.created_on) DESC, s.id DESC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $this->bindCompanySubmissionFilters($stmt, $companyId, $productId, $search, $userId, $submissionId);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($data as &$submissionRow) {
            $price = $this->numericAmount($submissionRow['product_price'] ?? null);
            $less = $this->numericAmount($submissionRow['less'] ?? null);
            $submissionRow['product_price'] = $price;
            $submissionRow['less'] = $less;
            // Refund amount = product amount − less (missing less treated as 0).
            $submissionRow['expected_price'] = $price !== null
                ? round($price - ($less ?? 0), 2)
                : null;
        }
        unset($submissionRow);

        $productsSql = "SELECT DISTINCT p.id, p.name
            FROM revo_products AS p
            INNER JOIN revo_forms AS f ON f.product_id = p.id AND f.form_type = 1
            INNER JOIN revo_form_submission AS s ON s.form_id = f.id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
            WHERE p.company_id = :company_id";
        if ($userId > 0) {
            $productsSql .= ' AND s.user_id = :user_id';
        }
        $productsSql .= ' ORDER BY p.name ASC';
        $productsStmt = $this->getDb()->prepare($productsSql);
        $productsStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($userId > 0) {
            $productsStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        }
        $productsStmt->execute();

        return [
            'data' => $data,
            'products' => $productsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'counts' => [
                'submitted' => (int)($summary['submitted'] ?? 0),
                'under_review' => (int)($summary['under_review'] ?? 0),
                'approved' => 0,
                'rejected' => (int)($summary['rejected'] ?? 0),
                'paid' => (int)($summary['paid'] ?? 0),
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    private function bindCompanySubmissionFilters(
        \PDOStatement $stmt,
        int $companyId,
        int $productId,
        string $search = '',
        int $userId = 0,
        int $submissionId = 0
    ): void {
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($productId > 0) {
            $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        }
        if ($userId > 0) {
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        }
        if ($submissionId > 0) {
            $stmt->bindValue(':submission_id', $submissionId, PDO::PARAM_INT);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':q_id', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_member', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_product', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_company', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_order', $like, PDO::PARAM_STR);
        }
    }

    /**
     * Submissions for one end-user under a company or mediator owner.
     *
     * @return array{user:?array,data:array,products:array,pagination:array}
     */
    public function getUserSubmissionsForOwner(
        string $ownerType,
        int $ownerId,
        int $targetUserId,
        int $page = 1,
        int $perPage = 20,
        int $productId = 0
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $ownerType = $ownerType === 'mediator' ? 'mediator' : 'company';

        $userStmt = $this->getDb()->prepare(
            "SELECT revo_user_id, revo_user_name, revo_user_email, revo_user_phone
             FROM revo_users WHERE revo_user_id = :id LIMIT 1"
        );
        $userStmt->bindValue(':id', $targetUserId, PDO::PARAM_INT);
        $userStmt->execute();
        $user = $userStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $ownerClause = $ownerType === 'company'
            ? 'p.company_id = :owner_id'
            : 'promoter_ci.mediator_id = :owner_id';

        $productClause = $productId > 0 ? ' AND p.id = :product_id' : '';
        $fromWhere = "FROM revo_form_submission AS s
            INNER JOIN revo_forms AS f ON f.id = s.form_id AND f.form_type = 1
            INNER JOIN revo_products AS p ON p.id = f.product_id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
            INNER JOIN revo_company AS c ON c.id = p.company_id
            INNER JOIN revo_users AS u ON u.revo_user_id = s.user_id
            LEFT JOIN revo_common_ids AS promoter_ci ON promoter_ci.unique_id = pp.common_id
            LEFT JOIN revo_company AS promoter_company
                ON promoter_company.id = promoter_ci.company_id AND promoter_ci.company_id > 0
            LEFT JOIN revo_mediator AS promoter_mediator
                ON promoter_mediator.id = promoter_ci.mediator_id AND promoter_ci.mediator_id > 0
            LEFT JOIN revo_refund_submission AS rs
                ON rs.submission_id = s.id
                AND rs.id = (
                    SELECT MAX(r2.id)
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                )
            WHERE {$ownerClause}
              AND s.user_id = :user_id{$productClause}";

        $countStmt = $this->getDb()->prepare("SELECT COUNT(*) AS total {$fromWhere}");
        $this->bindOwnerUserFilters($countStmt, $ownerId, $targetUserId, $productId);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                s.id,
                s.form_id,
                s.promote_id,
                s.user_id,
                s.submission,
                s.order_id,
                s.order_amount AS product_price,
                s.`less` AS less,
                f.form_json,
                s.created_on,
                s.updated_on,
                p.id AS product_id,
                p.name AS product_name,
                c.company_name,
                u.revo_user_name,
                u.revo_user_email,
                u.revo_user_phone,
                (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) AS refund_submission_count,
                COALESCE(rs.accept_status, 0) AS refund_accept_status,
                CASE
                    WHEN rs.id IS NULL THEN 'submitted'
                    WHEN COALESCE(rs.accept_status, 0) = 1 THEN 'paid'
                    WHEN COALESCE(rs.accept_status, 0) = 2 THEN 'rejected'
                    ELSE 'under_review'
                END AS status,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN COALESCE(NULLIF(promoter_company.company_name, ''), promoter_company.alias, '')
                    WHEN promoter_ci.mediator_id > 0 THEN COALESCE(NULLIF(promoter_mediator.mediator_name, ''), promoter_mediator.alias, '')
                    ELSE ''
                END AS promoted_by,
                CASE
                    WHEN promoter_ci.company_id > 0 THEN 'Company'
                    WHEN promoter_ci.mediator_id > 0 THEN 'Mediator'
                    ELSE ''
                END AS promoter_type,
                CASE
                    WHEN promoter_ci.mediator_id > 0 THEN 'Via Mediator'
                    WHEN promoter_ci.company_id > 0 THEN 'Direct'
                    ELSE ''
                END AS submission_channel
            {$fromWhere}
            ORDER BY p.name ASC, COALESCE(s.updated_on, s.created_on) DESC, s.id DESC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $this->bindOwnerUserFilters($stmt, $ownerId, $targetUserId, $productId);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $productsSql = "SELECT DISTINCT p.id, p.name
            FROM revo_products AS p
            INNER JOIN revo_forms AS f ON f.product_id = p.id AND f.form_type = 1
            INNER JOIN revo_form_submission AS s ON s.form_id = f.id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status IN (0, 1, 2)
            LEFT JOIN revo_common_ids AS promoter_ci ON promoter_ci.unique_id = pp.common_id
            WHERE {$ownerClause} AND s.user_id = :user_id
            ORDER BY p.name ASC";
        $productsStmt = $this->getDb()->prepare($productsSql);
        $productsStmt->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $productsStmt->bindValue(':user_id', $targetUserId, PDO::PARAM_INT);
        $productsStmt->execute();

        return [
            'user' => $user,
            'data' => $data,
            'products' => $productsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    private function bindOwnerUserFilters(
        \PDOStatement $stmt,
        int $ownerId,
        int $userId,
        int $productId = 0
    ): void {
        $stmt->bindValue(':owner_id', $ownerId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        if ($productId > 0) {
            $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        }
    }

    private function bindOrderIdFilter(\PDOStatement $stmt, string $orderId): void
    {
        if ($orderId === '') {
            return;
        }
        $like = '%' . addcslashes(strtolower($orderId), '%_\\') . '%';
        $stmt->bindValue(':order_id', $like, PDO::PARAM_STR);
    }

    private function bindPromotedByFilter(\PDOStatement $stmt, string $promotedBy): void
    {
        if ($promotedBy === '') {
            return;
        }
        $like = '%' . addcslashes(strtolower($promotedBy), '%_\\') . '%';
        $stmt->bindValue(':promoted_by', $like, PDO::PARAM_STR);
    }

    public function getAllByMediatorSubmissionsPaginated(
        int $mediatorId,
        int $page = 1,
        int $perPage = 10,
        int $productId = 0,
        string $status = 'all',
        string $search = '',
        int $submissionId = 0
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $search = trim($search);
        if (strlen($search) > 80) {
            $search = substr($search, 0, 80);
        }
        $submissionId = max(0, $submissionId);

        $allowedStatus = ['all', 'action', 'submitted', 'under_review', 'approved', 'rejected', 'paid'];
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'all';
        }

        $productClause = $productId > 0 ? ' AND p.id = :product_id' : '';
        $idClause = $submissionId > 0 ? ' AND s.id = :submission_id' : '';
        // Only this mediator's actively promoted products can be reviewed here.
        $fromWhere = "FROM revo_form_submission AS s
            INNER JOIN revo_forms AS f ON f.id = s.form_id AND f.form_type = 1
            INNER JOIN revo_products AS p ON p.id = f.product_id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status = 1
            INNER JOIN revo_common_ids AS co ON co.unique_id = pp.common_id AND co.mediator_id = :mediator_id AND co.company_id = -1
            INNER JOIN revo_company AS c ON c.id = p.company_id
            INNER JOIN revo_users AS u ON u.revo_user_id = s.user_id
            LEFT JOIN revo_refund_submission AS rs
                ON rs.submission_id = s.id
                AND rs.id = (
                    SELECT MAX(r2.id)
                    FROM revo_refund_submission AS r2
                    WHERE r2.submission_id = s.id
                )
            WHERE 1 = 1{$productClause}{$idClause}";

        $summarySql = "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN rs.id IS NULL THEN 1 ELSE 0 END) AS submitted,
                SUM(CASE WHEN rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0 THEN 1 ELSE 0 END) AS under_review,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 2 THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN COALESCE(rs.accept_status, 0) = 1 THEN 1 ELSE 0 END) AS paid
            {$fromWhere}";
        $summaryStmt = $this->getDb()->prepare($summarySql);
        $this->bindMediatorSubmissionFilters($summaryStmt, $mediatorId, $productId, '', $submissionId);
        $summaryStmt->execute();
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $statusClause = match ($status) {
            'submitted' => ' AND rs.id IS NULL',
            'under_review', 'action' => ' AND rs.id IS NOT NULL AND COALESCE(rs.accept_status, 0) = 0',
            'rejected' => ' AND COALESCE(rs.accept_status, 0) = 2',
            'paid' => ' AND COALESCE(rs.accept_status, 0) = 1',
            'approved' => ' AND 1 = 0',
            default => '',
        };
        $searchClause = $search !== ''
            ? ' AND (CAST(s.id AS CHAR) LIKE :q_id OR u.revo_user_name LIKE :q_member OR p.name LIKE :q_product OR c.company_name LIKE :q_company)'
            : '';

        $filteredWhere = $fromWhere . $statusClause . $searchClause;
        $countStmt = $this->getDb()->prepare("SELECT COUNT(*) AS total {$filteredWhere}");
        $this->bindMediatorSubmissionFilters($countStmt, $mediatorId, $productId, $search, $submissionId);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                s.id,
                s.form_id,
                s.promote_id,
                s.user_id,
                s.submission,
                s.order_id,
                s.order_amount AS product_price,
                s.`less` AS less,
                f.form_json,
                s.created_on,
                s.updated_on,
                p.id AS product_id,
                p.name AS product_name,
                c.company_name,
                u.revo_user_name,
                u.revo_user_email,
                (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) AS refund_submission_count,
                rs.id AS refund_submission_id,
                rs.submission_text AS refund_submission,
                COALESCE(rs.accept_status, 0) AS refund_accept_status,
                COALESCE(rs.accept_reject_remark, '') AS refund_accept_reject_remark,
                COALESCE(rs.accept_reject_screenshot, '') AS refund_screenshot,
                CASE
                    WHEN rs.id IS NULL THEN 'submitted'
                    WHEN COALESCE(rs.accept_status, 0) = 1 THEN 'paid'
                    WHEN COALESCE(rs.accept_status, 0) = 2 THEN 'rejected'
                    ELSE 'under_review'
                END AS status
            {$filteredWhere}
            ORDER BY COALESCE(s.updated_on, s.created_on) DESC, s.id DESC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $this->bindMediatorSubmissionFilters($stmt, $mediatorId, $productId, $search, $submissionId);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($data as &$submissionRow) {
            $price = $this->numericAmount($submissionRow['product_price'] ?? null);
            $less = $this->numericAmount($submissionRow['less'] ?? null);
            $submissionRow['product_price'] = $price;
            $submissionRow['less'] = $less;
            // Refund amount = product amount − less (missing less treated as 0).
            $submissionRow['expected_price'] = $price !== null
                ? round($price - ($less ?? 0), 2)
                : null;
        }
        unset($submissionRow);

        $productsStmt = $this->getDb()->prepare(
            "SELECT DISTINCT p.id, p.name
            FROM revo_products AS p
            INNER JOIN revo_forms AS f ON f.product_id = p.id AND f.form_type = 1
            INNER JOIN revo_form_submission AS s ON s.form_id = f.id
            INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id AND pp.status = 1
            INNER JOIN revo_common_ids AS co ON co.unique_id = pp.common_id AND co.mediator_id = :mediator_id AND co.company_id = -1
            ORDER BY p.name ASC"
        );
        $productsStmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $productsStmt->execute();

        return [
            'data' => $data,
            'products' => $productsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'counts' => [
                'submitted' => (int)($summary['submitted'] ?? 0),
                'under_review' => (int)($summary['under_review'] ?? 0),
                'approved' => 0,
                'rejected' => (int)($summary['rejected'] ?? 0),
                'paid' => (int)($summary['paid'] ?? 0),
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    private function bindMediatorSubmissionFilters(
        \PDOStatement $stmt,
        int $mediatorId,
        int $productId,
        string $search = '',
        int $submissionId = 0
    ): void {
        $stmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        if ($productId > 0) {
            $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        }
        if ($submissionId > 0) {
            $stmt->bindValue(':submission_id', $submissionId, PDO::PARAM_INT);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':q_id', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_member', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_product', $like, PDO::PARAM_STR);
            $stmt->bindValue(':q_company', $like, PDO::PARAM_STR);
        }
    }

    public function getAllByUser(int $userId): array
    {
        $sql = "SELECT
                    id,
                    form_id,
                    promote_id,
                    submission,
                    order_id,
                    order_amount,
                    reviewer_name,
                    deal_type,
                    `less`,
                    user_id,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                FROM {$this->table}
                WHERE user_id = :user_id
                ORDER BY id ASC";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function getById(int $id): ?array
    {
        $sql = "SELECT
                    id,
                    form_id,
                    promote_id,
                    submission,
                    order_id,
                    order_amount,
                    reviewer_name,
                    deal_type,
                    `less`,
                    user_id,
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
        $required = [
            'form_id',
            'promote_id',
            'submission',
            'user_id',
            'created_by',
        ];

        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                return [
                    'status' => false,
                    'error' => 400,
                    'message' => "Field {$field} is required",
                ];
            }
        }

        $now = date('Y-m-d H:i:s');
        $updatedBy = $data['updated_by'] ?? $data['created_by'];
        $fixed = $this->fixedSubmissionColumns((string)$data['submission']);
        $orderId = isset($fixed['order_id']) ? trim((string)$fixed['order_id']) : '';
        if ($orderId === '') {
            return [
                'status' => false,
                'error' => 400,
                'message' => 'Order Id is required',
            ];
        }
        $fixed['order_id'] = $orderId;
        if ($this->orderIdExistsForForm((int)$data['form_id'], $orderId)) {
            return [
                'status' => false,
                'error' => 409,
                'message' => 'A submission with this Order Id already exists',
            ];
        }

        $sql = "INSERT INTO {$this->table} (
                    form_id,
                    promote_id,
                    submission,
                    order_id,
                    order_amount,
                    reviewer_name,
                    deal_type,
                    `less`,
                    user_id,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                ) VALUES (
                    :form_id,
                    :promote_id,
                    :submission,
                    :order_id,
                    :order_amount,
                    :reviewer_name,
                    :deal_type,
                    :less,
                    :user_id,
                    :updated_on,
                    :updated_by,
                    :created_on,
                    :created_by
                )";

        try {
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':form_id', (int)$data['form_id'], PDO::PARAM_INT);
            $stmt->bindValue(':promote_id', (int)$data['promote_id'], PDO::PARAM_INT);
            $stmt->bindValue(':submission', (string)$data['submission'], PDO::PARAM_STR);
            $this->bindNullableString($stmt, ':order_id', $fixed['order_id']);
            $this->bindNullableString($stmt, ':order_amount', $fixed['order_amount']);
            $this->bindNullableString($stmt, ':reviewer_name', $fixed['reviewer_name']);
            $this->bindNullableString($stmt, ':deal_type', $fixed['deal_type']);
            $promoteLess = $this->lessFromPromote((int)$data['promote_id']);
            $this->bindNullableString($stmt, ':less', $promoteLess);
            $stmt->bindValue(':user_id', (int)$data['user_id'], PDO::PARAM_INT);
            $stmt->bindValue(':updated_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':updated_by', (int)$updatedBy, PDO::PARAM_INT);
            $stmt->bindValue(':created_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':created_by', (int)$data['created_by'], PDO::PARAM_INT);
            $stmt->execute();

            $submissionId = (int)$this->getDb()->lastInsertId();
            $this->syncSubmissionToGoogleSheet(
                $submissionId,
                (int)$data['form_id'],
                (string)$data['submission'],
                (int)$data['user_id'],
                $now,
                'form'
            );

            return [
                'status' => true,
                'error' => 201,
                'id' => $submissionId,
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

    /**
     * Company or mediator who promoted this submission.
     *
     * @return array{Promoted By:string,Promoter Type:string}
     */
    public function promoterColumns(int $submissionId): array
    {
        $empty = ['Promoted By' => '', 'Promoter Type' => ''];
        if ($submissionId <= 0) {
            return $empty;
        }

        $sql = "SELECT ci.company_id, ci.mediator_id,
                       c.company_name, c.alias AS company_alias,
                       m.mediator_name, m.alias AS mediator_alias
                FROM revo_form_submission AS s
                INNER JOIN revo_products_promote AS pp ON pp.id = s.promote_id
                LEFT JOIN revo_common_ids AS ci ON ci.unique_id = pp.common_id
                LEFT JOIN revo_company AS c ON c.id = ci.company_id
                LEFT JOIN revo_mediator AS m ON m.id = ci.mediator_id
                WHERE s.id = :id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $submissionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!$row) {
            return $empty;
        }

        $companyId = (int)($row['company_id'] ?? 0);
        if ($companyId === -1) {
            $name = trim((string)($row['mediator_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($row['mediator_alias'] ?? ''));
            }
            return ['Promoted By' => $name, 'Promoter Type' => 'Mediator'];
        }

        $name = trim((string)($row['company_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($row['company_alias'] ?? ''));
        }
        return ['Promoted By' => $name, 'Promoter Type' => $name === '' ? '' : 'Company'];
    }

    /**
     * Sheets that should receive this submission.
     * The promotion used for the entry gets the row.
     * A mediator entry is also copied onto the company promotion sheet.
     *
     * @return list<string>
     */
    public function googleSheetUrlsForSubmission(int $submissionId): array
    {
        if ($submissionId <= 0) {
            return [];
        }

        $sql = "SELECT
                    pp.googlesheet_url AS promote_sheet,
                    company_pp.googlesheet_url AS company_sheet,
                    p.googlesheet_url AS product_sheet,
                    co.company_id AS promoter_company_id
                FROM revo_form_submission AS s
                INNER JOIN revo_forms AS f ON f.id = s.form_id
                INNER JOIN revo_products AS p ON p.id = f.product_id
                LEFT JOIN revo_products_promote AS pp ON pp.id = s.promote_id
                LEFT JOIN revo_common_ids AS co ON co.unique_id = pp.common_id
                LEFT JOIN revo_common_ids AS company_co
                    ON company_co.company_id = p.company_id AND company_co.mediator_id = -1
                LEFT JOIN revo_products_promote AS company_pp
                    ON company_pp.product_id = p.id AND company_pp.common_id = company_co.unique_id
                WHERE s.id = :id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $submissionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $urls = [];
        $productSheet = trim((string)($row['product_sheet'] ?? ''));
        $promoteSheet = trim((string)($row['promote_sheet'] ?? ''));
        $companySheet = trim((string)($row['company_sheet'] ?? ''));
        if ($companySheet === '') {
            $companySheet = $productSheet;
        }

        $isCompanyPromotion = (int)($row['promoter_company_id'] ?? 0) > 0;

        if ($isCompanyPromotion) {
            // Company promote: own sheet, else product sheet from create.
            if ($promoteSheet === '') {
                $promoteSheet = $productSheet;
            }
            if ($promoteSheet !== '') {
                $urls[] = $promoteSheet;
            }
        } else {
            // Mediator promote: always write their own sheet when set.
            // Also copy onto the company sheet (product sheet if company promote has none).
            if ($promoteSheet !== '') {
                $urls[] = $promoteSheet;
            }
            if ($companySheet !== '' && !in_array($companySheet, $urls, true)) {
                $urls[] = $companySheet;
            }
            // If mediator never saved a sheet, still land on the company/product sheet.
            if ($urls === [] && $productSheet !== '') {
                $urls[] = $productSheet;
            }
        }

        return $urls;
    }

    /**
     * Write the promoter onto an existing Google Sheet row.
     */
    public function syncPromoterToGoogleSheet(int $submissionId): void
    {
        try {
            $sheets = new GoogleSheetsService();
            foreach ($this->googleSheetUrlsForSubmission($submissionId) as $sheetUrl) {
                if (!$sheets->isEnabled($sheetUrl)) {
                    continue;
                }
                $result = $sheets->updateRefundByEncodedFormId(
                    $sheets->encodeFormId($submissionId),
                    [],
                    ['columns' => $this->promoterColumns($submissionId)],
                    $sheetUrl
                );
                if (empty($result['status'])) {
                    error_log('Google Sheet promoter update failed: ' . ($result['message'] ?? 'unknown error'));
                }
            }
        } catch (\Throwable $e) {
            error_log('Google Sheet promoter sync failed: ' . $e->getMessage());
        }
    }

    /**
     * Push a submission row to the product's Google Sheet (never blocks DB create).
     */
    /**
     * Write a full copy of a submission to the sheet.
     * Modes: append | fill_empty (new refund) | replace_pending (accept/reject).
     *
     * @param array<string,string> $extraFields
     * @param 'append'|'fill_empty'|'replace_pending' $sheetMode
     */
    public function appendSheetLog(
        int $submissionId,
        array $extraFields = [],
        string $sheetMode = 'append'
    ): void {
        $sql = "SELECT id, form_id, submission, user_id, created_on
                FROM {$this->table}
                WHERE id = :id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $submissionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $this->syncSubmissionToGoogleSheet(
            (int)$row['id'],
            (int)$row['form_id'],
            (string)($row['submission'] ?? ''),
            (int)$row['user_id'],
            (string)($row['created_on'] ?? date('Y-m-d H:i:s')),
            'form',
            $extraFields,
            $sheetMode
        );
    }

    /**
     * @param 'append'|'fill_empty'|'replace_pending' $sheetMode
     */
    private function syncSubmissionToGoogleSheet(
        int $submissionId,
        int $formId,
        string $submissionJson,
        int $userId,
        string $createdOn,
        string $type,
        array $extraFields = [],
        string $sheetMode = 'append'
    ): void {
        try {
            $sheets = new GoogleSheetsService();

            $sheetUrls = $this->googleSheetUrlsForSubmission($submissionId);
            if ($sheetUrls === []) {
                return;
            }

            $formSql = "SELECT f.id, f.form_name, f.form_json, f.form_type
                        FROM revo_forms AS f
                        WHERE f.id = :id
                        LIMIT 1";
            $formStmt = $this->getDb()->prepare($formSql);
            $formStmt->bindValue(':id', $formId, PDO::PARAM_INT);
            $formStmt->execute();
            $form = $formStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $userSql = "SELECT revo_user_name, revo_user_email, revo_user_phone
                        FROM revo_users WHERE revo_user_id = :id LIMIT 1";
            $userStmt = $this->getDb()->prepare($userSql);
            $userStmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $userStmt->execute();
            $user = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            // Less is promote-specific (not a form field). Prefer the stamped submission value.
            $amountSql = "SELECT s.promote_id, s.order_amount, s.`less`,
                                 COALESCE(s.`less`, pp.less, p.less) AS promote_less
                          FROM {$this->table} AS s
                          LEFT JOIN revo_products_promote AS pp ON pp.id = s.promote_id
                          LEFT JOIN revo_products AS p ON p.id = (
                              SELECT f2.product_id FROM revo_forms AS f2 WHERE f2.id = s.form_id LIMIT 1
                          )
                          WHERE s.id = :id
                          LIMIT 1";
            $amountStmt = $this->getDb()->prepare($amountSql);
            $amountStmt->bindValue(':id', $submissionId, PDO::PARAM_INT);
            $amountStmt->execute();
            $amountRow = $amountStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $lessAmount = $this->numericAmount($amountRow['promote_less'] ?? $amountRow['less'] ?? null);
            $lessText = $lessAmount !== null ? (string)$lessAmount : '';

            $heads = $sheets->fieldHeadsFromFormJson((string)($form['form_json'] ?? '[]'));
            $submissionData = $this->decodeJsonMap($submissionJson);
            $fieldValues = [];
            foreach ($heads as $head) {
                $fieldValues[$head['label']] = $this->getFieldValue($submissionData, $head['id']);
            }
            // Fallback: include any submission keys not in form_json
            if (empty($heads)) {
                foreach ($submissionData as $fieldId => $fieldData) {
                    $label = is_array($fieldData)
                        ? (string)($fieldData['label'] ?? $fieldId)
                        : (string)$fieldId;
                    $fieldValues[$label !== '' ? $label : (string)$fieldId] = $this->getFieldValue(
                        $submissionData,
                        (string)$fieldId
                    );
                }
            }

            $productPrice = $this->numericAmount($amountRow['order_amount'] ?? null);
            if ($productPrice === null) {
                foreach ($fieldValues as $label => $value) {
                    $normalized = strtolower(trim((string)$label));
                    if (
                        $normalized === 'order amount'
                        || $normalized === 'order amt'
                        || $normalized === 'product price'
                        || $normalized === 'product amount'
                    ) {
                        $productPrice = $this->numericAmount($value);
                        if ($productPrice !== null) {
                            break;
                        }
                    }
                }
            }
            $productPriceText = $productPrice !== null ? (string)$productPrice : '';
            $expectedRefund = $productPrice !== null
                ? round($productPrice - ($lessAmount ?? 0), 2)
                : null;
            $expectedRefundText = $expectedRefund !== null ? (string)$expectedRefund : '';

            // Always write promote-id Less (overrides any leftover form Less).
            $fieldValues['Less'] = $lessText;
            $fieldValues['Product Price'] = $productPriceText;
            $fieldValues['Expected Refund Amount'] = $expectedRefundText;

            $fieldValues = array_merge(
                $fieldValues,
                (new RevoRefundSubmission($this->getDb()))->defaultBankColumns($userId),
                $extraFields
            );
            // Keep amount columns after extraFields merge.
            $fieldValues['Product Price'] = $productPriceText;
            $fieldValues['Less'] = $lessText;
            $fieldValues['Expected Refund Amount'] = $expectedRefundText;
            unset($fieldValues['Expected price'], $fieldValues['Expected Price']);

            $promoter = $this->promoterColumns($submissionId);

            $payload = [
                'submission_id' => $submissionId,
                'type' => $type,
                'form_id' => $formId,
                'form_name' => (string)($form['form_name'] ?? ''),
                'user_name' => (string)($user['revo_user_name'] ?? ''),
                'user_email' => (string)($user['revo_user_email'] ?? ''),
                'user_phone' => (string)($user['revo_user_phone'] ?? ''),
                'created_on' => $createdOn,
                'promoted_by' => $promoter['Promoted By'],
                'promoter_type' => $promoter['Promoter Type'],
                'product_price' => $productPriceText,
                'less' => $lessText,
                'expected_refund_amount' => $expectedRefundText,
            ];
            foreach ($sheetUrls as $sheetUrl) {
                if (!$sheets->isEnabled($sheetUrl)) {
                    continue;
                }
                $result = ['status' => false, 'message' => 'not attempted'];
                $attempts = 3;
                for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                    if ($sheetMode === 'replace_pending') {
                        $result = $sheets->replacePendingSubmission($payload, $fieldValues, $sheetUrl);
                    } elseif ($sheetMode === 'fill_empty') {
                        $result = $sheets->fillEmptyRefundStatusOrAppend($payload, $fieldValues, $sheetUrl);
                    } else {
                        $result = $sheets->appendSubmission($payload, $fieldValues, $sheetUrl);
                    }
                    if (!empty($result['status'])) {
                        break;
                    }
                    $msg = (string)($result['message'] ?? '');
                    $transient = stripos($msg, 'curl') !== false
                        || stripos($msg, 'resolve host') !== false
                        || stripos($msg, 'timed out') !== false
                        || stripos($msg, 'connection') !== false;
                    if (!$transient || $attempt >= $attempts) {
                        break;
                    }
                    usleep(400000 * $attempt);
                }
                if (empty($result['status'])) {
                    error_log(
                        'Google Sheet submission '
                        . $sheetMode
                        . ' failed for '
                        . $sheetUrl
                        . ': '
                        . ($result['message'] ?? 'unknown error')
                    );
                }
            }
        } catch (\Throwable $e) {
            error_log('Google Sheet submission sync failed: ' . $e->getMessage());
        }
    }

    /**
     * @return bool|array{status:false,error:int,message:string}
     */
    public function update(int $id, array $data)
    {
        $fields = [];
        $params = [':id' => $id];

        $updatable = [
            'form_id',
            'promote_id',
            'submission',
            'updated_by',
        ];

        foreach ($updatable as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = "{$field} = :{$field}";
                $params[":{$field}"] = $data[$field];
            }
        }

        if (array_key_exists('submission', $data)) {
            $fixed = $this->fixedSubmissionColumns((string)$data['submission']);
            $orderId = isset($fixed['order_id']) ? trim((string)$fixed['order_id']) : '';
            if ($orderId === '') {
                return [
                    'status' => false,
                    'error' => 400,
                    'message' => 'Order Id is required',
                ];
            }
            $fixed['order_id'] = $orderId;
            $formId = array_key_exists('form_id', $data)
                ? (int)$data['form_id']
                : (int)($this->getById($id)['form_id'] ?? 0);
            if ($this->orderIdExistsForForm($formId, $orderId, $id)) {
                return [
                    'status' => false,
                    'error' => 409,
                    'message' => 'A submission with this Order Id already exists',
                ];
            }
            foreach ($fixed as $column => $value) {
                $fields[] = "`{$column}` = :fixed_{$column}";
                $params[":fixed_{$column}"] = $value;
            }
        }

        if (empty($fields)) {
            return false;
        }

        $fields[] = "updated_on = :updated_on";
        $params[':updated_on'] = date('Y-m-d H:i:s');

        $sql = "UPDATE {$this->table} SET " . implode(', ', $fields) . " WHERE id = :id";
        try {
            $stmt = $this->getDb()->prepare($sql);
            return $stmt->execute($params);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                return [
                    'status' => false,
                    'error' => 409,
                    'message' => 'A submission with this Order Id already exists',
                ];
            }
            return false;
        }
    }

    public function getAllByUserSubmissions(int $userId, int $promote_id, int $form_type = 1): array
    {
        return $this->getAllByUserSubmissionsPaginated($userId, $promote_id, $form_type, 1, 9999)['data'];
    }

    public function getAllByUserSubmissionsPaginated(
        int $userId,
        int $promote_id,
        int $form_type = 1,
        int $page = 1,
        int $perPage = Pagination_Default_Subsmission_Per_Page
    ): array {
        $page = max(1, $page);
        $perPage = max($this->paginationPerPage, $perPage);
        $offset = ($page - 1) * $perPage;

        $fromWhere = "FROM {$this->table} AS s
                INNER JOIN revo_forms AS f ON s.form_id = f.id
                WHERE s.promote_id = :promote_id
                AND s.user_id = :user_id
                AND f.form_type = :form_type";

        $countSql = "SELECT COUNT(*) AS total {$fromWhere}";
        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':promote_id', $promote_id, PDO::PARAM_INT);
        $countStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $countStmt->bindValue(':form_type', $form_type, PDO::PARAM_INT);
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                    s.id,
                    s.form_id,
                    s.promote_id,
                    s.submission,
                    s.user_id,
                    s.updated_on,
                    s.updated_by,
                    s.created_on,
                    s.created_by,
                    u.revo_user_name,
                    u.revo_user_email,
                    u.revo_user_phone,
                    
                    (SELECT COUNT(*) FROM revo_refund_submission WHERE submission_id = s.id) as refund_submission_count,
                    COALESCE((SELECT form_json FROM revo_forms WHERE id = s.form_id AND status = 1 AND form_type = 1 LIMIT 1), '[]') as form_heads,
                    COALESCE((SELECT form_json FROM revo_forms WHERE product_id = (SELECT product_id FROM revo_forms WHERE id = s.form_id LIMIT 1) AND status = 1 AND form_type = 2 LIMIT 1), '[]') as form_submission_heads,
                    COALESCE(rs.submission_text, '') as refund_submission_text,
                    COALESCE(rs.accept_status, 0) as refund_accept_status,
                    COALESCE(rs.accept_reject_remark, '') as refund_accept_reject_remark,
                    COALESCE(rs.accept_reject_screenshot, '') as refund_accept_reject_screenshot,
                    p.name AS product_name,
                    c.company_name,
                    CASE
                        WHEN rs.id IS NULL THEN 'submitted'
                        WHEN COALESCE(rs.accept_status, 0) = 1 THEN 'paid'
                        WHEN COALESCE(rs.accept_status, 0) = 2 THEN 'rejected'
                        ELSE 'under_review'
                    END AS status
                    
                FROM {$this->table} AS s
                INNER JOIN revo_users AS u ON s.user_id = u.revo_user_id
                INNER JOIN revo_forms AS f ON s.form_id = f.id
                LEFT JOIN revo_products AS p ON p.id = f.product_id
                LEFT JOIN revo_company AS c ON c.id = p.company_id
                LEFT JOIN revo_refund_submission AS rs ON s.id = rs.submission_id
                WHERE s.promote_id = :promote_id
                AND s.user_id = :user_id
                AND f.form_type = :form_type
                ORDER BY s.id ASC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':promote_id', $promote_id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':form_type', $form_type, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'data' => $data,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ],
        ];
    }

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM {$this->table} WHERE id = :id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    public function getByFormIdAndUserId(int $formId, int $userId): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE form_id = :form_id AND user_id = :user_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Submissions for one user on one promote link (company or mediator).
     */
    public function getByFormIdUserIdAndPromoteId(int $formId, int $userId, int $promoteId): array
    {
        $sql = "SELECT * FROM {$this->table}
                WHERE form_id = :form_id AND user_id = :user_id AND promote_id = :promote_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':promote_id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function countByFormIdUserIdAndPromoteId(int $formId, int $userId, int $promoteId): int
    {
        $sql = "SELECT COUNT(*) AS total FROM {$this->table}
                WHERE form_id = :form_id AND user_id = :user_id AND promote_id = :promote_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':promote_id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    }

    public function countByFormId(int $formId): int
    {
        $sql = "SELECT COUNT(*) AS total FROM {$this->table} WHERE form_id = :form_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    }

    public function countByPromoteId(int $promoteId): int
    {
        if ($promoteId <= 0) {
            return 0;
        }
        $sql = "SELECT COUNT(*) AS total FROM {$this->table} WHERE promote_id = :promote_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':promote_id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        return (int)($stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    }

    /**
     * Same Order Id cannot be submitted twice for the same product form.
     * Resubmissions are allowed when the Order Id differs.
     */
    public function orderIdExistsForForm(int $formId, string $orderId, ?int $exceptSubmissionId = null): bool
    {
        $orderId = trim($orderId);
        if ($formId <= 0 || $orderId === '') {
            return false;
        }

        $sql = "SELECT 1 FROM {$this->table}
                WHERE form_id = :form_id AND LOWER(TRIM(order_id)) = LOWER(:order_id)";
        if ($exceptSubmissionId !== null && $exceptSubmissionId > 0) {
            $sql .= ' AND id <> :except_id';
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->bindValue(':order_id', $orderId, PDO::PARAM_STR);
        if ($exceptSubmissionId !== null && $exceptSubmissionId > 0) {
            $stmt->bindValue(':except_id', $exceptSubmissionId, PDO::PARAM_INT);
        }
        $stmt->execute();

        return (bool)$stmt->fetchColumn();
    }


    public function getExcel(int $formId): array
    {
        $formSql = "SELECT id, product_id, form_name, form_json
                FROM revo_forms
                WHERE id = :form_id
                LIMIT 1";
        $formStmt = $this->getDb()->prepare($formSql);
        $formStmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $formStmt->execute();
        $formRow = $formStmt->fetch(PDO::FETCH_ASSOC);
        if (!$formRow) {
            return [
                'status' => false,
                'message' => 'Form not found',
            ];
        }

        $skipTypes = ['heading', 'divider', 'paragraph', 'html', 'section'];
        $fieldHeads = $this->buildFieldHeadsFromFormJson((string)($formRow['form_json'] ?? '[]'), $skipTypes);

        // Get all refund heads from refund form (form_type = 2) for same product
        $refundFieldHeads = [];
        $productId = (int)($formRow['product_id'] ?? 0);
        $refundForm = null;
        if ($productId > 0) {
            $formModel = new RevoForm($this->getDb());
            $refundForm = $formModel->getByProductIdAndFormType($productId, 2);
            if ($refundForm && !empty($refundForm['form_json'])) {
                $refundFieldHeads = $this->buildFieldHeadsFromFormJson(
                    (string)$refundForm['form_json'],
                    $skipTypes
                );
            }
        }

        $sql = "SELECT
                    s.id,
                    s.form_id,
                    s.promote_id,
                    s.submission,
                    s.order_amount,
                    s.`less`,
                    s.user_id,
                    s.created_on,
                    s.updated_on,
                    u.revo_user_name,
                    u.revo_user_email,
                    u.revo_user_phone
                FROM {$this->table} AS s
                LEFT JOIN revo_users AS u ON u.revo_user_id = s.user_id
                WHERE s.form_id = :form_id
                ORDER BY s.id ASC";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':form_id', $formId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (empty($fieldHeads)) {
            $fieldHeads = $this->discoverFieldHeads($rows, 'submission');
        }

        // Fetch refunds by submission_id
        $refundBySubmissionId = [];
        $submissionIds = [];
        foreach ($rows as $row) {
            $sid = (int)($row['id'] ?? 0);
            if ($sid > 0) {
                $submissionIds[] = $sid;
            }
        }

        if (!empty($submissionIds)) {
            $placeholders = [];
            foreach ($submissionIds as $index => $submissionId) {
                $placeholders[] = ":sid_{$index}";
            }
            $inClause = implode(',', $placeholders);

            $refundSql = "SELECT
                        id,
                        submission_id,
                        submission_text,
                        accept_status,
                        accept_reject_remark,
                        accept_reject_screenshot,
                        created_on,
                        updated_on
                    FROM revo_refund_submission
                    WHERE submission_id IN ({$inClause})
                    ORDER BY id ASC";
            $refundStmt = $this->getDb()->prepare($refundSql);
            foreach ($submissionIds as $index => $submissionId) {
                $refundStmt->bindValue(":sid_{$index}", $submissionId, PDO::PARAM_INT);
            }
            $refundStmt->execute();
            foreach ($refundStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $refundRow) {
                $refundBySubmissionId[(int)$refundRow['submission_id']] = $refundRow;
            }
        }

        $dir = defined('EXCEL_UPLOAD_DIR') ? EXCEL_UPLOAD_DIR : (rtrim(UPLOAD_DIR, '/') . '/excels/');
        $dir = rtrim($dir, '/');
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return [
                'status' => false,
                'message' => 'Failed to create excel upload directory',
            ];
        }

        $filename = 'form_' . $formId . '_submissions_' . date('Ymd_His') . '.csv';
        $filepath = $dir . '/' . $filename;

        $handle = fopen($filepath, 'w');
        if ($handle === false) {
            return [
                'status' => false,
                'message' => 'Failed to create CSV file',
            ];
        }

        // UTF-8 BOM so Excel opens CSV as a table correctly
        fwrite($handle, "\xEF\xBB\xBF");

        // Same column order as GoogleSheetsService::META_HEADERS, then form fields,
        // then bank columns, then refund fields appended the way the sheet does.
        $sheets = new GoogleSheetsService();
        $formName = (string)($formRow['form_name'] ?? '');
        $metaHeaders = [
            'Form ID',
            'Form Name',
            'User Name',
            'User Email',
            'User Phone',
            'Created On',
            'Promoted By',
            'Promoter Type',
            'Product Price',
            'Less',
            'Expected Refund Amount',
        ];
        $bankHeaders = [
            'Bank Name',
            'Bank Account No',
            'Bank Holder Name',
            'Bank IFSC',
            'UPI',
            'UPI Display Name',
        ];
        $submissionHeaders = array_map(static fn(array $h) => $h['label'], $fieldHeads);
        $refundValueHeaders = array_map(static fn(array $h) => 'Refund: ' . $h['label'], $refundFieldHeads);
        $refundMetaHeaders = [
            'Refund Status',
            'Refund Remark',
            'Refund Screenshot',
            'Refund Created On',
            'Logged On',
        ];
        $headers = array_merge($metaHeaders, $submissionHeaders, $bankHeaders, $refundValueHeaders, $refundMetaHeaders);
        fputcsv($handle, $headers);

        $refundModel = new RevoRefundSubmission($this->getDb());
        foreach ($rows as $row) {
            $submissionId = (int)($row['id'] ?? 0);
            $submissionData = $this->decodeJsonMap((string)($row['submission'] ?? ''));
            $refund = $refundBySubmissionId[$submissionId] ?? null;
            $hasRefund = is_array($refund);
            $refundData = $hasRefund
                ? $this->decodeJsonMap((string)($refund['submission_text'] ?? ''))
                : [];
            $promoter = $this->promoterColumns($submissionId);
            $bank = $refundModel->defaultBankColumns((int)($row['user_id'] ?? 0));

            $productPrice = $this->numericAmount($row['order_amount'] ?? $row['product_price'] ?? null);
            $lessAmount = $this->numericAmount($row['less'] ?? null);
            $expectedRefund = $productPrice !== null
                ? round($productPrice - ($lessAmount ?? 0), 2)
                : null;

            $csvRow = [
                $sheets->encodeFormId($submissionId),
                $formName,
                (string)($row['revo_user_name'] ?? ''),
                (string)($row['revo_user_email'] ?? ''),
                (string)($row['revo_user_phone'] ?? ''),
                (string)($row['created_on'] ?? ''),
                $promoter['Promoted By'],
                $promoter['Promoter Type'],
                $productPrice !== null ? (string)$productPrice : '',
                $lessAmount !== null ? (string)$lessAmount : '',
                $expectedRefund !== null ? (string)$expectedRefund : '',
            ];

            foreach ($fieldHeads as $fieldHead) {
                $csvRow[] = $this->getFieldValue($submissionData, $fieldHead['id']);
            }

            foreach ($bankHeaders as $bankHeader) {
                $csvRow[] = (string)($bank[$bankHeader] ?? '');
            }

            foreach ($refundFieldHeads as $fieldHead) {
                $csvRow[] = $this->getFieldValue($refundData, $fieldHead['id']);
            }

            $screenshotUrl = '';
            $refundStatus = '';
            $refundRemark = '';
            $refundCreatedOn = '';
            $loggedOn = '';
            if ($hasRefund) {
                $screenshot = (string)($refund['accept_reject_screenshot'] ?? '');
                if ($screenshot !== '') {
                    if (preg_match('#^https?://#i', $screenshot)) {
                        $screenshotUrl = $screenshot;
                    } else {
                        $screenshotUrl = rtrim(UPLOAD_URL, '/') . '/refunds/' . ltrim($screenshot, '/');
                    }
                }
                $status = (int)($refund['accept_status'] ?? 0);
                $refundStatus = $status === 1 ? 'Accepted' : ($status === 2 ? 'Rejected' : 'Pending');
                $refundRemark = (string)($refund['accept_reject_remark'] ?? '');
                $refundCreatedOn = (string)($refund['created_on'] ?? '');
                if ($status === 1 || $status === 2) {
                    $loggedOn = (string)($refund['updated_on'] ?? '');
                    if ($loggedOn === '') {
                        $loggedOn = $refundCreatedOn;
                    }
                }
            }

            $csvRow[] = $refundStatus;
            $csvRow[] = $refundRemark;
            $csvRow[] = $screenshotUrl;
            $csvRow[] = $refundCreatedOn;
            $csvRow[] = $loggedOn;

            fputcsv($handle, $csvRow);
        }
        fclose($handle);

        return [
            'status' => true,
            'filename' => $filename,
            'path' => $filepath,
            'url' => rtrim(UPLOAD_URL, '/') . '/excels/' . $filename
            // 'count' => count($rows),
            // 'headers' => $headers,
            // 'refund_form_id' => $refundForm['id'] ?? null,
        ];
    }

    private function buildFieldHeadsFromFormJson(string $formJson, array $skipTypes): array
    {
        $formFields = json_decode($formJson, true);
        if (!is_array($formFields)) {
            return [];
        }

        $fieldHeads = [];
        foreach ($formFields as $field) {
            if (!is_array($field) || empty($field['id'])) {
                continue;
            }
            $type = strtolower((string)($field['type'] ?? ''));
            if (in_array($type, $skipTypes, true)) {
                continue;
            }
            $label = trim((string)($field['label'] ?? ''));
            if ($label === '') {
                $label = (string)$field['id'];
            }
            $fieldHeads[] = [
                'id' => (string)$field['id'],
                'label' => $label,
            ];
        }
        return $fieldHeads;
    }

    private function discoverFieldHeads(array $rows, string $column): array
    {
        $seen = [];
        $fieldHeads = [];
        foreach ($rows as $row) {
            $decoded = $this->decodeJsonMap((string)($row[$column] ?? ''));
            foreach ($decoded as $fieldId => $fieldData) {
                if (isset($seen[$fieldId])) {
                    continue;
                }
                $label = is_array($fieldData)
                    ? (string)($fieldData['label'] ?? $fieldId)
                    : (string)$fieldId;
                $seen[$fieldId] = true;
                $fieldHeads[] = [
                    'id' => (string)$fieldId,
                    'label' => $label !== '' ? $label : (string)$fieldId,
                ];
            }
        }
        return $fieldHeads;
    }

    /**
     * Columns for the mandatory product-form fields, pulled out of submission JSON.
     *
     * @return array{order_id:?string,order_amount:?string,reviewer_name:?string,deal_type:?string,less:?string}
     */
    private function fixedSubmissionColumns(string $submissionJson): array
    {
        $data = $this->decodeJsonMap($submissionJson);

        return [
            'order_id' => $this->matchFixedValue($data, ['fixed_order_id'], static function (string $label): bool {
                return str_contains($label, 'order id');
            }),
            'order_amount' => $this->matchFixedValue($data, ['fixed_order_amount'], static function (string $label): bool {
                return str_contains($label, 'order amount') || str_contains($label, 'order amt');
            }),
            'reviewer_name' => $this->matchFixedValue($data, ['fixed_reviewer_name'], static function (string $label): bool {
                return str_contains($label, 'reviewer name');
            }),
            'deal_type' => $this->matchFixedValue($data, ['fixed_deal_type'], static function (string $label): bool {
                return str_contains($label, 'deal type');
            }),
            'less' => $this->matchFixedValue($data, ['fixed_less'], static function (string $label): bool {
                return $label === 'less';
            }),
        ];
    }

    private function matchFixedValue(array $data, array $ids, callable $labelMatch): ?string
    {
        foreach ($ids as $id) {
            if (!array_key_exists($id, $data)) {
                continue;
            }
            $value = trim($this->getFieldValue($data, $id));
            return $value === '' ? null : $value;
        }

        foreach ($data as $fieldId => $fieldData) {
            $label = is_array($fieldData) ? (string)($fieldData['label'] ?? '') : '';
            $normalized = strtolower(trim((string)preg_replace('/[_-]+/', ' ', $label)));
            $normalized = trim((string)preg_replace('/\s+/', ' ', $normalized));
            if ($normalized === '' || !$labelMatch($normalized)) {
                continue;
            }
            $value = trim($this->getFieldValue($data, (string)$fieldId));
            return $value === '' ? null : $value;
        }

        return null;
    }

    private function lessFromPromote(int $promoteId): ?string
    {
        if ($promoteId <= 0) {
            return null;
        }
        // Prefer this promote's own less; only fall back when that promote has none.
        $sql = "SELECT COALESCE(pp.less, (
                    SELECT company_pp.less
                    FROM revo_products_promote AS company_pp
                    INNER JOIN revo_common_ids AS company_co
                        ON company_co.unique_id = company_pp.common_id
                        AND company_co.company_id = p.company_id
                        AND company_co.mediator_id = -1
                    WHERE company_pp.product_id = pp.product_id
                      AND company_pp.less IS NOT NULL
                    ORDER BY company_pp.id DESC
                    LIMIT 1
                ), p.less) AS less
                FROM revo_products_promote AS pp
                INNER JOIN revo_products AS p ON p.id = pp.product_id
                WHERE pp.id = :id
                LIMIT 1";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['less'] === null || $row['less'] === '') {
            return null;
        }
        return (string)$row['less'];
    }

    private function bindNullableString(\PDOStatement $stmt, string $name, ?string $value): void
    {
        if ($value === null || $value === '') {
            $stmt->bindValue($name, null, PDO::PARAM_NULL);
            return;
        }
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    private function numericAmount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', (string)$value);
        if ($clean === '' || !is_numeric($clean)) {
            return null;
        }
        return (float)$clean;
    }

    private function decodeJsonMap(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function getFieldValue(array $data, string $fieldId): string
    {
        if (!array_key_exists($fieldId, $data)) {
            return '';
        }

        $fieldValue = $data[$fieldId];
        if (is_array($fieldValue)) {
            $value = $fieldValue['value'] ?? '';
            if (is_array($value)) {
                return implode(', ', array_map('strval', $value));
            }
            return is_scalar($value) || $value === null ? (string)$value : json_encode($value);
        }

        return is_scalar($fieldValue) || $fieldValue === null ? (string)$fieldValue : json_encode($fieldValue);
    }

    private function formatRefundStatus(?int $status): string
    {
        if ($status === null) {
            return 'No Refund';
        }

        return match ($status) {
            1 => 'Accepted',
            2 => 'Rejected',
            default => 'Pending',
        };
    }

}
