<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Database\EngineCatalog;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    public function __construct(private readonly EngineCatalog $engines) {}

    public function __invoke(): Response
    {
        return Inertia::render('Workspace/Index', [
            'engines' => $this->engines->all(),
            // Saved connections arrive in Phase 2; the explorer renders an honest empty state.
            'connections' => [],
        ]);
    }
}
