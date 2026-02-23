<?php

namespace App\Http\Requests;

use App\Enums\GateAssetType;
use App\Models\Gate;
use Illuminate\Foundation\Http\FormRequest;

class WithdrawalRequest extends FormRequest
{
    public ?Gate $resolvedGate = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'asset_gate' => ['required', 'string', 'exists:gates,name'],
            'to_address' => ['required', 'string', 'regex:/^0x[0-9a-fA-F]{40}$/'],
            'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]*)(\.[0-9]+)?$/'],
        ];
    }

    /**
     * Additional validation after basic rules pass.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->any()) {
                return;
            }

            $this->resolvedGate = Gate::where('name', $this->input('asset_gate'))->first();
            if (!$this->resolvedGate) {
                return;
            }

            $gate = $this->resolvedGate;

            $amount = $this->input('amount');
            $decimals = $gate->asset_type === GateAssetType::ERC20
                ? $gate->token_decimals
                : 18;

            // Check that amount has no more decimal places than allowed
            if (str_contains($amount, '.')) {
                $decimalPart = explode('.', $amount, 2)[1];
                if (strlen($decimalPart) > $decimals) {
                    $validator->errors()->add(
                        'amount',
                        "Amount precision exceeds {$decimals} decimals for {$gate->name}."
                    );
                }
            }

            // Amount must be > 0
            if (bccomp($amount, '0', $decimals) <= 0) {
                $validator->errors()->add('amount', 'Amount must be greater than zero.');
            }
        });
    }
}
