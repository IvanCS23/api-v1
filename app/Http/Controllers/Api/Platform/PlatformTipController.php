<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Library\IndexPlatformTipsRequest;
use App\Http\Requests\Library\StoreTipRequest;
use App\Http\Requests\Library\UpdateTipRequest;
use App\Http\Resources\TipResource;
use App\Models\Tip;
use App\Services\Library\LibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Tips — administración, sólo el operador de la plataforma.
 *
 * GET    /api/platform/library/tips        todos (category_id opcional, paginado)
 * POST   /api/platform/library/tips
 * PUT    /api/platform/library/tips/{id}
 * DELETE /api/platform/library/tips/{id}
 */
class PlatformTipController extends Controller
{
    public function __construct(private readonly LibraryService $library) {}

    public function index(IndexPlatformTipsRequest $request): AnonymousResourceCollection
    {
        $categoryId = $request->validated('category_id');

        return TipResource::collection(
            $this->library->allTips($categoryId === null ? null : (int) $categoryId)->withQueryString(),
        );
    }

    public function store(StoreTipRequest $request): JsonResponse
    {
        $tip = $this->library->createTip(
            (int) $request->validated('library_category_id'),
            $request->validated('content'),
            $request->validated('title'),
        );

        return (new TipResource($tip->load('category:id,name')))->response()->setStatusCode(201);
    }

    public function update(UpdateTipRequest $request, int $id): TipResource
    {
        $tip = $this->library->updateTip(Tip::query()->findOrFail($id), $request->validated());

        return new TipResource($tip->load('category:id,name'));
    }

    public function destroy(int $id): JsonResponse
    {
        Gate::authorize('manage-library');

        $this->library->deleteTip(Tip::query()->findOrFail($id));

        return response()->json(null, 204);
    }
}
