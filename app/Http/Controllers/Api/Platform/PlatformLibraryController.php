<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Library\IndexPlatformLibraryRequest;
use App\Http\Requests\Library\StoreLibraryResourceRequest;
use App\Http\Requests\Library\UpdateLibraryResourceRequest;
use App\Http\Resources\LibraryResource;
use App\Models\Library;
use App\Services\Library\LibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Biblioteca — escritura de recursos, sólo el operador de la plataforma
 * (Gate manage-library: en el Form Request o, al borrar, en el método).
 *
 * GET    /api/platform/library      lista con contenido (Administración › Recursos)
 * POST   /api/platform/library
 * PUT    /api/platform/library/{id}
 * DELETE /api/platform/library/{id}
 */
class PlatformLibraryController extends Controller
{
    public function __construct(private readonly LibraryService $library) {}

    public function index(IndexPlatformLibraryRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        return LibraryResource::collection(
            $this->library->manageList($filters, (int) ($filters['per_page'] ?? 50))->withQueryString(),
        );
    }

    public function store(StoreLibraryResourceRequest $request): JsonResponse
    {
        $resource = $this->library->createResource($request->validated());

        return (new LibraryResource($resource))->response()->setStatusCode(201);
    }

    public function update(UpdateLibraryResourceRequest $request, int $id): LibraryResource
    {
        return new LibraryResource(
            $this->library->updateResource(Library::query()->findOrFail($id), $request->validated()),
        );
    }

    public function destroy(int $id): JsonResponse
    {
        Gate::authorize('manage-library');

        $this->library->deleteResource(Library::query()->findOrFail($id));

        return response()->json(null, 204);
    }
}
