<?php

namespace Tests\Feature;

use Tests\TestCase;

// 画面の URL には Vue を読み込むページを返し、API などの URL では返さないことを確かめる（routes/web.php）
class SpaRouteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // テストでは Vite のビルド結果を使わない
        $this->withoutVite();
    }

    public function test_screen_urls_return_the_vue_page(): void
    {
        $urls = [
            '/',
            '/login',
            '/projects',
            '/projects/1/karis',
            '/karis/1',
            '/questions/1',
            '/answer/3f9a1c7e5b2d4a8f9c0e1b2a3d4c5e6f',
            '/no-such-page',
            '/apis',
            '/upload',
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertOk()->assertViewIs('app');
        }
    }

    public function test_api_auth_and_sanctum_urls_do_not_return_the_vue_page(): void
    {
        $this->getJson('/api')->assertNotFound();
        $this->getJson('/api/no-such-api')->assertNotFound();
        $this->get('/auth/no-such-route')->assertNotFound();
        $this->get('/sanctum/no-such-route')->assertNotFound();
    }

    public function test_health_check_still_works(): void
    {
        $this->get('/up')->assertOk();
    }
}
