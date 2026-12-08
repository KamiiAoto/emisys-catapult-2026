<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * API のレスポンスが、docs/api.md の例の JSON（resources/api-examples/）と
 * 同じ形かを確かめる。値ではなく形（キーと型）だけを比べる。
 *
 * - 例のオブジェクトのキーは、レスポンスにすべてあること。レスポンスに余分なキーがあってもだめ
 *   （DB の列がそのまま漏れていないかも、ここで分かる）
 * - 配列は、レスポンスの各要素が、例の要素の**どれか1つ**と同じ形ならよい
 *   （「日時が入っている例」と「null の例」を並べておけば、どちらも通る）
 * - 例で null の値は「null だけ」の意味。null になりうる項目は、
 *   配列の中なら上のように要素を並べ、単体のレスポンスなら例のファイルを複数渡す
 *   （例：assertMatchesApiExample(['projects/show', 'projects/show-archived'], $response)。どれか1つと同じ形なら通る）
 * - 例が空の配列 `[]` なら、レスポンスも空の配列のときだけ通る（中身の形が分からないため）
 * - `{}`（空のオブジェクト）と `[]`（空の配列）、`{"0": …}` と配列は区別する
 * - 数値は整数と小数を区別しない
 * - 形だけを見る。ステータスコードは別に確かめる（$response->assertOk() など）
 *
 * 使い方は docs/architecture.md の「2. 例の JSON をモックとテストで共有する」。
 */
trait AssertsApiExample
{
    /**
     * @param  string|list<string>  $names  例のファイル名（resources/api-examples/ からの相対、.json なし）。例：'projects/index'。
     *                                      複数渡すと、どれか1つと同じ形なら通る
     * @param  TestResponse<Response>|string  $actual  レスポンス、または JSON の文字列
     *                                                 （PHP の配列だと {} と [] を区別できないので受け付けない）
     */
    protected function assertMatchesApiExample(string|array $names, TestResponse|string $actual): void
    {
        $names = (array) $names;
        $this->assertNotEmpty($names, '例のファイル名を1つ以上渡す');

        // 比べる前に、渡された例をすべて読む。途中の例と一致して通っても、
        // あとの例がない・壊れているのを見逃さないため（基準が正しいかと、形が合うかを分ける）
        $examples = [];
        foreach ($names as $name) {
            $examples[] = [$name, $this->loadApiExample($name)];
        }

        $json = $actual instanceof TestResponse ? (string) $actual->getContent() : $actual;
        try {
            // オブジェクトは stdClass のまま読み、配列と区別する
            $actualData = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $status = $actual instanceof TestResponse ? "（ステータス {$actual->getStatusCode()}）" : '';
            $this->fail("レスポンスが JSON ではない{$status}：".mb_strimwidth($json, 0, 200, '…'));
        }

        // 例ごとに比べ、どれか1つと同じ形なら通す。どれとも違えば、違いがいちばん少ない例を報告する
        $best = null;
        foreach ($examples as [$name, $example]) {
            $errors = [];
            $this->compareApiShape($example, $actualData, '$', $errors);
            if ($errors === []) {
                $this->addToAssertionCount(1);

                return;
            }
            if ($best === null || count($errors) < count($best[1])) {
                $best = [$name, $errors];
            }
        }

        [$name, $errors] = $best;
        $this->fail("レスポンスの形が例（{$this->apiExampleLabel($name)}）と違う：\n".implode("\n", $errors));
    }

    protected function apiExamplePath(string $name): string
    {
        return resource_path("api-examples/{$name}.json");
    }

    private function apiExampleLabel(string $name): string
    {
        return str_replace(base_path().'/', '', $this->apiExamplePath($name));
    }

    private function loadApiExample(string $name): mixed
    {
        $path = $this->apiExamplePath($name);
        $this->assertFileExists($path, "例の JSON がない：{$this->apiExampleLabel($name)}");

        try {
            return json_decode((string) file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->fail("例の JSON が読めない（{$this->apiExampleLabel($name)}）：{$e->getMessage()}");
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function compareApiShape(mixed $example, mixed $actual, string $path, array &$errors): void
    {
        $expectedType = $this->apiShapeType($example);
        $actualType = $this->apiShapeType($actual);

        if ($expectedType !== $actualType) {
            $errors[] = "{$path}: {$expectedType} のはずが {$actualType}";

            return;
        }

        if (is_array($example) && is_array($actual)) {
            if ($example === []) {
                if ($actual !== []) {
                    $errors[] = "{$path}: 例が空の配列なので要素の形を確かめられない（例に要素を1つ以上書く）";
                }

                return;
            }
            foreach ($actual as $i => $item) {
                // 例の要素のどれか1つと同じ形なら通す。どれとも違えば、違いがいちばん少ない候補を報告する
                $bestErrors = null;
                foreach ($example as $candidate) {
                    $itemErrors = [];
                    $this->compareApiShape($candidate, $item, "{$path}[{$i}]", $itemErrors);
                    if ($bestErrors === null || count($itemErrors) < count($bestErrors)) {
                        $bestErrors = $itemErrors;
                    }
                    if ($itemErrors === []) {
                        break;
                    }
                }
                foreach ($bestErrors as $error) {
                    $errors[] = $error;
                }
            }

            return;
        }

        if ($example instanceof stdClass && $actual instanceof stdClass) {
            $exampleProps = get_object_vars($example);
            $actualProps = get_object_vars($actual);
            foreach ($exampleProps as $key => $value) {
                if (! array_key_exists($key, $actualProps)) {
                    $errors[] = "{$path}.{$key}: キーがない";

                    continue;
                }
                $this->compareApiShape($value, $actualProps[$key], "{$path}.{$key}", $errors);
            }
            foreach (array_diff_key($actualProps, $exampleProps) as $extra => $_) {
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
            is_array($value) => 'array',
            $value instanceof stdClass => 'object',
            default => get_debug_type($value),
        };
    }
}
