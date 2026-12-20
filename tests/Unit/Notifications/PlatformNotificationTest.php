<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Models\User;
use App\Services\Notifications\PlatformNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformNotificationTest extends TestCase
{
    public function test_platform_notification_implements_should_be_encrypted(): void
    {
        $this->assertTrue(
            is_subclass_of(PlatformNotification::class, ShouldBeEncrypted::class),
            'PlatformNotification must implement ShouldBeEncrypted to protect sensitive payloads in queue.'
        );
    }

    public function test_laravel_queue_encrypts_platform_notification_payload(): void
    {
        // تجهيز جدول jobs مؤقت في الذاكرة لاختبار التخزين الفعلي في الطابور
        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function ($table): void {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }

        config(['queue.default' => 'database']);

        $secretCode = '948271';

        $notification = new PlatformNotification(
            notificationUuid: (string) Str::uuid(),
            typeKey: 'password_reset',
            channels: ['mail'],
            renderedTemplates: [
                'mail' => [
                    'subject' => 'Password Reset',
                    'body' => "Your reset code is {$secretCode}",
                ],
            ],
            data: ['expires_in_minutes' => 10],
            options: ['secret' => $secretCode],
            recipientUuid: (string) Str::uuid(),
        );

        $user = new User;
        $user->id = 1;
        $user->email = 'user@example.com';

        // دفع المهمة فعلياً إلى الطابور
        Queue::push(new SendQueuedNotifications($user, $notification));

        // قراءة الحمولة المخزنة فعلياً في قاعدة البيانات
        $rawPayload = (string) DB::table('jobs')->value('payload');
        $decodedPayload = json_decode($rawPayload, true);

        // 1. التأكد من عدم وجود الرمز السري أو نص الرسالة كنص صريح
        $this->assertStringNotContainsString($secretCode, $rawPayload);
        $this->assertStringNotContainsString('Password Reset', $rawPayload);

        // 2. التحقق من أن الـ command مشفر فعلياً عبر فك تشفيره بنجاح
        $decryptedJob = unserialize(Crypt::decryptString($decodedPayload['data']['command']));
        $decryptedJob = unserialize($decryptedJob);
        $this->assertInstanceOf(SendQueuedNotifications::class, $decryptedJob);
    }
}
