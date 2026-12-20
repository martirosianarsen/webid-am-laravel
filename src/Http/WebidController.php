<?php

namespace Webid\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;
use Webid\Laravel\Events\Connected;
use Webid\Laravel\Events\SignedIn;
use Webid\Laravel\Unreachable;
use Webid\Laravel\Users;
use Webid\Laravel\Webid;

/**
 * The site's webid routes: /webid/login sends the visitor to webid, /webid/callback brings them back signed in,
 * /webid/connect links the account a person is signed in to here with their webid account, /webid/token gives the
 * page (the chat widget) the visitor's token, /webid/logout signs them out, and /webid/backchannel-logout lets webid
 * sign a person out of the site from their webid account.
 */
class WebidController extends Controller
{
    /** The account (its id) that is linking itself with webid in this session. */
    private const CONNECT = 'webid.connect';

    public function __construct(private Webid $webid) {}

    public function login(Request $request): RedirectResponse
    {
        $this->keepReturn($request);
        $request->session()->forget(self::CONNECT);

        return $this->toWebid($request);
    }

    /**
     * On to webid's sign-in page. When webid does not answer, back to the site with webid_error in the session
     * (Unreachable::MESSAGE) instead of an error page.
     */
    private function toWebid(Request $request): RedirectResponse
    {
        try {
            return redirect()->away($this->webid->authorizationUrl($request->session(), route('webid.callback')));
        } catch (Unreachable $exception) {
            report($exception);
            $request->session()->forget([self::CONNECT, 'webid.flow']);

            return redirect(config('webid.home'))->with('webid_error', $exception->getMessage());
        }
    }

    /**
     * A person signed in here (with the site's own password) links this account with their webid account: they sign
     * in to webid on webid's own page, and only the one who started here gets the link (the sign-in's state is kept
     * in this session). An equal e-mail address is never enough to link accounts.
     */
    public function connect(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('webid.login', array_filter(['return' => $request->query('return')]));
        }
        $this->keepReturn($request);
        $request->session()->put(self::CONNECT, $user->getAuthIdentifier());

        return $this->toWebid($request);
    }

    private function keepReturn(Request $request): void
    {
        // Only a page of this site: a full address elsewhere (or "//host") would send the visitor away after signing in.
        $return = $request->string('return')->toString();
        if ($return !== '' && ($this->isOwnPath($return) || str_starts_with($return, $request->getSchemeAndHttpHost().'/'))) {
            $request->session()->put('url.intended', $return);
        }
    }

    private function isOwnPath(string $return): bool
    {
        return str_starts_with($return, '/') && ! str_starts_with($return, '//') && ! str_contains($return, '\\');
    }

    public function callback(Request $request, Users $users): RedirectResponse
    {
        if (! $request->filled('code')) {
            // The visitor said no on webid's page, or webid could not sign them in.
            return redirect(config('webid.home'))->with('webid_error', (string) $request->query('error_description', $request->query('error', 'cancelled')));
        }
        try {
            ['claims' => $claims] = $this->webid->finish($request->session(), (string) $request->query('code'), (string) $request->query('state'), route('webid.callback'));
        } catch (Throwable $exception) {
            report($exception);

            return redirect(config('webid.home'))->with('webid_error', $exception->getMessage());
        }
        $connecting = $request->session()->pull(self::CONNECT);
        if ($connecting !== null) {
            return $this->finishConnecting($request, $users, $connecting, $claims);
        }
        try {
            $user = $users->resolve($claims);
        } catch (Throwable $exception) {
            // The site could not make a user of this person (Users::createUsing said why): nobody is signed in.
            report($exception);
            $request->session()->forget(Webid::SESSION_TOKENS);

            return redirect(config('webid.home'))->with('webid_error', $exception->getMessage());
        }
        Auth::login($user, (bool) config('webid.users.remember'));
        $this->signedInWith($request, $claims);
        event(new SignedIn($user, $claims));

        return redirect()->intended(config('webid.home'));
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function finishConnecting(Request $request, Users $users, mixed $connecting, array $claims): RedirectResponse
    {
        $user = $request->user();
        if ($user === null || $user->getAuthIdentifier() !== $connecting) {
            // Signed out (or into another account) while away at webid: nothing is linked.
            $request->session()->forget(Webid::SESSION_TOKENS);

            return redirect(config('webid.home'))->with('webid_error', 'The account that asked to connect is no longer signed in.');
        }
        try {
            $users->connect($user, $claims);
        } catch (Throwable $exception) {
            $request->session()->forget(Webid::SESSION_TOKENS);

            return redirect()->intended(config('webid.home'))->with('webid_error', $exception->getMessage());
        }
        $this->signedInWith($request, $claims);
        event(new Connected($user, $claims));

        return redirect()->intended(config('webid.home'))->with('webid_status', 'connected');
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signedInWith(Request $request, array $claims): void
    {
        $request->session()->regenerate();
        // Whose webid sign-in this session is, and since when: webid can end it from the person's account.
        $request->session()->put(Webid::SESSION_SIGN_IN, ['sub' => (string) $claims['sub'], 'at' => microtime(true)]);
    }

    public function token(Request $request): JsonResponse
    {
        // The page gets the chat token only, never the access token that reads the visitor's data, and only while the
        // user signed in here is the person who signed in with webid in this session (another account signed in here
        // since, by its own password, gets none).
        $signIn = $request->session()->get(Webid::SESSION_SIGN_IN);
        $user = $request->user();
        $same = $user !== null && is_array($signIn) && (string) $user->getAttribute(config('webid.users.column')) === (string) ($signIn['sub'] ?? '');
        try {
            $token = $same ? $this->webid->chatToken($request->session()) : null;
        } catch (Unreachable $exception) {
            // Still signed in: the page asks again later.
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return $token === null
            ? response()->json(['message' => 'Not signed in with webid.'], 401)
            : response()->json(['access_token' => $token]);
    }

    /**
     * webid tells the site that a person is signed out of it (from their webid account, without visiting the site):
     * their sessions here end on their next request, and "remember me" stops working for them.
     */
    public function backchannelLogout(Request $request): JsonResponse
    {
        try {
            $sub = $this->webid->signOut((string) $request->input('logout_token'));
        } catch (Throwable) {
            return response()->json(['error' => 'invalid_request'], 400);
        }
        $model = config('webid.users.model');
        $user = $model::query()->where(config('webid.users.column'), $sub)->first();
        if ($user !== null && $user->getRememberTokenName() !== '') {
            $user->setRememberToken(Str::random(60));
            $user->save();
        }

        return response()->json([])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): RedirectResponse
    {
        $signedIn = $request->session()->has(Webid::SESSION_TOKENS);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $home = url(config('webid.home'));

        return redirect()->away(($signedIn ? $this->webid->logoutUrl($home) : null) ?? $home);
    }
}
