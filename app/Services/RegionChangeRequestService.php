<?php

namespace App\Services;

use App\Models\Region;
use App\Models\User;
use App\Models\UserRegionChange;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegionChangeRequestService
{
    public function create(User $user, array $data): UserRegionChange
    {
        return DB::transaction(function () use ($user, $data): UserRegionChange {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($lockedUser->regionChanges()->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages([
                    'region_change' => 'لديك طلب تغيير منطقة قيد المراجعة بالفعل.',
                ]);
            }

            $region = Region::query()->find($data['new_region_id']);
            if ($region === null || (int) $region->country_id !== (int) $data['new_country_id']) {
                throw ValidationException::withMessages([
                    'new_region_id' => 'المنطقة المحددة لا تتبع الدولة المحددة.',
                ]);
            }

            if ((int) $lockedUser->country_id === (int) $data['new_country_id']
                && (int) $lockedUser->region_id === (int) $data['new_region_id']) {
                throw ValidationException::withMessages([
                    'new_region_id' => 'يجب أن تختلف المنطقة الجديدة عن منطقتك الحالية.',
                ]);
            }

            $change = $lockedUser->regionChanges()->create([
                'old_country_id' => $lockedUser->country_id,
                'old_region_id' => $lockedUser->region_id,
                'new_country_id' => $data['new_country_id'],
                'new_region_id' => $data['new_region_id'],
                'reason' => $data['reason'],
                'requested_by' => $lockedUser->getKey(),
            ])->refresh();

            $this->audit($lockedUser, $change, 'region_change.requested', [], $this->snapshot($change));

            return $change->load(['oldCountry', 'oldRegion', 'newCountry', 'newRegion']);
        });
    }

    public function review(User $actor, UserRegionChange $change, array $data): UserRegionChange
    {
        return DB::transaction(function () use ($actor, $change, $data): UserRegionChange {
            $change = UserRegionChange::query()->lockForUpdate()->findOrFail($change->getKey());
            if ($change->status !== 'pending') {
                throw ValidationException::withMessages([
                    'decision' => 'تمت مراجعة هذا الطلب مسبقًا.',
                ]);
            }

            $before = $this->snapshot($change);
            $event = $data['decision'] === 'approve' ? 'region_change.applied' : 'region_change.rejected';
            $properties = ['decision' => $data['decision']];
            if ($data['decision'] === 'reject') {
                $properties['notes'] = $data['notes'];
                $change->status = 'rejected';
            } else {
                if (isset($data['notes'])) {
                    $properties['notes'] = $data['notes'];
                }

                $user = User::query()->lockForUpdate()->findOrFail($change->user_id);
                if ((int) $user->country_id !== (int) $change->old_country_id
                    || (int) $user->region_id !== (int) $change->old_region_id) {
                    throw ValidationException::withMessages([
                        'request' => 'تغيّرت منطقة المستخدم بعد إنشاء الطلب؛ لا يمكن تطبيقه.',
                    ]);
                }

                $region = Region::query()->find($change->new_region_id);
                if ($region === null || (int) $region->country_id !== (int) $change->new_country_id) {
                    throw ValidationException::withMessages([
                        'request' => 'الدولة والمنطقة المستهدفتان لم تعودا متطابقتين؛ لا يمكن تطبيق الطلب.',
                    ]);
                }

                $user->forceFill([
                    'country_id' => $change->new_country_id,
                    'region_id' => $change->new_region_id,
                ])->save();
                $change->status = 'applied';
            }

            $change->forceFill([
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->audit($actor, $change, $event, $before, [...$this->snapshot($change), ...$properties]);

            return $change->refresh()->load(['user', 'oldCountry', 'oldRegion', 'newCountry', 'newRegion', 'reviewer']);
        });
    }

    private function snapshot(UserRegionChange $change): array
    {
        return Arr::only($change->getAttributes(), [
            'user_id', 'old_country_id', 'old_region_id', 'new_country_id', 'new_region_id',
            'reason', 'status', 'requested_by', 'reviewed_by', 'reviewed_at',
        ]);
    }

    private function audit(User $actor, UserRegionChange $change, string $event, array $before, array $after): void
    {
        activity('admin')->causedBy($actor)->performedOn($change)
            ->tap(function ($activity) use ($actor): void {
                $activity->sensitivity = 'sensitive';
                $activity->ip_address = request()?->ip();
                $activity->user_agent = request()?->userAgent();
                $activity->context_id = $actor->effectiveAccess()->activeContextId;
            })
            ->withProperties(['before' => $before, 'after' => $after])
            ->event($event)->log($event);
    }
}
