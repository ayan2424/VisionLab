<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('start', $this->route('assignment'));
    }

    public function rules(): array
    {
        return [
            'assignment_id' => ['sometimes', 'integer', 'in:'.$this->route('assignment')->id],
            'submission_notes' => ['nullable', 'string', 'max:5000'],
            'workspace_snapshot_id' => 'prohibited',
            'attachments' => 'prohibited',
            'code_snapshot' => 'prohibited',
        ];
    }
}
