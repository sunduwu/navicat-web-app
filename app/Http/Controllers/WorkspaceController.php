<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Http\Presenters\ConnectionProfilePresenter;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Database\EngineCatalog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly EngineCatalog $engines,
        private readonly ConnectionProfilePresenter $presenter,
        private readonly ConnectionAccess $access,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // Until a password typed by an administrator is changed, the page shows nothing else.
        $connections = $user->hasPermission(Permission::ViewStructure) && ! $user->must_change_password
            ? $this->access->accessible($user)->with('user')->orderByRaw('folder IS NULL, folder')->orderBy('name')->get()
            : [];

        return Inertia::render('Workspace/Index', [
            'engines' => $this->engines->all(),
            'connections' => $this->presenter->collection($user, $connections),
        ]);
    }
}
