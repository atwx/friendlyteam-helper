<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Control;

use Atwx\FriendlyTeam\Oidc\OidcClient;
use Atwx\FriendlyTeam\Oidc\OidcException;
use Atwx\FriendlyTeam\Oidc\Settings;
use Atwx\FriendlyTeam\Security\MemberProvisioner;
use Atwx\FriendlyTeam\Tenancy\AppTenants;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Security\IdentityStore;
use SilverStripe\Security\Security;
use Throwable;

/**
 * /friendlyteam/login starts the sign-in at FriendlyTeam,
 * /friendlyteam/callback finishes it (this URL is the registered redirect URI).
 */
class FriendlyTeamController extends Controller
{
    public const SESSION_KEY = 'FriendlyTeam.Login';

    /** Session key with the `sid` of the FriendlyTeam session (for later logout handling). */
    public const SESSION_SID_KEY = 'FriendlyTeam.SID';

    /** Seconds a started sign-in stays valid. */
    private const LIFETIME = 600;

    private static array $allowed_actions = ['login', 'callback', 'tenants'];

    private static bool $remember_login = false;

    public static function loginLink(string $backURL = ''): string
    {
        $link = Director::absoluteURL('friendlyteam/login');
        return $backURL !== '' ? $link . '?BackURL=' . rawurlencode($backURL) : $link;
    }

    public function login(HTTPRequest $request): HTTPResponse
    {
        $settings = Settings::fromEnvironment();
        if (!$settings) {
            return $this->fail($request, 'FriendlyTeam login is not configured.');
        }
        try {
            $appTenant = Injector::inst()->get(AppTenants::class)->currentKey();
            $auth = $this->client($settings)->authorization($appTenant);
        } catch (Throwable $exception) {
            return $this->fail($request, $exception->getMessage());
        }
        $request->getSession()->set(self::SESSION_KEY, [
            'state' => $auth['state'],
            'nonce' => $auth['nonce'],
            'verifier' => $auth['verifier'],
            'app_tenant' => (string) $appTenant,
            'back' => $this->safeBackURL((string) $request->requestVar('BackURL')),
            'expires' => time() + self::LIFETIME,
        ]);
        return $this->redirect($auth['url']);
    }

    public function callback(HTTPRequest $request): HTTPResponse
    {
        $session = $request->getSession();
        // One attempt per started login, whatever happens next.
        $pending = $session->get(self::SESSION_KEY);
        $session->clear(self::SESSION_KEY);

        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time()) {
            return $this->fail($request, 'No sign-in in progress or it has expired.');
        }
        if (!hash_equals((string) $pending['state'], (string) $request->getVar('state'))) {
            return $this->fail($request, 'State mismatch.');
        }
        if ($request->getVar('error')) {
            return $this->fail($request, 'Provider returned ' . (string) $request->getVar('error') . '.', true);
        }
        $code = (string) $request->getVar('code');
        $settings = Settings::fromEnvironment();
        if ($code === '' || !$settings) {
            return $this->fail($request, 'Missing code or configuration.');
        }

        try {
            $claims = $this->client($settings)->claimsForCode(
                $code,
                (string) $pending['verifier'],
                (string) $pending['nonce'],
                (string) ($pending['app_tenant'] ?? '')
            );
            $member = MemberProvisioner::singleton()->memberFor($claims);
            // The site may act on what FriendlyTeam says, e.g. give a new person their place in a tenant.
            $member->extend('onFriendlyTeamSignIn', $claims);
        } catch (Throwable $exception) {
            return $this->fail($request, $exception->getMessage());
        }

        $session->set(self::SESSION_SID_KEY, (string) ($claims['sid'] ?? ''));
        Injector::inst()->get(IdentityStore::class)->logIn(
            $member,
            (bool) static::config()->get('remember_login'),
            $request
        );
        return $this->redirect((string) ($pending['back'] ?: Director::baseURL()));
    }

    /**
     * FriendlyTeam asks which tenants this site has (to assign them in its administration).
     * Only a token signed by FriendlyTeam for this client is answered.
     */
    public function tenants(HTTPRequest $request): HTTPResponse
    {
        $settings = Settings::fromEnvironment();
        $header = (string) $request->getHeader('Authorization');
        $response = HTTPResponse::create('', 200)
            ->addHeader('Content-Type', 'application/json; charset=utf-8')
            ->addHeader('Cache-Control', 'no-store');
        try {
            if (!$settings || !preg_match('/^Bearer ([A-Za-z0-9._-]+)$/', $header, $matches)) {
                throw new OidcException('Missing token.');
            }
            $this->client($settings)->validateServiceToken($matches[1], 'tenant-directory');
        } catch (Throwable $exception) {
            error_log('FriendlyTeam tenant directory refused: ' . $exception->getMessage());
            return $response->setStatusCode(401)->setBody('{"error":"invalid_token"}');
        }
        return $response->setBody(json_encode(
            ['tenants' => array_values(Injector::inst()->get(AppTenants::class)->tenants())],
            JSON_THROW_ON_ERROR
        ));
    }

    protected function client(Settings $settings): OidcClient
    {
        return OidcClient::create($settings);
    }

    /**
     * Only local targets; everything else falls back to the start page.
     */
    protected function safeBackURL(string $url): string
    {
        return $url !== '' && Director::is_site_url($url) && !str_starts_with($url, '//') ? $url : '';
    }

    /**
     * Logs the reason, tells people only that sign-in did not work, and goes
     * back to the login page. An error from the provider (e.g. no access to
     * this app) gets its own hint. Never a fallback to a successful login.
     */
    private function fail(HTTPRequest $request, string $reason, bool $providerError = false): HTTPResponse
    {
        error_log('FriendlyTeam sign-in failed: ' . $reason);
        $message = $providerError
            ? _t(self::class . '.DENIED', 'FriendlyTeam did not allow the sign-in. You may not have access to this app yet.')
            : _t(self::class . '.FAILED', 'Signing in with FriendlyTeam did not work. Please try again.');
        $request->getSession()
            ->set('Security.Message.message', $message)
            ->set('Security.Message.type', ValidationResult::TYPE_ERROR)
            ->set('Security.Message.cast', ValidationResult::CAST_TEXT);
        return $this->redirect(Security::login_url());
    }
}
