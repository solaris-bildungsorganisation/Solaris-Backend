<?php

namespace Tests\Feature\Api\V1\Faqs;

use App\Models\Faq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaqTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_index_returns_only_published_faqs(): void
    {
        $published = Faq::factory()->create([
            'is_published' => true,
        ]);

        Faq::factory()->unpublished()->create();

        $response = $this->getJson('/api/v1/faqs');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $published->uuid);
    }

    public function test_public_index_returns_faqs_ordered_by_position(): void
    {
        $second = Faq::factory()->create([
            'position' => 2,
            'is_published' => true,
        ]);

        $first = Faq::factory()->create([
            'position' => 1,
            'is_published' => true,
        ]);

        $response = $this->getJson('/api/v1/faqs');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.uuid', $first->uuid)
            ->assertJsonPath('data.1.uuid', $second->uuid);
    }

    public function test_public_index_can_filter_by_category(): void
    {
        $accountFaq = Faq::factory()->create([
            'category' => 'account',
            'is_published' => true,
        ]);

        Faq::factory()->create([
            'category' => 'courses',
            'is_published' => true,
        ]);

        $response = $this->getJson('/api/v1/faqs?category=account');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $accountFaq->uuid);
    }

    public function test_public_index_can_search_question(): void
    {
        $matchingFaq = Faq::factory()->create([
            'question' => [
                'ar' => 'كيف أنشئ حساباً جديداً؟',
                'en' => 'How do I create a new account?',
                'de' => 'Wie erstelle ich ein neues Konto?',
            ],
            'is_published' => true,
        ]);

        Faq::factory()->create([
            'question' => [
                'ar' => 'كيف أسجل في دورة؟',
                'en' => 'How do I enroll in a course?',
                'de' => 'Wie melde ich mich für einen Kurs an?',
            ],
            'is_published' => true,
        ]);

        $response = $this->getJson('/api/v1/faqs?q=account');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $matchingFaq->uuid);
    }

    public function test_public_show_returns_published_faq(): void
    {
        $faq = Faq::factory()->create([
            'is_published' => true,
        ]);

        $response = $this->getJson("/api/v1/faqs/{$faq->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.uuid', $faq->uuid);
    }

    public function test_public_show_returns_404_for_unpublished_faq(): void
    {
        $faq = Faq::factory()->unpublished()->create();

        $response = $this->getJson("/api/v1/faqs/{$faq->uuid}");

        $response->assertNotFound();
    }

    public function test_public_show_returns_404_for_unknown_uuid(): void
    {
        $response = $this->getJson('/api/v1/faqs/00000000-0000-0000-0000-000000000000');

        $response->assertNotFound();
    }

    public function test_faq_translation_follows_accept_language_header(): void
    {
        $faq = Faq::factory()->create([
            'question' => [
                'ar' => 'كيف أنشئ حساباً؟',
                'en' => 'How do I create an account?',
                'de' => 'Wie erstelle ich ein Konto?',
            ],
            'answer' => [
                'ar' => 'يمكنك إنشاء حساب من صفحة التسجيل.',
                'en' => 'You can create an account from the registration page.',
                'de' => 'Sie können auf der Registrierungsseite ein Konto erstellen.',
            ],
            'is_published' => true,
        ]);

        $response = $this->withHeaders([
            'Accept-Language' => 'ar',
        ])->getJson("/api/v1/faqs/{$faq->uuid}");

        $response->assertOk()
            ->assertJsonPath('data.question', 'كيف أنشئ حساباً؟')
            ->assertJsonPath('data.answer', 'يمكنك إنشاء حساب من صفحة التسجيل.')
            ->assertJsonPath('data.locale', 'ar');
    }
}
