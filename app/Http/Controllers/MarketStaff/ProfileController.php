<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Services\MarketStaffActivationService;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('market-staff.profile', [
            'marketStaff' => $this->marketStaff($request),
        ]);
    }

    public function update(
        Request $request,
        MarketStaffActivationService $activation
    ): RedirectResponse
    {
        $marketStaff = $this->marketStaff($request);

        $request->merge([
            'email' => trim((string) $request->input('email')) ?: null,
            'contact_number' => trim((string) $request->input('contact_number')) ?: null,
        ]);

        $data = $request->validate([
            'email' => [
                'nullable',
                'email',
                'max:100',
                Rule::unique('market_staff', 'email')
                    ->ignore($marketStaff->staff_id, 'staff_id'),
            ],
            'contact_number' => [
                'nullable',
                'string',
                'regex:/^[0-9]{11}$/',
            ],
        ], [
            'contact_number.regex' => 'The contact number must contain exactly 11 digits.',
        ]);

        $email = $data['email'] ?? null;
        $contactNumber = $data['contact_number'] ?? null;
        $changed = $marketStaff->email !== $email
            || $marketStaff->contact_number !== $contactNumber;

        $deliveryStatus = $activation->updateProfileContactDetails(
            $marketStaff,
            $email,
            $contactNumber
        );
        $marketStaff->refresh();

        if ($changed) {
            AuditLogger::record(
                $request,
                'profile_updated',
                'Market Staff Profile',
                'Market Staff member updated their contact details.',
                $marketStaff->staff_id
            );
        }

        $response = redirect()
            ->route('market-staff.profile.edit')
            ->with('success', 'Your contact information has been saved.');

        if ($deliveryStatus === 'queued') {
            return $response->with(
                'success',
                'Your contact information has been saved. A fresh activation email is queued for delivery.'
            );
        }

        if (in_array($deliveryStatus, ['failed', 'unconfirmed'], true)) {
            return $response->with(
                'warning',
                'Your contact information has been saved, but activation email delivery could not be confirmed. Contact an Admin for a fresh activation link.'
            );
        }

        return $response;
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }
}
