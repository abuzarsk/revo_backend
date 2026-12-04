<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoConnectController extends Controller
{
    /**
     * GET /revo-connects - list all connects
     */
    public function index()
    {
        $model = $this->model('RevoConnect');
        $rows = $model->getAll();

        $this->success($rows, 'Connects retrieved successfully');
    }

    /**
     * GET /revo-connects/{id} - get a single connect
     */
    public function show($id = null)
    {
        $id = $id ?? ($this->params['id'] ?? null);

        if (!$id) {
            $this->error('Connect ID is required', 400);
            return;
        }

        $model = $this->model('RevoConnect');
        $row = $model->getById((int)$id);

        if (!$row) {
            $this->notFound('Connect not found');
            return;
        }

        $this->success($row, 'Connect retrieved successfully');
    }

    /**
     * POST /revo-connects - create new connect
     *
     * Expected JSON body fields:
     * - company_id
     * - mediator_id
     * - user_id
     * - status
     * - note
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
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }

        if($user['role'] == 3 || $user['role'] == 4){

            // if($user['role'] != 2 && $user['role'] != 3 && $user['role'] != 4){
            //     $this->error('You are not authorized to create a connect.', 401);
            //     return;
            // }
            $data = $this->getRequestBody();

            if($user['role'] == 3){
                $mediatorModel = $this->model('RevoMediator');
                $mediator = $mediatorModel->getByUserId((int)$user['sub']);
                if (!$mediator) {
                    $this->error('Mediator not found', 404);
                    return;
                }

                $data['company_id'] = (int)$data['company'];
                $data['mediator_id'] = (int)$mediator['id'];
                $data['user_id'] = -1;//(int)$data['user'];
                $data['status'] = 0;//(int)$data['status'];
                $data['note'] = isset($data['note']) ? $data['note'] : '';
                $data['created_by'] = (int)$user['sub'];
                $data['updated_by'] = (int)$user['sub'];
                $data['updated_on'] = date('Y-m-d H:i:s');
                $data['created_on'] = date('Y-m-d H:i:s');

                //check if connect already exists
                $model = $this->model('RevoConnect');
                $connect = $model->getbycompanyormediatoragainstuser((int)$data['company_id'], (int)$data['mediator_id'], -1);
                
                $active = 0;

                if(count($connect) > 0){

                  for($i = 0; $i < count($connect); $i++){
                        if($connect[$i]['status'] == 1){
                            $active = 1;
                            break;
                        }                
                    }
                }
                if($active == 1){
                    $this->error('Connect already exists', 409);
                    return;
                }
                

            }else if($user['role'] == 4){

                $data['company_id'] = (int)$data['company'];
                $data['mediator_id'] = (int)$data['mediator'];
                $data['user_id'] = (int)$user['sub'];
                $data['status'] = 1;//(int)$data['status'];
                $data['note'] = isset($data['note']) ? $data['note'] : '';
                $data['created_by'] = (int)$user['sub'];
                $data['updated_by'] = (int)$user['sub'];
                $data['updated_on'] = date('Y-m-d H:i:s');
                $data['created_on'] = date('Y-m-d H:i:s');


                //check if connect already exists
                $model = $this->model('RevoConnect');
                $userId = (int)$user['sub'];
                if ((int)$data['company_id'] > 0
                    && $model->isUserBlocked($userId, 2, (int)$data['company_id'])) {
                    $this->error('You are blocked by this company.', 403);
                    return;
                }
                if ((int)$data['mediator_id'] > 0
                    && $model->isUserBlocked($userId, 3, (int)$data['mediator_id'])) {
                    $this->error('You are blocked by this mediator.', 403);
                    return;
                }

                $connect = $model->getbycompanyormediatoragainstuser((int)$data['company_id'], (int)$data['mediator_id'], $userId);
               
                $active = 0;

                if(count($connect) > 0){

                  for($i = 0; $i < count($connect); $i++){
                        if($connect[$i]['status'] == 1){
                            $active = 1;
                            break;
                        }
                        if((int)$connect[$i]['status'] === 3){
                            $this->error('You are blocked and cannot reconnect.', 403);
                            return;
                        }
                    }
                }
                if($active == 1){
                    $this->error('Connect already exists', 409);
                    return;
                }
                

            }

            

            $model = $this->model('RevoConnect');
            $result = $model->create($data);

            if ($result['status'] && $result['error'] === 201) {
                $this->model('RevoNotification')->onConnectCreated(
                    (int)$user['role'],
                    (int)$user['sub'],
                    (int)$data['company_id'],
                    (int)$data['mediator_id']
                );
                $response = [
                    'id' => $result['id'],
                    'company_id' => (int)$data['company_id'],
                    'mediator_id' => (int)$data['mediator_id'],
                    'user_id' => (int)$data['user_id'],
                    'status' => (int)$data['status'],
                    'note' => $data['note'],
                    'created_by' => (int)$data['created_by'],
                ];
                $this->success($response, 'Connect created successfully', 201);
            } elseif ($result['error'] === 400) {
                $this->error($result['message'] ?? 'Invalid data for connect', 400);
            } elseif ($result['error'] === 409) {
                $this->error('Connect already exists', 409);
            } else {
                $this->error($result['message'] ?? 'Failed to create connect', 500);
            }
        }else{
            $this->error('You are not authorized to create a connect.', 401);
            return;
        }
    }

    /**
     * PUT/PATCH /revo-connects/{id} - update connect
     *
     * Body may include:
     * - company_id
     * - mediator_id
     * - user_id
     * - status
     * - note
     * - updated_by
     */
    public function update()
    {
        if (!in_array($this->getMethod(), ['PUT', 'PATCH','POST'], true)) {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 4){
            $this->error('You are not authorized to update a connect.', 401);
            return;
        }
        // $id = $this->params['id'] ?? null;
        // if (!$id) {
        //     $this->error('Connect ID is required', 400);
        //     return;
        // }


        $data = $this->getRequestBody();
        $id = (int)$data['id'];
        $data['updated_by'] = (int)$user['sub'];
        $data['updated_on'] = date('Y-m-d H:i:s');


        $model = $this->model('RevoConnect');
        $existing = $model->getById($id);
        if (!$existing) {
            $this->error('Connect not found', 404);
            return;
        }
        if ((int)($existing['user_id'] ?? 0) !== (int)$user['sub']) {
            $this->error('You are not authorized to update this connect.', 403);
            return;
        }
        // Blocked users cannot self-unblock or reconnect.
        if ((int)($existing['status'] ?? 0) === 3) {
            $this->error('You are blocked and cannot update this connection.', 403);
            return;
        }
        if (isset($data['status']) && (int)$data['status'] === 3) {
            $this->error('Users cannot block themselves.', 400);
            return;
        }

        $updated = $model->update((int)$id, $data);

        if ($updated) {
            $updatedRow = $model->getById((int)$id);
            $this->success($updatedRow, 'Connect updated successfully');
        } else {
            $this->error('Failed to update connect', 500);
        }
    }

    /**
     * DELETE /revo-connects/{id} - delete connect
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('Connect ID is required', 400);
            return;
        }

        $model = $this->model('RevoConnect');
        $deleted = $model->delete((int)$id);

        if ($deleted) {
            $this->success(null, 'Connect deleted successfully');
        } else {
            $this->error('Failed to delete connect', 500);
        }
    }

    public function mediatorconnectedcompanies()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 3){
            $this->error('You are not authorized to get connected companies.', 401);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        $model = $this->model('RevoConnect');
        $connects = $model->getMediatorConnectedCompanies((int)$mediator['id']);
        if (!$connects) {
            $this->error('Connects not found', 404);
            return;
        }
        $this->success($connects, 'Connects retrieved successfully');
    }

    public function mediatorrequestedcompanies()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 3){
            $this->error('You are not authorized to get requested companies.', 401);
            return;
        }
        
        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        $model = $this->model('RevoConnect');
        $connects = $model->getMediatorConnectedCompanies((int)$mediator['id'],0);
        if (!$connects) {
            $this->error('Connects not found', 404);
            return;
        }
        $this->success($connects, 'Connects retrieved successfully');
    }

    public function mediatorrejectedcompany()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 3){
            $this->error('You are not authorized to get rejected companies.', 401);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }


        $model = $this->model('RevoConnect');
        $connects = $model->getMediatorConnectedCompanies((int)$mediator['id'],2);
        if (!$connects) {
            $this->error('Connects not found', 404);
            return;
        }
        $this->success($connects, 'Connects retrieved successfully');
    }

    public function companiesconnectedmediator()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 2){
            $this->error('You are not authorized to get connected mediators.', 401);
            return;
        }

        $user_id = (int)$user['sub'];
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId($user_id);
        
        $model = $this->model('RevoConnect');
        $connects = $model->getCompaniesConnectedMediator((int)$company['company']);
        if (!$connects) {
            $this->error('Connects not found', 404);
            return;
        }
        $this->success($connects, 'Connects retrieved successfully');
    }

    public function companiesrequestedmediator()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 2){
            $this->error('You are not authorized to get requested mediators.', 401);
            return;
        }


        $user_id = (int)$user['sub'];
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId($user_id);


        $model = $this->model('RevoConnect');
        $connects = $model->getCompaniesRequestedMediator((int)$company['company']);
        if (!$connects) {
            $this->error('Connects not found', 404);
            return;
        }
        $this->success($connects, 'Connects retrieved successfully');
    }

    public function companyrejectedmediator()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 2){
            $this->error('You are not authorized to get rejected mediators.', 401);
            return;
        }   

        $user_id = (int)$user['sub'];
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId($user_id);
        

        $model = $this->model('RevoConnect');
        $connects = $model->getCompaniesRejectedMediator((int)$company['company']);
        $this->success($connects ?: [], 'Connects retrieved successfully');
    }

    public function companiespausedmediator()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if ((int)$user['role'] !== 2) {
            $this->error('You are not authorized to get paused mediators.', 403);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }

        $model = $this->model('RevoConnect');
        $connects = $model->getCompaniesPausedMediator((int)$company['company']);
        $this->success($connects ?: [], 'Connects retrieved successfully');
    }

    public function mediatorpausedcompanies()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if ((int)$user['role'] !== 3) {
            $this->error('You are not authorized to get paused companies.', 403);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);
        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        $model = $this->model('RevoConnect');
        $connects = $model->getMediatorConnectedCompanies((int)$mediator['id'], 3);
        $this->success($connects ?: [], 'Connects retrieved successfully');
    }

    public function verifymediator()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
    
        if($user['role'] != 2){
            $this->error('You are not authorized to verify mediators.', 401);
            return;
        }

        $data = $this->getRequestBody();
        $status = (int)($data['status'] ?? -1);
        if (!in_array($status, [0, 1, 2, 3], true)) {
            $this->error('Invalid mediator connection status.', 400);
            return;
        }
        if (empty($data['mediator_id'])) {
            $this->error('Mediator ID is required', 400);
            return;
        }
        if (!isset($data['note']) || trim((string)$data['note']) === '') {
            $notes = [1 => 'Accepted', 2 => 'Removed', 3 => 'Paused', 0 => 'Requested'];
            $data['note'] = $notes[$status] ?? 'Updated';
        }

        $user_id = (int)$user['sub'];
        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId($user_id);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }

        $model = $this->model('RevoConnect');
        $connect = $model->verifyMediator((int)$company['company'], $data);
        if (!$connect) {
            $this->error('Could not update mediator connection.', 404);
            return;
        }
        $this->model('RevoNotification')->onMediatorVerified(
            (int)$company['company'],
            (int)($data['mediator_id'] ?? 0),
            $status
        );
        $this->success(['status' => $status], 'Connect updated successfully');
    }


    public function getbycompanyormediatoragainstuser()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 4){
            $this->error('You are not authorized to get connect by company or mediator against user.', 401);
            return;
        }
        $data = $this->getRequestBody();
        $companyId = (int)$data['company'];
        $mediatorId = (int)$data['mediator'];
        $userId = (int)$user['sub'];
        $model = $this->model('RevoConnect');
        $connect = $model->getbycompanyormediatoragainstuser($companyId, $mediatorId, $userId);
        if (!$connect) {
            $this->error('Connect not found', 404);
            return;
        }
        $this->success($connect, 'Connect retrieved successfully');
    }

    public function companyConnectedUsers()
    {
        $this->connectedUsersForRole(2, 'company', 1);
    }

    public function mediatorConnectedUsers()
    {
        $this->connectedUsersForRole(3, 'mediator', 1);
    }

    public function companyBlockedUsers()
    {
        $this->connectedUsersForRole(2, 'company', 3);
    }

    public function mediatorBlockedUsers()
    {
        $this->connectedUsersForRole(3, 'mediator', 3);
    }

    public function companyBlockUser()
    {
        $this->blockUserForRole(2, 'company');
    }

    public function mediatorBlockUser()
    {
        $this->blockUserForRole(3, 'mediator');
    }

    private function connectedUsersForRole(int $role, string $owner, int $status = 1): void
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        if ((int)$user['role'] !== $role) {
            $this->error('You are not authorized to view connected users.', 403);
            return;
        }

        $ownerId = $this->resolveOwnerId($owner, (int)$user['sub']);
        if ($ownerId <= 0) {
            $this->error(ucfirst($owner) . ' not found', 404);
            return;
        }

        $column = $owner === 'company' ? 'company_id' : 'mediator_id';
        $users = $this->model('RevoConnect')->getConnectedUsers($ownerId, $column, $status);
        $label = $status === 3 ? 'Blocked users' : 'Connected users';
        $this->success($users, $label . ' retrieved successfully');
    }

    private function blockUserForRole(int $role, string $owner): void
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        if ((int)$user['role'] !== $role) {
            $this->error('You are not authorized to block users.', 403);
            return;
        }

        $data = $this->getRequestBody();
        $targetUserId = (int)($data['user_id'] ?? 0);
        $status = (int)($data['status'] ?? 3);
        if ($targetUserId <= 0) {
            $this->error('User ID is required', 400);
            return;
        }
        // 1 = unblock, 3 = block
        if (!in_array($status, [1, 3], true)) {
            $this->error('Invalid user connection status.', 400);
            return;
        }

        $ownerId = $this->resolveOwnerId($owner, (int)$user['sub']);
        if ($ownerId <= 0) {
            $this->error(ucfirst($owner) . ' not found', 404);
            return;
        }

        $column = $owner === 'company' ? 'company_id' : 'mediator_id';
        $connectModel = $this->model('RevoConnect');
        $existing = $connectModel->getUserOwnerConnect($targetUserId, $role, $ownerId);
        if (!$existing) {
            $this->error('User is not connected to this ' . $owner . '.', 404);
            return;
        }

        $note = isset($data['note']) ? trim((string)$data['note']) : '';
        if ($note === '') {
            $note = $status === 3
                ? ('Blocked by ' . $owner)
                : ('Unblocked by ' . $owner);
        }

        $updated = $connectModel->verifyUser(
            $ownerId,
            $column,
            $targetUserId,
            $status,
            $note,
            (int)$user['sub']
        );
        if (!$updated) {
            $this->error('Could not update user connection.', 404);
            return;
        }

        $this->success(
            ['user_id' => $targetUserId, 'status' => $status],
            $status === 3 ? 'User blocked successfully' : 'User unblocked successfully'
        );
    }

    private function resolveOwnerId(string $owner, int $userId): int
    {
        if ($owner === 'company') {
            $company = $this->model('RevoCompany')->getByUserId($userId);
            return (int)($company['company'] ?? 0);
        }
        $mediator = $this->model('RevoMediator')->getByUserId($userId);
        return (int)($mediator['id'] ?? 0);
    }

    public function getallconnections()
    {
        $user = $this->requireAuth();
        if (!$user) {
            $this->error('Authentication required. Please provide a valid token.', 401);
            return;
        }
        if($user['role'] != 4){
            $this->error('You are not authorized to get all connections.', 401);
            return;
        }
        $model = $this->model('RevoConnect');
        $connects = $model->getAllConnections((int)$user['sub']);
        $this->success($connects, 'Connections retrieved successfully');
    }


    
}

