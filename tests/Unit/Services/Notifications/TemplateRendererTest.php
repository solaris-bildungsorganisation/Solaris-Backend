<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Notifications;

use App\Models\Language;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Notifications\TemplateRenderer;
use InvalidArgumentException;
use stdClass;
use Tests\TestCase;

class TemplateRendererTest extends TestCase
{
    public function test_render_replaces_all_supported_template_variables(): void
    {
        $renderer = new TemplateRenderer;
        $stringable = new class implements \Stringable
        {
            public function __toString(): string
            {
                return 'stringable';
            }
        };
        $object = new stdClass;
        $object->value = 'object';

        $rendered = $renderer->render(
            '{{ name }}|{{ user.name }}|{{ count }}|{{ enabled }}|{{ empty }}|{{ stringable }}|{{ list }}|{{ object }}',
            [
                'name' => '<Firas>',
                'user' => ['name' => 'Firas'],
                'count' => 3,
                'enabled' => true,
                'empty' => null,
                'stringable' => $stringable,
                'list' => ['first', 'second'],
                'object' => $object,
            ]
        );

        $this->assertSame(
            '&lt;Firas&gt;|Firas|3|1||stringable|[&quot;first&quot;,&quot;second&quot;]|{&quot;value&quot;:&quot;object&quot;}',
            $rendered
        );
        $this->assertSame('', $renderer->render(null));
        $this->assertSame('', $renderer->render('  '));
    }

    public function test_render_throws_when_a_variable_is_missing_in_testing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing notification template variable: missing');

        (new TemplateRenderer)->render('Hello {{ missing }}');
    }

    public function test_notification_models_cast_attributes_and_expose_their_relations(): void
    {
        $type = new NotificationType([
            'is_mandatory' => 1,
            'default_channels' => ['in_app'],
            'is_active' => 0,
        ]);
        $this->assertTrue($type->is_mandatory);
        $this->assertSame(['in_app'], $type->default_channels);
        $this->assertFalse($type->is_active);
        $this->assertInstanceOf(NotificationTemplate::class, $type->templates()->getRelated());
        $this->assertInstanceOf(NotificationDelivery::class, $type->deliveries()->getRelated());

        $template = new NotificationTemplate(['version' => '2', 'is_active' => '1']);
        $this->assertSame(2, $template->version);
        $this->assertTrue($template->is_active);
        $this->assertInstanceOf(NotificationType::class, $template->type()->getRelated());
        $this->assertInstanceOf(NotificationChannel::class, $template->channel()->getRelated());
        $this->assertInstanceOf(Language::class, $template->language()->getRelated());
        $this->assertInstanceOf(User::class, $template->updater()->getRelated());
        $this->assertInstanceOf(NotificationDelivery::class, $template->deliveries()->getRelated());

        $activeQuery = NotificationTemplate::query()->active()->getQuery();
        $this->assertSame('is_active', $activeQuery->wheres[0]['column']);
        $this->assertTrue($activeQuery->wheres[0]['value']);
    }
}
