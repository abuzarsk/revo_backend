<?php

namespace App\Models;

use App\Core\Model;
use PDO;
use PDOException;

class RevoProduct extends Model
{
    private string $table = 'revo_products';
    private int $paginationPerPage = Pagination_Default_Per_Page;

    public function getAllByCompany(int $companyId): array
    {
        return $this->getAllByCompanyPaginated($companyId, 1, 9999)['data'];
    }

    public function getAllByCompanyPaginated(
        int $companyId,
        int $page = 1,
        int $perPage = Pagination_Default_Per_Page,
        ?int $brand_id = null,
        ?int $has_submission = null,
        ?int $has_refund = null
    ): array {
        $page = max(1, $page);
        $perPage = max($this->paginationPerPage, $perPage);
        $offset = ($page - 1) * $perPage;

        $brandClause = '';
        if ($brand_id !== null) {
            $brandClause = ' AND p.brand_id = :brand_id';
        }

        $has_submissionClause = '';
        if ($has_submission === 1) {
            $has_submissionClause = " AND (
                SELECT COUNT(*)
                FROM revo_form_submission
                WHERE form_id = pf.id
                AND promote_id = COALESCE(pp.id, 0)
            ) > 0";
        } elseif ($has_submission === 0) {
            $has_submissionClause = " AND (
                SELECT COUNT(*)
                FROM revo_form_submission
                WHERE form_id = pf.id
                AND promote_id = COALESCE(pp.id, 0)
            ) = 0";
        }

        $has_refundClause = '';
        if ($has_refund === 1) {
            $has_refundClause = " AND (
                SELECT COUNT(*)
                FROM revo_refund_submission AS res
                INNER JOIN revo_form_submission AS s1 ON s1.id = res.submission_id
                WHERE s1.form_id = pf.id
                AND s1.promote_id = COALESCE(pp.id, 0)
            ) > 0";
        } elseif ($has_refund === 0) {
            $has_refundClause = " AND (
                SELECT COUNT(*)
                FROM revo_refund_submission AS res
                INNER JOIN revo_form_submission AS s1 ON s1.id = res.submission_id
                WHERE s1.form_id = pf.id
                AND s1.promote_id = COALESCE(pp.id, 0)
            ) = 0";
        }

        // Ensure company common_id exists so promote joins can resolve.
        (new RevoCommonId($this->getDb()))->ensureForCompany($companyId);

        $countSql = "SELECT COUNT(DISTINCT p.id) AS total
                FROM {$this->table} AS p
                LEFT JOIN revo_forms AS pf ON p.id = pf.product_id AND pf.form_type = 1
                LEFT JOIN revo_common_ids AS c
                    ON p.company_id = c.company_id
                    AND c.mediator_id = -1
                LEFT JOIN revo_products_promote AS pp
                    ON p.id = pp.product_id
                    AND pp.common_id = c.unique_id
                WHERE p.company_id = :company_id
                AND pf.id IS NOT NULL
                {$brandClause}
                {$has_submissionClause}
                {$has_refundClause}";

        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($brand_id !== null) {
            $countStmt->bindValue(':brand_id', $brand_id, PDO::PARAM_INT);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = $this->getCompanyProductsSelectSql($brandClause, $has_submissionClause, $has_refundClause) . "
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($brand_id !== null) {
            $stmt->bindValue(':brand_id', $brand_id, PDO::PARAM_INT);
        }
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
     * Super-admin company catalog with promotion filter + name search.
     *
     * @return array{data:list<array>,pagination:array{page:int,per_page:int,total:int,total_pages:int}}
     */
    public function getAdminCompanyProductsPaginated(
        int $companyId,
        int $page = 1,
        int $perPage = 20,
        string $promotion = 'all',
        string $search = ''
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $promotion = in_array($promotion, ['all', 'promoted', 'not_promoted', 'demoted'], true)
            ? $promotion
            : 'all';
        $search = trim($search);

        $promotionClause = match ($promotion) {
            'promoted' => ' AND (p.status = 1 OR COALESCE(pp.status, 0) = 1)',
            'demoted' => ' AND NOT (p.status = 1 OR COALESCE(pp.status, 0) = 1)
                AND (p.status = 2 OR COALESCE(pp.status, 0) = 2 OR COALESCE(pp.id, 0) > 0)',
            'not_promoted' => ' AND NOT (p.status = 1 OR COALESCE(pp.status, 0) = 1)
                AND p.status != 2
                AND COALESCE(pp.status, 0) != 2
                AND COALESCE(pp.id, 0) = 0',
            default => '',
        };
        $searchClause = $search !== ''
            ? ' AND (p.name LIKE :search OR COALESCE(b.brand_name, \'\') LIKE :search_brand)'
            : '';

        $fromWhere = "FROM {$this->table} AS p
                LEFT JOIN revo_brands AS b ON p.brand_id = b.id
                LEFT JOIN revo_forms AS pf ON p.id = pf.product_id AND pf.form_type = 1
                INNER JOIN revo_common_ids AS c
                    ON p.company_id = c.company_id
                    AND c.mediator_id = -1
                LEFT JOIN revo_products_promote AS pp
                    ON p.id = pp.product_id
                    AND pp.common_id = c.unique_id
                WHERE p.company_id = :company_id
                {$promotionClause}
                {$searchClause}";

        $countSql = "SELECT COUNT(DISTINCT p.id) AS total {$fromWhere}";
        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $countStmt->bindValue(':search', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':search_brand', $like, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                p.id AS id,
                p.company_id AS company_id,
                p.brand_id AS brand_id,
                p.name AS name,
                p.product_link AS product_link,
                b.brand_name AS brand_name,
                p.photo AS photo,
                p.status AS status,
                COALESCE(pp.id, 0) AS promote_id,
                COALESCE(pp.status, 0) AS promote_status,
                pf.id AS form_id,
                (
                    SELECT COUNT(*)
                    FROM revo_form_submission
                    WHERE form_id = pf.id
                    AND promote_id = COALESCE(pp.id, 0)
                ) AS submission_count,
                (
                    SELECT COUNT(*)
                    FROM revo_refund_submission AS rs
                    INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                    WHERE fs.form_id = pf.id
                    AND fs.promote_id = COALESCE(pp.id, 0)
                ) AS refund_submission_count,
                p.created_on AS created_on,
                p.updated_on AS updated_on
            {$fromWhere}
            ORDER BY p.id ASC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':search', $like, PDO::PARAM_STR);
            $stmt->bindValue(':search_brand', $like, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $data = array_map(function (array $product): array {
            $productStatus = (int)($product['status'] ?? 0);
            $promoteStatus = (int)($product['promote_status'] ?? 0);
            $promoteId = (int)($product['promote_id'] ?? 0);
            $isPromoted = $productStatus === 1 || $promoteStatus === 1;
            $isExplicitDemote = $productStatus === 2 || $promoteStatus === 2;
            $wasPromotedThenOff = $promoteId > 0 && !$isPromoted;

            if ($isPromoted) {
                $product['promotion_state'] = 'promoted';
                $product['promotion_label'] = 'Promoted';
            } elseif ($isExplicitDemote || $wasPromotedThenOff) {
                $product['promotion_state'] = 'demoted';
                $product['promotion_label'] = 'Demoted';
            } else {
                $product['promotion_state'] = 'not_promoted';
                $product['promotion_label'] = 'Not promoted';
            }
            return $product;
        }, $rows);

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
     * @return array{total:int,promoted:int,not_promoted:int,demoted:int}
     */
    public function getAdminCompanyProductCounts(int $companyId): array
    {
        $products = $this->getAllByCompany($companyId);
        $promoted = 0;
        $notPromoted = 0;
        $demoted = 0;
        foreach ($products as $product) {
            $productStatus = (int)($product['status'] ?? 0);
            $promoteStatus = (int)($product['promote_status'] ?? 0);
            $promoteId = (int)($product['promote_id'] ?? 0);
            $isPromoted = $productStatus === 1 || $promoteStatus === 1;
            $isExplicitDemote = $productStatus === 2 || $promoteStatus === 2;
            $wasPromotedThenOff = $promoteId > 0 && !$isPromoted;
            if ($isPromoted) {
                $promoted++;
            } elseif ($isExplicitDemote || $wasPromotedThenOff) {
                $demoted++;
            } else {
                $notPromoted++;
            }
        }

        return [
            'total' => count($products),
            'promoted' => $promoted,
            'not_promoted' => $notPromoted,
            'demoted' => $demoted,
        ];
    }

    /**
     * Super-admin: products available to a mediator (connected company catalog),
     * with optional promotion filter based on the mediator's own promote row.
     */
    public function getAdminMediatorProductsPaginated(
        int $mediatorId,
        int $page = 1,
        int $perPage = 20,
        string $promotion = 'all',
        string $search = ''
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $promotion = in_array($promotion, ['all', 'promoted', 'not_promoted', 'demoted'], true)
            ? $promotion
            : 'all';
        $search = trim($search);

        $promotionClause = match ($promotion) {
            'promoted' => ' AND COALESCE(pp.status, 0) = 1',
            'demoted' => ' AND (COALESCE(pp.status, 0) = 2 OR (COALESCE(pp.id, 0) > 0 AND COALESCE(pp.status, 0) != 1))',
            'not_promoted' => ' AND COALESCE(pp.id, 0) = 0',
            default => '',
        };
        $searchClause = $search !== ''
            ? ' AND (p.name LIKE :search OR COALESCE(b.brand_name, \'\') LIKE :search_brand OR COALESCE(product_company.company_name, \'\') LIKE :search_company)'
            : '';

        $fromWhere = "FROM {$this->table} AS p
                INNER JOIN revo_connects AS c
                    ON c.company_id = p.company_id
                    AND c.mediator_id = :promote_mediator_id
                    AND c.user_id = -1
                    AND c.status = 1
                LEFT JOIN revo_brands AS b ON p.brand_id = b.id
                LEFT JOIN revo_company AS product_company ON product_company.id = p.company_id
                LEFT JOIN revo_forms AS pf ON p.id = pf.product_id AND pf.form_type = 1 AND pf.status = 1
                LEFT JOIN revo_common_ids AS co
                    ON co.mediator_id = :mediator_id
                    AND co.company_id = -1
                LEFT JOIN revo_products_promote AS pp
                    ON pp.product_id = p.id
                    AND pp.common_id = co.unique_id
                WHERE p.status = 1
                {$promotionClause}
                {$searchClause}";

        $countSql = "SELECT COUNT(DISTINCT p.id) AS total {$fromWhere}";
        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $countStmt->bindValue(':promote_mediator_id', $mediatorId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $countStmt->bindValue(':search', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':search_brand', $like, PDO::PARAM_STR);
            $countStmt->bindValue(':search_company', $like, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT
                p.id AS id,
                p.company_id AS company_id,
                p.brand_id AS brand_id,
                p.name AS name,
                p.product_link AS product_link,
                b.brand_name AS brand_name,
                product_company.company_name AS company_name,
                p.photo AS photo,
                p.status AS status,
                COALESCE(pp.id, 0) AS promote_id,
                COALESCE(pp.status, 0) AS promote_status,
                pf.id AS form_id,
                (
                    SELECT COUNT(*)
                    FROM revo_form_submission
                    WHERE form_id = pf.id
                    AND promote_id = COALESCE(pp.id, 0)
                ) AS submission_count,
                (
                    SELECT COUNT(*)
                    FROM revo_refund_submission AS rs
                    INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                    WHERE fs.form_id = pf.id
                    AND fs.promote_id = COALESCE(pp.id, 0)
                ) AS refund_submission_count,
                p.created_on AS created_on,
                p.updated_on AS updated_on
            {$fromWhere}
            ORDER BY p.id DESC
            LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $stmt->bindValue(':promote_mediator_id', $mediatorId, PDO::PARAM_INT);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':search', $like, PDO::PARAM_STR);
            $stmt->bindValue(':search_brand', $like, PDO::PARAM_STR);
            $stmt->bindValue(':search_company', $like, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $data = array_map(function (array $product): array {
            $promoteStatus = (int)($product['promote_status'] ?? 0);
            $promoteId = (int)($product['promote_id'] ?? 0);
            if ($promoteStatus === 1) {
                $product['promotion_state'] = 'promoted';
                $product['promotion_label'] = 'Promoted';
            } elseif ($promoteStatus === 2 || $promoteId > 0) {
                $product['promotion_state'] = 'demoted';
                $product['promotion_label'] = 'Demoted';
            } else {
                $product['promotion_state'] = 'not_promoted';
                $product['promotion_label'] = 'Not promoted';
            }
            return $product;
        }, $rows);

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
     * @return array{total:int,promoted:int,not_promoted:int,demoted:int}
     */
    public function getAdminMediatorProductCounts(int $mediatorId): array
    {
        $all = $this->getAdminMediatorProductsPaginated($mediatorId, 1, 9999, 'all', '');
        $promoted = 0;
        $notPromoted = 0;
        $demoted = 0;
        foreach ($all['data'] as $product) {
            $state = $product['promotion_state'] ?? 'not_promoted';
            if ($state === 'promoted') {
                $promoted++;
            } elseif ($state === 'demoted') {
                $demoted++;
            } else {
                $notPromoted++;
            }
        }

        return [
            'total' => count($all['data']),
            'promoted' => $promoted,
            'not_promoted' => $notPromoted,
            'demoted' => $demoted,
        ];
    }

    private function getCompanyProductsSelectSql(
        string $brandClause = '',
        string $has_submissionClause = '',
        string $has_refundClause = ''
    ): string {
        return "SELECT 
    p.id AS id,
    p.company_id AS company_id,
    p.brand_id AS brand_id,
    p.name AS name,
    p.product_link AS product_link,
    b.brand_name AS brand_name,
    p.photo AS photo,
    p.order_limit AS order_limit,
    p.is_multiple_submission_by_one AS is_multiple_submission_by_one,
    p.max_submission_by_one AS max_submission_by_one,
    p.default_completed_order AS default_completed_order,
    p.less AS less,
    COALESCE(p.googlesheet_url, '') AS googlesheet_url,
    COALESCE(pp.googlesheet_url, '') AS promote_googlesheet_url,
    p.status AS status,
    pf.status AS form_status,
    p.id AS product_id,
    COALESCE(pp.id, 0) AS promote_id,
    c.unique_id AS common_id,

    pf.id AS form_id,

    ( 
        SELECT COUNT(*) 
        FROM revo_form_submission 
        WHERE form_id = pf.id
    ) AS submission_count,


    ( 
        SELECT COUNT(*) FROM `revo_refund_submission` AS rs 
        INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id 
        WHERE fs.form_id=pf.id
    ) AS refund_submission_count,


    COALESCE(pp.status, 0) AS promote_status,
    pp.less AS promote_less,

    (SELECT id FROM revo_forms WHERE product_id=p.id AND form_type = 2) AS refund_form_id,

    pf.form_name AS form_name,
    pf.form_json AS form_json,
    pf.status AS form_status,
    pf.form_type AS form_type,
    
    p.updated_on AS updated_on,
    p.updated_by AS updated_by,
    p.created_on AS created_on,
    p.created_by AS created_by

FROM {$this->table} AS p

LEFT JOIN revo_brands AS b 
    ON p.brand_id = b.id

LEFT JOIN revo_forms AS pf 
    ON p.id = pf.product_id AND pf.form_type = 1

LEFT JOIN revo_common_ids AS c 
    ON p.company_id = c.company_id 
    AND c.mediator_id = -1

LEFT JOIN revo_products_promote AS pp 
    ON p.id = pp.product_id 
    AND pp.common_id = c.unique_id

WHERE p.company_id = :company_id AND pf.id IS NOT NULL
{$brandClause}
{$has_submissionClause}
{$has_refundClause}

ORDER BY p.id DESC";
    }

    /**
     * Lightweight product lookup for admin company detail/history pages.
     */
    public function getAdminCompanyProduct(int $companyId, int $productId): ?array
    {
        $sql = "SELECT
                    p.id,
                    p.company_id,
                    p.brand_id,
                    p.name,
                    p.product_link,
                    p.photo,
                    p.status AS product_status,
                    p.status,
                    COALESCE(b.brand_name, '') AS brand_name,
                    COALESCE(pp.id, 0) AS promote_id,
                    COALESCE(pp.status, 0) AS promote_status,
                    pf.id AS form_id,
                    (
                        SELECT COUNT(*)
                        FROM revo_form_submission
                        WHERE form_id = pf.id
                        AND promote_id = COALESCE(pp.id, 0)
                    ) AS submission_count,
                    (
                        SELECT COUNT(*)
                        FROM revo_refund_submission AS rs
                        INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                        WHERE fs.form_id = pf.id
                        AND fs.promote_id = COALESCE(pp.id, 0)
                    ) AS refund_submission_count
                FROM {$this->table} AS p
                LEFT JOIN revo_brands AS b ON b.id = p.brand_id
                LEFT JOIN revo_forms AS pf ON pf.product_id = p.id AND pf.form_type = 1
                LEFT JOIN revo_common_ids AS c
                    ON c.company_id = p.company_id
                    AND c.mediator_id = -1
                LEFT JOIN revo_products_promote AS pp
                    ON pp.product_id = p.id
                    AND pp.common_id = c.unique_id
                WHERE p.id = :product_id
                  AND p.company_id = :company_id
                LIMIT 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    public function getById(int $id): ?array
    {
        $sql = "SELECT 
                p.*,
                b.brand_name,
                pf.id as form_id,
                rf.id as refund_form_id,
                pf.form_name,
                pf.form_json,
                rf.form_json as refund_form_json,
                pf.status,
                rf.status as refund_form_status,
                pf.form_type,
                pf.status as form_status,
                pp.id as promote_id,
                pp.status as promote_status,
                COALESCE(pp.less, p.less) as promote_less,
                pp.googlesheet_url as promote_googlesheet_url,
                c.unique_id as common_id,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = pf.id) as submission_count,
                (SELECT COUNT(*) FROM revo_refund_submission AS rs
                    INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                    WHERE fs.form_id = pf.id) as refund_submission_count
                FROM {$this->table} AS p
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                LEFT JOIN revo_forms AS pf ON p.id = pf.product_id AND pf.form_type = 1
                LEFT JOIN revo_forms AS rf ON p.id = rf.product_id AND rf.form_type = 2
                INNER JOIN revo_common_ids AS c ON p.company_id = c.company_id AND c.mediator_id = -1
                LEFT JOIN revo_products_promote AS pp ON p.id = pp.product_id AND pp.common_id = c.unique_id
                WHERE p.id = :id
                LIMIT 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Company product detail: show promote sheet, or the sheet saved on the product at create.
        return $row !== false ? $this->withPromoteSheet($row, true) : null;
    }

    public function create(array $data): array
    {
        $required = [
            'company_id',
            'brand_id',
            'name',
            
            'order_limit',
            'is_multiple_submission_by_one',
            'max_submission_by_one',
            'default_completed_order',
            'product_link',
            'less',
            'created_by',
        ];

        // print_r($data);
        // exit();

        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                return [
                    'status' => false,
                    'error' => 400,
                    'message' => "Field {$field} is required",
                ];
            }
        }

        if (!is_numeric($data['less']) || (float)$data['less'] < 0) {
            return [
                'status' => false,
                'error' => 400,
                'message' => 'Less amount must be a non-negative number',
            ];
        }
        $less = round((float)$data['less'], 2);

        $now = date('Y-m-d H:i:s');
        $updatedBy = $data['updated_by'] ?? $data['created_by'];

        $sql = "INSERT INTO {$this->table} (
                    company_id,
                    brand_id,
                    name,
                    photo,
                    order_limit,
                    is_multiple_submission_by_one,
                    max_submission_by_one,
                    default_completed_order,
                    googlesheet_url,
                    product_link,
                    less,
                    status,
                    updated_on,
                    updated_by,
                    created_on,
                    created_by
                ) VALUES (
                    :company_id,
                    :brand_id,
                    :name,
                    :photo,
                    :order_limit,
                    :is_multiple_submission_by_one,
                    :max_submission_by_one,
                    :default_completed_order,
                    :googlesheet_url,
                    :product_link,
                    :less,
                    :status,
                    :updated_on,
                    :updated_by,
                    :created_on,
                    :created_by
                )";

        try {
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':company_id', (int)$data['company_id'], PDO::PARAM_INT);
            $stmt->bindValue(':brand_id', (int)$data['brand_id'], PDO::PARAM_INT);
            $stmt->bindValue(':name', $data['name'], PDO::PARAM_STR);
            $stmt->bindValue(':photo', $data['photo'], PDO::PARAM_STR);
            $stmt->bindValue(':order_limit', (int)$data['order_limit'], PDO::PARAM_INT);
            $stmt->bindValue(':is_multiple_submission_by_one', (int)$data['is_multiple_submission_by_one'], PDO::PARAM_INT);
            $stmt->bindValue(':max_submission_by_one', (int)$data['max_submission_by_one'], PDO::PARAM_INT);
            $stmt->bindValue(':default_completed_order', (int)$data['default_completed_order'], PDO::PARAM_INT);
            $stmt->bindValue(':googlesheet_url', (string)($data['googlesheet_url'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':product_link', trim((string)$data['product_link']), PDO::PARAM_STR);
            $stmt->bindValue(':less', $less);
            $stmt->bindValue(':status', 0, PDO::PARAM_INT);
            $stmt->bindValue(':updated_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':updated_by', (int)$updatedBy, PDO::PARAM_INT);
            $stmt->bindValue(':created_on', $now, PDO::PARAM_STR);
            $stmt->bindValue(':created_by', (int)$data['created_by'], PDO::PARAM_INT);

            $stmt->execute();


            //insert into revo_product_forms
            $productId = (int)$this->getDb()->lastInsertId();

            //Create a from
            $formModel = new RevoForm($this->getDb());
            //$form_json='[{"id":"heading_1771845504726_rgp2f","type":"heading","label":"'.$data['name'].'","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"divider_1771845505549_1v755","type":"divider","label":"","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"email_1771845507537_ltv2y","type":"email","label":"Email","placeholder":"Enter email","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1771846070925_lg0y8","type":"text","label":"ORDER ID ( copy paste from app)","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1771846084131_w43ra","type":"text","label":"REVIEWER NAME[profile name]","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1771846106348_cl7yh","type":"text","label":"ORDER AMT","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"dropdown_1771846143094_8kkml","type":"dropdown","label":"DEAL TYPE","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{},"options":["Review","Rating","Only Order"]}]';

            $form_json = '[{"id":"heading_1771845504726_rgp2f","type":"heading","label":"'.$data['name'].'","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"divider_1771845505549_1v755","type":"divider","label":"","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1771846070925_lg0y8","type":"text","label":"ORDER ID ( copy paste from app)","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1771846106348_cl7yh","type":"text","label":"ORDER AMT","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"dropdown_1771846143094_8kkml","type":"dropdown","label":"DEAL TYPE","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{},"options":["Review","Rating","Only Order"]},{"id":"text_1771846084131_w43ra","type":"text","label":"REVIEWER NAME[profile name]","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"image_upload_1785841152009_hr9qh","type":"image_upload","label":"Image Upload","placeholder":"Choose an image","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}}]';

            $form =$formModel->create([
                'product_id' => $productId,
                'form_name' => $data['name'],
                'form_json' => $form_json,
                'created_by' => (int)$data['created_by'],
                'status' => 1, // auto-publish Product Form
                'form_type' => 1,
            ]);


            //$refundJson = '[{"id":"heading_1778394501139_mqjdg","type":"heading","label":"Refund Form","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"divider_1778394542838_lcvyb","type":"divider","label":"","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1778394545588_hv6lt","type":"text","label":"ORDER ID (dont type order id copy paste only)","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142330183_4dmcy","type":"text","label":"REVIEWER NAME","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142338324_ss95n","type":"text","label":"ORDER AMT","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142787280_k7his","type":"text","label":"REVIEW LINK","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142806796_fyi47","type":"text","label":"LESS","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142819788_88itz","type":"text","label":"UPI ID","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142832312_tjsid","type":"text","label":"MEDIATOR NAME","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}}]';
            $refundJson = '[{"id":"heading_1778394501139_mqjdg","type":"heading","label":"Refund Form","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"divider_1778394542838_lcvyb","type":"divider","label":"","required":false,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}},{"id":"text_1780142787280_k7his","type":"text","label":"REVIEW LINK","placeholder":"Enter text","required":true,"helperText":"","styles":{"fontSize":14,"color":"#111827","textAlign":"left"},"validation":{},"logic":{}}]';
            $form =$formModel->create([
                'product_id' => $productId,
                'form_name' => "Refund ".$data['name'],
                'form_json' => $refundJson,
                'created_by' => (int)$data['created_by'],
                'status' => 1, // auto-publish Refund Form
                'form_type' => 2,
            ]);

//            print_r($form);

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

    public function update(int $id, array $data): bool
    {
        $fields = [];
        $params = [':id' => $id];

        $updatable = [
            'brand_id',
            'name',
            'photo',
            'order_limit',
            'is_multiple_submission_by_one',
            'max_submission_by_one',
            'default_completed_order',
            'googlesheet_url',
            'product_link',
            'less',
            'status',
            'updated_by',
        ];

        foreach ($updatable as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = "{$field} = :{$field}";
                if ($field === 'less') {
                    $params[":{$field}"] = round((float)$data[$field], 2);
                } else {
                    $params[":{$field}"] = $data[$field];
                }
            }
        }

        if (empty($fields)) {
            return false;
        }

        $fields[] = "updated_on = :updated_on";
        $params[':updated_on'] = date('Y-m-d H:i:s');
        $params[':company_id'] = (int)$data['company_id'];
        $params[':id'] = (int)$data['id'];
        $sql = "UPDATE {$this->table} SET " . implode(', ', $fields) . " WHERE id = :id AND company_id = :company_id";

        $stmt = $this->getDb()->prepare($sql);
        //$stmt->bindValue(':company_id', (int)$data['company_id'], PDO::PARAM_INT);
        //$stmt->bindValue(':id', (int)$data['id'], PDO::PARAM_INT);
        return $stmt->execute($params);
    }

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM {$this->table} WHERE id = :id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }
    

    public function promoteDemoteProduct(int $id, int $companyId, int $status, ?float $less = null): bool
    {
        $sql = "UPDATE {$this->table} SET status = :status WHERE id = :id AND company_id = :company_id";
        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_INT);
        $updated = $stmt->execute();
        if (!$updated) {
            return false;
        }

        //get common_id from revo_common_ids where company_id = $companyId
        $commonIdModel = new RevoCommonId($this->getDb());
        $commonId = $commonIdModel->ensureForCompany($companyId);
        if (!$commonId || !isset($commonId['unique_id'])) {
            return false;
        }
        $common_id = $commonId['unique_id'];
        

        $createdBy = $companyId;

        //Insert into revo_products_promote
        $promoteProductModel = new RevoProductPromote($this->getDb());
        $payload = [
            'product_id' => $id,
            'common_id' => $common_id,
            'status' => $status,
            'updated_by' => $createdBy,
            'created_by' => $createdBy,
        ];
        if ($less !== null) {
            $payload['less'] = $less;
        }
        $promoteProduct = $promoteProductModel->create($payload);
        return is_array($promoteProduct) ? (bool)($promoteProduct['status'] ?? false) : (bool)$promoteProduct;
    }

    public function getMediatorProducts(int $mediatorId): array
    {
        return $this->getMediatorProductsPaginated($mediatorId, 1, 9999)['data'];
    }


    public function getPromoteIdByProductId(int $id, int $userId, int $roleId): ?array
    {

        if ($roleId == 4) {

            $sqlUserConnections = "SELECT * FROM revo_connects WHERE user_id=:user_id AND status=1";
            $stmt = $this->getDb()->prepare($sqlUserConnections);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $userConnections= $stmt->fetchAll(PDO::FETCH_ASSOC) ?: null;

            $commonIds = [];
            foreach($userConnections as $userConnection){
                if($userConnection['company_id'] != -1){
                    $commonIdSql = "SELECT unique_id FROM revo_common_ids WHERE company_id=:company_id";
                    $commonstmt = $this->getDb()->prepare($commonIdSql);
                    $commonstmt->bindValue(':company_id', $userConnection['company_id'], PDO::PARAM_INT);
                    $commonstmt->execute();
                    $commonId = $commonstmt->fetch(PDO::FETCH_ASSOC) ?: null;
                    if($commonId){
                        $commonIds[] = $commonId['unique_id'];
                    }
                }else if($userConnection['mediator_id'] != -1){
                    $commonIdSql = "SELECT unique_id FROM revo_common_ids WHERE mediator_id=:mediator_id";
                    $commonstmt = $this->getDb()->prepare($commonIdSql);
                    $commonstmt->bindValue(':mediator_id', $userConnection['mediator_id'], PDO::PARAM_INT);
                    $commonstmt->execute();
                    $commonId = $commonstmt->fetch(PDO::FETCH_ASSOC) ?: null;
                    if($commonId){
                        $commonIds[] = $commonId['unique_id'];
                    }
                }

            }
            // print_r($userConnections);
            // print_r($commonIds);

            $sql = "
            SELECT pp.id as promote_id 
            FROM `revo_products_promote` as pp 
            WHERE pp.product_id=:id AND pp.common_id IN (".implode(',', $commonIds).") AND pp.status=1
            ";
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
//            exit();
        }else{
            $sql = "
                SELECT pp.id as promote_id 
                FROM `revo_products_promote` as pp 
                INNER JOIN revo_company as m ON m.revo_user_id=:user_id
                INNER JOIN revo_common_ids as ci ON ci.company_id=m.id
                WHERE pp.product_id=:id AND ci.unique_id=pp.common_id AND pp.status=1
            ";
            if($roleId == 3){
                $sql = "
                SELECT pp.id as promote_id 
                FROM `revo_products_promote` as pp 
                INNER JOIN revo_mediator as m ON m.revo_user_id=:user_id
                INNER JOIN revo_common_ids as ci ON ci.mediator_id=m.id
                WHERE pp.product_id=:id AND ci.unique_id=pp.common_id AND pp.status=1
            ";
            }

            
            $stmt = $this->getDb()->prepare($sql);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

    }

    public function getProductByIdAndUserIdAndRole(int $id, int $mediatorId, int $userId, int $role): ?array
    {

        $sql = "SELECT 
                p.*,
                b.brand_name,
                f.id as form_id,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id AND promote_id = pp.id) as submission_count,
                pp.id as promote_id,
                pp.less as promote_less,
                pp.status as promote_status
                FROM {$this->table} AS p
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                INNER JOIN revo_forms AS f ON p.id = f.product_id AND f.form_type = 1 AND f.status = 1
                INNER JOIN revo_common_ids AS co ON co.mediator_id = :mediator_id AND co.company_id = -1
                INNER JOIN revo_products_promote AS pp ON p.id = pp.product_id AND pp.common_id = co.unique_id
                INNER JOIN revo_connects AS c ON p.company_id = c.company_id AND c.mediator_id = :promote_mediator_id AND c.user_id = -1 AND c.status = 1
                WHERE p.id = :id";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $stmt->bindValue(':promote_mediator_id', $mediatorId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getMediatorProductsPaginated(
        int $mediatorId,
        int $page = 1,
        int $perPage = Pagination_Default_Per_Page,
        int $brand_id = null,
        int $has_submission = null,
        int $has_refund = null,
        int $companyId = 0
    ): array {
        $page = max(1, $page);
        $perPage = max($this->paginationPerPage, $perPage);
        $offset = ($page - 1) * $perPage;
        $brand_id = $brand_id ?? null;
        $brandClause = "";
        if($brand_id!=null){
            $brandClause = " AND p.brand_id = $brand_id";
        }
        $companyClause = $companyId > 0 ? ' AND p.company_id = :company_id' : '';

        $has_submissionClause = "";
        if($has_submission!==null && $has_submission===1){
            $has_submissionClause = " AND (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id AND promote_id = COALESCE(pp.id, 0)) > 0";
        }else if($has_submission!==null && $has_submission===0){
            $has_submissionClause = " AND (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id AND promote_id = COALESCE(pp.id, 0)) = 0";
        }
        $has_refundClause = "";
        if($has_refund!==null && $has_refund===1){
            $has_refundClause = " AND (SELECT COUNT(res.id) FROM `revo_refund_submission` res  
                inner join revo_form_submission s1 ON s1.id=res.submission_id 
                WHERE s1.form_id=f.id AND s1.promote_id = COALESCE(pp.id, 0)) > 0";
        }else if($has_refund!==null && $has_refund===0){
            $has_refundClause = " AND (SELECT COUNT(res.id) FROM `revo_refund_submission` res  
                inner join revo_form_submission s1 ON s1.id=res.submission_id 
                WHERE s1.form_id=f.id AND s1.promote_id = COALESCE(pp.id, 0)) = 0";
        }

        // Mediator list: products promoted by a connected company only.
        // Mediator's own promote row is optional (for Less / sheet / promote controls).
        $fromWhere = "FROM revo_products p
                INNER JOIN revo_connects c
                    ON c.company_id = p.company_id
                    AND c.mediator_id = :promote_mediator_id
                    AND c.user_id = -1
                    AND c.status = 1
                INNER JOIN revo_brands b ON p.brand_id = b.id
                LEFT JOIN revo_company AS product_company ON product_company.id = p.company_id
                INNER JOIN revo_forms f ON p.id = f.product_id AND f.status = 1 AND f.form_type = 1
                INNER JOIN revo_common_ids AS company_co
                    ON company_co.company_id = p.company_id
                    AND company_co.mediator_id = -1
                INNER JOIN revo_products_promote AS company_pp
                    ON company_pp.product_id = p.id
                    AND company_pp.common_id = company_co.unique_id
                    AND company_pp.status = 1
                LEFT JOIN revo_common_ids co
                    ON co.mediator_id = :mediator_id
                    AND co.company_id = -1
                LEFT JOIN revo_products_promote pp
                    ON pp.product_id = p.id
                    AND pp.common_id = co.unique_id
                WHERE p.status = 1
                {$brandClause}
                {$companyClause}
                {$has_submissionClause}
                {$has_refundClause}";

        $countSql = "SELECT COUNT(DISTINCT p.id) AS total {$fromWhere}";
        $countStmt = $this->getDb()->prepare($countSql);
        $countStmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $countStmt->bindValue(':promote_mediator_id', $mediatorId, PDO::PARAM_INT);
        if ($companyId > 0) {
            $countStmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT p.id,
                p.company_id,
                p.brand_id,
                p.name,
                p.photo,
                p.order_limit,
                p.is_multiple_submission_by_one,
                p.max_submission_by_one,
                p.default_completed_order,
                p.googlesheet_url,
                p.product_link,
                p.less,
                p.status,
                p.updated_on,
                p.updated_by,
                p.created_on,
                p.created_by,
                b.brand_name,
                product_company.company_name AS promoted_by_name,
                f.form_name,
                f.form_json,
                f.status AS form_status,
                pp.id as promote_id,
                COALESCE(pp.status, 0) as promote_status,
                pp.less as promote_less,
                pp.googlesheet_url as promote_googlesheet_url,
                COALESCE(company_pp.less, p.less) as company_less,
                company_pp.id as company_promote_id,
                p.id as product_id,
                co.unique_id as common_id,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id AND promote_id = COALESCE(pp.id, 0)) as submission_count,
                (SELECT COUNT(res.id) FROM `revo_refund_submission` res
                    INNER JOIN revo_form_submission s1 ON s1.id = res.submission_id
                    WHERE s1.form_id = f.id AND s1.promote_id = COALESCE(pp.id, 0)) as refund_submission_count,
                (SELECT COUNT(res.id) FROM `revo_refund_submission` res
                    INNER JOIN revo_form_submission s1 ON s1.id = res.submission_id
                    WHERE s1.form_id = f.id
                      AND s1.promote_id = COALESCE(pp.id, 0)
                      AND COALESCE(res.accept_status, 0) = 1) as paid_refund_count
                {$fromWhere}
                ORDER BY p.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':mediator_id', $mediatorId, PDO::PARAM_INT);
        $stmt->bindValue(':promote_mediator_id', $mediatorId, PDO::PARAM_INT);
        if ($companyId > 0) {
            $stmt->bindValue(':company_id', $companyId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($data as &$item) {
            if (isset($item['form_json'])) {
                $item['form_json'] = RevoForm::stripBreadcrumb((string)$item['form_json']);
            }
            $item = $this->withPromoteSheet($item);
        }
        unset($item);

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
    
    private function promoterJoinSql(string $commonAlias): string
    {
        return "LEFT JOIN revo_company AS promoter_company
                    ON promoter_company.id = {$commonAlias}.company_id AND {$commonAlias}.company_id > 0
                LEFT JOIN revo_mediator AS promoter_mediator
                    ON promoter_mediator.id = {$commonAlias}.mediator_id AND {$commonAlias}.mediator_id > 0";
    }

    private function promoterSelectSql(string $commonAlias): string
    {
        return "CASE
                    WHEN {$commonAlias}.company_id > 0 THEN promoter_company.company_name
                    WHEN {$commonAlias}.mediator_id > 0 THEN promoter_mediator.mediator_name
                    ELSE ''
                END AS promoted_by_name,
                CASE
                    WHEN {$commonAlias}.company_id > 0 THEN 'company'
                    WHEN {$commonAlias}.mediator_id > 0 THEN 'mediator'
                    ELSE ''
                END AS promoted_by_type";
    }

    public function getUserProducts(int $userId): array
    {
        $result = $this->getUserProductsPaginated($userId, 1, 9999);
        if ($result === false) {
            return false;
        }
        return $result['data'];
    }

    /**
     * @return array{data: array, pagination: array}|false
     */
    public function getUserProductsPaginated(int $userId, int $page = 1, int $perPage = Pagination_Default_Per_Page)
    {
        $page = max(1, $page);
        $perPage = max($this->paginationPerPage, $perPage);
        $offset = ($page - 1) * $perPage;

        $commonIds = $this->resolveUserCommonIds($userId);
        if ($commonIds === false) {
            return false;
        }

        if (empty($commonIds)) {
            return [
                'data' => [],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'total_pages' => 0,
                ],
            ];
        }

        $inPlaceholders = [];
        foreach ($commonIds as $index => $commonId) {
            $inPlaceholders[] = ":common_id_{$index}";
        }
        $inClause = implode(',', $inPlaceholders);

        $fromWhere = "FROM `revo_products_promote` as pp
                INNER JOIN revo_common_ids as co ON pp.common_id = co.unique_id
                INNER JOIN revo_products AS p ON p.id = pp.product_id
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                INNER JOIN revo_forms AS f ON p.id = f.product_id
                LEFT JOIN revo_company AS promoter_company ON promoter_company.id = co.company_id AND co.company_id > 0
                LEFT JOIN revo_mediator AS promoter_mediator ON promoter_mediator.id = co.mediator_id AND co.mediator_id > 0
                WHERE f.form_type = 1 AND p.status IN (0, 1) AND pp.status = 1 AND co.unique_id IN ({$inClause})";

        $countSql = "SELECT COUNT(*) AS total 
                {$fromWhere}
                ";
        $countStmt = $this->getDb()->prepare($countSql);
        foreach ($commonIds as $index => $commonId) {
            $countStmt->bindValue(":common_id_{$index}", $commonId, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

    

        $sql = "SELECT p.*, b.brand_name, f.form_name, f.form_json,
                pp.status as promote_status, pp.id as promote_id, pp.common_id as common_id,
                COALESCE(pp.less, (
                    SELECT company_pp.less
                    FROM revo_products_promote AS company_pp
                    INNER JOIN revo_common_ids AS company_co
                        ON company_co.unique_id = company_pp.common_id
                        AND company_co.company_id = p.company_id
                        AND company_co.mediator_id = -1
                    WHERE company_pp.product_id = p.id
                      AND company_pp.less IS NOT NULL
                    ORDER BY company_pp.id DESC
                    LIMIT 1
                ), p.less) AS promote_less,
                p.id as product_id,
                CASE
                    WHEN co.mediator_id > 0 THEN promoter_mediator.mediator_name
                    WHEN co.company_id > 0 THEN promoter_company.company_name
                    ELSE ''
                END AS promoter_name,
                CASE
                    WHEN co.mediator_id > 0 THEN 'mediator'
                    WHEN co.company_id > 0 THEN 'company'
                    ELSE ''
                END AS promoter_type,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id) as submission_count,
                (SELECT COUNT(*) FROM revo_form_submission
                    WHERE form_id = f.id AND user_id = :user_id AND promote_id = pp.id) as user_submission_count,
                (SELECT COUNT(res.id) FROM revo_refund_submission res
                    INNER JOIN revo_form_submission s1 ON s1.id = res.submission_id
                    WHERE s1.form_id = f.id AND s1.promote_id = pp.id) as refund_submission_count
                {$fromWhere} 
                ORDER BY p.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        foreach ($commonIds as $index => $commonId) {
            $stmt->bindValue(":common_id_{$index}", $commonId, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];


        foreach ($data as &$item) {
            $promoterType = (string)($item['promoter_type'] ?? '');
            $promoterName = (string)($item['promoter_name'] ?? '');
            unset($item['promoter_type'], $item['promoter_name']);
            $item['promoted_by_name'] = ($promoterType !== '' && $promoterName !== '')
                ? ['type' => $promoterType, 'name' => $promoterName]
                : null;
            if (isset($item['form_json'])) {
                $item['form_json'] = RevoForm::stripBreadcrumb((string)$item['form_json']);
            }
        }
        unset($item);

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
     * @return array<int, string>|false
     */
    private function resolveUserCommonIds(int $userId)
    {
        $connectModel = new RevoConnect($this->getDb());
        $userConnections = $connectModel->getUserConnections($userId);

        $commonIds = [];
        $commonIdModel = new RevoCommonId($this->getDb());

        foreach ($userConnections as $connection) {
            $companyId = $connection['company_id'];
            $mediatorId = $connection['mediator_id'];

            if ($companyId != -1) {
                $commonId = $commonIdModel->getByCompanyId($companyId);
            } elseif ($mediatorId != -1) {
                $commonId = $commonIdModel->getByMediatorId($mediatorId);
            } else {
                continue;
            }

            if (!$commonId || !isset($commonId['unique_id'])) {
                return false;
            }
            $commonIds[] = $commonId['unique_id'];
        }

        return $commonIds;
    }

    public function getByPromoteId(int $promoteId): ?array
    {
       $sql = "SELECT p.*,b.brand_name,f.form_name, f.form_json,
                pp.id as promote_id,
                pp.status as promote_status,
                pp.googlesheet_url as promote_googlesheet_url,
                co.mediator_id as promote_mediator_id,
                pp.less AS promote_less,
                COALESCE((
                    SELECT company_pp.less
                    FROM revo_products_promote AS company_pp
                    INNER JOIN revo_common_ids AS company_co
                        ON company_co.unique_id = company_pp.common_id
                        AND company_co.company_id = p.company_id
                        AND company_co.mediator_id = -1
                    WHERE company_pp.product_id = p.id
                      AND company_pp.less IS NOT NULL
                    ORDER BY company_pp.id DESC
                    LIMIT 1
                ), p.less) AS company_less,
                {$this->promoterSelectSql('co')},
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id) as submission_count,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id) as total_submission_count
                FROM `revo_products_promote` AS pp 
                INNER JOIN revo_products AS p ON pp.product_id=p.id 
                INNER JOIN revo_brands AS b ON p.brand_id=b.id
                INNER JOIN revo_forms AS f ON p.id=f.product_id
                INNER JOIN revo_common_ids AS co ON pp.common_id = co.unique_id
                {$this->promoterJoinSql('co')}
                WHERE pp.id=:promote_id AND p.status IN (0, 1) AND pp.status IN (0, 1, 2) AND f.status=1 AND f.form_type = 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':promote_id', $promoteId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (isset($row['form_json'])) {
            $row['form_json'] = RevoForm::stripBreadcrumb((string)$row['form_json']);
        }
        // Company promote can fall back to product sheet; mediator promote shows only their sheet.
        $isCompanyPromote = (int)($row['promote_mediator_id'] ?? 0) === -1;
        $mediatorId = (int)($row['promote_mediator_id'] ?? 0);
        unset($row['promote_mediator_id']);
        if ($isCompanyPromote && ($row['promote_less'] === null || $row['promote_less'] === '')) {
            $row['promote_less'] = $row['company_less'] ?? $row['less'] ?? null;
        }

        // Same promoter company/mediator shape as form fill API (logo + role).
        if ($isCompanyPromote) {
            $companyId = (int)($row['company_id'] ?? 0);
            if ($companyId > 0) {
                $companyStmt = $this->getDb()->prepare(
                    'SELECT company_name, logo AS company_image, alias AS company_alias FROM revo_company WHERE id = :id LIMIT 1'
                );
                $companyStmt->bindValue(':id', $companyId, PDO::PARAM_INT);
                $companyStmt->execute();
                $company = $companyStmt->fetch(PDO::FETCH_ASSOC);
                if ($company) {
                    $row['company'] = $company;
                }
            }
            $row['role'] = 2;
        } elseif ($mediatorId > 0) {
            $mediatorStmt = $this->getDb()->prepare(
                'SELECT mediator_name AS company_name, profile_pic AS company_image, alias AS company_alias FROM revo_mediator WHERE id = :id LIMIT 1'
            );
            $mediatorStmt->bindValue(':id', $mediatorId, PDO::PARAM_INT);
            $mediatorStmt->execute();
            $mediator = $mediatorStmt->fetch(PDO::FETCH_ASSOC);
            if ($mediator) {
                $row['company'] = $mediator;
            }
            $row['role'] = 3;
        }

        $promoterType = strtolower(trim((string)($row['promoted_by_type'] ?? '')));
        $promoterName = trim((string)($row['promoted_by_name'] ?? ''));
        $row['promoted_by_name'] = ($promoterType !== '' && $promoterName !== '')
            ? ['type' => $promoterType, 'name' => $promoterName]
            : null;

        return $this->withPromoteSheet($row, $isCompanyPromote);
    }   

    public function getMediatorByPromoteId(int $productId,int $mediatorId): ?array{
        // Same visibility rules as mediator list: connected company + company-promoted product.
        // Mediator common_id / promote row are optional until the mediator promotes.
        $sql = "SELECT srci.unique_id,
                spp.id as promote_id,
                COALESCE(spp.status, 0) as promote_status,
                spp.less as promote_less,
                spp.googlesheet_url as promote_googlesheet_url,
                COALESCE(pp.less, p.less) as company_less,
                pp.id as company_promote_id,
                b.brand_name,
                product_company.company_name AS promoted_by_name,
                f.form_name,f.status as form_status,
                (SELECT COUNT(*) FROM revo_form_submission WHERE form_id = f.id) as submission_count,
                COALESCE((SELECT COUNT(*) FROM revo_refund_submission AS rs
                    INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                    WHERE fs.form_id = f.id AND fs.promote_id = COALESCE(spp.id, 0)),0) as refund_submission_count,
                p.* FROM `revo_products` AS p 
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                LEFT JOIN revo_company AS product_company ON product_company.id = p.company_id
                INNER JOIN revo_forms AS f ON p.id = f.product_id AND f.form_type=1 AND f.status = 1
                INNER JOIN revo_connects AS rc
                    ON rc.company_id = p.company_id
                    AND rc.mediator_id=:mediator_id1
                    AND rc.user_id = -1
                    AND rc.status = 1
                INNER JOIN revo_common_ids AS rci
                    ON rci.company_id = p.company_id
                    AND rci.mediator_id = -1
                INNER JOIN revo_products_promote AS pp
                    ON pp.product_id = :product_id1
                    AND pp.common_id = rci.unique_id
                    AND pp.status = 1
                LEFT JOIN revo_common_ids AS srci
                    ON srci.mediator_id = :mediator_id2
                    AND srci.company_id = -1
                LEFT JOIN revo_products_promote AS spp
                    ON spp.product_id = :product_id2
                    AND spp.common_id = srci.unique_id
                WHERE p.id=:product_id3 AND p.status = 1
                LIMIT 1";

        $stmt = $this->getDb()->prepare($sql);
        $stmt->bindValue(':product_id1', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':product_id2', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':product_id3', $productId, PDO::PARAM_INT);

        $stmt->bindValue(':mediator_id1', $mediatorId, PDO::PARAM_INT);
        $stmt->bindValue(':mediator_id2', $mediatorId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Mediator sheet/status/less only — never fall back to product/company sheet.
        return $row !== false ? $this->withPromoteSheet($row, false) : null;
    }

    public function getDashboard(int $userId, int $userRole): array
    {
        if ((int)$userRole === 1) {
            return $this->getAdminDashboard();
        }

        if ((int)$userRole === 2) {
            return $this->getCompanyDashboard($userId);
        }

        if ((int)$userRole === 3) {
            return $this->getMediatorDashboard($userId);
        }

        if ((int)$userRole === 4) {
            $usersDashboard = $this->getUserDashboard($userId);
            $usersDashboard['products'] = $this->getUserTotalProducts($userId);
            return $usersDashboard;
        }

        return $this->emptyDashboard();
    }

    /**
     * Platform-wide totals for the super-admin home dashboard.
     */
    private function getAdminDashboard(): array
    {
        $companiesTotal = $this->fetchCount('SELECT COUNT(*) FROM revo_company', []);
        $companiesVerified = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_company WHERE status = 1',
            []
        );
        $companiesUnverified = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_company WHERE status = 2',
            []
        );
        $companiesPaused = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_company WHERE status = 3',
            []
        );
        $companiesRejected = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_company WHERE status = 4',
            []
        );
        $companiesCancelled = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_company WHERE status = 5',
            []
        );
        $companyRequestsPending = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_user_role_requests WHERE revo_role_id = 2 AND status = 0',
            []
        );
        $mediatorsTotal = $this->fetchCount('SELECT COUNT(*) FROM revo_mediator', []);
        $usersTotal = $this->fetchCount('SELECT COUNT(*) FROM revo_users', []);
        $productsTotal = $this->fetchCount("SELECT COUNT(*) FROM {$this->table}", []);
        $formSubmissions = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_form_submission AS fs
             INNER JOIN revo_forms AS f ON f.id = fs.form_id
             WHERE f.form_type = 1',
            []
        );
        $refundSubmissions = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_refund_submission',
            []
        );
        $acceptedRefunds = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_refund_submission WHERE accept_status = 1',
            []
        );
        $pendingRefunds = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_refund_submission WHERE accept_status = 0',
            []
        );
        $rejectedRefunds = $this->fetchCount(
            'SELECT COUNT(*) FROM revo_refund_submission WHERE accept_status = 2',
            []
        );

        return [
            'companies_total' => $companiesTotal,
            'companies_verified' => $companiesVerified,
            'companies_unverified' => $companiesUnverified,
            'companies_paused' => $companiesPaused,
            'companies_rejected' => $companiesRejected,
            'companies_cancelled' => $companiesCancelled,
            'company_requests_pending' => $companyRequestsPending,
            'mediators_total' => $mediatorsTotal,
            'users_total' => $usersTotal,
            'products' => $productsTotal,
            'active_promoted_products' => $this->fetchCount(
                'SELECT COUNT(*) FROM revo_products_promote WHERE status = 1',
                []
            ),
            'demoted_products' => $this->fetchCount(
                'SELECT COUNT(*) FROM revo_products_promote WHERE status != 1',
                []
            ),
            'form_submissions' => $formSubmissions,
            'refund_submissions' => $refundSubmissions,
            'accepted_refunds' => $acceptedRefunds,
            'pending_refunds' => $pendingRefunds,
            'rejected_refunds' => $rejectedRefunds,
            // Aliases used by older dashboard consumers
            'mediators_connected' => $mediatorsTotal,
            'users_connected' => $usersTotal,
            'mediator_promoted_products' => 0,
            'mediator_demoted_products' => 0,
        ];
    }

    /**
     * Platform reports for super admin analytics.
     *
     * @return array{
     *   period:string,
     *   summary:array,
     *   trend:list<array>,
     *   companies_by_status:list<array>,
     *   refund_mix:list<array>,
     *   top_companies:list<array>
     * }
     */
    public function getAdminAnalytics(string $period = '90'): array
    {
        $period = in_array($period, ['30', '90', '365', 'all'], true) ? $period : '90';
        $summary = $this->getAdminDashboard();
        $decided = (int)$summary['accepted_refunds'] + (int)$summary['rejected_refunds'];
        $summary['approval_rate'] = $decided > 0
            ? (int)round(((int)$summary['accepted_refunds'] / $decided) * 100)
            : 0;

        $since = null;
        if ($period !== 'all') {
            $since = (new \DateTimeImmutable('today'))
                ->modify('-' . ((int)$period - 1) . ' days')
                ->format('Y-m-d 00:00:00');
        }

        return [
            'period' => $period,
            'summary' => $summary,
            'trend' => $this->adminSubmissionTrend($period, $since),
            'companies_by_status' => [
                ['key' => 'verified', 'label' => 'Verified', 'count' => (int)$summary['companies_verified']],
                ['key' => 'unverified', 'label' => 'Unverified', 'count' => (int)$summary['companies_unverified']],
                ['key' => 'paused', 'label' => 'Paused', 'count' => (int)$summary['companies_paused']],
                ['key' => 'rejected', 'label' => 'Rejected', 'count' => (int)$summary['companies_rejected']],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => (int)$summary['companies_cancelled']],
            ],
            'refund_mix' => [
                ['key' => 'pending', 'label' => 'Pending', 'count' => (int)$summary['pending_refunds']],
                ['key' => 'accepted', 'label' => 'Accepted', 'count' => (int)$summary['accepted_refunds']],
                ['key' => 'rejected', 'label' => 'Rejected', 'count' => (int)$summary['rejected_refunds']],
            ],
            'top_companies' => $this->adminTopCompanies($since),
            'companies_promoted_products' => $this->adminCompaniesPromotedProducts(),
        ];
    }

    /**
     * @return list<array{label:string,submissions:int,refunds:int,companies:int}>
     */
    private function adminSubmissionTrend(string $period, ?string $since): array
    {
        $bucketCount = $period === '30' ? 6 : ($period === '90' ? 6 : ($period === '365' ? 12 : 6));
        $bucketDays = $period === '30' ? 5 : ($period === '90' ? 15 : ($period === '365' ? 30 : 30));

        $end = new \DateTimeImmutable('today');
        $end = $end->setTime(23, 59, 59);
        $buckets = [];
        for ($i = $bucketCount - 1; $i >= 0; $i--) {
            $bucketEnd = $end->modify('-' . ($i * $bucketDays) . ' days');
            $bucketStart = $bucketEnd->modify('-' . ($bucketDays - 1) . ' days')->setTime(0, 0, 0);
            if ($since !== null && $bucketStart->format('Y-m-d H:i:s') < $since) {
                $bucketStart = new \DateTimeImmutable($since);
            }
            $buckets[] = [
                'label' => $bucketStart->format('d M'),
                'start' => $bucketStart->format('Y-m-d H:i:s'),
                'end' => $bucketEnd->format('Y-m-d H:i:s'),
                'submissions' => 0,
                'refunds' => 0,
                'companies' => 0,
            ];
        }

        $subSql = "SELECT fs.created_on
                   FROM revo_form_submission AS fs
                   INNER JOIN revo_forms AS f ON f.id = fs.form_id AND f.form_type = 1";
        $refSql = 'SELECT created_on FROM revo_refund_submission';
        $coSql = 'SELECT created_on FROM revo_company';
        $params = [];
        if ($since !== null) {
            $subSql .= ' WHERE fs.created_on >= :since';
            $refSql .= ' WHERE created_on >= :since';
            $coSql .= ' WHERE created_on >= :since';
            $params[':since'] = $since;
        }

        foreach (
            [
                ['sql' => $subSql, 'key' => 'submissions'],
                ['sql' => $refSql, 'key' => 'refunds'],
                ['sql' => $coSql, 'key' => 'companies'],
            ] as $query
        ) {
            $stmt = $this->getDb()->prepare($query['sql']);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value, PDO::PARAM_STR);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $created = (string)($row['created_on'] ?? '');
                if ($created === '') {
                    continue;
                }
                foreach ($buckets as $index => $bucket) {
                    if ($created >= $bucket['start'] && $created <= $bucket['end']) {
                        $buckets[$index][$query['key']]++;
                        break;
                    }
                }
            }
        }

        return array_map(static function (array $bucket): array {
            return [
                'label' => $bucket['label'],
                'submissions' => (int)$bucket['submissions'],
                'refunds' => (int)$bucket['refunds'],
                'companies' => (int)$bucket['companies'],
            ];
        }, $buckets);
    }

    /**
     * @return list<array{id:int,name:string,products:int,submissions:int,refunds:int}>
     */
    private function adminTopCompanies(?string $since): array
    {
        $subFilter = $since ? ' AND fs.created_on >= :since_sub' : '';
        $refFilter = $since ? ' AND rs.created_on >= :since_ref' : '';
        $sql = "SELECT
                    c.id,
                    COALESCE(NULLIF(c.company_name, ''), c.alias, CONCAT('Company #', c.id)) AS name,
                    (SELECT COUNT(*) FROM {$this->table} AS p WHERE p.company_id = c.id) AS products,
                    (
                        SELECT COUNT(DISTINCT p.id)
                        FROM {$this->table} AS p
                        INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.status = 1
                        WHERE p.company_id = c.id
                    ) AS promoted_products,
                    (
                        SELECT COUNT(*)
                        FROM revo_form_submission AS fs
                        INNER JOIN revo_forms AS f ON f.id = fs.form_id AND f.form_type = 1
                        INNER JOIN {$this->table} AS p ON p.id = f.product_id
                        WHERE p.company_id = c.id{$subFilter}
                    ) AS submissions,
                    (
                        SELECT COUNT(*)
                        FROM revo_refund_submission AS rs
                        INNER JOIN revo_form_submission AS fs ON fs.id = rs.submission_id
                        INNER JOIN revo_forms AS f ON f.id = fs.form_id
                        INNER JOIN {$this->table} AS p ON p.id = f.product_id
                        WHERE p.company_id = c.id{$refFilter}
                    ) AS refunds
                FROM revo_company AS c
                ORDER BY submissions DESC, refunds DESC, products DESC, c.id ASC
                LIMIT 8";

        $stmt = $this->getDb()->prepare($sql);
        if ($since) {
            $stmt->bindValue(':since_sub', $since, PDO::PARAM_STR);
            $stmt->bindValue(':since_ref', $since, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'products' => (int)$row['products'],
                'promoted_products' => (int)$row['promoted_products'],
                'submissions' => (int)$row['submissions'],
                'refunds' => (int)$row['refunds'],
            ];
        }, $rows);
    }

    /**
     * Active promoted products grouped by owning company.
     *
     * @return list<array{
     *   id:int,
     *   name:string,
     *   promoted_count:int,
     *   products:list<array{id:int,name:string,promoted_by:string,promoted_by_type:string,promote_id:int}>
     * }>
     */
    private function adminCompaniesPromotedProducts(): array
    {
        $sql = "SELECT
                    c.id AS company_id,
                    COALESCE(NULLIF(c.company_name, ''), c.alias, CONCAT('Company #', c.id)) AS company_name,
                    p.id AS product_id,
                    p.name AS product_name,
                    pp.id AS promote_id,
                    CASE
                        WHEN ci.company_id > 0 THEN 'Company'
                        WHEN ci.mediator_id > 0 THEN 'Mediator'
                        ELSE ''
                    END AS promoted_by_type,
                    CASE
                        WHEN ci.company_id > 0 THEN COALESCE(NULLIF(pc.company_name, ''), pc.alias, '')
                        WHEN ci.mediator_id > 0 THEN COALESCE(NULLIF(pm.mediator_name, ''), pm.alias, '')
                        ELSE ''
                    END AS promoted_by
                FROM revo_company AS c
                INNER JOIN {$this->table} AS p ON p.company_id = c.id
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.status = 1
                INNER JOIN revo_common_ids AS ci ON ci.unique_id = pp.common_id
                LEFT JOIN revo_company AS pc ON pc.id = ci.company_id AND ci.company_id > 0
                LEFT JOIN revo_mediator AS pm ON pm.id = ci.mediator_id AND ci.mediator_id > 0
                ORDER BY company_name ASC, product_name ASC, promoted_by_type ASC, promoted_by ASC";

        $stmt = $this->getDb()->query($sql);
        $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];

        $grouped = [];
        foreach ($rows as $row) {
            $companyId = (int)$row['company_id'];
            if (!isset($grouped[$companyId])) {
                $grouped[$companyId] = [
                    'id' => $companyId,
                    'name' => (string)$row['company_name'],
                    'promoted_count' => 0,
                    'products' => [],
                ];
            }
            $grouped[$companyId]['products'][] = [
                'id' => (int)$row['product_id'],
                'name' => (string)$row['product_name'],
                'promote_id' => (int)$row['promote_id'],
                'promoted_by' => (string)$row['promoted_by'],
                'promoted_by_type' => (string)$row['promoted_by_type'],
            ];
            $grouped[$companyId]['promoted_count'] = count($grouped[$companyId]['products']);
        }

        return array_values($grouped);
    }

    private function getCompanyDashboard(int $userId): array
    {
        $companyModel = new RevoCompany($this->getDb());
        $company = $companyModel->getByUserId($userId);
        if (!$company || !isset($company['company'])) {
            return $this->emptyDashboard();
        }

        $companyId = (int)$company['company'];
        $connectModel = new RevoConnect($this->getDb());

        return [
            'mediators_connected' => count($connectModel->getCompaniesConnectedMediator($companyId)),
            'users_connected' => $this->fetchCount(
                "SELECT COUNT(*) FROM revo_connects
                WHERE company_id = :company_id AND user_id != -1 AND status = 1",
                [':company_id' => $companyId]
            ),
            'products' => $this->fetchCount(
                "SELECT COUNT(*) FROM {$this->table} WHERE company_id = :company_id",
                [':company_id' => $companyId]
            ),
            'active_promoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_common_ids AS ci ON ci.company_id = p.company_id AND ci.mediator_id = -1
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = ci.unique_id AND pp.status = 1
                WHERE p.company_id = :company_id",
                [':company_id' => $companyId]
            ),
            'demoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_common_ids AS ci ON ci.company_id = p.company_id AND ci.mediator_id = -1
                LEFT JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = ci.unique_id 
                WHERE p.company_id = :company_id AND pp.status != 1",
                [':company_id' => $companyId]
            ),
            'mediator_promoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id != -1 AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = rc.mediator_id AND mci.company_id = -1
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id AND pp.status = 1
                WHERE p.company_id = :company_id",
                [':company_id' => $companyId]
            ),
            'mediator_demoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id != -1 AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = rc.mediator_id AND mci.company_id = -1
                LEFT JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id 
                WHERE p.company_id = :company_id AND pp.status = 1",
                [':company_id' => $companyId]
            ),
            'form_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_form_submission AS fs
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE p.company_id = :company_id AND f.form_type = 1",
                [':company_id' => $companyId]
            ),
            'refund_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE p.company_id = :company_id",
                [':company_id' => $companyId]
            ),
            'accepted_refunds' => $this->fetchCompanyRefundCountByStatus($companyId, 1),
            'pending_refunds' => $this->fetchCompanyRefundCountByStatus($companyId, 0),
            'rejected_refunds' => $this->fetchCompanyRefundCountByStatus($companyId, 2),
        ];
    }

    private function getMediatorDashboard(int $userId): array
    {
        $mediatorModel = new RevoMediator($this->getDb());
        $mediator = $mediatorModel->getByUserId($userId);
        if (!$mediator || !isset($mediator['id'])) {
            return $this->emptyDashboard();
        }

        $mediatorId = (int)$mediator['id'];
        $connectModel = new RevoConnect($this->getDb());

        return [
            'companies_connected' => count($connectModel->getMediatorConnectedCompanies($mediatorId, 1)),
            'users_connected' => $this->fetchCount(
                "SELECT COUNT(*) FROM revo_connects
                WHERE mediator_id = :mediator_id AND user_id != -1 AND status = 1",
                [':mediator_id' => $mediatorId]
            ),
            'products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
                WHERE p.status = 1",
                [':mediator_id' => $mediatorId]
            ),
            'active_promoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = :source_mediator_id AND mci.company_id = -1
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id AND pp.status = 1
                WHERE p.status = 1",
                [
                    ':mediator_id' => $mediatorId,
                    ':source_mediator_id' => $mediatorId,
                ]
            ),
            'demoted_products' => $this->fetchCount(
                "SELECT COUNT(DISTINCT p.id)
                FROM {$this->table} AS p
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = :source_mediator_id AND mci.company_id = -1
                LEFT JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id AND pp.status = 1
                WHERE p.status = 1 AND pp.id IS NULL",
                [
                    ':mediator_id' => $mediatorId,
                    ':source_mediator_id' => $mediatorId,
                ]
            ),
            'form_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_form_submission AS fs
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = :source_mediator_id AND mci.company_id = -1
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id
                WHERE f.form_type = 1 AND fs.promote_id = pp.id",
                [
                    ':mediator_id' => $mediatorId,
                    ':source_mediator_id' => $mediatorId,
                ]
            ),
            'refund_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
                INNER JOIN revo_common_ids AS mci ON mci.mediator_id = :source_mediator_id AND mci.company_id = -1
                INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id
                WHERE fs.promote_id = pp.id",
                [
                    ':mediator_id' => $mediatorId,
                    ':source_mediator_id' => $mediatorId,
                ]
            ),
            'accepted_refunds' => $this->fetchMediatorRefundCountByStatus($mediatorId, 1),
            'pending_refunds' => $this->fetchMediatorRefundCountByStatus($mediatorId, 0),
            'rejected_refunds' => $this->fetchMediatorRefundCountByStatus($mediatorId, 2),
        ];
    }


    public function getUserTotalProducts(int $userId): int{

        $commonIds = $this->resolveUserCommonIds($userId);
        if (!$commonIds) {
        return $this->emptyDashboard();
        }

        $inPlaceholders = [];
        foreach ($commonIds as $index => $commonId) {
            $inPlaceholders[] = ":common_id_{$index}";
        }
        $inClause = implode(',', $inPlaceholders);

        $fromWhere = "FROM `revo_products_promote` as pp
                INNER JOIN revo_common_ids as co ON pp.common_id = co.unique_id
                INNER JOIN revo_products AS p ON p.id = pp.product_id
                INNER JOIN revo_brands AS b ON p.brand_id = b.id
                INNER JOIN revo_forms AS f ON p.id = f.product_id
                WHERE f.form_type = 1 AND co.unique_id IN ({$inClause})";

                        // $countSql = "SELECT COUNT(DISTINCT p.id) AS total {$fromWhere}";
        $countSql = "SELECT COUNT(*) AS total 
                {$fromWhere}
                ";
        $countStmt = $this->getDb()->prepare($countSql);
        foreach ($commonIds as $index => $commonId) {
            $countStmt->bindValue(":common_id_{$index}", $commonId, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
        return $total;
    }

    private function getUserDashboard(int $userId): array
    {


        return [
            'companies_connected' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_connects
                WHERE user_id = :user_id AND status = 1",
                [
                    ':user_id' => $userId,
                ]
            ),
            'products' => '
            
            ',
            'form_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_form_submission AS fs
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE fs.user_id = :user_id AND f.form_type = 1",
                [
                    ':user_id' => $userId,
                ]
            ),
            'refund_submissions' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE rs.user_id = :user_id",
                [
                    ':user_id' => $userId,
                ]
            ),
            'accepted_refunds' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE rs.user_id = :user_id AND rs.accept_status = 1",
                [':user_id' => $userId]
            )   ,
            'pending_refunds' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE rs.user_id = :user_id AND rs.accept_status = 0",
                [':user_id' => $userId]
            ),
            'rejected_refunds' => $this->fetchCount(
                "SELECT COUNT(*)
                FROM revo_refund_submission AS rs
                INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
                INNER JOIN revo_forms AS f ON fs.form_id = f.id
                INNER JOIN {$this->table} AS p ON f.product_id = p.id
                WHERE rs.user_id = :user_id AND rs.accept_status = 2",
                [':user_id' => $userId]
            ),
        ];
    }


    private function emptyDashboard(): array
    {
        return [
            'mediators_connected' => 0,
            'users_connected' => 0,
            'products' => 0,
            'active_promoted_products' => 0,
            'demoted_products' => 0,
            'mediator_promoted_products' => 0,
            'mediator_demoted_products' => 0,
            'form_submissions' => 0,
            'refund_submissions' => 0,
            'accepted_refunds' => 0,
            'pending_refunds' => 0,
            'rejected_refunds' => 0,
        ];
    }

    private function fetchCount(string $sql, array $params): int
    {
        $stmt = $this->getDb()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int)($stmt->fetchColumn() ?: 0);
    }

    private function fetchCompanyRefundCountByStatus(int $companyId, int $status): int
    {
        return $this->fetchCount(
            "SELECT COUNT(*)
            FROM revo_refund_submission AS rs
            INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
            INNER JOIN revo_forms AS f ON fs.form_id = f.id
            INNER JOIN {$this->table} AS p ON f.product_id = p.id
            WHERE p.company_id = :company_id AND rs.accept_status = :accept_status",
            [
                ':company_id' => $companyId,
                ':accept_status' => $status,
            ]
        );
    }

    private function fetchMediatorRefundCountByStatus(int $mediatorId, int $status): int
    {
        return $this->fetchCount(
            "SELECT COUNT(*)
            FROM revo_refund_submission AS rs
            INNER JOIN revo_form_submission AS fs ON rs.submission_id = fs.id
            INNER JOIN revo_forms AS f ON fs.form_id = f.id
            INNER JOIN {$this->table} AS p ON f.product_id = p.id
            INNER JOIN revo_connects AS rc ON rc.company_id = p.company_id AND rc.mediator_id = :mediator_id AND rc.user_id = -1 AND rc.status = 1
            INNER JOIN revo_common_ids AS mci ON mci.mediator_id = :source_mediator_id AND mci.company_id = -1
            INNER JOIN revo_products_promote AS pp ON pp.product_id = p.id AND pp.common_id = mci.unique_id
            WHERE fs.promote_id = pp.id AND rs.accept_status = :accept_status",
            [
                ':mediator_id' => $mediatorId,
                ':source_mediator_id' => $mediatorId,
                ':accept_status' => $status,
            ]
        );
    }

    /**
     * Resolve googlesheet_url for the viewer.
     * - Company product detail: promote sheet, else the product sheet from create.
     * - Mediator: only the sheet on their own promote (never the company/product sheet).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function withPromoteSheet(array $row, bool $fallbackToProductSheet = false): array
    {
        if (array_key_exists('promote_googlesheet_url', $row)) {
            $promoteSheet = trim((string)($row['promote_googlesheet_url'] ?? ''));
            $productSheet = trim((string)($row['googlesheet_url'] ?? ''));
            if ($promoteSheet !== '') {
                $row['googlesheet_url'] = $promoteSheet;
            } elseif ($fallbackToProductSheet) {
                $row['googlesheet_url'] = $productSheet;
            } else {
                $row['googlesheet_url'] = '';
            }
            unset($row['promote_googlesheet_url']);
        }
        return $row;
    }
}

