<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoUserController extends Controller
{
    /**
     * GET /admin/users - list users with pagination (20 per page).
     * Optional query: page (int, default 1).
     * Super-admin only.
     */
    public function index()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $auth = $this->requireAuth();
        if (!$auth) {
            return;
        }
        if ((int)($auth['role'] ?? 0) !== 1) {
            $this->error('You are not authorized to list users.', 403);
            return;
        }

        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $page = max(1, $page);

        $userModel = $this->model('RevoUser');
        $result = $userModel->getPaginated($page, 20);

        $roleModel = $this->model('RevoUserRole');
        foreach ($result['data'] as &$user) {
            $user['roles'] = $roleModel->getRoles((int)$user['revo_user_id']);
        }
        unset($user);

        $this->success($result, 'Users retrieved successfully');
    }

    /**
     * GET /revo-users/{id} - get a single user
     */
    public function show($id = null)
    {
        $id = $id ?? ($this->params['id'] ?? null);

        if (!$id) {
            $this->error('User ID is required', 400);
            return;
        }

        $userModel = $this->model('RevoUser');
        $user = $userModel->getById((int)$id);

        if (!$user) {
            $this->notFound('User not found');
            return;
        }

        $this->success($user, 'User retrieved successfully');
    }

    /**
     * GET /revo-users/check?email={email}&phone={phone}
     * Check if a user exists by email and/or phone.
     * At least one of email or phone must be provided via query parameter.
     */
    /**
     * POST /revo-users - create new user
     *
     * Expected JSON body fields (matching DB columns):
     * - revo_user_name
     * - revo_user_email
     * - revo_user_phone
     * - revo_user_password (plain text; will be hashed)
     * - revo_user_default_role
     * - revo_user_created_source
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

        $userModel = $this->model('RevoUser');
        $result = $userModel->create($data);

        if ($result['status'] && $result['error'] === 201) {
            $response = [
                'revo_user_id' => $result['id'],
                'revo_user_name' => $data['revo_user_name'],
                'revo_user_email' => $data['revo_user_email'],
                'revo_user_phone' => $data['revo_user_phone'],
                'revo_user_default_role' => (int)$data['revo_user_default_role'],
                'revo_user_created_source' => $data['revo_user_created_source'],
                'created_by' => (int)$data['created_by'],
            ];
            $this->success($response, 'User created successfully', 201);
        } elseif ($result['error'] === 400) {
            $this->error($result['message'] ?? 'Invalid data for user', 400);
        } elseif ($result['error'] === 409) {
            $this->error('User with given email already exists', 409);
        } else {
            $this->error($result['message'] ?? 'Failed to create user', 500);
        }
    }

    public function getByEmail(string $email): array
    {
        $userModel = $this->model('RevoUser');
        return $userModel->getByEmail($email);
    }

    public function getByPhone(string $phone): array
    {
        $userModel = $this->model('RevoUser');
        return $userModel->getByPhone($phone);
    }

    public function getByEmailOrPhone(string $email, string $phone): array
    {
        $userModel = $this->model('RevoUser');
        return $userModel->getByEmailOrPhone($email, $phone);
    }


    public function verifyCredentials(string $password,string $emailormobile,string $val)
    {
        $userModel = $this->model('RevoUser');
        return $userModel->verifyCredentials($password, $emailormobile, $val);
    }

    /**
     * PUT/PATCH /revo-users/{id} - update user
     *
     * Body may include any updatable fields:
     * - revo_user_name
     * - revo_user_email
     * - revo_user_phone
     * - revo_user_password (plain text; will be hashed)
     * - revo_user_default_role
     * - revo_user_created_source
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
            $this->error('User ID is required', 400);
            return;
        }

        $data = $this->getRequestBody();

        $userModel = $this->model('RevoUser');
        $updated = $userModel->update((int)$id, $data);

        if ($updated) {
            $updatedUser = $userModel->getById((int)$id);
            $this->success($updatedUser, 'User updated successfully');
        } else {
            $this->error('Failed to update user', 500);
        }
    }

    /**
     * DELETE /revo-users/{id} - delete user
     */
    public function delete()
    {
        if ($this->getMethod() !== 'DELETE') {
            $this->error('Method not allowed', 405);
            return;
        }

        $id = $this->params['id'] ?? null;
        if (!$id) {
            $this->error('User ID is required', 400);
            return;
        }

        $userModel = $this->model('RevoUser');
        $deleted = $userModel->delete((int)$id);

        if ($deleted) {
            $this->success(null, 'User deleted successfully');
        } else {
            $this->error('Failed to delete user', 500);
        }
    }

    public function formimageupload()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $data = $this->getRequestBody();
        $user = $this->verifyAuth();
        if ($user) {
         
        
       
        // if (!isset($user['role']) || (int)$user['role'] !== 4) {
        //     $this->error('You are not authorized to update a brand.', 401);
        //     return;
        // }
        

            $userModel = $this->model('RevoUser');

            $user = $userModel->getById($user['sub']);
            if (!$user) {
                $this->error('User not found', 404);
                return;
            }
        }

        if($_FILES['image']) {
        
            $data = $this->getRequestBody();
            $image = $_FILES['image'];
            $image = handlePhotoUpload($image, FORM_IMAGE_UPLOAD_DIR);
            $this->success($image, 'Image uploaded successfully');
        }else{
            $this->error('Image is required', 400);
            return;
        }
    }

    /**
     * GET /user/profile — profile for the logged-in user.
     */
    public function profile()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $auth = $this->requireAuth();
        if (!$auth) {
            return;
        }
        if ((int)($auth['role'] ?? 0) !== 4) {
            $this->error('Profile is available on a user account.', 403);
            return;
        }

        $userModel = $this->model('RevoUser');
        $row = $userModel->getById((int)$auth['sub']);
        if (!$row) {
            $this->error('User not found', 404);
            return;
        }

        $this->success($this->presentProfile($row), 'Profile retrieved successfully');
    }

    /**
     * POST /user/profile/update — save the logged-in user's profile.
     */
    public function updateProfile()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $auth = $this->requireAuth();
        if (!$auth) {
            return;
        }
        if ((int)($auth['role'] ?? 0) !== 4) {
            $this->error('Profile is available on a user account.', 403);
            return;
        }

        $data = $_POST;
        if (!is_array($data) || $data === []) {
            $data = $this->getRequestBody();
        }
        if (!is_array($data)) {
            $data = [];
        }

        $name = trim((string)($data['name'] ?? ''));
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $phone = trim((string)($data['phone'] ?? ''));
        if (strlen($name) < 2) {
            $this->error('Name must be at least 2 characters.', 400);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Enter a valid email address.', 400);
            return;
        }
        if ($phone === '' || strlen($phone) > 15) {
            $this->error('Enter a phone number up to 15 characters.', 400);
            return;
        }

        $userId = (int)$auth['sub'];
        $userModel = $this->model('RevoUser');
        $byEmail = $userModel->getByEmail($email);
        if ($byEmail && (int)($byEmail['revo_user_id'] ?? 0) !== $userId) {
            $this->error('This email is already used by another account.', 409);
            return;
        }
        $byPhone = $userModel->getByPhone($phone);
        if ($byPhone && (int)($byPhone['revo_user_id'] ?? 0) !== $userId) {
            $this->error('This phone number is already used by another account.', 409);
            return;
        }

        $payload = [
            'revo_user_name' => $name,
            'revo_user_email' => $email,
            'revo_user_phone' => $phone,
            'revo_user_organization' => mb_substr(trim((string)($data['organization'] ?? '')), 0, 100),
            'revo_user_location' => mb_substr(trim((string)($data['location'] ?? '')), 0, 100),
            'revo_user_bio' => mb_substr(trim((string)($data['bio'] ?? '')), 0, 300),
            'revo_user_interests' => $this->profileInterests($data['interests'] ?? ''),
            'updated_by' => $userId,
        ];

        if (!empty($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadResult = handlePhotoUpload($_FILES['photo'], USER_UPLOAD_DIR);
            if (!$uploadResult['success']) {
                $this->error($uploadResult['message'], $uploadResult['code'] ?? 400);
                return;
            }
            $payload['revo_user_photo'] = $uploadResult['filename'];
        } elseif ((string)($data['remove_photo'] ?? '') === '1') {
            $payload['revo_user_photo'] = '';
        }

        $updated = $userModel->update($userId, $payload);
        if (!$updated) {
            $this->error('Failed to update profile', 500);
            return;
        }

        $row = $userModel->getById($userId);
        $this->success($row ? $this->presentProfile($row) : null, 'Profile updated successfully');
    }

    private function profileInterests($value): string
    {
        $allowed = ['Audio', 'Wearables', 'Accessories', 'Beauty', 'Fashion', 'Home'];
        $parts = is_array($value) ? $value : explode(',', (string)$value);
        $picked = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            foreach ($allowed as $item) {
                if (strcasecmp($part, $item) === 0 && !in_array($item, $picked, true)) {
                    $picked[] = $item;
                }
            }
        }
        return implode(',', $picked);
    }

    private function presentProfile(array $row): array
    {
        $photo = basename(trim((string)($row['revo_user_photo'] ?? '')));
        $interests = array_values(array_filter(array_map('trim', explode(',', (string)($row['revo_user_interests'] ?? '')))));
        return [
            'id' => (int)($row['revo_user_id'] ?? 0),
            'name' => (string)($row['revo_user_name'] ?? ''),
            'email' => (string)($row['revo_user_email'] ?? ''),
            'phone' => (string)($row['revo_user_phone'] ?? ''),
            'organization' => (string)($row['revo_user_organization'] ?? ''),
            'location' => (string)($row['revo_user_location'] ?? ''),
            'bio' => (string)($row['revo_user_bio'] ?? ''),
            'interests' => $interests,
            'photo' => $photo,
            'photo_url' => $photo !== '' ? BASE_URL . 'uploads/users/' . $photo : '',
            'created_source' => (string)($row['revo_user_created_source'] ?? ''),
            'created_on' => (string)($row['created_on'] ?? ''),
            'updated_on' => (string)($row['updated_on'] ?? ''),
        ];
    }
}

