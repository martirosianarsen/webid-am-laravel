<?php

namespace Webid\Laravel\Tests;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Webid\Laravel\Tests\Fixtures\User;

class ComponentsTest extends TestCase
{
    #[Test]
    public function the_button_carries_webids_mark_and_speaks_the_page_language(): void
    {
        app()->setLocale('hy');
        $html = Blade::render('<x-webid::button return="/checkout" />');

        $this->assertStringContainsString('href="http://localhost/webid/login?return=%2Fcheckout"', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('Մուտք webid-ով', $html);
        $this->assertStringContainsString('background:#0a66e8', $html, 'styled without a stylesheet');

        app()->setLocale('en');
        $this->assertStringContainsString('Sign in with webid', Blade::render('<x-webid::button />'));
        $this->assertStringContainsString('Join', Blade::render('<x-webid::button>Join</x-webid::button>'));
        $this->assertStringNotContainsString('background:#0a66e8', Blade::render('<x-webid::button plain class="btn" />'));
    }

    #[Test]
    public function a_pressed_button_says_so_and_takes_no_second_press(): void
    {
        app()->setLocale('hy');
        $html = Blade::render('<x-webid::button /><x-webid::button connect />');

        // What the script looks for, and the words it shows in place of the button's own.
        $this->assertSame(2, substr_count($html, 'data-webid-button '));
        $this->assertSame(2, substr_count($html, '<span class="webid-button-busy" style="display:none">Միանում ենք webid-ին…</span>'));
        $this->assertSame(2, substr_count($html, 'class="webid-button-spinner"'));
        // The script and its style come once a page, however many buttons it has.
        $this->assertSame(1, substr_count($html, '<script>'));
        $this->assertSame(1, substr_count($html, '@keyframes webid-button-spin'));
        $this->assertStringContainsString("setAttribute('aria-busy', 'true')", $html);
        $this->assertStringContainsString("addEventListener('pageshow'", $html);

        app()->setLocale('en');
        $this->assertStringContainsString('Connecting to webid…', Blade::render('<x-webid::button />'));
        $this->assertStringContainsString('>One moment…</span>', Blade::render('<x-webid::button busy="One moment…" />'));
    }

    #[Test]
    public function the_mark_is_the_w_alone(): void
    {
        $html = Blade::render('<x-webid::button theme="light" />');

        $this->assertStringContainsString('M31.5 48.5 42.5 26.5 53.5 48.5', $html);
        $this->assertStringNotContainsString('<circle cx="42.5"', $html, 'no person in the mark');
    }

    #[Test]
    public function the_chat_component_loads_webids_widget_for_this_site(): void
    {
        $html = Blade::render('<x-webid::chat mode="agent" target="#inbox" />');

        $this->assertStringContainsString('src="https://chat.webid.test/widget.js"', $html);
        $this->assertStringContainsString('data-client-id="'.self::CLIENT.'"', $html);
        $this->assertStringContainsString('data-token-url="http://localhost/webid/token"', $html);
        // The widget adds the page to come back to; a visitor nobody knows signs in with webid.
        $this->assertStringContainsString('data-login-url="http://localhost/webid/login"', $html);
        $this->assertStringContainsString('data-mode="agent"', $html);
        $this->assertStringContainsString('data-target="#inbox"', $html);
        $this->assertStringNotContainsString('data-title', $html);

        // Someone signed in here with the site's own password connects that account instead of becoming another.
        $this->actingAs(new User);
        $this->assertStringContainsString('data-login-url="http://localhost/webid/connect"', Blade::render('<x-webid::chat />'));
    }
}
