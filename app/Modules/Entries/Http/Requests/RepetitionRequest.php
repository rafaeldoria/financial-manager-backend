<?php

namespace App\Modules\Entries\Http\Requests;

use App\Modules\Entries\Schedules\Repetitions;
use Illuminate\Foundation\Http\FormRequest;

final class RepetitionRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'count' => ['required', 'integer', 'between:1,'.Repetitions::MAX],
            'token' => $creating ? ['required', 'string', 'size:64'] : ['missing'],
            'submission_id' => $creating ? ['required', 'uuid'] : ['missing'],
        ];
    }
}
