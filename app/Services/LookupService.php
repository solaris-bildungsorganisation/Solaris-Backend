<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class LookupService
{
    public const SUPPORTED_LOCALES = ['en', 'ar', 'de'];

    public const KEYS = [
        'account_types',
        'region_change_statuses',
        'invitation_statuses',
        'locales',
    ];

    public function __construct(private readonly GeoReferenceCache $geoCache) {}

    public function getLookups(string $locale, ?array $only = null): array
    {
        if ($only !== null) {
            $unknown = array_diff($only, self::KEYS);
            if (!empty($unknown)) {
                throw ValidationException::withMessages([
                    'only' => ['Unknown lookup key(s): ' . implode(', ', $unknown)],
                ]);
            }
        }

        $locale = $this->resolveLocale($locale);

        $all = [
            'account_types'          => $this->accountTypes($locale),
            'region_change_statuses' => $this->regionChangeStatuses($locale),
            'invitation_statuses'    => $this->invitationStatuses($locale),
            'locales'                => $this->locales($locale),
        ];

        if (!empty($only)) {
            $all = array_intersect_key($all, array_flip($only));
        }

        return $all;
    }

    private function resolveLocale(string $locale): string
    {
        if (in_array($locale, self::SUPPORTED_LOCALES, true)) {
            return $locale;
        }

        $available = array_column($this->geoCache->languages($locale), 'code');
        return in_array($locale, $available, true) ? $locale : 'ar';
    }

    private function accountTypes(string $locale): array
    {
        return $this->mapValues(
            ['learner', 'instructor', 'organization'],
            'lookups.account_types',
            $locale
        );
    }

    private function regionChangeStatuses(string $locale): array
    {
        return $this->mapValues(
            ['pending', 'approved', 'rejected', 'applied'],
            'lookups.region_change_statuses',
            $locale
        );
    }

    private function invitationStatuses(string $locale): array
    {
        return $this->mapValues(
            ['pending', 'accepted', 'rejected', 'expired'],
            'lookups.invitation_statuses',
            $locale
        );
    }

    private function locales(string $locale): array
    {
        return array_map(fn ($l) => [
            'code' => $l['code'],
            'name' => $l['name'],
            'dir'  => $l['direction'] ?? 'ltr',
        ], $this->geoCache->languages($locale));
    }

    private function mapValues(array $values, string $prefix, string $locale): array
    {
        return array_map(fn ($v) => [
            'value' => $v,
            'label' => __("$prefix.$v", [], $locale),
        ], $values);
    }
}
