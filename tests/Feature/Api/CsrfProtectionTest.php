<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Session\TokenMismatchException;
use Tests\TestCase;

/**
 * Genuine CSRF enforcement tests for the stateful `/api/*` routes.
 *
 * Laravel's PreventRequestForgery bypasses verification when runningUnitTests()
 * is true, so a normal feature test cannot exercise the real token check. These
 * tests drive the real middleware directly, neutralising ONLY the documented
 * unit-test bypass and the Sec-Fetch-Site origin shortcut, so the production
 * tokensMatch()/getTokenFromRequest() logic is what actually runs.
 */
class CsrfProtectionTest extends TestCase
{
    private function middleware(): PreventRequestForgery
    {
        return new class(app(), app(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }

            protected function hasValidOrigin($request)
            {
                return false;
            }
        };
    }

    private function makeSession(): Store
    {
        $session = new Store('test', new ArraySessionHandler(120));
        $session->start();

        return $session;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $headers
     */
    private function request(string $method, array $input = [], array $headers = []): Request
    {
        $request = Request::create('/api/cases', $method, $input);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    public function test_post_without_token_is_rejected(): void
    {
        $request = $this->request('POST');
        $request->setLaravelSession($this->makeSession());

        $this->expectException(TokenMismatchException::class);

        $this->middleware()->handle($request, fn () => new Response('ok'));
    }

    public function test_post_with_valid_input_token_is_accepted(): void
    {
        $session = $this->makeSession();

        $request = $this->request('POST', ['_token' => $session->token()]);
        $request->setLaravelSession($session);

        $response = $this->middleware()->handle($request, fn () => new Response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_post_with_valid_csrf_header_is_accepted(): void
    {
        $session = $this->makeSession();

        $request = $this->request('POST', [], ['X-CSRF-TOKEN' => $session->token()]);
        $request->setLaravelSession($session);

        $response = $this->middleware()->handle($request, fn () => new Response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_post_with_valid_xsrf_header_is_accepted(): void
    {
        $session = $this->makeSession();
        $encrypter = app(Encrypter::class);

        // Reproduce the encrypted XSRF-TOKEN cookie value exactly as EncryptCookies emits it.
        $header = $encrypter->encrypt(
            CookieValuePrefix::create('XSRF-TOKEN', $encrypter->getKey()).$session->token(),
            false,
        );

        $request = $this->request('POST', [], ['X-XSRF-TOKEN' => $header]);
        $request->setLaravelSession($session);

        $response = $this->middleware()->handle($request, fn () => new Response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_post_with_mismatched_token_is_rejected(): void
    {
        $session = $this->makeSession();

        $request = $this->request('POST', ['_token' => 'not-the-real-token']);
        $request->setLaravelSession($session);

        $this->expectException(TokenMismatchException::class);

        $this->middleware()->handle($request, fn () => new Response('ok'));
    }

    public function test_get_without_token_is_allowed(): void
    {
        $request = $this->request('GET');
        $request->setLaravelSession($this->makeSession());

        $response = $this->middleware()->handle($request, fn () => new Response('ok'));

        $this->assertSame('ok', $response->getContent());
    }

    public function test_delete_without_token_is_rejected(): void
    {
        $request = $this->request('DELETE');
        $request->setLaravelSession($this->makeSession());

        $this->expectException(TokenMismatchException::class);

        $this->middleware()->handle($request, fn () => new Response('ok'));
    }

    public function test_api_routes_use_web_group(): void
    {
        // The `web` group (Illuminate\Foundation\Configuration\Middleware) includes
        // PreventRequestForgery; proving the route is in that group proves CSRF applies.
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/cases' && in_array('POST', $route->methods(), true));

        $this->assertNotNull($route);
        $this->assertContains('web', $route->gatherMiddleware());
    }
}
