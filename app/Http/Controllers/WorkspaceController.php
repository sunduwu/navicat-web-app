<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Http\Presenters\ConnectionProfilePresenter;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\EngineCatalog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly EngineCatalog $engines,
        private readonly ConnectionProfilePresenter $presenter,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $connections = $user->hasPermission(Permission::ViewStructure)
            ? ConnectionProfile::query()->where('user_id', $user->id)->orderByRaw('folder IS NULL, folder')->orderBy('name')->get()
            : [];

        return Inertia::render('Workspace/Index', [
            'engines' => $this->engines->all(),
            'connections' => $this->presenter->collection($user, $connections),
        ]);
    }
}
