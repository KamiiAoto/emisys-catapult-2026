<?php

namespace Tests\Unit;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * 例の JSON と形を比べる仕組み（AssertsApiExample）そのもののテスト。
 * 例には tests/Fixtures/api-examples/ を使う（本物の API の例とは別）。
 * - sample.json：一覧（日時が入った要素と null の要素を並べた例）
 * - shapes.json：空のオブジェクト・空の配列・null を持つ単体の例
 * - show.json / show-archived.json：単体のレスポンスで、null になりうる項目を2つの例で表したもの
 * 細かいパターンは、表（shapeCases）の例を一時ディレクトリに書き出して確かめる。
 */
class AssertsApiExampleTest extends TestCase
{
    use AssertsApiExample;

    private ?string $exampleDir = null;

    protected function apiExamplePath(string $name): string
    {
        return ($this->exampleDir ?? base_path('tests/Fixtures/api-examples'))."/{$name}.json";
    }

    protected function tearDown(): void
    {
        if ($this->exampleDir !== null) {
            File::deleteDirectory($this->exampleDir);
        }
        parent::tearDown();
    }

    /**
     * 例の JSON を一時ディレクトリに書き出す。
     */
    private function writeExample(string $name, string $json): void
    {
        $this->exampleDir ??= sys_get_temp_dir().'/api-examples-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->exampleDir);
        File::put("{$this->exampleDir}/{$name}.json", $json);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function item(array $override = []): array
    {
        return array_merge(['id' => 10, 'name' => 'x', 'updated_at' => null], $override);
    }

    /**
     * @param  array<mixed>  $items
     */
    private function list(array $items): string
    {
        return (string) json_encode(['data' => $items]);
    }

    private function shapes(string $settings = '{}', string $tags = '[]', string $deletedAt = 'null'): string
    {
        return "{\"settings\": {$settings}, \"tags\": {$tags}, \"owner\": {\"id\": 5, \"deleted_at\": {$deletedAt}}}";
    }

    private function expectShapeError(string $message): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);
    }

    /**
     * 失敗したときのメッセージを返す（通ってしまったらテストを落とす）。
     *
     * @param  string|list<string>  $names
     */
    private function failureMessage(string|array $names, string $actual): string
    {
        try {
            $this->assertMatchesApiExample($names, $actual);
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        $this->fail('通ってしまった');
    }

    // --- 通るもの ---

    public function test_値が違っても形が同じなら通る(): void
    {
        $this->assertMatchesApiExample('sample', $this->list([
            $this->item(),
            $this->item(['updated_at' => '2026-12-01T00:00:00+09:00']),
        ]));
    }

    public function test_空の一覧も通る(): void
    {
        $this->assertMatchesApiExample('sample', $this->list([]));
    }

    public function test_空のオブジェクトと空の配列が例どおりなら通る(): void
    {
        $this->assertMatchesApiExample('shapes', $this->shapes());
    }

    public function test_実際のレスポンスを渡せる(): void
    {
        Route::get('/_test/sample', fn () => JsonResource::collection(collect([
            ['id' => 1, 'name' => 'a', 'updated_at' => null],
        ])));

        $this->assertMatchesApiExample('sample', $this->getJson('/_test/sample'));
    }

    public function test_単体のレスポンスでも_例を複数渡せば_null_と値の両方が通る(): void
    {
        $names = ['show', 'show-archived'];
        $this->assertMatchesApiExample($names, '{"data": {"id": 2, "name": "b", "archived_at": null}}');
        $this->assertMatchesApiExample($names, '{"data": {"id": 2, "name": "b", "archived_at": "2026-12-01"}}');
    }

    // --- 落ちるもの ---

    public function test_キーが足りないと落ちる(): void
    {
        $item = $this->item();
        unset($item['name']);

        $this->expectShapeError('$.data[0].name: キーがない');
        $this->assertMatchesApiExample('sample', $this->list([$item]));
    }

    public function test_例にないキーがあると落ちる(): void
    {
        $this->expectShapeError('$.data[0].created_at: 例にないキー');
        $this->assertMatchesApiExample('sample', $this->list([$this->item(['created_at' => '2026-12-01'])]));
    }

    public function test_型が違うと落ちる(): void
    {
        $this->expectShapeError('$.data[0].id: number のはずが string');
        $this->assertMatchesApiExample('sample', $this->list([$this->item(['id' => '10'])]));
    }

    public function test_一覧のはずが1件だと落ちる(): void
    {
        $this->expectShapeError('$.data: array のはずが object');
        $this->assertMatchesApiExample('sample', (string) json_encode(['data' => $this->item()]));
    }

    public function test_例の値が_null_でも型を確かめる(): void
    {
        $this->expectShapeError('$.owner.deleted_at: null のはずが string');
        $this->assertMatchesApiExample('shapes', $this->shapes(deletedAt: '"2026-12-01"'));
    }

    public function test_例に_null_の要素があっても_ほかの型は通さない(): void
    {
        // 例の要素は「日時」と「null」。数値はどちらとも違う
        $this->expectShapeError('$.data[0].updated_at: string のはずが number');
        $this->assertMatchesApiExample('sample', $this->list([$this->item(['updated_at' => 123])]));
    }

    public function test_例に_null_の要素があっても_オブジェクトの混入を通さない(): void
    {
        $this->expectShapeError('$.data[0].updated_at: string のはずが object');
        $this->assertMatchesApiExample('sample', $this->list([
            $this->item(['updated_at' => ['password_hash' => 'secret', 'role' => 'admin']]),
        ]));
    }

    public function test_例を複数渡しても_どれとも違えば落ちる(): void
    {
        $this->expectShapeError('$.data.archived_at: null のはずが object');
        $this->assertMatchesApiExample(['show', 'show-archived'], '{"data": {"id": 2, "name": "b", "archived_at": {"leaked": 1}}}');
    }

    public function test_空のオブジェクトのはずが空の配列だと落ちる(): void
    {
        $this->expectShapeError('$.settings: object のはずが array');
        $this->assertMatchesApiExample('shapes', $this->shapes(settings: '[]'));
    }

    public function test_空の配列のはずが空のオブジェクトだと落ちる(): void
    {
        $this->expectShapeError('$.tags: array のはずが object');
        $this->assertMatchesApiExample('shapes', $this->shapes(tags: '{}'));
    }

    public function test_数字のキーのオブジェクトを配列と見なさない(): void
    {
        $this->expectShapeError('$.data: array のはずが object');
        $this->assertMatchesApiExample('sample', '{"data": {"0": {"id": 1, "name": "a", "updated_at": null}}}');
    }

    public function test_例が空の配列でもレスポンスに要素があると落ちる(): void
    {
        $this->expectShapeError('$.tags: 例が空の配列なので要素の形を確かめられない');
        $this->assertMatchesApiExample('shapes', $this->shapes(tags: '[{"secret_col": "leaked", "x": 1}, true, 123]'));
    }

    public function test_実際のレスポンスでも余分なキーを見つける(): void
    {
        Route::get('/_test/sample-leak', fn () => JsonResource::collection(collect([
            ['id' => 1, 'name' => 'a', 'updated_at' => null, 'password' => 'secret'],
        ])));

        $this->expectShapeError('$.data[0].password: 例にないキー');
        $this->assertMatchesApiExample('sample', $this->getJson('/_test/sample-leak'));
    }

    public function test_実際のレスポンスでも_空のオブジェクトを一覧と見なさない(): void
    {
        Route::get('/_test/empty-object', fn () => response()->json(['data' => new \stdClass]));

        $this->expectShapeError('$.data: array のはずが object');
        $this->assertMatchesApiExample('sample', $this->getJson('/_test/empty-object'));
    }

    public function test_実際のレスポンスでも_数字のキーのオブジェクトを一覧と見なさない(): void
    {
        Route::get('/_test/numeric-keys', fn () => response()->json(
            ['data' => [1 => ['id' => 1, 'name' => 'a', 'updated_at' => null]]]
        ));

        $this->expectShapeError('$.data: array のはずが object');
        $this->assertMatchesApiExample('sample', $this->getJson('/_test/numeric-keys'));
    }

    // --- 失敗したときの知らせ方 ---

    public function test_jso_n_でないレスポンスは_ステータスとともに落ちる(): void
    {
        Route::get('/_test/html', fn () => response('<h1>Server Error</h1>', 500));

        $this->expectShapeError('レスポンスが JSON ではない（ステータス 500）：<h1>Server Error</h1>');
        $this->assertMatchesApiExample('sample', $this->get('/_test/html'));
    }

    public function test_中身が空のレスポンスは落ちる(): void
    {
        Route::get('/_test/no-content', fn () => response()->noContent());

        $this->expectShapeError('レスポンスが JSON ではない（ステータス 204）');
        $this->assertMatchesApiExample('sample', $this->get('/_test/no-content'));
    }

    public function test_例のファイルがないと_実際のパスを出して落ちる(): void
    {
        $this->expectShapeError('例の JSON がない：tests/Fixtures/api-examples/nope.json');
        $this->assertMatchesApiExample('nope', '{}');
    }

    public function test_例の_jso_n_が壊れていると落ちる(): void
    {
        $this->writeExample('broken', '{"a": 1,}');

        $this->expectShapeError('例の JSON が読めない');
        $this->assertMatchesApiExample('broken', '{"a": 1}');
    }

    public function test_例を複数渡したとき_先の例と同じ形でも_あとの例がなければ落ちる(): void
    {
        $this->expectShapeError('例の JSON がない：tests/Fixtures/api-examples/missing-example.json');
        $this->assertMatchesApiExample(['show', 'missing-example'], '{"data": {"id": 2, "name": "b", "archived_at": null}}');
    }

    public function test_例を複数渡したとき_先の例と同じ形でも_あとの例が壊れていれば落ちる(): void
    {
        $this->writeExample('ok', '{"a": 1}');
        $this->writeExample('broken', '{"a": 1,}');

        $this->expectShapeError('例の JSON が読めない');
        $this->assertMatchesApiExample(['ok', 'broken'], '{"a": 2}');
    }

    public function test_例に問題があれば_レスポンスより先に知らせる(): void
    {
        $this->expectShapeError('例の JSON がない：tests/Fixtures/api-examples/nope.json');
        $this->assertMatchesApiExample('nope', '<h1>Server Error</h1>');
    }

    public function test_一覧で違うときは_違いがいちばん少ない例の要素との差を出す(): void
    {
        // 2つ目の例の要素（updated_at が null）とは id だけが違う。1つ目とは id と updated_at の2つが違う
        $message = $this->failureMessage('sample', $this->list([$this->item(['id' => 'x'])]));

        $this->assertStringContainsString('$.data[0].id: number のはずが string', $message);
        $this->assertStringNotContainsString('updated_at', $message);
    }

    public function test_例を複数渡して違うときは_違いがいちばん少ない例を出す(): void
    {
        $message = $this->failureMessage(['show', 'show-archived'], '{"data": {"id": 2, "name": "b", "archived_at": "x", "extra": 1}}');

        $this->assertStringContainsString('show-archived.json', $message);
        $this->assertStringContainsString('$.data.extra: 例にないキー', $message);
        $this->assertStringNotContainsString('archived_at', $message);
    }

    // --- いろいろなパターン（例とレスポンスの組み合わせ） ---

    /**
     * @return iterable<string, array{string, string, ?string}>
     *                                                          [例の JSON, レスポンスの JSON, 落ちるときのメッセージ（通るなら null）]
     */
    public static function shapeCases(): iterable
    {
        // 通るもの
        yield '整数と小数は区別しない' => ['{"n": 1}', '{"n": 1.5}', null];
        yield '真偽値' => ['{"b": true}', '{"b": false}', null];
        yield '空文字も文字列' => ['{"s": "x"}', '{"s": ""}', null];
        yield '一番外が配列' => ['[1]', '[2, 3]', null];
        yield '一番外が文字列' => ['"x"', '"y"', null];
        yield '配列の配列' => ['[[1]]', '[[2], [3, 4], []]', null];
        yield '日本語のキー' => ['{"名前": "a"}', '{"名前": "b"}', null];
        yield '空文字のキー' => ['{"": 1}', '{"": 2}', null];
        yield 'ドットを含むキー' => ['{"a.b": 1}', '{"a.b": 2}', null];
        yield '数字のキーのオブジェクト同士' => ['{"0": {"a": 1}}', '{"0": {"a": 2}}', null];
        yield '空のオブジェクト同士' => ['{"m": {}}', '{"m": {}}', null];
        yield '空の配列同士' => ['{"t": []}', '{"t": []}', null];
        yield '例の要素に null と値' => ['[null, {"a": 1}]', '[null, {"a": 2}, null]', null];
        yield 'キーの順番は問わない' => ['{"a": 1, "b": "x"}', '{"b": "y", "a": 2}', null];
        yield '深い入れ子' => ['{"a": {"b": [{"c": [1]}]}}', '{"a": {"b": [{"c": [2, 3]}, {"c": []}]}}', null];

        // 落ちるもの
        yield '真偽値のはずが数値' => ['{"b": true}', '{"b": 1}', '$.b: boolean のはずが number'];
        yield '数値のはずが数字の文字列' => ['{"n": 1}', '{"n": "1"}', '$.n: number のはずが string'];
        yield 'null のはずが文字列の null' => ['{"x": null}', '{"x": "null"}', '$.x: null のはずが string'];
        yield '値が null のキーと、キーがないのは別' => ['{"a": null}', '{}', '$.a: キーがない'];
        yield '文字列のはずが null' => ['{"s": "x"}', '{"s": null}', '$.s: string のはずが null'];
        yield '空のオブジェクトのはずが要素のある配列' => ['{"meta": {}}', '{"meta": [1, 2, 3]}', '$.meta: object のはずが array'];
        yield '空のオブジェクトのはずがキーのあるオブジェクト' => ['{"meta": {}}', '{"meta": {"a": 1}}', '$.meta.a: 例にないキー'];
        yield '一番外の型が違う' => ['{"a": 1}', '[1]', '$: object のはずが array'];
        yield '一番外が null' => ['{"a": 1}', 'null', '$: object のはずが null'];
        yield '一覧の2つ目だけ違う' => ['[{"a": 1}]', '[{"a": 1}, {"a": "x"}]', '$[1].a: number のはずが string'];
        yield '配列の中の型が混ざる' => ['[1]', '[1, "x"]', '$[1]: number のはずが string'];
        yield '配列の配列の中が違う' => ['[[1]]', '[[1], ["x"]]', '$[1][0]: number のはずが string'];
        yield '深い入れ子の中が違う' => ['{"a": {"b": [{"c": 1}]}}', '{"a": {"b": [{"c": 1}, {"c": "x"}]}}', '$.a.b[1].c: number のはずが string'];
        yield '空文字のキーの混入' => ['{"a": 1}', '{"a": 1, "": 2}', '$.: 例にないキー'];
        yield '数字のキーの混入' => ['{"a": 1}', '{"a": 1, "0": 2}', '$.0: 例にないキー'];
        yield '数字のキーのオブジェクトのはずが配列' => ['{"0": {"a": 1}}', '[{"a": 1}]', '$: object のはずが array'];
    }

    #[DataProvider('shapeCases')]
    public function test_いろいろなパターン(string $example, string $actual, ?string $expectedError): void
    {
        $this->writeExample('case', $example);

        if ($expectedError !== null) {
            $this->expectShapeError($expectedError);
        }
        $this->assertMatchesApiExample('case', $actual);
    }
}
