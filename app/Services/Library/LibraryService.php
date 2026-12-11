<?php

namespace App\Services\Library;

use App\Enums\LibraryTypeKey;
use App\Models\Library;
use App\Models\LibraryCategory;
use App\Models\LibraryType;
use App\Models\Tip;
use App\Models\User;
use App\Services\Library\Exceptions\CategoryInUse;
use App\Services\Library\Exceptions\PaidResourceLocked;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Servicio de Biblioteca: CRUD de recursos, categorías y tips, y contenedor del
 * algoritmo de tips. Los controladores solo autorizan (LibraryAccess) y delegan aquí.
 */
class LibraryService
{
    public function __construct(
        protected LibraryAccess $access,
        protected TipSelector $selector,
    ) {}

    // ---------------- Lectura (cualquier usuario activo)

    /**
     * Lista sin el contenido. Cada recurso lleva `locked` según el acceso del usuario.
     *
     * @param  array{category_id?: int|null, type?: string|null, search?: string|null}  $filters
     */
    public function list(User $user, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Library::query()
            ->select(['id', 'library_category_id', 'library_type_id', 'name', 'created_at', 'updated_at'])
            ->with(['category:id,name', 'type:id,name'])
            ->orderBy('name')
            ->orderBy('id');

        if (! empty($filters['category_id'])) {
            $query->where('library_category_id', (int) $filters['category_id']);
        }
        if (! empty($filters['type']) && ($type = LibraryTypeKey::tryFrom($filters['type']))) {
            $query->where('library_type_id', LibraryType::idFor($type));
        }
        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filters['search']).'%';
            $query->where('name', 'like', $term);
        }

        $page = $query->paginate(min(max($perPage, 1), 50));
        $canPaid = $this->access->canViewPaid($user);
        $page->getCollection()->each(fn (Library $r) => $r->setAttribute('locked', $r->isPaid() && ! $canPaid));

        return $page;
    }

    /**
     * Recurso con contenido y hasta 3 tips de su categoría.
     *
     * @return array{resource: Library, tips: list<Tip>}
     *
     * @throws PaidResourceLocked
     */
    public function show(User $user, int $id): array
    {
        $resource = Library::query()->with(['category', 'type'])->findOrFail($id);

        if (! $this->access->canViewContent($user, $resource)) {
            throw new PaidResourceLocked;
        }

        return [
            'resource' => $resource,
            'tips' => $this->tipsFor($user, $resource->library_category_id, 3),
        ];
    }

    /**
     * Algoritmo de tips: rotación diaria por usuario, opcionalmente de una categoría.
     *
     * @return list<Tip>
     */
    public function tipsFor(User $user, ?int $categoryId = null, int $limit = 3): array
    {
        $candidates = Tip::query()
            ->with('category:id,name')
            ->when($categoryId, fn ($q) => $q->where('library_category_id', $categoryId))
            ->orderBy('id')
            ->get()
            ->all();

        return $this->selector->pick($candidates, (int) $user->id, now(), min(max($limit, 1), 10));
    }

    /**
     * Todos los tips, para administrarlos (sólo el operador; la lectura normal
     * usa tipsFor, que devuelve a lo más 10).
     */
    public function allTips(?int $categoryId = null, int $perPage = 50): LengthAwarePaginator
    {
        return Tip::query()
            ->with('category:id,name')
            ->when($categoryId, fn ($q) => $q->where('library_category_id', $categoryId))
            ->orderBy('id')
            ->paginate(min(max($perPage, 1), 50));
    }

    public function tipOfTheDay(User $user): ?Tip
    {
        return $this->tipsFor($user, null, 1)[0] ?? null;
    }

    /** @return Collection<int, LibraryCategory> */
    public function categories(): Collection
    {
        return LibraryCategory::query()->withCount(['resources', 'tips'])->orderBy('name')->get();
    }

    /** @return Collection<int, LibraryType> */
    public function types(): Collection
    {
        return LibraryType::query()->orderBy('id')->get();
    }

    // ---------------- Escritura (solo operador; el controlador autoriza con LibraryAccess::canManage)

    /** @param array{library_category_id: int, type: string, name: string, content: string} $data */
    public function createResource(array $data): Library
    {
        return Library::query()->create($this->resourceAttributes($data))->load(['category', 'type']);
    }

    /** @param array{library_category_id?: int, type?: string, name?: string, content?: string} $data */
    public function updateResource(Library $resource, array $data): Library
    {
        $resource->fill($this->resourceAttributes($data))->save();

        return $resource->load(['category', 'type']);
    }

    public function deleteResource(Library $resource): void
    {
        $resource->delete();
    }

    public function createCategory(string $name): LibraryCategory
    {
        return LibraryCategory::query()->create(['name' => trim($name)]);
    }

    public function renameCategory(LibraryCategory $category, string $name): LibraryCategory
    {
        $category->update(['name' => trim($name)]);

        return $category;
    }

    /** @throws CategoryInUse */
    public function deleteCategory(LibraryCategory $category): void
    {
        DB::transaction(function () use ($category) {
            $locked = LibraryCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();

            if ($locked->resources()->exists() || $locked->tips()->exists()) {
                throw new CategoryInUse;
            }

            $locked->delete();
        });
    }

    public function createTip(int $categoryId, string $content): Tip
    {
        return Tip::query()->create(['library_category_id' => $categoryId, 'content' => trim($content)]);
    }

    /** @param array{library_category_id?: int, content?: string} $data */
    public function updateTip(Tip $tip, array $data): Tip
    {
        $tip->fill(array_filter([
            'library_category_id' => $data['library_category_id'] ?? null,
            'content' => isset($data['content']) ? trim($data['content']) : null,
        ], fn ($v) => $v !== null))->save();

        return $tip;
    }

    public function deleteTip(Tip $tip): void
    {
        $tip->delete();
    }

    /** @return array<string, mixed> */
    protected function resourceAttributes(array $data): array
    {
        $attrs = [];
        if (isset($data['library_category_id'])) {
            $attrs['library_category_id'] = (int) $data['library_category_id'];
        }
        if (isset($data['type'])) {
            $attrs['library_type_id'] = LibraryType::idFor(LibraryTypeKey::from($data['type']));
        }
        if (isset($data['name'])) {
            $attrs['name'] = trim($data['name']);
        }
        if (isset($data['content'])) {
            $attrs['content'] = $data['content'];
        }

        return $attrs;
    }
}
