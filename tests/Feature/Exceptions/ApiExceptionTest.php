<?php

declare(strict_types=1);

namespace Tests\Feature\Exceptions;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Providers\AppServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ApiExceptionTest extends TestCase
{
    use RefreshDatabase;

    public function testQueryExceptionReturnsFullDetailsInTheLocalEnvironment(): void
    {
        config()->set('app.env', 'local');
        config()->set('app.debug', false);
        Route::get('/api/query-exception-regression', static fn () => DB::table('missing_api_exception_regression_table')->first());

        $response = $this->getJson('/api/query-exception-regression');

        $response->assertInternalServerError()
            ->assertJsonPath('success', false)
            ->assertJsonPath('debug.exception', QueryException::class)
            ->assertJsonStructure(['debug' => ['message', 'exception', 'file', 'line', 'trace']])
            ->assertSee('SQLSTATE')
            ->assertSee('missing_api_exception_regression_table');
    }

    public function testQueryExceptionReturnsGeneric500WithoutDetailsInProduction(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', true);
        Route::get('/api/query-exception-regression', static fn () => DB::table('missing_api_exception_regression_table')->first());

        $response = $this->getJson('/api/query-exception-regression');

        $response->assertInternalServerError()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Server error')
            ->assertJsonMissingPath('debug')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('missing_api_exception_regression_table');
    }

    public function testUnexpectedExceptionReturnsFullDetailsInTheLocalEnvironment(): void
    {
        config()->set('app.env', 'local');
        config()->set('app.debug', false);
        Route::get('/api/unexpected-exception-regression', static function (): never {
            throw new RuntimeException('Detailed local exception');
        });

        $response = $this->getJson('/api/unexpected-exception-regression');

        $response->assertInternalServerError()
            ->assertJsonPath('message', 'Detailed local exception')
            ->assertJsonPath('debug.exception', RuntimeException::class);
    }

    public function testUnexpectedExceptionReturnsGeneric500WithoutDetailsInProduction(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', true);
        Route::get('/api/unexpected-exception-production-regression', static function (): never {
            throw new RuntimeException('Sensitive production exception detail');
        });

        $productionResponse = $this->getJson('/api/unexpected-exception-production-regression');

        $productionResponse->assertInternalServerError()
            ->assertJsonPath('message', 'Server error')
            ->assertJsonMissingPath('debug')
            ->assertDontSee('Sensitive production exception detail');
    }

    public function testStoredLocalEnvironmentCannotEnableDetailedProductionErrors(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', false);
        Setting::set('app_env', 'local');
        (new AppServiceProvider($this->app))->boot();
        Route::get('/api/stored-environment-exception-regression', static function (): never {
            throw new RuntimeException('Sensitive stored-environment detail');
        });

        $response = $this->getJson('/api/stored-environment-exception-regression');

        $response->assertInternalServerError()
            ->assertJsonPath('message', 'Server error')
            ->assertJsonMissingPath('debug')
            ->assertDontSee('Sensitive stored-environment detail');
    }

    public function testHttpResponseExceptionReturnsGenericServerMessageInProduction(): void
    {
        config()->set('app.env', 'production');
        $exception = new HttpResponseException(response()->json(['error' => 'Sensitive response detail'], 500));

        $response = resolve(ApiException::class)->renderApiException($exception);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Server error', $response->getData(true)['message']);
        $this->assertStringNotContainsString('Sensitive response detail', $response->getContent());
    }
}
