<?php

namespace Webid\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Webid\Laravel\Tests\Fixtures\User;
use Webid\Laravel\Unreachable;
use Webid\Laravel\Webid;

/**
 * webid is down or slow: the site's own pages keep answering.
 */
class UnreachableTest extends TestCase
{
    private bool $up = true;

    /** How many times webid was asked for its settings. */
    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/.well-known/openid-configuration')) {
                $this->asked++;
            }
            if (! $this->up) {
                throw new ConnectionException('Connection timed out.');
            }

            return match (true) {
                str_ends_with($request->url(), '/.well-known/openid-configuration') => Http::response($this->discovery()),
                str_ends_with($request->url(), '/oauth/token') => Http::response(['access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 900]),
                str_ends_with($request->url(), '/oauth/chat-token') => Http::response(['chat_token' => 'chat', 'expires_in' => 600]),
                default => Http::response(['message' => 'not here'], 404),
            };
        });
    }

    private function forgetFreshSettings(): void
    {
        Cache::forget('webid.discovery.'.md5(self::ISSUER));
    }

    #[Test]
    public function signing_in_comes_back_to_the_site_when_webid_does_not_answer(): void
    {
        $this->up = false;

        $this->get('/webid/login')->assertRedirect('/')->assertSessionHas('webid_error', Unreachable::MESSAGE);
        $this->assertSame(1, $this->asked);
    }

    #[Test]
    public function the_next_visitors_do_not_wait_for_webid_again(): void
    {
        $this->up = false;

        $this->get('/webid/login')->assertRedirect('/');
        $this->get('/webid/login')->assertRedirect('/')->assertSessionHas('webid_error', Unreachable::MESSAGE);
        $this->assertSame(1, $this->asked);

        $this->travel(31)->seconds();
        $this->up = true;
        $this->assertStringStartsWith(self::ISSUER.'/oauth/authorize?', $this->get('/webid/login')->assertRedirect()->headers->get('Location'));
        $this->assertSame(2, $this->asked);
    }

    #[Test]
    public function the_settings_read_before_are_used_while_webid_does_not_answer(): void
    {
        $this->get('/webid/login')->assertRedirect();
        $this->forgetFreshSettings();
        $this->up = false;

        $this->assertStringStartsWith(self::ISSUER.'/oauth/authorize?', $this->get('/webid/login')->assertRedirect()->headers->get('Location'));
        $this->get('/webid/login')->assertRedirect()->assertSessionMissing('webid_error');
        $this->assertSame(2, $this->asked);
    }

    #[Test]
    public function an_answer_that_is_not_webids_settings_is_no_answer(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('<html>maintenance</html>', 200)]);

        $this->get('/webid/login')->assertRedirect('/')->assertSessionHas('webid_error', Unreachable::MESSAGE);
        $this->assertFalse(Cache::has('webid.discovery.'.md5(self::ISSUER)));
    }

    #[Test]
    public function connecting_an_account_comes_back_too(): void
    {
        $this->up = false;
        $user = User::create(['name' => 'Ani', 'email' => 'ani@example.com', 'password' => 'x']);

        $this->actingAs($user)->get('/webid/connect')->assertRedirect('/')
            ->assertSessionHas('webid_error', Unreachable::MESSAGE)->assertSessionMissing('webid.connect');
    }

    #[Test]
    public function signing_out_works_without_webid(): void
    {
        $this->up = false;
        $user = User::create(['name' => 'Ani', 'email' => 'ani@example.com', 'password' => 'x']);

        $this->actingAs($user)->withSession([Webid::SESSION_TOKENS => ['access_token' => 'a', 'expires_at' => time() + 900]])
            ->post('/webid/logout')->assertRedirect('http://localhost');
        $this->assertGuest();
    }

    #[Test]
    public function the_page_token_says_try_later_and_the_visitor_stays_signed_in_with_webid(): void
    {
        $user = User::create(['name' => 'Ani', 'email' => 'ani@example.com', 'password' => 'x']);
        $user->forceFill(['webid_sub' => 'sub-1'])->save();
        $session = [
            Webid::SESSION_TOKENS => ['access_token' => 'old', 'refresh_token' => 'refresh', 'expires_at' => time() - 10],
            Webid::SESSION_SIGN_IN => ['sub' => 'sub-1', 'at' => microtime(true)],
        ];
        $this->up = false;

        $this->actingAs($user)->withSession($session)->get('/webid/token')->assertStatus(503)
            ->assertSessionHas(Webid::SESSION_TOKENS.'.refresh_token', 'refresh');

        // webid is back half a minute later: the same session gets its token.
        $this->travel(31)->seconds();
        $this->up = true;
        $this->get('/webid/token')->assertOk()->assertJson(['access_token' => 'chat']);
    }
}
