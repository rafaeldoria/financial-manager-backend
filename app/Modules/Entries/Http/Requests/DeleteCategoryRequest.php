<?php

namespace App\Modules\Entries\Http\Requests;

use App\Modules\Entries\Models\Category;
use Illuminate\Foundation\Http\FormRequest;

final class DeleteCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        Category::forOwner($this->user()->getAuthIdentifier())->findOrFail((string) $this->route('category'));

        return true;
    }

    public function rules(): array
    {
        return ['confirmed' => ['bail', 'required', 'boolean:strict', 'accepted']];
    }
}
