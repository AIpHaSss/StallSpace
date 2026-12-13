<?php

namespace App\Support;

use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorDataValidator
{
    private const MARKET_STAFF_FIELDS = [
        'first_name',
        'middle_name',
        'last_name',
        'business_name',
        'business_type',
        'contact_number',
        'email',
        'address',
    ];

    public function administrator(Request $request, ?Vendor $vendor = null): array
    {
        $rules = $this->profileRules($vendor);
        if ($vendor === null) {
            $rules['email'] = ['required', 'email', 'max:100'];
        }
        $rules['status'] = ['required', Rule::in(Vendor::STATUSES)];
        $rules['staff_id'] = [
            'required',
            'integer',
            Rule::exists('market_staff', 'staff_id')
                ->where(function ($query) use ($vendor): void {
                    $query->where(function ($condition) use ($vendor): void {
                        $condition->where('status', 'Active');

                        if ($vendor && $vendor->staff_id) {
                            $condition->orWhere('staff_id', $vendor->staff_id);
                        }
                    });
                }),
        ];

        return $request->validate($rules, $this->messages());
    }

    public function adminAssistedRegistration(Request $request): array
    {
        $rules = $this->marketStaffRules();
        $rules['email'] = ['required', 'email', 'max:100'];
        $rules['notes'] = ['nullable', 'string', 'max:2000'];
        $rules['staff_id'] = [
            'nullable',
            'integer',
            Rule::exists('market_staff', 'staff_id')
                ->where(fn ($query) => $query->where('status', 'Active')),
        ];

        return $request->validate($rules, $this->messages());
    }

    public function marketStaffRegistration(Request $request): array
    {
        $rules = $this->marketStaffRules();
        $rules['email'] = ['required', 'email', 'max:100'];

        return $request->validate(
            $rules,
            $this->messages()
        );
    }

    public function selfRegistration(Request $request): array
    {
        $rules = $this->marketStaffRules();
        $rules['email'] = ['required', 'email', 'max:100'];

        return $request->validate($rules, $this->messages());
    }

    public function marketStaffUpdate(Request $request, Vendor $vendor): array
    {
        return $request->validate(
            $this->marketStaffRules($vendor),
            $this->messages()
        );
    }

    public function validateUpdateSubmissionData(array $data, Vendor $vendor): array
    {
        return $this->validateStoredData($data, $vendor);
    }

    public function validateRegistrationData(array $data): array
    {
        $validated = $this->validateStoredData($data);

        if (! filled($validated['email'] ?? null)) {
            throw ValidationException::withMessages([
                'email' => 'A valid vendor email address is required for sign-in codes.',
            ]);
        }

        return $validated;
    }

    public function validateUpdateData(array $data, Vendor $vendor): array
    {
        return $this->validateStoredData($data, $vendor, true);
    }

    private function profileRules(?Vendor $vendor = null): array
    {
        return [
            'first_name' => ['required', 'string', 'max:50'],
            'middle_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'business_name' => ['required', 'string', 'max:150'],
            'business_type' => $this->businessTypeRules($vendor),
            'contact_number' => [
                'required',
                'string',
                'regex:/^[0-9]{11}$/',
                Rule::unique('vendor', 'contact_number')
                    ->ignore($vendor?->vendor_id, 'vendor_id'),
            ],
            'email' => ['nullable', 'email', 'max:100'],
            'address' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function marketStaffRules(?Vendor $vendor = null, bool $partial = false): array
    {
        $rules = array_intersect_key(
            $this->profileRules($vendor),
            array_flip(self::MARKET_STAFF_FIELDS)
        );

        if ($partial) {
            foreach ($rules as $field => $fieldRules) {
                $rules[$field] = array_merge(['sometimes'], $fieldRules);
            }
        }

        return $rules;
    }

    private function businessTypeRules(?Vendor $vendor = null): array
    {
        $businessTypes = config('vendor.business_types', []);

        if (
            $vendor
            && filled($vendor->business_type)
            && ! in_array($vendor->business_type, $businessTypes, true)
        ) {
            $businessTypes[] = $vendor->business_type;
        }

        return [
            'nullable',
            'string',
            'max:100',
            Rule::in(array_merge($businessTypes, [''])),
        ];
    }

    private function validateStoredData(
        array $data,
        ?Vendor $vendor = null,
        bool $partial = false
    ): array {
        if (array_diff(array_keys($data), self::MARKET_STAFF_FIELDS) !== []) {
            throw ValidationException::withMessages([
                'request' => 'The request contains fields that cannot be changed by Market Staff.',
            ]);
        }

        return Validator::make(
            $data,
            $this->marketStaffRules($vendor, $partial),
            $this->messages()
        )->validate();
    }

    private function messages(): array
    {
        return [
            'contact_number.unique' => 'Another vendor already uses this mobile number.',
            'contact_number.regex' => 'The mobile number must contain exactly 11 digits.',
            'staff_id.required' => 'Please assign a Market Staff member to this vendor.',
            'staff_id.exists' => 'The selected Market Staff member is inactive or does not exist.',
        ];
    }
}
