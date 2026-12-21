<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetPasswordRequest;
use App\Http\Requests\Admin\SaveUserRequest;
use App\Models\User;
use App\Services\Access\UserAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Users tab (Phase 9A). Every route needs users.manage; escalation rules live in
 * UserAdministration.
 */
class UserController extends Controller
{
    private const LISTED = 500;

    public function __construct(private readonly UserAdministration $users) {}

    public function index(Request $request): JsonResponse
    {
        $q = trim($request->string('q')->limit(100, '')->toString());
        $like = '%'.addcslashes($q, '%_\\').'%';

        $users = User::query()
            ->when($q !== '', static fn ($query) => $query->where(static fn ($query) => $query->where('name', 'like', $like)->orWhere('email', 'like', $like)))
            ->orderBy('name')
            ->limit(self::LISTED)
            ->get();

        return response()->json(['data' => $users->map(self::present(...))->values()->all()]);
    }

    public function store(SaveUserRequest $request): JsonResponse
    {
        $user = $this->users->create(
            $this->actor($request),
            $request->string('name')->toString(),
            $request->string('email')->toString(),
            $request->role(),
            $request->string('password')->toString(),
        );

        return response()->json(['data' => self::present($user)], 201);
    }

    public function update(SaveUserRequest $request, User $user): JsonResponse
    {
        $user = $this->users->update($this->actor($request), $user, $request->string('name')->toString(), $request->string('email')->toString(), $request->role());

        return response()->json(['data' => self::present($user)]);
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        return response()->json(['data' => self::present($this->users->deactivate($this->actor($request), $user))]);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        return response()->json(['data' => self::present($this->users->reactivate($this->actor($request), $user))]);
    }

    public function resetPassword(ResetPasswordRequest $request, User $user): JsonResponse
    {
        return response()->json(['data' => self::present($this->users->resetPassword($this->actor($request), $user, $request->string('password')->toString()))]);
    }

    public function assignableRoles(Request $request): JsonResponse
    {
        return response()->json(['data' => array_map(
            static fn (Role $role): array => ['value' => $role->value, 'label' => $role->label()],
            $this->users->assignable($this->actor($request)),
        )]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'roleLabel' => $user->role->label(),
            'active' => $user->is_active,
            'lastLoginAt' => $user->last_login_at?->toAtomString(),
            'mustChangePassword' => $user->must_change_password,
        ];
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
