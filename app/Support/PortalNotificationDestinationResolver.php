<?php

namespace App\Support;

use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\SuperAdmin;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

class PortalNotificationDestinationResolver
{
    private const ALLOWED_DESTINATIONS = [
        SuperAdmin::class => [
            'super-admin.administrators.show' => ['administrator'],
            'super-admin.activity-logs.show' => ['auditId'],
            'super-admin.security-center' => [],
            'super-admin.system-health' => [],
            'super-admin.backups.index' => [],
        ],
        Administrator::class => [
            'admin.vendors.edit' => ['vendor'],
            'admin.vendor-requests.show' => ['requestId'],
            'admin.vendor-self-registrations.show' => ['requestId'],
            'admin.reservation-requests.show' => ['requestId'],
            'admin.reservations.show' => ['reservation'],
            'admin.market-staff.show' => ['market_staff'],
            'admin.delinquency-cases.show' => ['caseId'],
        ],
        MarketStaff::class => [
            'market-staff.vendors.show' => ['vendorId'],
            'market-staff.stalls.show' => ['stallId'],
            'market-staff.reservations.show' => ['requestId'],
            'market-staff.requests.show' => ['requestId'],
            'market-staff.payments.show' => ['paymentId'],
        ],
        Vendor::class => [
            'vendor.dashboard' => [],
            'vendor.account' => [],
            'vendor.documents.index' => [],
            'vendor.reservations.index' => [],
            'vendor.reservations.show' => ['requestId'],
            'vendor.payments.index' => [],
        ],
    ];

    public function forDelivery(
        Model $recipient,
        ?string $routeName,
        array $parameters
    ): ?array {
        if ($routeName === null) {
            if ($parameters !== []) {
                throw new InvalidArgumentException('Destination parameters require an allowlisted route.');
            }

            return null;
        }

        $allowedRoutes = self::ALLOWED_DESTINATIONS[$recipient::class] ?? [];
        $expectedParameters = $allowedRoutes[$routeName] ?? null;

        if ($expectedParameters === null || ! Route::has($routeName)) {
            throw new InvalidArgumentException('The notification destination is not allowed for this portal.');
        }

        $route = Route::getRoutes()->getByName($routeName);
        $routeParameters = $route?->parameterNames() ?? [];
        $actualKeys = array_keys($parameters);
        sort($expectedParameters);
        sort($routeParameters);
        sort($actualKeys);

        if ($actualKeys !== $expectedParameters || $routeParameters !== $expectedParameters) {
            throw new InvalidArgumentException('The notification destination parameters are invalid.');
        }

        $validatedParameters = [];

        foreach ($expectedParameters as $parameter) {
            $validatedId = $this->positiveInteger($parameters[$parameter] ?? null);

            if ($validatedId === null) {
                throw new InvalidArgumentException('Notification destination parameters must be positive record IDs.');
            }

            $validatedParameters[$parameter] = $validatedId;
        }

        $url = route($routeName, $validatedParameters, false);

        if (! str_starts_with($url, '/') || parse_url($url, PHP_URL_HOST) !== null) {
            throw new InvalidArgumentException('Notification destinations must be internal routes.');
        }

        return [
            'route' => $routeName,
            'parameters' => $validatedParameters,
        ];
    }

    public function urlForPayload(Model $recipient, mixed $destination): ?string
    {
        if (
            ! is_array($destination)
            || ! is_string($destination['route'] ?? null)
            || ! is_array($destination['parameters'] ?? null)
        ) {
            return null;
        }

        try {
            $validated = $this->forDelivery(
                $recipient,
                $destination['route'],
                $destination['parameters']
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        return $validated === null
            ? null
            : route($validated['route'], $validated['parameters'], false);
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || ! ctype_digit($value)) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer !== false && $integer > 0 ? $integer : null;
    }
}
