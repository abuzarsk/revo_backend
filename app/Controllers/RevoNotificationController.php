<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoNotificationController extends Controller
{
    public function index()
    {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 405);
            return;
        }

        $actor = $this->actor();
        if (!$actor) {
            return;
        }

        $model = $this->model('RevoNotification');
        $this->success($model->listFor($actor['user_id'], $actor['role']), 'Notifications retrieved successfully');
    }

    public function read()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $actor = $this->actor();
        if (!$actor) {
            return;
        }

        $data = $this->getRequestBody();
        $model = $this->model('RevoNotification');
        if (!empty($data['all'])) {
            $model->markAllRead($actor['user_id'], $actor['role']);
        } else {
            $id = (int)($data['id'] ?? 0);
            if ($id <= 0) {
                $this->error('Notification ID is required', 400);
                return;
            }
            $model->markRead($actor['user_id'], $actor['role'], $id);
        }

        $this->success(null, 'Notification updated');
    }

    public function clear()
    {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 405);
            return;
        }

        $actor = $this->actor();
        if (!$actor) {
            return;
        }

        $this->model('RevoNotification')->clear($actor['user_id'], $actor['role']);
        $this->success(null, 'Notifications cleared');
    }

    /**
     * @return array{user_id: int, role: int}|null
     */
    private function actor(): ?array
    {
        $user = $this->requireAuth();
        if (!$user) {
            return null;
        }
        $role = (int)($user['role'] ?? 0);
        if (!in_array($role, [2, 3, 4], true)) {
            $this->error('You are not authorized to view notifications.', 403);
            return null;
        }
        return [
            'user_id' => (int)$user['sub'],
            'role' => $role,
        ];
    }
}
