<?php

namespace App\Services\Admin;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * ONB-02 — حالة النظام للمسؤولين.
 *
 *  - كل فحص بدالة مستقلة، وكل فحص معزول عبر guard(): أي استثناء يُسجَّل في الـ log فقط
 *    (لا يظهر نصه في الرد أبداً) ويُعاد "down" للحقل المعني.
 *  - فشل أي فحص لا يفشل الطلب: الحالة العامة تصبح "degraded" والرد يبقى 200.
 *  - لا يُعاد أي قدر حساس (كلمات سر، مفاتيح، اسم القاعدة، مسارات سيرفر، نص خطأ).
 */
class SystemStatusService
{
    /** الطوابير المراقَبة حسب متطلبات ONB-02. */
    public const QUEUES = ['default', 'notifications', 'reports'];

    /**
     * الحالة الكاملة للنظام: الحالة العامة + الفحوصات + معلومات التطبيق.
     * الدالة لا ترمي استثناءً؛ أسوأ نتيجة ممكنة هي فحص "down".
     *
     * @return array{status: string, checks: array<string, mixed>, application: array<string, string>}
     */
    public function status(): array
    {
        $checks = [
            'database' => $this->checkDatabase(),
            'cache' => $this->checkCache(),
            'queues' => $this->checkQueues(),
            'failed_jobs' => $this->checkFailedJobs(),
        ];

        $degraded = collect($checks)->contains(
            fn (array $check): bool => ($check['status'] ?? 'down') !== 'ok'
        );

        return [
            'status' => $degraded ? 'degraded' : 'ok',
            'checks' => $checks,
            'application' => $this->applicationInfo(),
        ];
    }

    /**
     * قاعدة البيانات: اتصال select 1 مع قياس زمن الاستجابة بالمللي ثانية.
     *
     * @return array{status: string, latency_ms?: int}
     */
    public function checkDatabase(): array
    {
        return $this->guard('database', function (): array {
            $startedAt = microtime(true);

            DB::select('select 1');

            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            return ['status' => 'ok', 'latency_ms' => $latencyMs];
        });
    }

    /**
     * الكاش: كتابة مفتاح مؤقت ثم قراءته ثم حذفه — دورة كاملة.
     *
     * @return array{status: string}
     */
    public function checkCache(): array
    {
        return $this->guard('cache', function (): array {
            $probeKey = 'system-status:probe:'.Str::uuid()->toString();

            Cache::put($probeKey, 'ok', now()->addSeconds(30));

            if (Cache::get($probeKey) !== 'ok') {
                // القيمة المكتوبة لم تُقرأ كما هي = الكاش لا يعمل بشكل سليم.
                throw new RuntimeException('Cache probe round-trip mismatch.');
            }

            Cache::forget($probeKey);

            return ['status' => 'ok'];
        });
    }

    /**
     * الطوابير: عدد المهام المنتظرة في كل طابور مراقَب.
     * Queue::size مستقلة عن الدرايفر (Redis في الإنتاج حسب بنية الطوابير،
     * sync في الاختبارات) — لا يوجد جدول jobs في هذا المشروع.
     *
     * @return array{status: string, pending?: array<string, int>}
     */
    public function checkQueues(): array
    {
        return $this->guard('queues', function (): array {
            $pending = [];

            foreach (self::QUEUES as $queue) {
                $pending[$queue] = (int) Queue::size($queue);
            }

            return ['status' => 'ok', 'pending' => $pending];
        });
    }

    /**
     * عدد المهام الفاشلة في جدول failed_jobs.
     * العدد معلومة للمسؤول وليس فشلاً للفحص؛ الفشل الوحيد هو تعذر قراءة الجدول.
     *
     * @return array{status: string, count?: int}
     */
    public function checkFailedJobs(): array
    {
        return $this->guard('failed_jobs', function (): array {
            return ['status' => 'ok', 'count' => (int) DB::table('failed_jobs')->count()];
        });
    }

    /**
     * معلومات التطبيق: النسخة والبيئة والوقت بتوقيت التطبيق.
     *
     * @return array{version: string, environment: string, time: string}
     */
    public function applicationInfo(): array
    {
        return [
            'version' => (string) config('app.version', '1.0.0'),
            'environment' => (string) app()->environment(),
            'time' => now()->toIso8601String(),
        ];
    }

    /**
     * يعزل الفحص عن بقية الفحوصات: الاستثناء يُسجَّل في الـ log فقط
     * ويُعاد "down" للحقل المعني بدل أن يفشل الطلب كله.
     *
     * @param  callable(): array  $callback
     * @return array{status: string, ...}
     */
    private function guard(string $check, callable $callback): array
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            Log::error('System status check failed.', [
                'check' => $check,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return ['status' => 'down'];
        }
    }
}
