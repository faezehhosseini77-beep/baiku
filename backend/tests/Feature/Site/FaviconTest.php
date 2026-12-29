<?php

namespace Tests\Feature\Site;

use Tests\TestCase;

class FaviconTest extends TestCase
{
    public function test_the_panel_has_the_baiku_tab_icon(): void
    {
        $this->get('/admin/login')->assertOk()
            ->assertSee('<link rel="icon" href="/favicon.ico" sizes="32x32">', false)
            ->assertSee('<link rel="apple-touch-icon" href="/apple-touch-icon.png">', false);

        foreach (['favicon.ico', 'favicon.svg', 'apple-touch-icon.png'] as $file) {
            $this->assertGreaterThan(0, filesize(public_path($file)), $file);
        }
    }
}
