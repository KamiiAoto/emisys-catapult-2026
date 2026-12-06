<?php

namespace Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * 例の JSON と形を比べる仕組み（AssertsApiExample）そのもののテスト。
 * 例には resources/api-examples/projects/index.json を使う。
 */
class AssertsApiExampleTest extends TestCase
{
    use AssertsApiExample;

    /**
     * @return array<string, mixed>
     */
    private function project(array $override = []): array
    {
        return array_merge([
            'id' => 10,
            'name' => '別のプロジェクト',
            'kari_count' => 5,
            'open_question_count' => 1,
            'last_imported_at' => null,
        ], $override);
    }

    public function test_値が違っても形が同じなら通る(): void
    {
        $this->assertMatchesApiExample('projects/index', ['data' => [$this->project()]]);
    }

    public function test_空の一覧も通る(): void
    {
        $this->assertMatchesApiExample('projects/index', ['data' => []]);
    }

    public function test_キーが足りないと落ちる(): void
    {
        $item = $this->project();
        unset($item['kari_count']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].kari_count: キーがない');
        $this->assertMatchesApiExample('projects/index', ['data' => [$item]]);
    }

    public function test_例にないキーがあると落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].created_at: 例にないキー');
        $this->assertMatchesApiExample('projects/index', ['data' => [$this->project(['created_at' => '2026-12-01'])]]);
    }

    public function test_型が違うと落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].id: number のはずが string');
        $this->assertMatchesApiExample('projects/index', ['data' => [$this->project(['id' => '10'])]]);
    }

    public function test_一覧のはずが1件だと落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data: array のはずが object');
        $this->assertMatchesApiExample('projects/index', ['data' => $this->project()]);
    }
}
