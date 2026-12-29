<?php

namespace Tests\Feature;

use App\Support\AnswerLink;
use Illuminate\Foundation\Cloud\ExceptionReporter;
use Illuminate\Foundation\CloudBootstrapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Laravel Cloud の例外報告に、お客様の回答リンクの文字を残さない（O3 #36）
 */
class CloudExceptionReportTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['LARAVEL_CLOUD'], $_SERVER['LARAVEL_CLOUD_EXCEPTIONS']);

        parent::tearDown();
    }

    #[Test]
    #[TestWith(['{}'])]
    #[TestWith(['{"redact_headers":["Authorization","Cookie"]}'])]
    public function 例外報告のヘッダーで_回答リンクの文字とクッキーを伏せる(string $cloudConfig): void
    {
        $_SERVER['LARAVEL_CLOUD'] = '1';
        $_SERVER['LARAVEL_CLOUD_EXCEPTIONS'] = $cloudConfig;
        $this->refreshApplication();

        $request = Request::create('/api/answer');
        $request->headers->add([AnswerLink::HEADER => 'himitsu-link', 'Cookie' => 'a=himitsu-cookie', 'Authorization' => 'Bearer himitsu-auth', 'X-Other' => 'mieru']);
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        // 送り先は Laravel Cloud の中の受け口なので、送る直前のヘッダーを見る
        $headers = (new ReflectionMethod(ExceptionReporter::class, 'requestHeaders'))->invoke($this->app->make(ExceptionReporter::class));

        $this->assertSame(['mieru'], $headers['x-other']);
        $this->assertStringNotContainsString('himitsu', (string) json_encode($headers));
    }

    #[Test]
    public function 例外報告で伏せるヘッダーに_laravel_の既定が全部入っている(): void
    {
        $_SERVER['LARAVEL_CLOUD'] = '1';
        $_SERVER['LARAVEL_CLOUD_EXCEPTIONS'] = '{}';
        $this->refreshApplication();
        $ours = $this->redactHeaders();

        // Laravel の既定だけで作り直して比べる（bootstrap/app.php の書き写しの漏れと、Laravel が既定を増やしたことに気づくため）
        config(['_cloud.exceptions' => []]);
        CloudBootstrapper::registerExceptionReporting($this->app);
        $defaults = $this->redactHeaders();

        $this->assertNotEmpty($defaults);
        $this->assertNotContains(AnswerLink::HEADER, $defaults);
        $this->assertSame([], array_values(array_diff($defaults, $ours)));
    }

    /** @return list<string> */
    private function redactHeaders(): array
    {
        return (new ReflectionProperty(ExceptionReporter::class, 'config'))
            ->getValue($this->app->make(ExceptionReporter::class))['redact_headers'];
    }
}
