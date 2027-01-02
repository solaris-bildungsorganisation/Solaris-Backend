<?php

namespace Tests\Feature;

use Tests\TestCase;

class ContactInfoTest extends TestCase
{
    public function test_contact_info_works_without_login(): void
    {
        $this->getJson('/api/v1/contact-info')
            ->assertOk()
            ->assertJsonStructure([
                'data' => ['email', 'phone', 'address', 'working_hours', 'social'],
            ]);
    }

    public function test_address_and_working_hours_follow_accept_language(): void
    {
        foreach (['ar', 'en', 'de'] as $locale) {
            $this->withHeaders(['Accept-Language' => $locale])
                ->getJson('/api/v1/contact-info')
                ->assertOk()
                ->assertJsonPath('data.address', __('contact.address', [], $locale))
                ->assertJsonPath('data.working_hours', __('contact.working_hours', [], $locale));
        }
    }

    public function test_empty_social_link_is_not_returned(): void
    {
        config()->set('contact.social', [
            'facebook' => 'https://facebook.com/test',
            'linkedin' => null,
            'instagram' => '',
            'youtube' => null,
        ]);

        $this->getJson('/api/v1/contact-info')
            ->assertOk()
            ->assertJsonPath('data.social.facebook', 'https://facebook.com/test')
            ->assertJsonMissingPath('data.social.linkedin')
            ->assertJsonMissingPath('data.social.instagram')
            ->assertJsonMissingPath('data.social.youtube');
    }

    public function test_social_is_an_empty_object_when_no_link_is_set(): void
    {
        config()->set('contact.social', [
            'facebook' => null,
            'linkedin' => '',
            'instagram' => null,
            'youtube' => null,
        ]);

        $this->getJson('/api/v1/contact-info')
            ->assertOk()
            ->assertSee('"social":{}', false);
    }
}
