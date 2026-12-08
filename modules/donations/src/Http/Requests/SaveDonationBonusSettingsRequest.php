<?php

namespace KaevCMS\Modules\Donations\Http\Requests;

use App\Http\Requests\Admin\AdminFormRequest;
use Illuminate\Validation\Validator;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;

final class SaveDonationBonusSettingsRequest extends AdminFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'snapshot' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'enabled' => ['required', 'boolean'],
            'rule_count' => ['required', 'integer', 'min:0', 'max:'.DonationBonusSettings::MAX_RULES],
            'rules' => ['sometimes', 'array', 'max:'.DonationBonusSettings::MAX_RULES],
            'rules.*' => ['required', 'array:currency,threshold,percent'],
            'rules.*.currency' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/D'],
            'rules.*.threshold' => ['required', 'string', 'max:20'],
            'rules.*.percent' => ['required', 'integer', 'min:1', 'max:'.DonationBonusSettings::MAX_PERCENT],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rules = $this->input('rules', []);
            if (! is_array($rules) || ! is_scalar($this->input('rule_count')) || (int) $this->input('rule_count') !== count($rules)) {
                $validator->errors()->add('rules', __('module-donations::messages.bonus_invalid'));
            }
        });
    }
}
