<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoProductController extends Controller
{
    /**
     * GET /products/company - list products for logged-in company (paginated)
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 1) — one product per page by default
     */
    public function byCompany()
    {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;

        $brand_id = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : null;
        $has_submission = isset($_GET['has_submission']) ? (int)$_GET['has_submission'] : null;
        $has_refund = isset($_GET['has_refund']) ? (int)$_GET['has_refund'] : null;

        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 2) {
            $this->error('You are not authorized to get a products list.', 401);
            return;
        }
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }
        $companyId = $company['company'];

        if (!$companyId) {
            $this->error('Company ID is required', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $result = $productModel->getAllByCompanyPaginated((int)$companyId, $page, $perPage, $brand_id, $has_submission, $has_refund);

        $this->success($result, 'Products retrieved successfully');
    }



    /**
     * GET /revo-products/{id} - get a single product
     */
    public function show($id = null)
    {
        $id = $id ?? ($this->params['id'] ?? null);

        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $product = $productModel->getById((int)$id);

        if (!$product) {
            $this->notFound('Product not found');
            return;
        }

        $this->success($product, 'Product retrieved successfully');
    }

    /**
     * POST /revo-products - create new product
     *
     * Expected JSON body fields:
     * - company_id
     * - brand_id
     * - name
     * - photo
     * - order_limit
     * - is_multiple_submission_by_one
     * - max_submission_by_one
     * - default_completed_order
     * - created_by
     * - updated_by (optional; falls back to created_by)
     */
    public function create()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 2) {
            $this->error('You are not authorized to create a product.', 401);
            return;
        }
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }


        $data = $_POST;//$this->getRequestBody();
        $data['company_id'] = (int)$company['company'];
        $data['created_by'] = (int)$user['sub'];

        //print_r($data);
        //exit();
        //echo PRODUCT_UPLOAD_DIR;
        //Product Image
        $photoFilename = '';
        if (!empty($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
                        // Handle multipart/form-data
            $data['name'] = $_POST['name'] ?? '';
                        
            // Handle photo upload
            $uploadResult = handlePhotoUpload($_FILES['photo'],PRODUCT_UPLOAD_DIR);
            if ($uploadResult['success']) {
                $photoFilename = $uploadResult['filename'];
            } else {
                $this->error($uploadResult['message'], $uploadResult['code'] ?? 400);
                return;
            }
        } else {
                        // Handle JSON request
                       // $data = $this->getRequestBody();
                        
                        // If photo is sent as base64 in JSON
            if (!empty($data['photo']) && $data['photo']!='null' && is_string($data['photo'])) {
                $uploadResult = handleBase64Photo($data['photo'], PRODUCT_UPLOAD_DIR);
                if ($uploadResult['success']) {
                    $photoFilename = $uploadResult['filename'];
                } else {
                    $this->error($uploadResult['message'], $uploadResult['code'] ?? 400);
                    return;
                }
            }
        }
        /////////////

        $data['photo'] = $photoFilename;
        $data['company_id'] = (int)$data['company_id'];
        $data['brand_id'] = (int)$data['brand_id'];
        $data['name'] = $data['name'];
        $data['order_limit'] = (int)$data['order_limit'];
        $data['is_multiple_submission_by_one'] = (int)$data['is_multiple_submission_by_one'];

        $data['max_submission_by_one'] = ($data['is_multiple_submission_by_one']==1) ? (int)$data['max_submission_by_one'] : 1;
        $data['default_completed_order'] = (isset($data['default_completed_order'])) ? (int)$data['default_completed_order'] : 0;
        $data['googlesheet_url'] = isset($data['googlesheet_url']) ? trim((string)$data['googlesheet_url']) : '';
        $data['product_link'] = isset($data['product_link']) ? trim((string)$data['product_link']) : '';
        if ($data['product_link'] === '') {
            $this->error('product_link is required', 400);
            return;
        }
        if (!isset($data['less']) || $data['less'] === '' || !is_numeric($data['less'])) {
            $this->error('Less amount is required', 400);
            return;
        }
        $data['less'] = round((float)$data['less'], 2);
        if ($data['less'] < 0) {
            $this->error('Less amount cannot be negative.', 400);
            return;
        }
        $data['updated_by'] = (int)$user['sub'];
        $data['created_by'] = (int)$user['sub'];
        $data['updated_on'] = date('Y-m-d H:i:s');
        $data['created_on'] = date('Y-m-d H:i:s');

        // print_r($data);
        // print_r($photoFilename);
        // print_r($_FILES);
        // exit();
        $productModel = $this->model('RevoProduct');
        $result = $productModel->create($data);

        if ($result['status'] && $result['error'] === 201) {
            $this->model('RevoProductPromote')->saveSheetForCompany(
                (int)$result['id'],
                (int)$data['company_id'],
                (string)($data['googlesheet_url'] ?? ''),
                (int)$user['sub']
            );

            $response = [
                'id' => $result['id'],
                'company_id' => (int)$data['company_id'],
                'brand_id' => (int)$data['brand_id'],
                'name' => $data['name'],
                'photo' => $photoFilename,//data['photo'],
                'order_limit' => (int)$data['order_limit'],
                'is_multiple_submission_by_one' => (int)$data['is_multiple_submission_by_one'],
                'max_submission_by_one' => (int)$data['max_submission_by_one'],
                'default_completed_order' => (int)$data['default_completed_order'],
                'product_link' => $data['product_link'],
                'less' => $data['less'],
                'created_by' => (int)$data['created_by'],
            ];
            $this->success($response, 'Product created successfully', 201);
        } elseif ($result['error'] === 400) {
            $this->error($result['message'] ?? 'Invalid data for product', 400);
        } elseif ($result['error'] === 409) {
            $this->error('Product already exists', 409);
        } else {
            $this->error($result['message'] ?? 'Failed to create product', 500);
        }
    }

    /**
     * PUT/PATCH /revo-products/{id} - update product
     *
     * Body may include any updatable fields:
     * - company_id
     * - brand_id
     * - name
     * - photo
     * - order_limit
     * - is_multiple_submission_by_one
     * - max_submission_by_one
     * - default_completed_order
     * - product_link (required)
     * - updated_by
     */
    public function update()
    {

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 2) {
            $this->error('You are not authorized to update a product.', 401);
            return;
        }
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }
        $companyId = $company['company'];
        if (!$companyId) {
            $this->error('Company ID is required', 400);
            return;
        }

        if (!in_array($this->getMethod(), ['PUT', 'PATCH','POST'], true)) {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }

        $data = $_POST;//$this->getRequestBody();
        $data['company_id'] = (int)$companyId;
        $data['updated_by'] = (int)$user['sub'];
        $data['updated_on'] = date('Y-m-d H:i:s');


        $photoFilename = '';
        if (!empty($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
                        // Handle multipart/form-data
            $data['name'] = $_POST['name'] ?? '';
                        
            // Handle photo upload
            $uploadResult = handlePhotoUpload($_FILES['photo'],PRODUCT_UPLOAD_DIR);
            if ($uploadResult['success']) {
                $photoFilename = $uploadResult['filename'];
            } else {
                $this->error($uploadResult['message'], $uploadResult['code'] ?? 400);
                return;
            }
        } elseif (isset($data['photo']) && $data['photo'] !== '' && $data['photo'] !== 'null') {
            $photoFilename = (string)$data['photo'];
        }

        if ($photoFilename !== '') {
            $data['photo'] = $photoFilename;
        } else {
            unset($data['photo']);
        }
        $data['id'] = (int)$id;
        $data['company_id'] = (int)$data['company_id'];
        $data['brand_id'] = (int)$data['brand_id'];
        $data['name'] = $data['name'];
        $data['order_limit'] = (int)$data['order_limit'];
        $data['is_multiple_submission_by_one'] = (int)$data['is_multiple_submission_by_one'];
        $data['max_submission_by_one'] = (int)$data['max_submission_by_one'];
        $data['default_completed_order'] = (int)$data['default_completed_order'];
        if (array_key_exists('googlesheet_url', $data)) {
            $data['googlesheet_url'] = trim((string)$data['googlesheet_url']);
        }
        $data['product_link'] = isset($data['product_link']) ? trim((string)$data['product_link']) : '';
        if ($data['product_link'] === '') {
            $this->error('product_link is required', 400);
            return;
        }
        if (!isset($data['less']) || $data['less'] === '' || !is_numeric($data['less'])) {
            $this->error('Less amount is required', 400);
            return;
        }
        $data['less'] = round((float)$data['less'], 2);
        if ($data['less'] < 0) {
            $this->error('Less amount cannot be negative.', 400);
            return;
        }
        $data['updated_by'] = (int)$user['sub'];
        $data['created_by'] = (int)$user['sub'];
        $data['updated_on'] = date('Y-m-d H:i:s');
        $data['created_on'] = date('Y-m-d H:i:s');


        $productModel = $this->model('RevoProduct');
        $updated = $productModel->update((int)$id, $data);

        if ($updated) {
            if (array_key_exists('googlesheet_url', $data)) {
                $this->model('RevoProductPromote')->saveSheetForCompany(
                    (int)$id,
                    (int)$data['company_id'],
                    (string)$data['googlesheet_url'],
                    (int)$user['sub']
                );
            }
            $updatedProduct = $productModel->getById((int)$id);
            $this->success($updatedProduct, 'Product updated successfully');
        } else {
            $this->error('Failed to update product', 500);
        }
    }

    /**
     * DELETE /revo-products/{id} - delete product
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $deleted = $productModel->delete((int)$id);

        if ($deleted) {
            $this->success(null, 'Product deleted successfully');
        } else {
            $this->error('Failed to delete product', 500);
        }
    }

    public function promoteDemoteProduct()
    {
        
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 2) {
            $this->error('You are not authorized to promote a product.', 401);
            return;
        }

        $data = $this->getRequestBody();
        //print_r($data);
        $id = $data['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }
        $status = $data['status'] ?? null;
        if ($status === null || $status === '') {
            $this->error('Status is required', 400);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        //print_r($company);

        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }
        $companyId = $company['company'];
        if (!$companyId) {
            $this->error('Company ID is required', 400);
        }

        $productModel = $this->model('RevoProduct');
        $existingProduct = $productModel->getById((int)$id);
        if (!$existingProduct) {
            $this->error('Product not found', 404);
            return;
        }

        $less = null;
        if ((int)$status === 1) {
            if (isset($data['less']) && $data['less'] !== '' && is_numeric($data['less'])) {
                $less = round((float)$data['less'], 2);
            } elseif (isset($existingProduct['less']) && $existingProduct['less'] !== '' && is_numeric($existingProduct['less'])) {
                $less = round((float)$existingProduct['less'], 2);
            } else {
                $this->error('Less amount is required when promoting a product.', 400);
                return;
            }
            if ($less < 0) {
                $this->error('Less amount cannot be negative.', 400);
                return;
            }
        } elseif (isset($data['less']) && $data['less'] !== '' && is_numeric($data['less'])) {
            $less = round((float)$data['less'], 2);
        }

        $product = $productModel->promoteDemoteProduct((int)$id, (int)$companyId, (int)$status, $less);
        if (!$product) {
            $this->error('Product not found', 404);
            return;
        }
        $this->model('RevoNotification')->onCompanyPromotion((int)$companyId, (int)$id, (int)$status);
        $this->success($product, 'Product promoted successfully');
        
    }

    /**
     * GET /mediator/products - list products for logged-in mediator (paginated)
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 1)
     */
    public function getMediatorProducts()
    {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $brand_id = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : null;
        $has_submission = isset($_GET['has_submission']) ? (int)$_GET['has_submission'] : null;
        $has_refund = isset($_GET['has_refund']) ? (int)$_GET['has_refund'] : null;
        $companyId = isset($_GET['company_id']) ? (int)$_GET['company_id'] : 0;
        
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 3) {
            $this->error('You are not authorized to get a products list.', 401);
            return;
        }
        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }
        $mediatorId = $mediator['id'];
        if (!$mediatorId) {
            $this->error('Mediator ID is required', 400);
            return;
        }
        $productModel = $this->model('RevoProduct');
        $result = $productModel->getMediatorProductsPaginated(
            (int)$mediatorId,
            $page,
            $perPage,
            $brand_id,
            $has_submission,
            $has_refund,
            $companyId
        );
        $this->success($result, 'Products retrieved successfully');
    }

    public function getPromoteIdByProductId()
    {
        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        $productModel = $this->model('RevoProduct');
        $promoteId = $productModel->getPromoteIdByProductId((int)$id,$user['sub'],$user['role']);
        if (!$promoteId) {
            $this->error('Product not found', 404);
            return;
        }
        $this->success($promoteId, 'Product retrieved successfully');
    }

    public function getMediatorProductById()
    {
       
        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !==3) {
            $this->error('You are not authorized to get a product.', 401);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }
        $mediatorId = $mediator['id'];
        if (!$mediatorId) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $product = $productModel->getMediatorByPromoteId((int)$id,(int)$mediatorId);
        if (!$product) {
            $this->error('Product not found', 404);
            return;
        }
        $this->success($product, 'Product retrieved successfully');
    }

    /**
     * GET /user/products - list products for logged-in user (paginated)
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 1)
     */
    public function getUserProducts()
    {
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if (!isset($user['role']) || (int)$user['role'] !== 4) {
            $this->error('You are not authorized to get a products list.', 401);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $result = $productModel->getUserProductsPaginated((int)$user['sub'], $page, $perPage);

        if ($result === false) {
            $this->error('Unable to resolve connection for products', 404);
            return;
        }

        $this->success($result, 'Products retrieved successfully');
    }
    

    public function getProductByPromoteId()
    {
        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        $role = isset($user['role']) ? (int)$user['role'] : 0;
        // Company, mediator, and user can open a specific promote (promote ids differ).
        if ($role !== 2 && $role !== 3 && $role !== 4) {
            $this->error('You are not authorized to get a product.', 401);
            return;
        }
        $productModel = $this->model('RevoProduct');
        $product = $productModel->getByPromoteId((int)$id);
        if (!$product) {
            $this->error('Product not found', 404);
            return;
        }
        $this->success($product, 'Product retrieved successfully');
    }

    public function dashboard()
    {

        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }

        $userId = (int)$user['sub'];
        $userRole = (int)$user['role'];

        // Super admin (role 1) is allowed from JWT even when revo_user_roles has no row yet.
        if ($userRole !== 1) {
            $userRoleModel = $this->model('RevoUserRole');
            $userRoleArr = $userRoleModel->getRoles($userId);
            if (!$userRoleArr) {
                $this->error('User role not found', 404);
                return;
            }

            if (!in_array($userRole, $userRoleArr, false)) {
                $this->error('You are not authorized to get a dashboard.', 401);
                return;
            }
        }

        $productModel = $this->model('RevoProduct');
        $products = $productModel->getDashboard($userId, $userRole);
        if (!$products) {
            $this->error('Products not found', 404);
            return;
        }
        $this->success($products, 'Products retrieved successfully');
    }

    /**
     * GET /admin/analytics?period=30|90|365|all
     * Super-admin platform reports.
     */
    public function adminAnalytics()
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
            $this->error('You are not authorized to view platform analytics.', 403);
            return;
        }

        $period = isset($_GET['period']) ? (string)$_GET['period'] : '90';
        $report = $this->model('RevoProduct')->getAdminAnalytics($period);
        $this->success($report, 'Admin analytics retrieved successfully');
    }

    /**
     * POST /products/promote/sheet
     * Saves the Google Sheet on the caller's own promoted product.
     */
    public function savePromoteSheet()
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
        if ($role !== 2 && $role !== 3) {
            $this->error('You are not authorized to update this Google Sheet.', 403);
            return;
        }

        $data = $this->getRequestBody();
        $productId = (int)($data['product_id'] ?? 0);
        $url = trim((string)($data['googlesheet_url'] ?? ''));
        if ($productId <= 0) {
            $this->error('Product ID is required', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $product = $role === 2
            ? $productModel->getById($productId)
            : $productModel->getMediatorByPromoteId($productId, $this->mediatorIdForUser((int)$user['sub']));
        if (!$product) {
            $this->error('Product not found', 404);
            return;
        }

        $promoteModel = $this->model('RevoProductPromote');
        if ($role === 2) {
            $company = $this->model('RevoCompany')->getByUserId((int)$user['sub']);
            $companyId = (int)($company['company'] ?? 0);
            if ($companyId <= 0 || $companyId !== (int)($product['company_id'] ?? 0)) {
                $this->error('You are not authorized to update this Google Sheet.', 403);
                return;
            }
            $saved = $promoteModel->saveSheetForCompany($productId, $companyId, $url, (int)$user['sub']);
        } else {
            $mediator = $this->model('RevoMediator')->getByUserId((int)$user['sub']);
            $mediatorId = (int)($mediator['id'] ?? 0);
            if ($mediatorId <= 0) {
                $this->error('Mediator not found', 404);
                return;
            }
            $saved = $promoteModel->saveSheetForMediator($productId, $mediatorId, $url, (int)$user['sub']);
        }

        if (empty($saved['status'])) {
            $code = (int)($saved['error'] ?? 500);
            $this->error($saved['message'] ?? 'Failed to save Google Sheet', $code >= 400 ? $code : 500);
            return;
        }

        $this->success([
            'product_id' => $productId,
            'googlesheet_url' => (string)($saved['googlesheet_url'] ?? $url),
        ], 'Google Sheet saved');
    }

    private function mediatorIdForUser(int $userId): int
    {
        $mediator = $this->model('RevoMediator')->getByUserId($userId);
        return (int)($mediator['id'] ?? 0);
    }

}

