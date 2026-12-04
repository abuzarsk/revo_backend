<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoCompanyController extends Controller
{
    /**
     * GET /revo-companies - list companies with pagination (20 per page)
     *
     * Optional query parameter:
     * - page (int, default 1)
     */
    public function index()
    {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $page = max(1, $page);

        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 1){
            $this->error('You are not authorized to get a companies list.', 401);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $result = $companyModel->getPaginated($page, 20);

        $userModel = $this->model('RevoUser');
        foreach ($result['data'] as &$company) {
            //print_r($company['user']);
            $company['user'] = $userModel->getById((int)$company['user']);
        }
        unset($company);

        $this->success($result, 'Companies retrieved successfully');
    }

    /**
     * GET /revo-companies/{id} - get a single company
     */
    public function show($id = null)
    {
        $id = $id ?? ($this->params['id'] ?? null);

        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getById((int)$id);

        if (!$company) {
            $this->notFound('Company not found');
            return;
        }

        $this->success($company, 'Company retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}
     * Super-admin company detail: profile, connected users, and products
     * (promoted / not promoted / demoted).
     */
    public function adminDetail($id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view company details.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getById($id);
        if (!$company) {
            $this->notFound('Company not found');
            return;
        }

        if (!isset($company['company'])) {
            $company['company'] = (int)$company['id'];
        }

        $ownerId = (int)($company['revo_user_id'] ?? 0);
        if ($ownerId > 0) {
            $owner = $this->model('RevoUser')->getById($ownerId);
            if ($owner) {
                $company['user'] = $owner;
            }
        }

        $connectModel = $this->model('RevoConnect');
        $connectedCount = $connectModel->countConnectedUsers($id, 'company_id', 1);
        $blockedCount = $connectModel->countConnectedUsers($id, 'company_id', 3);
        $productCounts = $this->model('RevoProduct')->getAdminCompanyProductCounts($id);

        $this->success([
            'company' => $company,
            'summary' => [
                'connected_users' => $connectedCount,
                'blocked_users' => $blockedCount,
                'products_total' => (int)$productCounts['total'],
                'products_promoted' => (int)$productCounts['promoted'],
                'products_not_promoted' => (int)$productCounts['not_promoted'],
                'products_demoted' => (int)$productCounts['demoted'],
            ],
        ], 'Company detail retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}/users?page=1&per_page=20&status=1&search=
     * Super-admin paginated connected users for a company (search by name).
     */
    public function adminConnectedUsers($id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view company users.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getById($id);
        if (!$company) {
            $this->notFound('Company not found');
            return;
        }
        if (!isset($company['company'])) {
            $company['company'] = (int)$company['id'];
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $status = isset($_GET['status']) ? (int)$_GET['status'] : 1;
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
        if (!in_array($status, [1, 3], true)) {
            $status = 1;
        }

        $result = $this->model('RevoConnect')->getConnectedUsersPaginated(
            $id,
            'company_id',
            $status,
            $page,
            $perPage,
            $search
        );

        $this->success([
            'company' => [
                'id' => (int)$company['id'],
                'company' => (int)$company['company'],
                'name' => $company['name'] ?? null,
                'alias' => $company['alias'] ?? null,
            ],
            'status' => $status,
            'search' => $search,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
            'counts' => [
                'connected' => $this->model('RevoConnect')->countConnectedUsers($id, 'company_id', 1),
                'blocked' => $this->model('RevoConnect')->countConnectedUsers($id, 'company_id', 3),
            ],
        ], 'Company users retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}/products?page=1&per_page=20&promotion=all&search=
     */
    public function adminProducts($id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view company products.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Company ID is required', 400);
            return;
        }

        $company = $this->model('RevoCompany')->getById($id);
        if (!$company) {
            $this->notFound('Company not found');
            return;
        }
        if (!isset($company['company'])) {
            $company['company'] = (int)$company['id'];
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $promotion = isset($_GET['promotion']) ? (string)$_GET['promotion'] : 'all';
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';

        $productModel = $this->model('RevoProduct');
        $result = $productModel->getAdminCompanyProductsPaginated($id, $page, $perPage, $promotion, $search);
        $counts = $productModel->getAdminCompanyProductCounts($id);

        $this->success([
            'company' => [
                'id' => (int)$company['id'],
                'company' => (int)$company['company'],
                'name' => $company['name'] ?? null,
                'alias' => $company['alias'] ?? null,
            ],
            'promotion' => $promotion,
            'search' => $search,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
            'counts' => $counts,
        ], 'Company products retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}/products/{product_id}
     * Super-admin product detail with paginated submissions (default) or refunds.
     * Query: tab=submissions|refunds&page=1&per_page=20&search=
     */
    public function adminProductDetail($id = null, $product_id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view product detail.', 403);
            return;
        }

        $ids = $this->resolveAdminCompanyProductIds($id, $product_id);
        if (!$ids) {
            return;
        }
        [$companyId, $productId] = $ids;

        $product = $this->assertAdminCompanyProduct($companyId, $productId);
        if (!$product) {
            return;
        }

        $tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'submissions';
        if (!in_array($tab, ['submissions', 'refunds'], true)) {
            $tab = 'submissions';
        }
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
        $status = isset($_GET['status']) ? (string)$_GET['status'] : 'all';

        if ($tab === 'refunds') {
            $result = $this->model('RevoRefundSubmission')->getCompanyRefundsPaginated(
                $companyId,
                $page,
                $perPage,
                $status,
                $search,
                $productId
            );
        } else {
            $result = $this->model('RevoFormSubmission')->getAdminProductSubmissionsPaginated(
                $companyId,
                $productId,
                $page,
                $perPage,
                $status,
                $search
            );
        }

        $this->success([
            'company_id' => $companyId,
            'tab' => $tab,
            'product' => $this->formatAdminProductPayload($product),
            'data' => $result['data'] ?? [],
            'counts' => $result['counts'] ?? [],
            'pagination' => $result['pagination'] ?? [],
        ], 'Product detail retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}/products/{product_id}/submissions
     */
    public function adminProductSubmissions($id = null, $product_id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view product submissions.', 403);
            return;
        }

        $ids = $this->resolveAdminCompanyProductIds($id, $product_id);
        if (!$ids) {
            return;
        }
        [$companyId, $productId] = $ids;

        $product = $this->assertAdminCompanyProduct($companyId, $productId);
        if (!$product) {
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $status = isset($_GET['status']) ? (string)$_GET['status'] : 'all';
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';

        $result = $this->model('RevoFormSubmission')->getAdminProductSubmissionsPaginated(
            $companyId,
            $productId,
            $page,
            $perPage,
            $status,
            $search
        );

        $this->success([
            'company_id' => $companyId,
            'product' => $this->formatAdminProductPayload($product),
            'data' => $result['data'] ?? [],
            'counts' => $result['counts'] ?? [],
            'pagination' => $result['pagination'] ?? [],
        ], 'Product submissions retrieved successfully');
    }

    /**
     * GET /admin/companies/{id}/products/{product_id}/refunds
     */
    public function adminProductRefunds($id = null, $product_id = null)
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)($user['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to view product refunds.', 403);
            return;
        }

        $ids = $this->resolveAdminCompanyProductIds($id, $product_id);
        if (!$ids) {
            return;
        }
        [$companyId, $productId] = $ids;

        $product = $this->assertAdminCompanyProduct($companyId, $productId);
        if (!$product) {
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $status = isset($_GET['status']) ? (string)$_GET['status'] : 'all';
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';

        $result = $this->model('RevoRefundSubmission')->getCompanyRefundsPaginated(
            $companyId,
            $page,
            $perPage,
            $status,
            $search,
            $productId
        );

        $this->success([
            'company_id' => $companyId,
            'product' => $this->formatAdminProductPayload($product),
            'data' => $result['data'] ?? [],
            'counts' => $result['counts'] ?? [],
            'pagination' => $result['pagination'] ?? [],
        ], 'Product refunds retrieved successfully');
    }

    /**
     * @return array{0:int,1:int}|null
     */
    private function resolveAdminCompanyProductIds($id = null, $product_id = null): ?array
    {
        $companyId = (int)($id ?? ($this->params['id'] ?? 0));
        $productId = (int)($product_id ?? ($this->params['product_id'] ?? ($this->params['productId'] ?? 0)));
        if ($companyId <= 0 || $productId <= 0) {
            $this->error('Company ID and product ID are required', 400);
            return null;
        }
        return [$companyId, $productId];
    }

    private function formatAdminProductPayload(array $product): array
    {
        return [
            'id' => (int)($product['id'] ?? 0),
            'name' => $product['name'] ?? null,
            'brand_name' => $product['brand_name'] ?? null,
            'status' => isset($product['product_status'])
                ? (int)$product['product_status']
                : (int)($product['status'] ?? 0),
            'promote_id' => (int)($product['promote_id'] ?? 0),
            'promote_status' => (int)($product['promote_status'] ?? 0),
            'submission_count' => (int)($product['submission_count'] ?? 0),
            'refund_submission_count' => (int)($product['refund_submission_count'] ?? 0),
            'product_link' => $product['product_link'] ?? null,
        ];
    }

    private function assertAdminCompanyProduct(int $companyId, int $productId): ?array
    {
        $company = $this->model('RevoCompany')->getById($companyId);
        if (!$company) {
            $this->notFound('Company not found');
            return null;
        }

        $product = $this->model('RevoProduct')->getAdminCompanyProduct($companyId, $productId);
        if (!$product) {
            $this->notFound('Product not found for this company');
            return null;
        }

        return $product;
    }

    /**
     * POST /revo-companies - create new company
     *
     * Expected JSON body fields (matching DB columns):
     * - revo_user_id
     * - logo
     * - alias
     * - company_size
     * - group_link
     * - slot_in_a_month
     * - description
     * - status (optional)
     * - created_by
     * - updated_by (optional; falls back to created_by)
     */
    public function create()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        

        $data = $this->getRequestBody();

        $companyModel = $this->model('RevoCompany');
        $result = $companyModel->create($data);

        if ($result['status'] && $result['error'] === 201) {
            $response = [
                'id' => $result['id'],
                'revo_user_id' => (int)$data['revo_user_id'],
                'logo' => $data['logo'],
                'alias' => $data['alias'],
                'company_size' => (int)$data['company_size'],
                'group_link' => $data['group_link'],
                'slot_in_a_month' => (int)$data['slot_in_a_month'],
                'description' => $data['description'],
                'status' => $data['status'] ?? null,
                'created_by' => (int)$data['created_by'],
            ];
            $this->success($response, 'Company created successfully', 201);
        } elseif ($result['error'] === 400) {
            $this->error($result['message'] ?? 'Invalid data for company', 400);
        } elseif ($result['error'] === 409) {
            $this->error('Company already exists', 409);
        } else {
            $this->error($result['message'] ?? 'Failed to create company', 500);
        }
    }

    /**
     * PUT/PATCH /revo-companies/{id} - update company
     *
     * Body may include any updatable fields:
     * - revo_user_id
     * - logo
     * - alias
     * - company_size
     * - group_link
     * - slot_in_a_month
     * - description
     * - status
     * - updated_by
     */
    public function update()
    {
        if (!in_array($this->getMethod(), ['PUT', 'PATCH'], true)) {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $data = $this->getRequestBody();

        $companyModel = $this->model('RevoCompany');
        $updated = $companyModel->update((int)$id, $data);

        if ($updated) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Company updated successfully');
        } else {
            $this->error('Failed to update company', 500);
        }
    }

    /**
     * DELETE /revo-companies/{id} - delete company
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $deleted = $companyModel->delete((int)$id);

        if ($deleted) {
            $this->success(null, 'Company deleted successfully');
        } else {
            $this->error('Failed to delete company', 500);
        }
    }

    public function getbyalias()
    {
        $alias = $this->params['alias'] ?? null;
        if (!$alias) {
            $this->error('Company alias is required', 400);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $companies = $companyModel->getByAlias($alias,(int)$user['sub'],(int)$user['role']);
        
        if($user['role'] == 3){
            $mediatorModel = $this->model('RevoMediator');
            $mediator = $mediatorModel->getByUserId((int)$user['sub']);
            if (!$mediator) {
                $this->error('Mediator not found', 404);
                return;
            }
            for($i=0;$i<count($companies);$i++){
                $connectModel = $this->model('RevoConnect');
                $connects = $connectModel->getMediatorCompanyConnects($companies[$i]['company'], $mediator['id']);
                $companies[$i]['connects'] = $connects;
            }
        }
        if (!$companies) {
            $this->error('Company not found', 404);
            return;
        }
        $this->success($companies, 'Company retrieved successfully');
    }

    /**
     * PATCH /admin/companies/{id}/verify - verify (approve) a company by setting its status.
     * Admin-only (role == 1).
     * Optional JSON body field: status (defaults to 1).
     */
    public function verify()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 1) {
            $this->error('You are not authorized to verify companies.', 401);
            return;
        }

        
        $data = $this->getRequestBody();
        $id = isset($data['company']) ? $data['company'] : null;
        $status = isset($data['status']) ? $data['status'] : 1;

        $companyModel = $this->model('RevoCompany');
        $updated = $companyModel->update((int)$id, [
            'status' => $status,
            'default_role' => 2,
            'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
            'updated_on' => date('Y-m-d H:i:s'),
        ]);

        // Add user role as 2 in USERROLE after company approval
        if ($updated) {
            $userRoleModel = $this->model('RevoUserRole');
            // Check if the user already has this role (avoid duplicate)
            $company = $companyModel->getById((int)$id);
            if ($company && isset($company['revo_user_id'])) {
                $userRoles = $userRoleModel->getByUserId((int)$company['revo_user_id']);
                $hasRole2 = false;
                foreach ($userRoles as $role) {
                    if (isset($role['revo_role_id']) && (int)$role['revo_role_id'] === 2) {
                        $hasRole2 = true;
                        break;
                    }
                }
                if (!$hasRole2) {
                    $userRoleModel->create([
                        'revo_user_id' => (int)$company['revo_user_id'],
                        'revo_role_id' => 2,
                        'created_by' => isset($user['sub']) ? (int)$user['sub'] : null,
                        'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
                    ]);
                }
            }

                // Remove all user role requests for this company user after approval
                $userRoleRequestModel = $this->model('RevoUserRoleRequest');
                if ($company && isset($company['revo_user_id'])) {
                    $userRoleRequestModel->deleteByUserId((int)$company['revo_user_id']);
                }
        }

        if ($updated) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Company verified successfully');
        } else {
            $this->error('Failed to verify company', 500);
        }
    }

    /**
     * POST /admin/companies/pause - pause a company (set status = 3).
     * Admin-only (role == 1).
     * Expected JSON body: { "company": <company_id> }
     */
    public function pause()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 1) {
            $this->error('You are not authorized to pause companies.', 401);
            return;
        }

        $data = $this->getRequestBody();
        $id = isset($data['company']) ? $data['company'] : null;

        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $updated = $companyModel->update((int)$id, [
            'status' => 3,
            'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
            'updated_on' => date('Y-m-d H:i:s'),
        ]);

        if ($updated) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Company paused successfully');
        } else {
            $this->error('Failed to pause company', 500);
        }
    }

    /**
     * POST /admin/companies/cancel - cancel a company (set status = 5).
     * Admin-only (role == 1).
     * Expected JSON body: { "company": <company_id> }
     */
    public function cancel()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 1) {
            $this->error('You are not authorized to cancel companies.', 401);
            return;
        }

        $data = $this->getRequestBody();
        $id = isset($data['company']) ? $data['company'] : null;

        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $updated = $companyModel->update((int)$id, [
            'status' => 5,
            'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
            'updated_on' => date('Y-m-d H:i:s'),
        ]);

        if ($updated) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Company cancelled successfully');
        } else {
            $this->error('Failed to cancel company', 500);
        }
    }

    /**
     * POST /admin/companies/resume - resume a company (set status = 1).
     * Admin-only (role == 1).
     * Expected JSON body: { "company": <company_id> }
     */
    public function resume()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 1) {
            $this->error('You are not authorized to resume companies.', 401);
            return;
        }

        $data = $this->getRequestBody();
        $id = isset($data['company']) ? $data['company'] : null;

        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $updated = $companyModel->update((int)$id, [
            'status' => 1,
            'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
            'updated_on' => date('Y-m-d H:i:s'),
        ]);

        if ($updated) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Company resumed successfully');
        } else {
            $this->error('Failed to resume company', 500);
        }
    }

    /**
     * POST /admin/companyrequests/reject - reject a role request.
     * Sets company status = 4 and the related user role requests' status = 4.
     * Admin-only (role == 1).
     * Expected JSON body: { "company": <company_id> }
     */
    public function rejectRoleRequest()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 1) {
            $this->error('You are not authorized to reject role requests.', 401);
            return;
        }

        $data = $this->getRequestBody();
        $id = isset($data['company']) ? $data['company'] : null;

        if (!$id) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getById((int)$id);
        if (!$company || !isset($company['revo_user_id'])) {
            $this->error('Company not found', 404);
            return;
        }

        // 1) Update company status to 4
        $updatedCompanyStatus = $companyModel->update((int)$id, [
            'status' => 4,
            'updated_by' => isset($user['sub']) ? (int)$user['sub'] : null,
            'updated_on' => date('Y-m-d H:i:s'),
        ]);

        // 2) Update all role requests for this user to status = 4
        $userRoleRequestModel = $this->model('RevoUserRoleRequest');
        $updatedRequests = $userRoleRequestModel->updateStatusByUserId((int)$company['revo_user_id'], 4);

        if ($updatedCompanyStatus && $updatedRequests) {
            $updatedCompany = $companyModel->getById((int)$id);
            $this->success($updatedCompany, 'Role request rejected and company status updated successfully');
        } else {
            $this->error('Failed to reject role request', 500);
        }
    }

    public function searchbyalias()
    {
        $alias = $this->params['alias'] ?? null;
        if (!$alias) {
            $this->error('Company alias is required', 400);
            return;
        }
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $companies = $companyModel->searchByAlias($alias, $user);
        $this->success($companies, 'Companies retrieved successfully');
    }

    /**
     * GET /company/profile — company record for the logged-in company user.
     */
    public function profile()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $role = (int)($user['role'] ?? 0);
        if ($role !== 1 && $role !== 2) {
            $this->error('You are not authorized to view a company profile.', 403);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        if ($role === 2) {
            $company = $companyModel->getByUserId((int)$user['sub']);
        } else {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            $company = $id > 0 ? $companyModel->getById($id) : null;
            if ($company && !isset($company['company'])) {
                $company['company'] = (int)$company['id'];
            }
        }

        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }

        $ownerId = (int)($company['revo_user_id'] ?? $user['sub']);
        $userModel = $this->model('RevoUser');
        $owner = $userModel->getById($ownerId);
        if ($owner) {
            $company['user'] = $owner;
        }

        $this->success($company, 'Company retrieved successfully');
    }

    /**
     * POST /company/{id}/update — update company profile fields.
     */
    public function updateProfile()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $role = (int)($user['role'] ?? 0);
        if ($role !== 1 && $role !== 2) {
            $this->error('You are not authorized to update a company profile.', 403);
            return;
        }

        $id = (int)($this->params['id'] ?? 0);
        if ($id <= 0) {
            $this->error('Company ID is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        if ($role === 2) {
            $own = $companyModel->getByUserId((int)$user['sub']);
            if (!$own || (int)$own['company'] !== $id) {
                $this->error('You are not authorized to update this company.', 403);
                return;
            }
        }

        $data = $_POST;
        if (!is_array($data) || $data === []) {
            $data = $this->getRequestBody();
        }
        if (!is_array($data)) {
            $data = [];
        }

        $payload = ['updated_by' => (int)$user['sub']];
        if (isset($data['alias'])) {
            $payload['alias'] = trim((string)$data['alias']);
            if ($payload['alias'] === '') {
                $this->error('Alias is required', 400);
                return;
            }
            if ($companyModel->isAliasTaken($payload['alias'], $id, null)) {
                $this->error('This alias is already in use.', 409);
                return;
            }
        }
        if (isset($data['company_name'])) {
            $payload['company_name'] = trim((string)$data['company_name']);
        } elseif (isset($data['name']) && !isset($data['email'])) {
            $payload['company_name'] = trim((string)$data['name']);
        }
        if (isset($data['company_size']) && $data['company_size'] !== '') {
            $payload['company_size'] = $data['company_size'];
        } elseif (isset($data['size']) && $data['size'] !== '') {
            $payload['company_size'] = $data['size'];
        }
        if (isset($data['group_link'])) {
            $payload['group_link'] = trim((string)$data['group_link']);
        }
        if (isset($data['slot_in_a_month'])) {
            $payload['slot_in_a_month'] = $data['slot_in_a_month'];
        }
        if (isset($data['description'])) {
            $payload['description'] = trim((string)$data['description']);
        }

        if (!empty($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $uploadResult = handlePhotoUpload($_FILES['logo'], COMPANY_UPLOAD_DIR);
            if (!$uploadResult['success']) {
                $this->error($uploadResult['message'], $uploadResult['code'] ?? 400);
                return;
            }
            $payload['logo'] = $uploadResult['filename'];
        }

        $updated = $companyModel->update($id, $payload);
        if (!$updated) {
            $this->error('Failed to update company', 500);
            return;
        }

        $ownerId = (int)($user['sub']);
        $existing = $role === 2 ? ($own ?? null) : $companyModel->getById($id);
        if ($existing && isset($existing['revo_user_id'])) {
            $ownerId = (int)$existing['revo_user_id'];
        }
        $userPayload = ['updated_by' => (int)$user['sub']];
        if (isset($data['name']) && trim((string)$data['name']) !== '') {
            $userPayload['revo_user_name'] = trim((string)$data['name']);
        }
        if (isset($data['email']) && trim((string)$data['email']) !== '') {
            $userPayload['revo_user_email'] = trim((string)$data['email']);
        }
        if (isset($data['phone'])) {
            $userPayload['revo_user_phone'] = trim((string)$data['phone']);
        }
        if (count($userPayload) > 1) {
            $userModel = $this->model('RevoUser');
            $userModel->update($ownerId, $userPayload);
        }

        $company = $companyModel->getByUserId($ownerId);
        if (!$company) {
            $company = $companyModel->getById($id);
            if ($company && !isset($company['company'])) {
                $company['company'] = (int)$company['id'];
            }
        }
        if ($company) {
            $owner = $this->model('RevoUser')->getById($ownerId);
            if ($owner) {
                $company['user'] = $owner;
            }
        }

        $this->success($company, 'Company updated successfully');
    }

}
