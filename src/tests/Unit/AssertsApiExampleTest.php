<?php

namespace Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * 例の JSON と形を比べる仕組み（AssertsApiExample）そのもののテスト。
 * 例には tests/Fixtures/api-examples/sample.json を使う（本物の API の例とは別）。
 */
class AssertsApiExampleTest extends TestCase
{
    use AssertsApiExample;

    protected function apiExamplePath(string $name): string
    {
        return base_path("tests/Fixtures/api-examples/{$name}.json");
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function item(array $override = []): array
    {
        return array_merge(['id' => 10, 'name' => 'x', 'updated_at' => null], $override);
    }

    public function test_値が違っても形が同じなら通る(): void
    {
        $this->assertMatchesApiExample('sample', ['data' => [$this->item()]]);
    }

    public function test_空の一覧も通る(): void
    {
        $this->assertMatchesApiExample('sample', ['data' => []]);
    }

    public function test_キーが足りないと落ちる(): void
    {
        $item = $this->item();
        unset($item['name']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].name: キーがない');
        $this->assertMatchesApiExample('sample', ['data' => [$item]]);
    }

    public function test_例にないキーがあると落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].created_at: 例にないキー');
        $this->assertMatchesApiExample('sample', ['data' => [$this->item(['created_at' => '2026-12-01'])]]);
    }

    public function test_型が違うと落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data[0].id: number のはずが string');
        $this->assertMatchesApiExample('sample', ['data' => [$this->item(['id' => '10'])]]);
    }

    public function test_一覧のはずが1件だと落ちる(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('$.data: array のはずが object');
        $this->assertMatchesApiExample('sample', ['data' => $this->item()]);
    }
}
