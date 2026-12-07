<?php

namespace App\Modules\Entries\Http\Controllers;

use App\Modules\Entries\Http\Requests\CreateCategoryRequest;
use App\Modules\Entries\Http\Requests\DeleteCategoryRequest;
use App\Modules\Entries\Http\Requests\RenameCategoryRequest;
use App\Modules\Entries\Models\Category;
use App\Modules\Entries\Models\Entry;
use App\Modules\Entries\Models\InstallmentPlan;
use App\Modules\Entries\Models\RecurringSeries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CategoryController
{
    public function index(Request $request): JsonResponse
    {
        $categories = Category::visibleTo($request->user()->getAuthIdentifier())->orderByDesc('id')->get();

        return response()->json(['data' => $categories->map($this->categoryData(...))], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(CreateCategoryRequest $request): JsonResponse
    {
        $category = new Category($request->safe()->only(['name', 'type']));
        $category->user_id = $request->user()->getAuthIdentifier();

        $category->save();

        return response()->json(['data' => $this->categoryData($category)], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $category): JsonResponse
    {
        $ownedCategory = Category::forOwner($request->user()->getAuthIdentifier())->findOrFail($category);

        return $this->categoryDetails($ownedCategory);
    }

    public function update(RenameCategoryRequest $request): JsonResponse
    {
        $category = $request->category();
        $category->update(['name' => $request->validated('name')]);

        return $this->categoryDetails($category);
    }

    public function destroy(DeleteCategoryRequest $request, string $category): Response
    {
        DB::transaction(function () use ($request, $category): void {
            $owned = Category::forOwner($request->user()->getAuthIdentifier())->lockForUpdate()->findOrFail($category);
            if (Entry::where('category_id', $owned->getKey())->exists()
                || RecurringSeries::where('category_id', $owned->getKey())->exists()
                || InstallmentPlan::where('category_id', $owned->getKey())->exists()) {
                throw ValidationException::withMessages(['category' => 'This category is in use and cannot be deleted.']);
            }
            $owned->delete();
        }, 3);

        return response()->noContent();
    }

    private function categoryDetails(Category $category): JsonResponse
    {
        return response()->json(['data' => $this->categoryData($category)], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function categoryData(Category $category): array
    {
        return [
            'id' => $category->getKey(),
            'name' => $category->name,
            'type' => $category->type,
            'origin' => $category->user_id === null ? 'predefined' : 'custom',
        ];
    }
}
