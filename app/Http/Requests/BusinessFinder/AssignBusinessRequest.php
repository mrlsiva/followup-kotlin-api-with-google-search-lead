<?php

namespace App\Http\Requests\BusinessFinder;

use App\Enums\LeadPriority;
use App\Enums\LeadStatus;
use App\Http\Requests\Concerns\ParsesNextFollowup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Assign one business (POST .../leads/{id}/assign) or many (POST .../leads/bulk-assign, `ids[]`) to a salesperson.
 * `assign_to` = user id, or null to take the assignment back. `save_to_crm` also creates the CRM lead for them.
 */
class AssignBusinessRequest extends FormRequest
{
    use ParsesNextFollowup;

    public function rules(): array
    {
        return [
            'assign_to' => ['present', 'nullable', 'integer', 'required_if_accepted:save_to_crm'],
            'save_to_crm' => ['nullable', 'boolean'],
            'on_duplicate' => ['nullable', Rule::in(['reject', 'link'])],
            'priority' => ['nullable', Rule::enum(LeadPriority::class)],
            'lead_status' => ['nullable', Rule::enum(LeadStatus::class)],
            ...$this->nextFollowupRules(),
            ...($this->route('businessLead') ? [] : [
                'ids' => ['required', 'array', 'min:1', 'max:200'],
                'ids.*' => ['integer', 'distinct'],
            ]),
        ];
    }

    public function messages(): array
    {
        return ['assign_to.required_if_accepted' => 'Pick the salesperson who gets the CRM lead.'];
    }

    public function withValidator($validator): void
    {
        $this->validateNextIsFuture($validator);
    }

    public function assignToId(): ?int
    {
        return $this->filled('assign_to') ? $this->integer('assign_to') : null;
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map('intval', (array) $this->input('ids', []));
    }

    public function options(): array
    {
        return [
            'save_to_crm' => $this->boolean('save_to_crm'),
            'on_duplicate' => $this->input('on_duplicate', 'reject'),
            'priority' => $this->input('priority'),
            'status' => $this->input('lead_status'),
            'next_at' => $this->nextFollowupAt(),
        ];
    }
}
