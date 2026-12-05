<?php

namespace App\Modules\Entries\Http\Requests;

use App\Modules\Entries\Models\Category;
use Illuminate\Foundation\Http\FormRequest;

final class RenameCategoryRequest extends FormRequest
{
    private ?Category $category = null;

    public function authorize(): bool
    {
        $this->category();

        return true;
    }

    public function category(): Category
    {
        return $this->category ??= Category::forOwner($this->user()->getAuthIdentifier())
            ->findOrFail((string) $this->route('category'));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['missing'],
            'user_id' => ['missing'],
        ];
    }
}
