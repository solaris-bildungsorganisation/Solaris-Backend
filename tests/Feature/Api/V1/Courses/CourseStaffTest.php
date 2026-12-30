<?php

namespace Tests\Feature\Api\V1\Courses;

use Tests\TestCase;

class CourseStaffTest extends TestCase
{
    public function test_course_staff_endpoints_are_registered(): void
    {
        $this->assertTrue(
            collect(app('router')->getRoutes()->getRoutes())
                ->contains(fn ($route) =>
                    $route->uri() === 'api/v1/courses/{course}/staff'
                    && in_array('GET', $route->methods())
                )
        );

        $this->assertTrue(
            collect(app('router')->getRoutes()->getRoutes())
                ->contains(fn ($route) =>
                    $route->uri() === 'api/v1/courses/{course}/staff'
                    && in_array('POST', $route->methods())
                )
        );
    }
}
