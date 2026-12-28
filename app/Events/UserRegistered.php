<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * AUTH-09 (FR-AUTH-011) — يُطلق بعد إنشاء الحساب بنجاح (داخل الترانزاكشن)
 * ليستمع له SendEmailVerificationCode ويرسل رمز التفعيل تلقائيًا.
 */
class UserRegistered
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly User $user,
    ) {}
}
