<?php

declare(strict_types=1);

namespace QuietMetrics\Laravel\Tests;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use QuietMetrics\Client;
use QuietMetrics\Laravel\Facades\QuietMetrics;
use QuietMetrics\Laravel\QuietMetricsServiceProvider;
use QuietMetrics\Laravel\Testing\QuietMetricsFake;

/**
 * Preuve de rendu : `@quietMetricsProof` écrit le jeton dans la page, et la
 * page vue serveur de la même requête porte le même jeton.
 */
final class ProofTest extends TestCase
{
    private QuietMetricsFake $fake;

    protected function getPackageProviders($app): array
    {
        return [QuietMetricsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('quiet-metrics.public_key', 'qm_pub_test');
        $app['config']->set('quiet-metrics.secret_key', 'qm_sec_test');
        $app['config']->set('quiet-metrics.endpoint', 'https://stats.example.org/api/v1/collect');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('qm', 16)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = QuietMetrics::fake();

        Route::middleware('quiet-metrics')->get('/avec', fn () => Blade::render('<html><head>@quietMetricsProof @quietMetricsProof</head></html>'));
        Route::middleware('quiet-metrics')->get('/sans', fn () => response('<html></html>'));
    }

    /** @return list<string> */
    private static function tokensIn(string $html): array
    {
        preg_match_all('/data-proof="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    public function test_the_directive_renders_a_tag_and_the_pageview_carries_the_same_token(): void
    {
        $html = (string) $this->get('/avec')->assertOk()->getContent();

        $this->assertStringContainsString('<script defer src="https://stats.example.org/qm.js" data-site="qm_pub_test" data-mode="confirm" data-proof="', $html);
        $tokens = self::tokensIn($html);
        $this->assertCount(2, $tokens);
        $this->assertSame($tokens[0], $tokens[1], 'un seul jeton par requête, même appelé deux fois');
        $this->assertMatchesRegularExpression('/^\d{10}\.[a-f0-9]{16}\.[a-f0-9]{32}$/', $tokens[0]);

        $this->assertCount(1, $this->fake->pageviews());
        $this->assertSame($tokens[0], $this->fake->pageviews()[0]['proof']);
    }

    public function test_a_page_without_the_directive_sends_no_proof(): void
    {
        $this->get('/sans')->assertOk();

        $this->assertCount(1, $this->fake->pageviews());
        $this->assertArrayNotHasKey('proof', $this->fake->pageviews()[0]);
    }

    public function test_no_tag_without_a_secret_key(): void
    {
        $this->app->instance(Client::class, new Client('qm_pub_test', null));

        $html = (string) $this->get('/avec')->assertOk()->getContent();

        $this->assertSame([], self::tokensIn($html));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertArrayNotHasKey('proof', $this->fake->pageviews()[0]);
    }

    public function test_no_tag_for_an_opted_out_visitor(): void
    {
        $html = (string) $this->withUnencryptedCookie(Client::OPT_OUT_MARKER, '1')->get('/avec')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame([], $this->fake->pageviews());
    }

    public function test_two_requests_never_share_a_token(): void
    {
        $first = self::tokensIn((string) $this->get('/avec')->getContent())[0];
        $second = self::tokensIn((string) $this->get('/avec')->getContent())[0];

        $this->assertNotSame($first, $second);
        $this->assertSame([$first, $second], array_column($this->fake->pageviews(), 'proof'));
    }
}
