<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Library\StoreLibraryCategoryRequest;
use App\Http\Resources\LibraryCategoryResource;
use App\Models\LibraryCategory;
use App\Services\Library\Exceptions\CategoryInUse;
use App\Services\Library\LibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Biblioteca — categorías, sólo el operador de la plataforma.
 *
 * POST   /api/platform/library/categories
 * PUT    /api/platform/library/categories/{id}
 * DELETE /api/platform/library/categories/{id}   409 LIBRARY_CATEGORY_IN_USE
 */
class PlatformLibraryCategoryController extends Controller
{
    public function __construct(private readonly LibraryService $library) {}

    public function store(StoreLibraryCategoryRequest $request): JsonResponse
    {
        $category = $this->library->createCategory($request->validated('name'));

        return (new LibraryCategoryResource($category))->response()->setStatusCode(201);
    }

    public function update(StoreLibraryCategoryRequest $request, int $id): LibraryCategoryResource
    {
        return new LibraryCategoryResource(
            $this->library->renameCategory(LibraryCategory::query()->findOrFail($id), $request->validated('name')),
        );
    }

    public function destroy(int $id): JsonResponse
    {
        Gate::authorize('manage-library');

        try {
            $this->library->deleteCategory(LibraryCategory::query()->findOrFail($id));
        } catch (CategoryInUse $e) {
            return response()->json(['code' => $e->errorCode(), 'message' => $e->getMessage()], 409);
        }

        return response()->json(null, 204);
    }
}
