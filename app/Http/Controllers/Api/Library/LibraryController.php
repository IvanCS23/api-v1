<?php

namespace App\Http\Controllers\Api\Library;

use App\Http\Controllers\Controller;
use App\Http\Requests\Library\IndexLibraryRequest;
use App\Http\Requests\Library\LibraryTipsRequest;
use App\Http\Resources\LibraryCategoryResource;
use App\Http\Resources\LibraryResource;
use App\Http\Resources\LibraryTypeResource;
use App\Http\Resources\TipResource;
use App\Services\Library\Exceptions\PaidResourceLocked;
use App\Services\Library\LibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Biblioteca y tips: lectura para cualquier usuario activo. El contenido es
 * global (igual para todas las empresas); el de paga sólo se abre con un plan
 * comprado vigente o al operador (LibraryAccess, desde LibraryService).
 *
 * GET /api/library               lista sin contenido, con `locked`
 * GET /api/library/{id}          detalle con contenido y 3 tips de su categoría
 * GET /api/library/categories    categorías con conteos
 * GET /api/library/types         catálogo free/paid
 * GET /api/library/tips          tips del día (category_id, limit 1–10)
 * GET /api/library/tips/daily    tip del día
 */
class LibraryController extends Controller
{
    public function __construct(private readonly LibraryService $library) {}

    public function index(IndexLibraryRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        return LibraryResource::collection(
            $this->library
                ->list($request->user('api'), $filters, (int) ($filters['per_page'] ?? 15))
                ->withQueryString(),
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            ['resource' => $resource, 'tips' => $tips] = $this->library->show($request->user('api'), $id);
        } catch (PaidResourceLocked $e) {
            return response()->json(['code' => $e->errorCode(), 'message' => $e->getMessage()], 403);
        }

        return response()->json([
            ...(new LibraryResource($resource))->resolve($request),
            'tips' => TipResource::collection($tips)->resolve($request),
        ]);
    }

    public function categories(): AnonymousResourceCollection
    {
        return LibraryCategoryResource::collection($this->library->categories());
    }

    public function types(): AnonymousResourceCollection
    {
        return LibraryTypeResource::collection($this->library->types());
    }

    public function tips(LibraryTipsRequest $request): AnonymousResourceCollection
    {
        $categoryId = $request->validated('category_id');

        return TipResource::collection($this->library->tipsFor(
            $request->user('api'),
            $categoryId === null ? null : (int) $categoryId,
            (int) ($request->validated('limit') ?? 3),
        ));
    }

    public function dailyTip(Request $request): JsonResponse
    {
        $tip = $this->library->tipOfTheDay($request->user('api'));

        return response()->json(['tip' => $tip === null ? null : (new TipResource($tip))->resolve($request)]);
    }
}
