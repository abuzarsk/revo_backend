<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoFormSubmissionController extends Controller
{
    /**
     * GET /form-submissions/form?form_id={id} - list submissions by form
     */
    public function byForm()
    {
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $formId = isset($_GET['form_id']) ? (int)$_GET['form_id'] : 0;
        if (!$formId) {
            $this->error('Form ID is required', 400);
            return;
        }

        $formModel = $this->model('RevoForm');
        $form = $formModel->getById($formId);
        if (!$form) {
            $this->error('Form not found', 404);
            return;
        }

        // Company users can read submissions for their own forms
        if (isset($user['role']) && (int)$user['role'] === 2) {
            $companyModel = $this->model('RevoCompany');
            $company = $companyModel->getByUserId((int)$user['sub']);
            if (!$company) {
                $this->error('Company not found', 404);
                return;
            }

            $productModel = $this->model('RevoProduct');
            $product = $productModel->getById((int)$form['product_id']);
            if (!$product || (int)$product['company_id'] !== (int)$company['company']) {
                $this->error('You are not authorized to get submissions for this form.', 401);
                return;
            }
        } elseif (isset($user['role']) && (int)$user['role'] !== 1) {
            // Non-admin/non-company users are not allowed on byForm endpoint
            $this->error('You are not authorized to get submissions for this form.', 401);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $rows = $submissionModel->getAllByForm($formId);

        $this->success($rows, 'Form submissions retrieved successfully');
    }

    /**
     * GET /form-submissions/user - list submissions by logged-in user
     */
    public function byUser()
    {
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $rows = $submissionModel->getAllByUser((int)$user['sub']);

        $this->success($rows, 'User submissions retrieved successfully');
    }

    /**
     * POST /form-submissions - create new submission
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

        $data = $this->getRequestBody();
        $data['form_id'] = isset($data['form_id']) ? (int)$data['form_id'] : 0;
        $data['submission'] = isset($data['submission']) ? (string)$data['submission'] : '';
        $data['promote_id'] = isset($data['promote_id']) ? (int)$data['promote_id'] : 0;
        $data['user_id'] = (int)$user['sub'];
        $data['created_by'] = (int)$user['sub'];
        $data['updated_by'] = (int)$user['sub'];

        $formModel = $this->model('RevoForm');
        $form = $formModel->getById((int)$data['form_id'], (int)$user['sub']);
        if (!$form) {
            $this->error('Form not found', 404);
            return;
        }

        $promote = $this->model('RevoProductPromote')->getById((int)$data['promote_id']);
        if (!$promote) {
            $this->error('Promote not found', 404);
            return;
        }
        $commonIdValue = $promote['common_id'] ?? null;
        if ($commonIdValue !== null && $commonIdValue !== '') {
            $commonIdModel = $this->model('RevoCommonId');
            $commonId = is_numeric($commonIdValue)
                ? ($commonIdModel->getByUniqueId((int)$commonIdValue) ?: $commonIdModel->getById((int)$commonIdValue))
                : null;
            if ($commonId) {
                $connectModel = $this->model('RevoConnect');
                $userId = (int)$user['sub'];
                if ((int)$commonId['company_id'] !== -1
                    && $connectModel->isUserBlocked($userId, 2, (int)$commonId['company_id'])) {
                    $this->error('You are blocked by this company and cannot submit.', 403);
                    return;
                }
                if ((int)$commonId['mediator_id'] !== -1
                    && $connectModel->isUserBlocked($userId, 3, (int)$commonId['mediator_id'])) {
                    $this->error('You are blocked by this mediator and cannot submit.', 403);
                    return;
                }
            }
        }

        $allowMultiple = (int)($form['is_multiple_submission_by_one'] ?? 0) === 1;
        $maxSubmissions = (int)($form['max_submission_by_one'] ?? 1);
        if (!$allowMultiple || $maxSubmissions < 1) {
            $maxSubmissions = 1;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        // Limit is per promote link: company and mediator track submissions separately.
        $submissionCount = $submissionModel->countByFormIdUserIdAndPromoteId(
            (int)$data['form_id'],
            (int)$user['sub'],
            (int)$data['promote_id']
        );
        if ($submissionCount >= $maxSubmissions) {
            $this->error('You have reached the maximum number of submissions', 400);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $product = $productModel->getById((int)($promote['product_id'] ?? $form['product_id'] ?? 0));
        $orderLimit = (int)($product['order_limit'] ?? 0);
        if ($orderLimit > 0) {
            // Product order limit is shared across company + mediator promote links.
            $usedOrders = $submissionModel->countByFormId((int)$data['form_id'])
                + (int)($product['default_completed_order'] ?? 0);
            if ($usedOrders >= $orderLimit) {
                $this->error('This product has reached its order limit. No more submissions are allowed.', 400);
                return;
            }
        }

        $result = $submissionModel->create($data);

        if (isset($result['status']) && $result['status'] && isset($result['error']) && $result['error'] === 201) {
            $response = [
                'id' => $result['id'],
                'form_id' => (int)$data['form_id'],
                'promote_id' => (int)$data['promote_id'],
                'submission' => (string)$data['submission'],
                'user_id' => (int)$data['user_id'],
                'created_by' => (int)$data['created_by'],
            ];
            $this->model('RevoNotification')->onSubmission((int)$data['promote_id'], (int)$data['user_id']);
            $this->success($response, 'Form submission created successfully', 201);
        } elseif (isset($result['error']) && $result['error'] === 400) {
            $this->error(isset($result['message']) ? $result['message'] : 'Invalid data for form submission', 400);
        } elseif (isset($result['error']) && $result['error'] === 409) {
            $this->error(isset($result['message']) ? $result['message'] : 'A submission with this Order Id already exists', 409);
        } else {
            $this->error(isset($result['message']) ? $result['message'] : 'Failed to create form submission', 500);
        }
    }

    /**
     * POST /form-submissions/update - update submission
     */
    public function update()
    {
        if (!in_array($this->getMethod(), ['PUT', 'PATCH', 'POST'], true)) {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $data = $this->getRequestBody();
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if (!$id) {
            $this->error('Submission ID is required', 400);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $existing = $submissionModel->getById($id);
        if (!$existing) {
            $this->error('Submission not found', 404);
            return;
        }

        // Only submission owner or admin can update
        if ((int)$user['role'] !== 1 && (int)$existing['user_id'] !== (int)$user['sub']) {
            $this->error('You are not authorized to update this submission.', 401);
            return;
        }

        if (isset($data['form_id'])) {
            $formModel = $this->model('RevoForm');
            $form = $formModel->getById((int)$data['form_id']);
            if (!$form) {
                $this->error('Form not found', 404);
                return;
            }
            $data['form_id'] = (int)$data['form_id'];
        }

        if (isset($data['submission'])) {
            $data['submission'] = (string)$data['submission'];
        }
        $data['updated_by'] = (int)$user['sub'];

        $updated = $submissionModel->update($id, $data);
        if (is_array($updated) && ($updated['status'] ?? true) === false) {
            $this->error(
                $updated['message'] ?? 'Failed to update form submission',
                (int)($updated['error'] ?? 400)
            );
            return;
        }
        if ($updated) {
            $updatedRow = $submissionModel->getById($id);
            $this->success($updatedRow, 'Form submission updated successfully');
        } else {
            $this->error('Failed to update form submission', 500);
        }
    }

    /**
     * DELETE /form-submissions/{id} - delete submission
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = isset($this->params['id']) ? $this->params['id'] : null;
        if (!$id) {
            $this->error('Submission ID is required', 400);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $existing = $submissionModel->getById((int)$id);
        if (!$existing) {
            $this->error('Submission not found', 404);
            return;
        }

        // Only submission owner or admin can delete
        if ((int)$user['role'] !== 1 && (int)$existing['user_id'] !== (int)$user['sub']) {
            $this->error('You are not authorized to delete this submission.', 401);
            return;
        }

        $deleted = $submissionModel->delete((int)$id);
        if ($deleted) {
            $this->success(null, 'Form submission deleted successfully');
        } else {
            $this->error('Failed to delete form submission', 500);
        }
    }

    /**
     * GET /company/form-submissions/{promote_id}
     * GET /mediator/form-submissions/{promote_id}
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 1)
     */
    public function getAllByFormSubmissions()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $promote_id = isset($this->params['id']) ? (int)$this->params['id'] : 0;
        if (!$promote_id) {
            $this->error('Promote ID is required', 400);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $orderId = isset($_GET['order_id']) ? trim((string)$_GET['order_id']) : '';
        $promotedBy = isset($_GET['promoted_by']) ? trim((string)$_GET['promoted_by']) : '';

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }

        if ((int)$user['role'] !== 2 && (int)$user['role'] !== 3) {
            $this->error('You are not authorized to get form submissions.', 401);
            return;
        }

        $userRoleId = (int)$user['role'];
        $userRoleModel = $this->model('RevoUserRole');
        $userRole = $userRoleModel->getByUserIdAndRoleId((int)$user['sub'], $userRoleId, 1);
        if (!$userRole) {
            $this->error('User role not found', 404);
            return;
        }

        $mediator_id = -1;
        $company_id = -1;

        if ($userRole['revo_role_id'] == 2) {
            $companyModel = $this->model('RevoCompany');
            $company = $companyModel->getByUserId((int)$user['sub']);
            if (!$company) {
                $this->error('Company not found', 404);
                return;
            }
            $company_id = $company['company'];
        } elseif ($userRole['revo_role_id'] == 3) {
            $mediatorModel = $this->model('RevoMediator');
            $mediator = $mediatorModel->getByUserId((int)$user['sub']);
            if (!$mediator) {
                $this->error('Mediator not found', 404);
                return;
            }
            $mediator_id = $mediator['id'];
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getAllByFormSubmissionsPaginated(
            (int)$user['sub'],
            $company_id,
            $mediator_id,
            $promote_id,
            $page,
            $perPage,
            $orderId,
            $promotedBy
        );

        $this->success($result, 'Form submissions retrieved successfully');
    }

    /**
     * GET /company/submissions
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 10, max 100)
     * - product_id (int, optional)
     * - status (all|action|submitted|under_review|approved|rejected|paid)
     * - q (string, optional search)
     * - id (int, optional exact submission id)
     */
    /**
     * GET /company/users/{id}/submissions
     * GET /mediator/users/{id}/submissions
     */
    public function companyUserSubmissions()
    {
        $this->ownerUserSubmissions(2, 'company');
    }

    public function mediatorUserSubmissions()
    {
        $this->ownerUserSubmissions(3, 'mediator');
    }

    private function ownerUserSubmissions(int $role, string $ownerType): void
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $auth = $this->requireAuth();
        if (!$auth) {
            return;
        }
        if ((int)($auth['role'] ?? 0) !== $role) {
            $this->error('You are not authorized to view this user.', 403);
            return;
        }

        $targetUserId = isset($this->params['id']) ? (int)$this->params['id'] : 0;
        if ($targetUserId <= 0) {
            $this->error('User ID is required', 400);
            return;
        }

        if ($ownerType === 'company') {
            $company = $this->model('RevoCompany')->getByUserId((int)$auth['sub']);
            $ownerId = (int)($company['company'] ?? 0);
        } else {
            $mediator = $this->model('RevoMediator')->getByUserId((int)$auth['sub']);
            $ownerId = (int)($mediator['id'] ?? 0);
        }
        if ($ownerId <= 0) {
            $this->error(ucfirst($ownerType) . ' not found', 404);
            return;
        }

        $connect = $this->model('RevoConnect')->getUserOwnerConnect($targetUserId, $role, $ownerId);
        if (!$connect) {
            $this->error('User is not connected to this ' . $ownerType . '.', 404);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 20;
        $productId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;

        $result = $this->model('RevoFormSubmission')->getUserSubmissionsForOwner(
            $ownerType,
            $ownerId,
            $targetUserId,
            $page,
            $perPage,
            $productId
        );
        $result['connect'] = [
            'status' => (int)($connect['status'] ?? 0),
            'note' => (string)($connect['note'] ?? ''),
            'created_on' => (string)($connect['created_on'] ?? ''),
        ];

        $this->success($result, 'User submissions retrieved successfully');
    }

    public function companyList()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        // Company accounts only. Mediators, members, and admins cannot use this list.
        if (!isset($user['role']) || (int)$user['role'] !== 2) {
            $this->error('This submissions API is only available to companies.', 401);
            return;
        }

        $userRoleModel = $this->model('RevoUserRole');
        $userRole = $userRoleModel->getByUserIdAndRoleId((int)$user['sub'], 2, 1);
        if (!$userRole) {
            $this->error('User role not found', 404);
            return;
        }

        $companyModel = $this->model('RevoCompany');
        $company = $companyModel->getByUserId((int)$user['sub']);
        if (!$company) {
            $this->error('Company not found', 404);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
        $productId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
        $status = isset($_GET['status']) ? (string)$_GET['status'] : 'all';
        $search = isset($_GET['q']) ? (string)$_GET['q'] : '';
        $submissionId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getCompanySubmissionsPaginated(
            (int)$company['company'],
            $page,
            $perPage,
            $productId,
            $status,
            $search,
            0,
            $submissionId
        );

        $this->success($result, 'Company submissions retrieved successfully');
    }

    public function mediatorList()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)$user['role'] !== 3) {
            $this->error('You are not authorized to get mediator form submissions.', 401);
            return;
        }

        $userRoleModel = $this->model('RevoUserRole');
        $userRole = $userRoleModel->getByUserIdAndRoleId((int)$user['sub'], 3, 1);
        if (!$userRole) {
            $this->error('User role not found', 404);
            return;
        }

        $mediatorModel = $this->model('RevoMediator');
        $mediator = $mediatorModel->getByUserId((int)$user['sub']);

        if (!$mediator) {
            $this->error('Mediator not found', 404);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $productId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
        $status = isset($_GET['status']) ? (string)$_GET['status'] : 'all';
        $search = isset($_GET['q']) ? (string)$_GET['q'] : '';
        $submissionId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getAllByMediatorSubmissionsPaginated(
            (int)$mediator['id'],
            $page,
            $perPage,
            $productId,
            $status,
            $search,
            $submissionId
        );
        $this->success($result, 'Mediator submissions retrieved successfully');
    }

    /**
     * GET /user/form-submissions/{promote_id} - list user submissions for a promote (paginated)
     *
     * Query parameters:
     * - page (int, default 1)
     * - per_page (int, default 1)
     */
    public function getUserSubmissions()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $promoteId = isset($this->params['id']) ? (int)$this->params['id'] : 0;
        if (!$promoteId) {
            $this->error('Promote ID is required', 400);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)$user['role'] !== 4) {
            $this->error('You are not authorized to get user form submissions.', 401);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getAllByUserSubmissionsPaginated(
            (int)$user['sub'],
            $promoteId,
            1,
            $page,
            $perPage
        );
        $this->success($result, 'User submissions retrieved successfully');
    }

    /**
     * GET /user/refundForm-submissions/{promote_id} - refund form submissions (form_type=2, paginated)
     */
    public function getUserRefundSubmissions()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $promoteId = isset($this->params['id']) ? (int)$this->params['id'] : 0;
        if (!$promoteId) {
            $this->error('Promote ID is required', 400);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 1;
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)$user['role'] !== 4) {
            $this->error('You are not authorized to get user form submissions.', 401);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getAllByUserSubmissionsPaginated(
            (int)$user['sub'],
            $promoteId,
            2,
            $page,
            $perPage
        );
        $this->success($result, 'User submissions retrieved successfully');
    }

    public function getRefundFormBySubmissionId()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }
        $id = isset($this->params['id']) ? $this->params['id'] : null;
        if (!$id) {
            $this->error('Submission ID is required', 400);
            return;
        }
        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)$user['role'] != 4) {
            $this->error('You are not authorized to get user form submissions.', 401);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $rows = $submissionModel->getById((int)$id);

        $refundSubmissionModel = $this->model('RevoRefundSubmission');
        $refundRows = $refundSubmissionModel->getAllBySubmissionId((int)$id);
        foreach ($refundRows as $refundRow) {
            if ((int)($refundRow['accept_status'] ?? 0) !== 2) {
                $this->error('You have already submitted a refund for this form.', 400);
                return;
            }
        }
        $form = null;
        if ($rows != null) {
            $frow = $rows;
            $formModel = $this->model('RevoForm');
            $form = $formModel->getByPromoteId((int)$frow['promote_id'], (int)$user['sub'], 2);
            if ($form) {
                $form['promote_id'] = (int)($form['promote_id'] ?? $frow['promote_id'] ?? 0);
                $form['product_id'] = (int)($form['product_id'] ?? $frow['product_id'] ?? 0);
                $form['submission_id'] = (int)$id;
                $this->success($form, 'Form retrieved successfully');
                return;
            } else {
                $this->error('Form not found', 404);
                return;
            }
        }

        $this->success($form, 'Submission retrieved successfully');
    }

    public function getExcel()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = isset($this->params['id']) ? $this->params['id'] : null;
        if (!$id) {
            $this->error('Product ID is required', 400);
            return;
        }

        $user = $this->requireAuth();
        if (!$user) {
            return;
        }
        if ((int)$user['role'] > 3) {
            $this->error('You are not authorized to get user form submissions.', 401);
            return;
        }

        $productModel = $this->model('RevoProduct');
        $product = $productModel->getById((int)$id);
        if (!$product) {
            $this->error('Product not found', 404);
            return;
        }

        $formId = isset($product['form_id']) ? (int)$product['form_id'] : 0;
        if (!$formId) {
            $this->error('Form not found for this product', 404);
            return;
        }

        $submissionModel = $this->model('RevoFormSubmission');
        $result = $submissionModel->getExcel($formId);
        if (!(isset($result['status']) && $result['status'])) {
            $this->error(isset($result['message']) ? $result['message'] : 'Failed to generate CSV', 500);
            return;
        }

        $this->success($result, 'CSV generated successfully');
    }
}
