<?php

namespace App\Controllers;

use App\Core\Controller;

class RevoMessageController extends Controller
{
    public function index()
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
        if (!in_array($role, [2, 3, 4], true)) {
            $this->error('You are not authorized to view messages.', 403);
            return;
        }

        $model = $this->model('RevoMessage');
        if ($role === 4) {
            $this->success($model->threadsForUser((int)$user['sub']), 'Messages retrieved successfully');
            return;
        }

        $party = $this->partyFor($user);
        if (!$party) {
            $this->error('Account not found', 404);
            return;
        }

        $this->success(
            $model->threadsForParty($party['type'], $party['id'], $role),
            'Messages retrieved successfully'
        );
    }

    public function thread()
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
        $model = $this->model('RevoMessage');
        $target = $this->resolveThread($user, $model, false);
        if (!$target) {
            return;
        }

        $messages = $role === 4
            ? $model->threadForUser($target['user_id'], $target['party_type'], $target['party_id'])
            : $model->threadForParty($target['party_type'], $target['party_id'], $target['user_id'], $role);

        $this->success(['messages' => $messages], 'Messages retrieved successfully');
    }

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

        $body = trim((string)($this->getRequestBody()['body'] ?? ''));
        if ($body === '') {
            $this->error('Write a message before sending.', 400);
            return;
        }
        if (strlen($body) > 1000) {
            $body = substr($body, 0, 1000);
        }

        $role = (int)($user['role'] ?? 0);
        $model = $this->model('RevoMessage');
        $target = $this->resolveThread($user, $model, true);
        if (!$target) {
            return;
        }

        if ($role !== 4 && !$model->threadExists($target['user_id'], $target['party_type'], $target['party_id'])) {
            $this->error('You can reply after the member sends a message.', 403);
            return;
        }

        $message = $model->create(
            $target['user_id'],
            $target['party_type'],
            $target['party_id'],
            $role,
            $body,
            $role
        );

        $this->model('RevoNotification')->onMessage(
            $role,
            (int)$user['sub'],
            $target['user_id'],
            $target['party_type'],
            $target['party_id'],
            $body
        );

        $this->success($message, 'Message sent', 201);
    }

    /**
     * @return array{user_id: int, party_type: string, party_id: int}|null
     */
    private function resolveThread($user, $model, bool $sending): ?array
    {
        $role = (int)($user['role'] ?? 0);
        if (!in_array($role, [2, 3, 4], true)) {
            $this->error('You are not authorized to view messages.', 403);
            return null;
        }

        if ($role === 4) {
            $data = $sending ? $this->getRequestBody() : $_GET;
            $partyType = (string)($data['party_type'] ?? $data['type'] ?? '');
            $partyId = (int)($data['party_id'] ?? $data['id'] ?? 0);
            if (!in_array($partyType, ['company', 'mediator'], true) || $partyId <= 0) {
                $this->error('Choose a company or mediator.', 400);
                return null;
            }
            if (!$model->userCanMessage((int)$user['sub'], $partyType, $partyId)) {
                $this->error('You can message only a connected company or mediator.', 403);
                return null;
            }
            return [
                'user_id' => (int)$user['sub'],
                'party_type' => $partyType,
                'party_id' => $partyId,
            ];
        }

        $party = $this->partyFor($user);
        if (!$party) {
            $this->error('Account not found', 404);
            return null;
        }

        $data = $sending ? $this->getRequestBody() : $_GET;
        $memberId = (int)($data['user_id'] ?? 0);
        if ($memberId <= 0) {
            $this->error('Choose a member.', 400);
            return null;
        }

        return [
            'user_id' => $memberId,
            'party_type' => $party['type'],
            'party_id' => $party['id'],
        ];
    }

    /**
     * @return array{type: string, id: int}|null
     */
    private function partyFor(array $user): ?array
    {
        $role = (int)($user['role'] ?? 0);
        if ($role === 2) {
            $company = $this->model('RevoCompany')->getByUserId((int)$user['sub']);
            $id = (int)($company['company'] ?? 0);
            return $id > 0 ? ['type' => 'company', 'id' => $id] : null;
        }
        if ($role === 3) {
            $mediator = $this->model('RevoMediator')->getByUserId((int)$user['sub']);
            $id = (int)($mediator['id'] ?? 0);
            return $id > 0 ? ['type' => 'mediator', 'id' => $id] : null;
        }
        return null;
    }
}
