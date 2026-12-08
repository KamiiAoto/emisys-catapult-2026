<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * API のレスポンスが、docs/api.md の例の JSON（resources/api-examples/）と
 * 同じ形かを確かめる。値ではなく形（キーと型）だけを比べる。
 *
 * - 例のオブジェクトのキーは、レスポンスにすべてあること。レスポンスに余分なキーがあってもだめ
 *   （DB の列がそのまま漏れていないかも、ここで分かる）
 * - 配列は、レスポンスの各要素が、例の要素の**どれか1つ**と同じ形ならよい。例が空の配列なら中身は問わない
 *   （「日時が入っている例」と「null の例」を並べておけば、どちらも通る）
 * - 例で null の値は「何の型でもよい」の意味になる
 * - 数値は整数と小数を区別しない
 *
 * 使い方は docs/architecture.md の「2. 例の JSON をモックとテストで共有する」。
 */
trait AssertsApiExample
{
    /**
     * @param  string  $name  例のファイル名（resources/api-examples/ からの相対、.json なし）。例：'projects/index'
     * @param  TestResponse<Response>|array<mixed>  $actual
     */
    protected function assertMatchesApiExample(string $name, TestResponse|array $actual): void
    {
        $path = $this->apiExamplePath($name);
        $this->assertFileExists($path, "例の JSON がない：resources/api-examples/{$name}.json");

        $example = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $actualData = $actual instanceof TestResponse ? $actual->json() : $actual;

        $errors = [];
        $this->compareApiShape($example, $actualData, '$', $errors);

        $this->assertSame(
            [],
            $errors,
            "レスポンスの形が例（resources/api-examples/{$name}.json）と違う：\n".implode("\n", $errors)
        );
    }

    protected function apiExamplePath(string $name): string
    {
        return resource_path("api-examples/{$name}.json");
    }

    /**
     * @param  list<string>  $errors
     */
    private function compareApiShape(mixed $example, mixed $actual, string $path, array &$errors): void
    {
        if ($example === null) {
            return;
        }

        $expectedType = $this->apiShapeType($example);
        $actualType = $this->apiShapeType($actual);

        if ($expectedType !== $actualType) {
            $errors[] = "{$path}: {$expectedType} のはずが {$actualType}";

            return;
        }

        if ($expectedType === 'array') {
            if ($example === []) {
                return;
            }
            foreach ($actual as $i => $item) {
                // 例の要素のどれか1つと同じ形なら通す。どれとも違えば、最初の候補との違いを報告する
                $firstErrors = null;
                foreach ($example as $candidate) {
                    $itemErrors = [];
                    $this->compareApiShape($candidate, $item, "{$path}[{$i}]", $itemErrors);
                    if ($itemErrors === []) {
                        $firstErrors = [];
                        break;
                    }
                    $firstErrors ??= $itemErrors;
                }
                foreach ($firstErrors ?? [] as $error) {
                    $errors[] = $error;
                }
            }

            return;
        }

        if ($expectedType === 'object') {
            foreach ($example as $key => $value) {
                if (! array_key_exists($key, $actual)) {
                    $errors[] = "{$path}.{$key}: キーがない";

                    continue;
                }
                $this->compareApiShape($value, $actual[$key], "{$path}.{$key}", $errors);
            }
            foreach (array_diff(array_keys($actual), array_keys($example)) as $extra) {
                $errors[] = "{$path}.{$extra}: 例にないキー（docs/api.md と例の JSON に足すか、Resource から外す）";
            }
        }
    }

    private function apiShapeType(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && ($value === [] || array_is_list($value)) => 'array',
            is_array($value) => 'object',
            default => get_debug_type($value),
        };
    }
}
