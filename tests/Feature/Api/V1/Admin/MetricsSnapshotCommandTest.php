<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AccountTypeRequest;
use App\Models\MetricSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Command\Command;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class MetricsSnapshotCommandTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private const SNAPSHOT_DATE = '2025-01-15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_command_snapshots_all_wave_one_metrics_and_excludes_soft_deleted_records(): void
    {
        $country = $this->makeCountry('SY');
        $region = $this->makeRegion($country);
        $ngo = $this->makeOrganization($country, $region, 'ngo', 'active');
        $this->setCreatedAt('organizations', $ngo->getKey(), self::SNAPSHOT_DATE);
        $employer = $this->makeOrganization($country, $region, 'employer', 'pending');
        $this->setCreatedAt('organizations', $employer->getKey(), self::SNAPSHOT_DATE);
        $partner = $this->makeOrganization($country, $region, 'partner', 'active');
        $this->setCreatedAt('organizations', $partner->getKey(), '2025-01-16');
        $deletedOrganization = $this->makeOrganization($country, $region, 'government', 'active');
        $this->setCreatedAt('organizations', $deletedOrganization->getKey(), self::SNAPSHOT_DATE);
        $deletedOrganization->delete();

        $activeToday = $this->createUser(self::SNAPSHOT_DATE, 'active', $country->getKey(), $region->getKey());
        $suspendedToday = $this->createUser(self::SNAPSHOT_DATE, 'suspended', $country->getKey(), $region->getKey());
        $activeBefore = $this->createUser('2025-01-14', 'active', $country->getKey(), $region->getKey());
        $activeAfter = $this->createUser('2025-01-16', 'active', $country->getKey(), $region->getKey());
        $deletedUser = $this->createUser(self::SNAPSHOT_DATE, 'active', $country->getKey(), $region->getKey());
        $deletedUser->delete();

        $this->addContext($activeToday, 'learning');
        $this->addContext($activeBefore, 'learning');
        $this->addContext($suspendedToday, 'learning');
        $this->addContext($activeAfter, 'teaching');
        $this->addContext($deletedUser, 'learning');

        AccountTypeRequest::factory()->create([
            'user_id' => $activeToday->getKey(),
            'created_at' => self::SNAPSHOT_DATE.' 12:00:00',
        ]);
        AccountTypeRequest::factory()->create([
            'user_id' => $deletedUser->getKey(),
            'created_at' => self::SNAPSHOT_DATE.' 12:00:00',
        ]);
        AccountTypeRequest::factory()->underReview()->create([
            'user_id' => $suspendedToday->getKey(),
            'created_at' => self::SNAPSHOT_DATE.' 12:00:00',
        ]);
        AccountTypeRequest::factory()->create([
            'user_id' => $activeBefore->getKey(),
            'created_at' => '2025-01-16 12:00:00',
        ]);

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
        ]));

        $this->assertSame('2.0000', $this->snapshotValue('users.active'));
        $this->assertSame('2.0000', $this->snapshotValue('users.registered'));
        $this->assertSame('2.0000', $this->snapshotValue('users.by_status', dimensions: ['status' => 'active']));
        $this->assertSame('1.0000', $this->snapshotValue('users.by_status', dimensions: ['status' => 'suspended']));
        $this->assertSame('3.0000', $this->snapshotValue('users.by_context', dimensions: ['context' => 'learning']));
        $this->assertFalse($this->snapshotExists('users.by_context', dimensions: ['context' => 'teaching']));
        $this->assertSame('1.0000', $this->snapshotValue('orgs.active'));
        $this->assertSame('1.0000', $this->snapshotValue('orgs.by_type', dimensions: ['type' => 'ngo']));
        $this->assertSame('1.0000', $this->snapshotValue('orgs.by_type', dimensions: ['type' => 'employer']));
        $this->assertSame('1.0000', $this->snapshotValue('account_requests.pending'));

        $this->assertFalse($this->snapshotExists('orgs.by_type', dimensions: ['type' => 'government']));
        $this->assertFalse($this->snapshotExists('orgs.by_type', dimensions: ['type' => 'partner']));
    }

    public function test_command_calculates_country_region_and_organization_scopes(): void
    {
        $countryA = $this->makeCountry('SY');
        $regionA = $this->makeRegion($countryA);
        $countryB = $this->makeCountry('JO');
        $regionB = $this->makeRegion($countryB);
        $organizationA = $this->makeOrganization($countryA, $regionA, 'ngo', 'active');
        $organizationB = $this->makeOrganization($countryB, $regionB, 'employer', 'active');
        $this->setCreatedAt('organizations', $organizationA->getKey(), self::SNAPSHOT_DATE);
        $this->setCreatedAt('organizations', $organizationB->getKey(), self::SNAPSHOT_DATE);

        $activeMemberA = $this->createUser(self::SNAPSHOT_DATE, 'active', $countryA->getKey(), $regionA->getKey());
        $pendingMemberA = $this->createUser(self::SNAPSHOT_DATE, 'active', $countryA->getKey(), $regionA->getKey());
        $suspendedMemberA = $this->createUser(self::SNAPSHOT_DATE, 'suspended', $countryA->getKey(), $regionA->getKey());
        $activeMemberB = $this->createUser(self::SNAPSHOT_DATE, 'active', $countryB->getKey(), $regionB->getKey());

        $this->addMember($activeMemberA, $organizationA, 'active');
        $this->addMember($pendingMemberA, $organizationA, 'pending');
        $this->addMember($suspendedMemberA, $organizationA, 'active');
        $this->addMember($activeMemberB, $organizationB, 'active');
        $this->addContext($activeMemberA, 'learning');
        $this->addContext($pendingMemberA, 'teaching');
        $this->addContext($suspendedMemberA, 'learning');
        $this->addContext($activeMemberB, 'learning');

        AccountTypeRequest::factory()->create([
            'user_id' => $activeMemberA->getKey(),
            'region_id' => $regionB->getKey(),
            'organization_id' => $organizationB->getKey(),
            'created_at' => self::SNAPSHOT_DATE.' 12:00:00',
        ]);
        AccountTypeRequest::factory()->create([
            'user_id' => $activeMemberB->getKey(),
            'region_id' => $regionA->getKey(),
            'organization_id' => $organizationA->getKey(),
            'created_at' => self::SNAPSHOT_DATE.' 12:00:00',
        ]);
        AccountTypeRequest::factory()->create([
            'user_id' => $pendingMemberA->getKey(),
            'region_id' => $regionA->getKey(),
            'organization_id' => $organizationA->getKey(),
            'created_at' => '2025-01-16 12:00:00',
        ]);

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--country' => $countryA->getKey(),
        ]));
        $this->assertSame('2.0000', $this->snapshotValue('users.active', countryId: $countryA->getKey()));
        $this->assertSame('1.0000', $this->snapshotValue('orgs.active', countryId: $countryA->getKey()));
        $this->assertSame('1.0000', $this->snapshotValue(
            'account_requests.pending',
            countryId: $countryA->getKey(),
        ));

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--country' => $countryB->getKey(),
        ]));
        $this->assertSame('1.0000', $this->snapshotValue(
            'account_requests.pending',
            countryId: $countryB->getKey(),
        ));

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--region' => $regionA->getKey(),
        ]));
        $this->assertSame('2.0000', $this->snapshotValue('users.active', regionId: $regionA->getKey()));
        $this->assertSame('1.0000', $this->snapshotValue(
            'account_requests.pending',
            regionId: $regionA->getKey(),
        ));

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--organization' => $organizationA->getKey(),
        ]));
        $this->assertSame('1.0000', $this->snapshotValue(
            'users.active',
            organizationId: $organizationA->getKey(),
        ));
        $this->assertSame('1.0000', $this->snapshotValue(
            'account_requests.pending',
            organizationId: $organizationA->getKey(),
        ));
        $this->assertSame('2.0000', $this->snapshotValue(
            'users.by_context',
            organizationId: $organizationA->getKey(),
            dimensions: ['context' => 'learning'],
        ));
        $this->assertFalse($this->snapshotExists(
            'users.by_context',
            organizationId: $organizationA->getKey(),
            dimensions: ['context' => 'teaching'],
        ));
    }

    public function test_rerunning_same_date_upserts_snapshots_without_duplicating_rows(): void
    {
        $this->createUser(self::SNAPSHOT_DATE);

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
        ]));
        $rowCount = MetricSnapshot::query()->count();
        $snapshotKey = $this->snapshot('users.active')->getAttribute('snapshot_key');
        $this->assertSame('1.0000', $this->snapshotValue('users.active'));

        $this->createUser(self::SNAPSHOT_DATE);

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
        ]));

        $this->assertSame($rowCount, MetricSnapshot::query()->count());
        $this->assertSame(1, MetricSnapshot::query()
            ->where('metric_key', 'users.active')
            ->where('period_start', self::SNAPSHOT_DATE)
            ->whereNull('country_id')
            ->whereNull('region_id')
            ->whereNull('organization_id')
            ->count());
        $this->assertSame($snapshotKey, $this->snapshot('users.active')->getAttribute('snapshot_key'));
        $this->assertSame('2.0000', $this->snapshotValue('users.active'));
    }

    public function test_backfill_counts_registrations_only_on_the_reference_day(): void
    {
        $this->createUser('2025-01-14');
        $this->createUser(self::SNAPSHOT_DATE);
        $this->createUser('2025-01-16');

        $this->assertSame(Command::SUCCESS, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--metric' => ['users.registered'],
        ]));

        $this->assertSame('1.0000', $this->snapshotValue('users.registered'));
        $this->assertSame(1, MetricSnapshot::query()->count());
    }

    public function test_invalid_date_period_and_mismatched_region_options_fail(): void
    {
        foreach (['2025-1-15', 'not-a-date', '2025-02-30'] as $date) {
            $this->assertSame(Command::FAILURE, Artisan::call('metrics:snapshot', ['--date' => $date]));
        }

        foreach (['quarter', 'year', 'fortnight'] as $period) {
            $this->assertSame(Command::FAILURE, Artisan::call('metrics:snapshot', [
                '--date' => self::SNAPSHOT_DATE,
                '--period' => $period,
            ]));
        }

        $country = $this->makeCountry('SY');
        $otherCountry = $this->makeCountry('JO');
        $region = $this->makeRegion($otherCountry);

        $this->assertSame(Command::FAILURE, Artisan::call('metrics:snapshot', [
            '--date' => self::SNAPSHOT_DATE,
            '--country' => $country->getKey(),
            '--region' => $region->getKey(),
        ]));
    }

    public function test_command_is_scheduled_daily_at_one_am(): void
    {
        $event = collect(Schedule::events())
            ->first(fn ($event) => str_contains($event->command, 'metrics:snapshot'));

        $this->assertNotNull($event);
        $this->assertSame('0 1 * * *', $event->expression);
    }

    private function createUser(
        string $createdAt = self::SNAPSHOT_DATE,
        string $status = 'active',
        ?int $countryId = null,
        ?int $regionId = null,
    ): User {
        $user = User::factory()->create([
            'country_id' => $countryId,
            'region_id' => $regionId,
            'created_at' => $createdAt.' 12:00:00',
            'updated_at' => $createdAt.' 12:00:00',
        ]);

        if ($status !== 'active') {
            $user->forceFill(['status' => $status])->save();
        }

        return $user;
    }

    private function setCreatedAt(string $table, int|string $id, string $date): void
    {
        DB::table($table)
            ->where('id', $id)
            ->update(['created_at' => $date.' 12:00:00']);
    }

    private function addContext(User $user, string $context): void
    {
        DB::table('user_contexts')->insert([
            'user_id' => $user->getKey(),
            'context_id' => DB::table('contexts')->where('key', $context)->value('id'),
            'status' => 'active',
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function snapshot(
        string $metricKey,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
        array $dimensions = [],
    ): MetricSnapshot {
        $query = MetricSnapshot::query()
            ->where('metric_key', $metricKey)
            ->where('period_type', 'day')
            ->where('period_start', self::SNAPSHOT_DATE)
            ->where('dimensions_hash', $this->dimensionsHash($dimensions));

        foreach ([
            'country_id' => $countryId,
            'region_id' => $regionId,
            'organization_id' => $organizationId,
        ] as $column => $id) {
            $id === null ? $query->whereNull($column) : $query->where($column, $id);
        }

        return $query->firstOrFail();
    }

    private function snapshotValue(
        string $metricKey,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
        array $dimensions = [],
    ): string {
        return (string) $this->snapshot($metricKey, $countryId, $regionId, $organizationId, $dimensions)->value;
    }

    private function snapshotExists(
        string $metricKey,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
        array $dimensions = [],
    ): bool {
        $query = MetricSnapshot::query()
            ->where('metric_key', $metricKey)
            ->where('period_type', 'day')
            ->where('period_start', self::SNAPSHOT_DATE)
            ->where('dimensions_hash', $this->dimensionsHash($dimensions));

        foreach ([
            'country_id' => $countryId,
            'region_id' => $regionId,
            'organization_id' => $organizationId,
        ] as $column => $id) {
            $id === null ? $query->whereNull($column) : $query->where($column, $id);
        }

        return $query->exists();
    }

    private function dimensionsHash(array $dimensions): string
    {
        if ($dimensions === []) {
            return '';
        }

        ksort($dimensions, SORT_STRING);
        $encodedDimensions = json_encode(
            $dimensions,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $encodedDimensions);
    }
}
