<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // channels: is deliberately NOT declared here — it would register
        // /broadcasting/auth on the `web` middleware group, which authenticates
        // from the session. The SPA holds a Sanctum Bearer token and sends no
        // cookies, so every private-channel subscription would 403. See the
        // explicit withBroadcasting() below.
        health: '/up',
        then: function (): void {
            // Widget routes are called cross-origin from third-party sites.
            // No sessions, no cookies, no CSRF — just thin HTTP + CORS (handled
            // globally via config/cors.php).
            // Platform-only: the widget is built against the platform domain,
            // so a country domain answers 404 (EnsurePlatformHost).
            \Illuminate\Support\Facades\Route::middleware([
                \App\Http\Middleware\EnsurePlatformHost::class,
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                \App\Http\Middleware\SanitizeUpstreamErrors::class,
            ])->group(__DIR__.'/../routes/widget.php');

            // The MCP endpoint and its OAuth 2.1 server. Same shape as the
            // widget group and for the same reasons: called by programs on
            // other people's machines, no session, no cookies, no CSRF. The
            // discovery documents have to live at /.well-known/*, which cannot
            // be under /api, so the whole surface is registered at the root.
            // Platform-only — a country domain answers 404.
            //
            // ⚠️ Deliberately WITHOUT SanitizeUpstreamErrors, for the same
            // reason api/admin/* is exempt from it: there is no customer in
            // front of these endpoints. `invalid_grant` and `invalid_client`
            // are on that middleware's fingerprint list — they were put there
            // because other systems' OAuth errors used to leak through — and
            // here they are our own protocol vocabulary, the field a client
            // branches on. Rewriting them into a friendly sentence breaks the
            // protocol. Nothing upstream is called on this surface anyway, and
            // Server::handle() already replaces any exception message with our
            // own before it leaves.
            \Illuminate\Support\Facades\Route::middleware([
                \App\Http\Middleware\EnsurePlatformHost::class,
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
            ])->group(__DIR__.'/../routes/mcp.php');

            // Private media behind signed links. Replaces Laravel's built-in
            // storage.local route (serve => false on the local disk) at the same
            // address and signature, so links cached in dashboards survive the
            // move to object storage. Outside the web group: no session or
            // cookies on files that Meta, the AI hub and <img> tags fetch.
            \Illuminate\Support\Facades\Route::middleware([\App\Http\Middleware\EnsurePlatformHost::class])
                ->get('/storage/{path}', [\App\Http\Controllers\MediaFileController::class, 'show'])
                ->where('path', '.*')
                ->name('media.file');
        },
    )
    // Channel authorization runs on the API stack with the Sanctum guard, so
    // Echo can authorize `private-*` subscriptions with the same Bearer token
    // it already sends to /api. Endpoint: POST /api/broadcasting/auth.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // pingly_ref: the affiliate lock, read by the API's signup route, which
        // does not run the cookie decrypter. Its value is a public code.
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'pingly_ref']);

        // An SDP must end in CRLF (RFC 8866), and a trimmed one is refused by
        // the browser that has to answer it. Two patterns because the rule is
        // matched against the full dotted key: `sdp` is the answer the browser
        // posts (CallController::answer), `*.sdp` the offer nested in Meta's
        // webhook (…calls.0.session.sdp) — the one the first live call lost.
        // CallService normalises both anyway (App\Services\Calls\Sdp).
        $middleware->trimStrings(except: ['sdp', '*.sdp']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Safety net for upstream wording that escapes an un-translated catch
        // block. The call sites do the real work (App\Support\Errors\
        // UpstreamError); this is what keeps the guarantee true after the next
        // integration is added. Exempts api/admin/* — see the middleware.
        // A non-numeric id where the controller wants an int answers 404 instead
        // of a TypeError, a 500 and a stack trace in the log — see the class.
        $middleware->api(append: [
            \App\Http\Middleware\SanitizeUpstreamErrors::class,
            \App\Http\Middleware\RejectMalformedRouteIds::class,
        ]);

        // API JSON never lands in the browser's disk cache — see the class.
        // Global, not in the `api` group: `auth` sorts ahead of group
        // middleware, so a 401 would come back without passing through it.
        $middleware->append(\App\Http\Middleware\PreventApiResponseCaching::class);

        $middleware->validateCsrfTokens([
            '/webhook/*',
            // Campaign e-mail one-click unsubscribe (RFC 8058): the mail
            // client's POST carries no token. The signed URL is the guard.
            '/unsubscribe/*',
            '/oauth/instagram/deauthorize',
            '/oauth/instagram/data-deletion',
            '/oauth/facebook/deauthorize',
            '/oauth/facebook/data-deletion',
        ]);

        // Register Spatie Permission middleware aliases
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'super-admin' => \App\Http\Middleware\EnsureUserIsSuperAdmin::class,
            'admin.mfa' => \App\Http\Middleware\EnsureAdminTwoFactor::class,
            'subscription.active' => \App\Http\Middleware\EnsureSubscriptionActive::class,
            'onboarding.completed' => \App\Http\Middleware\EnsureOnboardingCompleted::class,
            'feature' => \App\Http\Middleware\EnsureFeatureEnabled::class,
            'capability' => \App\Http\Middleware\EnsureMarketCapability::class,
            // TikTok, YouTube, Instagram comments: off until the platform approves (config/social.php).
            'social' => \App\Http\Middleware\EnsureSocialFeatureEnabled::class,
            'whatsapp.verified' => \App\Http\Middleware\EnsureWhatsAppVerified::class,
            'messaging.window' => \App\Http\Middleware\EnsureMessagingWindowIsOpen::class,
            'platform.only' => \App\Http\Middleware\EnsurePlatformHost::class,
            'user.locale' => \App\Http\Middleware\UseUserLocale::class,
        ]);

        // The country-domain guard must run before authentication. Laravel
        // reorders middleware by its priority list, and without an entry there
        // auth:sanctum is moved ahead of it — a Back Office route probed through
        // a country domain would answer 401, confirming it exists, instead of 404.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsurePlatformHost::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Meta's refusals used to be passed through verbatim, on the grounds
        // that "The submitted image is not a valid JPEG" says exactly what to
        // fix. Most of them do not: the same field also carries OAuth codes,
        // fbtrace ids and internal object names, all of it written for whoever
        // integrates with Graph rather than for the person who just picked a
        // photo. So it is translated like every other upstream — the log line
        // and the `ref` keep the original.
        //
        // The permission case keeps its own code: it is the one failure the UI
        // can offer a remedy for (re-authorize the account).
        $exceptions->render(function (\App\Exceptions\InstagramApiException $e, \Illuminate\Http\Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            if ($e->isPermissionError()) {
                return response()->json([
                    'message' => 'A conta do Instagram conectada não tem as permissões necessárias para esta ação. '
                        .'Reconecte a conta concedendo todas as permissões pedidas.',
                    'code' => 'instagram_permission_required',
                ], $e->httpStatus());
            }

            return \App\Support\Errors\UpstreamError::response(
                \App\Support\Errors\UpstreamProvider::Meta,
                $e->getMessage(),
                upstreamCode: $e->metaCode(),
                status: $e->httpStatus(),
                context: ['meta_subcode' => $e->metaSubcode(), 'route' => $request->path()],
            );
        });

        // TikTok's Accounts API (posts and comments). The permission case keeps
        // its own code: an account connected for the inbox before posting
        // existed has a token without the permissions, and reconnecting is
        // the one fix the page can offer.
        $exceptions->render(function (\App\Exceptions\TikTokApiException $e, \Illuminate\Http\Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            if ($e->needsReconnect()) {
                return response()->json([
                    'message' => 'A conta do TikTok conectada não tem as permissões de publicações e comentários. Reconecte a conta na tela de Conexões.',
                    'code' => 'tiktok_permission_required',
                ], 422);
            }

            return \App\Support\Errors\UpstreamError::response(
                \App\Support\Errors\UpstreamProvider::TikTok,
                $e->getMessage(),
                upstreamCode: $e->tiktokCode(),
                status: $e->httpStatus(),
                context: ['route' => $request->path()],
            );
        });

        // Google's refusals for the YouTube pages. Same shape as Instagram's:
        // a grant Google stopped honouring (revoked, password changed, a
        // test-mode app's 7-day refresh token) keeps its own code — it is the
        // one failure the page can offer a remedy for, connecting again —
        // and everything else is translated like any upstream.
        $exceptions->render(function (\App\Exceptions\YoutubeApiException $e, \Illuminate\Http\Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            if ($e->needsReconnect()) {
                return response()->json([
                    'message' => 'O YouTube não aceita mais o acesso deste canal. Conecte o canal novamente.',
                    'code' => 'youtube_reconnect_required',
                ], 422);
            }

            return \App\Support\Errors\UpstreamError::response(
                \App\Support\Errors\UpstreamProvider::Youtube,
                $e->getMessage(),
                upstreamCode: $e->reason(),
                status: $e->httpStatus(),
                context: ['route' => $request->path()],
            );
        });

        // A session ended by a later sign-in (App\Services\Auth\SingleSession).
        // The token is gone, so on its own this is an ordinary "Unauthenticated"
        // — and the dashboard would drop the person on the login screen without
        // a word. The realtime event covers the tab that was open; this covers
        // the one that was not, and the socket that happened to be down.
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, \Illuminate\Http\Request $request) {
            if (! $request->is('api/*') || $request->is('api/admin/*')) {
                return null;
            }

            $by = \App\Services\Auth\SingleSession::supersededBy($request->bearerToken());

            if ($by === null) {
                return null;
            }

            return response()->json([
                'message' => 'This account was signed in on another device of the same kind, so this session was ended.',
                'code' => 'session_superseded',
                'device' => $by['device'],
                'kind' => $by['kind'],
                'at' => $by['at'],
            ], 401);
        });

        // Spatie's permission middleware answers 403 with its own English
        // sentence — "User does not have the right permissions." — which the
        // dashboard printed as-is. A stable code lets the SPA say it in the
        // reader's language (lib/axios.ts). The Back Office keeps the package's
        // wording: its operators are the audience it was written for.
        $exceptions->render(function (\Spatie\Permission\Exceptions\UnauthorizedException $e, \Illuminate\Http\Request $request) {
            if (! $request->is('api/*') || $request->is('api/admin/*')) {
                return null;
            }

            return response()->json([
                'message' => 'You do not have permission to do this.',
                'code' => 'forbidden',
            ], 403);
        });
    })->create();
