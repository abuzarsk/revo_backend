<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoMediatorController extends Controller
{
    /**
     * GET /revo-mediators - list mediators with pagination (20 per page)
     *
     * Optional query parameter: page (int, default 1)
     */
    public function index()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if ($user['role'] != 1) {
            $this->error('You are not authorized to get a mediators list.', 401);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $page = max(1, $page);

        $mediatorModel = $this->model('RevoMediator');
        $result = $mediatorModel->getPaginated($page, 20);

        $userModel = $this->model('RevoUser');
        foreach ($result['data'] as &$mediator) {
            $mediator['user'] = $userModel->getById((int)$mediator['revo_user_id']);
        }
        unset($mediator);

        $this->success($result, 'Mediators retrieved successfully');
    }

    /**
     * GET /revo-mediators/{id} - get a single mediator
     */
    public function show($id = null)
    {
        $id = $id ?? ($this->params['id'] ?? null);

        if (!$id) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$id);

        if (!$mediator) {
            $this->notFound('Mediator not found');
            return;
        }

        $this->success($mediator, 'Mediator retrieved successfully');
    }




    /**
     * POST /revo-mediators - create new mediator
     *
     * Expected JSON body fields (matching DB columns):
     * - revo_user_id
     * - profile_pic
     * - alias
     * - size
     * - group_link
     * - slot_in_a_month
     * - description
     * - created_by
     * - upated_by (optional; falls back to created_by)
     */
    public function create()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $data = $this->getRequestBody();

        $mediatorModel = $this->model('RevoMediator');
        //print_r($data);
        $result = $mediatorModel->create($data);

        if ($result['status'] && $result['error'] === 201) {
            $response = [
                'id' => $result['id'],
                'revo_user_id' => (int)$data['revo_user_id'],
                'mediator_name' => $data['revo_user_name'],
                'profile_pic' => $data['profile_pic'],
                'alias' => $data['alias'],
                'size' => (int)$data['size'],
                'group_link' => $data['group_link'],
                'slot_in_a_month' => (int)$data['slot_in_a_month'],
                'description' => $data['description'],
                'created_by' => (int)$data['created_by'],
            ];
            $this->success($response, 'Mediator created successfully', 201);
        } elseif ($result['error'] === 400) {
            $this->error($result['message'] ?? 'Invalid data for mediator', 400);
        } elseif ($result['error'] === 409) {
            $this->error('Mediator already exists', 409);
        } else {
            $this->error($result['message'] ?? 'Failed to create mediator', 500);
        }
    }

    /**
     * PUT/PATCH /revo-mediators/{id} - update mediator
     *
     * Body may include any updatable fields:
     * - revo_user_id
     * - profile_pic
     * - alias
     * - size
     * - group_link
     * - slot_in_a_month
     * - description
     * - upated_by
     */
    public function update()
    {
        if (!in_array($this->getMethod(), ['PUT', 'PATCH'], true)) {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $data = $this->getRequestBody();
        if (isset($data['alias']) && trim((string)$data['alias']) === '') {
            $this->error('Alias is required', 400);
            return;
        }
        if (isset($data['alias'])) {
            $data['alias'] = trim((string)$data['alias']);
            $companyModel = $this->model('RevoCompany');
            if ($companyModel->isAliasTaken($data['alias'], null, (int)$id)) {
                $this->error('This alias is already in use.', 409);
                return;
            }
        }

        $mediatorModel = $this->model('RevoMediator');
        $updated = $mediatorModel->update((int)$id, $data);

        if ($updated) {
            $updatedMediator = $mediatorModel->getById((int)$id);
            $this->success($updatedMediator, 'Mediator updated successfully');
        } else {
            $this->error('Failed to update mediator', 500);
        }
    }

    /**
     * DELETE /revo-mediators/{id} - delete mediator
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $deleted = $mediatorModel->delete((int)$id);

        if ($deleted) {
            $this->success(null, 'Mediator deleted successfully');
        } else {
            $this->error('Failed to delete mediator', 500);
        }
    }

    /**
     * GET /mediator/profile — mediator record for the logged-in mediator.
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

        if ((int)($user['role'] ?? 0) !== 3) {
            $this->error('You are not authorized to view a mediator profile.', 403);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        if (empty($mediator['name']) && !empty($mediator['mediator_name'])) {
            $mediator['name'] = $mediator['mediator_name'];
        }

        $this->success($mediator, 'Mediator retrieved successfully');
    }

    /**
     * POST /mediator/profile/update — update the logged-in mediator alias.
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

        if ((int)($user['role'] ?? 0) !== 3) {
            $this->error('You are not authorized to update a mediator profile.', 403);
            return;
        }

        $data = $_POST;
        if (!is_array($data) || $data === []) {
            $data = $this->getRequestBody();
        }
        if (!is_array($data)) {
            $data = [];
        }

        $alias = trim((string)($data['alias'] ?? ''));
        if ($alias === '') {
            $this->error('Alias is required', 400);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        $mediatorId = (int)$mediator['id'];
        $companyModel = $this->model('RevoCompany');
        if ($companyModel->isAliasTaken($alias, null, $mediatorId)) {
            $this->error('This alias is already in use.', 409);
            return;
        }

        $updated = $mediatorModel->update($mediatorId, [
            'alias' => $alias,
            'upated_by' => (int)$user['sub'],
        ]);
        if (!$updated) {
            $this->error('Failed to update mediator', 500);
            return;
        }

        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if ($mediator && empty($mediator['name']) && !empty($mediator['mediator_name'])) {
            $mediator['name'] = $mediator['mediator_name'];
        }

        $this->success($mediator, 'Mediator updated successfully');
    }

    /**
     * GET /admin/mediators/{id}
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
            $this->error('You are not authorized to view mediator details.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getById($id);
        if (!$mediator) {
            $this->notFound('Mediator not found');
            return;
        }

        $ownerId = (int)($mediator['revo_user_id'] ?? 0);
        if ($ownerId > 0) {
            $owner = $this->model('RevoUser')->getById($ownerId);
            if ($owner) {
                $mediator['user'] = $owner;
            }
        }

        $connectModel = $this->model('RevoConnect');
        $connectedCount = $connectModel->countConnectedUsers($id, 'mediator_id', 1);
        $blockedCount = $connectModel->countConnectedUsers($id, 'mediator_id', 3);
        $companiesConnected = count($connectModel->getMediatorConnectedCompanies($id, 1));
        $productCounts = $this->model('RevoProduct')->getAdminMediatorProductCounts($id);

        $this->success([
            'mediator' => $mediator,
            'summary' => [
                'connected_users' => $connectedCount,
                'blocked_users' => $blockedCount,
                'companies_connected' => $companiesConnected,
                'products_total' => (int)$productCounts['total'],
                'products_promoted' => (int)$productCounts['promoted'],
                'products_not_promoted' => (int)$productCounts['not_promoted'],
                'products_demoted' => (int)$productCounts['demoted'],
            ],
        ], 'Mediator detail retrieved successfully');
    }

    /**
     * GET /admin/mediators/{id}/users?page=1&per_page=20&status=1&search=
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
            $this->error('You are not authorized to view mediator users.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $mediator = $this->model('RevoMediator')->getById($id);
        if (!$mediator) {
            $this->notFound('Mediator not found');
            return;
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
            'mediator_id',
            $status,
            $page,
            $perPage,
            $search
        );

        $this->success([
            'mediator' => [
                'id' => (int)$mediator['id'],
                'name' => $mediator['name'] ?? null,
                'alias' => $mediator['alias'] ?? null,
            ],
            'status' => $status,
            'search' => $search,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
            'counts' => [
                'connected' => $this->model('RevoConnect')->countConnectedUsers($id, 'mediator_id', 1),
                'blocked' => $this->model('RevoConnect')->countConnectedUsers($id, 'mediator_id', 3),
            ],
        ], 'Mediator users retrieved successfully');
    }

    /**
     * GET /admin/mediators/{id}/products?page=1&per_page=20&promotion=all&search=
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
            $this->error('You are not authorized to view mediator products.', 403);
            return;
        }

        $id = (int)($id ?? ($this->params['id'] ?? 0));
        if ($id <= 0) {
            $this->error('Mediator ID is required', 400);
            return;
        }

        $mediator = $this->model('RevoMediator')->getById($id);
        if (!$mediator) {
            $this->notFound('Mediator not found');
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $promotion = isset($_GET['promotion']) ? (string)$_GET['promotion'] : 'all';
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';

        $productModel = $this->model('RevoProduct');
        $result = $productModel->getAdminMediatorProductsPaginated($id, $page, $perPage, $promotion, $search);
        $counts = $productModel->getAdminMediatorProductCounts($id);

        $this->success([
            'mediator' => [
                'id' => (int)$mediator['id'],
                'name' => $mediator['name'] ?? null,
                'alias' => $mediator['alias'] ?? null,
            ],
            'promotion' => $promotion,
            'search' => $search,
            'data' => $result['data'],
            'pagination' => $result['pagination'],
            'counts' => $counts,
        ], 'Mediator products retrieved successfully');
    }
}

