<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Tests;

use Atwx\FriendlyTeam\Control\FriendlyTeamController;
use Atwx\FriendlyTeam\Oidc\OidcClient;
use Atwx\FriendlyTeam\Oidc\OidcException;
use Atwx\FriendlyTeam\Oidc\Settings;
use Atwx\FriendlyTeam\Security\MemberProvisioner;
use Atwx\FriendlyTeam\Tenancy\AppTenants;
use Atwx\FriendlyTeam\Tenancy\NoAppTenants;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;
use SilverStripe\Security\MemberAuthenticator\MemberAuthenticator;
use SilverStripe\Security\Security;

class LoginFlowTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Environment::setEnv('FRIENDLYMEMBERS_ISSUER', 'https://team.example.org');
        Environment::setEnv('FRIENDLYMEMBERS_CLIENT_ID', 'friendlyplay');
        Environment::setEnv('FRIENDLYMEMBERS_CLIENT_SECRET', 'secret');
        Environment::setEnv('FRIENDLYMEMBERS_TENANT_ID', '7');
        Environment::setEnv('FRIENDLYMEMBERS_REDIRECT_URI', 'https://play.example.org/friendlyteam/callback');
        MemberProvisioner::config()->set('allow_provisioning', true);
        Injector::inst()->registerService(new NoAppTenants(), AppTenants::class);
    }

    public function testSettingsNeedAllValuesAndAnIntegerTenant(): void
    {
        $this->assertSame(7, Settings::fromEnvironment()->tenantID);
        Environment::setEnv('FRIENDLYMEMBERS_TENANT_ID', 'abc');
        $this->assertNull(Settings::fromEnvironment());
    }

    public function testAuthorizationUrlHasPkceStateNonceAndTenant(): void
    {
        $client = new class (Settings::fromEnvironment()) extends OidcClient {
            public function discovery(string $key): string
            {
                return 'https://team.example.org/oidc/authorize';
            }
        };
        $auth = $client->authorization();
        parse_str((string) parse_url($auth['url'], PHP_URL_QUERY), $q);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('friendlyplay', $q['client_id']);
        $this->assertSame('7', $q['tenant_id']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('openid profile email', $q['scope']);
        $this->assertSame($auth['state'], $q['state']);
        $this->assertSame($auth['nonce'], $q['nonce']);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $auth['verifier'], true)), '+/', '-_'), '='),
            $q['code_challenge']
        );
    }

    public function testTenantsEndpointRefusesWithoutAValidToken(): void
    {
        $controller = new FriendlyTeamController();
        $response = $controller->tenants(new HTTPRequest('GET', 'friendlyteam/tenants'));
        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('"tenants"', $response->getBody());

        $request = new HTTPRequest('GET', 'friendlyteam/tenants');
        $request->addHeader('Authorization', 'Basic abc');
        $this->assertSame(401, $controller->tenants($request)->getStatusCode());
    }

    public function testTenantsEndpointListsTheSitesTenantsForAValidToken(): void
    {
        Injector::inst()->registerService(new class implements AppTenants {
            public function currentKey(): ?string
            {
                return 'spielwerk';
            }

            public function tenants(): array
            {
                return [['key' => 'spielwerk', 'title' => 'Spielwerk'], ['key' => 'partner', 'title' => 'Partner']];
            }
        }, AppTenants::class);
        $controller = new class extends FriendlyTeamController {
            protected function client(Settings $settings): OidcClient
            {
                return new class ($settings) extends OidcClient {
                    public function validateServiceToken(string $jwt, string $purpose): void
                    {
                        if ($jwt !== 'good.token.value' || $purpose !== 'tenant-directory') {
                            throw new OidcException('no');
                        }
                    }
                };
            }
        };
        $request = new HTTPRequest('GET', 'friendlyteam/tenants');
        $request->addHeader('Authorization', 'Bearer good.token.value');
        $response = $controller->tenants($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            [['key' => 'spielwerk', 'title' => 'Spielwerk'], ['key' => 'partner', 'title' => 'Partner']],
            json_decode($response->getBody(), true)['tenants']
        );

        $request = new HTTPRequest('GET', 'friendlyteam/tenants');
        $request->addHeader('Authorization', 'Bearer bad.token.value');
        $this->assertSame(401, $controller->tenants($request)->getStatusCode());
    }

    public function testNewSubjectCreatesMemberWithoutPassword(): void
    {
        $member = MemberProvisioner::singleton()->memberFor([
            'sub' => 'sub-1', 'email' => 'Neu@Example.org', 'given_name' => 'Nina', 'family_name' => 'Neu',
        ]);
        $this->assertSame('neu@example.org', $member->Email);
        $this->assertSame('Nina', $member->FirstName);
        $this->assertSame('sub-1', $member->FriendlyTeamSubject);
        $stored = Member::get()->byID($member->ID);
        $this->assertFalse((new MemberAuthenticator())->checkPassword($stored, '')->isValid());
        $this->assertFalse((new MemberAuthenticator())->checkPassword($stored, 'password')->isValid());
    }

    public function testKnownSubjectIsFoundBySubNotEmail(): void
    {
        $first = MemberProvisioner::singleton()->memberFor(['sub' => 'sub-2', 'email' => 'a@example.org']);
        $again = MemberProvisioner::singleton()->memberFor(['sub' => 'sub-2', 'email' => 'changed@example.org']);
        $this->assertSame((int) $first->ID, (int) $again->ID);
        $this->assertSame('a@example.org', $again->Email);
    }

    public function testEmailOfExistingLocalMemberIsNeverTakenOver(): void
    {
        Member::create(['Email' => 'taken@example.org'])->write();
        $this->expectException(OidcException::class);
        MemberProvisioner::singleton()->memberFor(['sub' => 'sub-3', 'email' => 'taken@example.org']);
    }

    public function testProvisioningCanBeSwitchedOff(): void
    {
        MemberProvisioner::config()->set('allow_provisioning', false);
        $this->expectException(OidcException::class);
        MemberProvisioner::singleton()->memberFor(['sub' => 'sub-4', 'email' => 'x@example.org']);
    }

    public function testLockedOutMemberCannotSignIn(): void
    {
        $member = MemberProvisioner::singleton()->memberFor(['sub' => 'sub-5', 'email' => 'l@example.org']);
        $member->LockedOutUntil = date('Y-m-d H:i:s', time() + 3600);
        $member->write();
        $this->expectException(OidcException::class);
        MemberProvisioner::singleton()->memberFor(['sub' => 'sub-5']);
    }

    private function runCallback(array $session, array $query, array $claims, ?bool &$called = null): array
    {
        $called = false;
        $controller = new class ($claims, $called) extends FriendlyTeamController {
            public function __construct(private array $claims, private ?bool &$called)
            {
                parent::__construct();
            }

            protected function client(Settings $settings): OidcClient
            {
                $claims = $this->claims;
                $called = &$this->called;
                return new class ($settings, $claims, $called) extends OidcClient {
                    public function __construct(Settings $s, private array $claims, private ?bool &$called)
                    {
                        parent::__construct($s);
                    }

                    public function claimsForCode(string $code, string $codeVerifier, string $nonce, ?string $appTenantKey = null): array
                    {
                        $this->called = true;
                        return $this->claims;
                    }
                };
            }
        };
        $request = new HTTPRequest('GET', 'friendlyteam/callback', $query);
        $store = new Session([]);
        foreach ($session as $key => $value) {
            $store->set($key, $value);
        }
        $request->setSession($store);
        $response = $controller->callback($request);
        return [$response, $request->getSession()];
    }

    public function testCallbackLogsInAndReturnsToLocalPage(): void
    {
        [$response, $session] = $this->runCallback(
            [FriendlyTeamController::SESSION_KEY => [
                'state' => 'st', 'nonce' => 'no', 'verifier' => 'v', 'back' => '/spiele', 'expires' => time() + 60,
            ]],
            ['state' => 'st', 'code' => 'c'],
            ['sub' => 'sub-6', 'email' => 'in@example.org', 'sid' => 'sid-1']
        );
        $this->assertStringEndsWith('/spiele', (string) $response->getHeader('Location'));
        $this->assertSame('in@example.org', Member::get()->filter('FriendlyTeamSubject', 'sub-6')->first()->Email);
        $this->assertSame('sid-1', $session->get(FriendlyTeamController::SESSION_SID_KEY));
        $this->assertNull($session->get(FriendlyTeamController::SESSION_KEY), 'a started login is single-use');
    }

    public function testCallbackRejectsWrongStateWithoutExchangingTheCode(): void
    {
        [$response] = $this->runCallback(
            [FriendlyTeamController::SESSION_KEY => [
                'state' => 'st', 'nonce' => 'no', 'verifier' => 'v', 'back' => '', 'expires' => time() + 60,
            ]],
            ['state' => 'forged', 'code' => 'c'],
            ['sub' => 'sub-7', 'email' => 'no@example.org'],
            $called
        );
        $this->assertFalse($called);
        $this->assertStringContainsString('Security/login', (string) $response->getHeader('Location'));
        $this->assertNull(Member::get()->filter('FriendlyTeamSubject', 'sub-7')->first());
    }

    public function testCallbackRejectsExpiredAndMissingLogin(): void
    {
        [$expired] = $this->runCallback(
            [FriendlyTeamController::SESSION_KEY => ['state' => 'st', 'nonce' => 'n', 'verifier' => 'v', 'back' => '', 'expires' => time() - 1]],
            ['state' => 'st', 'code' => 'c'],
            ['sub' => 'sub-8', 'email' => 'e@example.org'],
            $calledExpired
        );
        [$none] = $this->runCallback([], ['state' => 'st', 'code' => 'c'], ['sub' => 'sub-8', 'email' => 'e@example.org'], $calledNone);
        $this->assertFalse($calledExpired);
        $this->assertFalse($calledNone);
        $this->assertStringContainsString('Security/login', (string) $expired->getHeader('Location'));
        $this->assertStringContainsString('Security/login', (string) $none->getHeader('Location'));
        $this->assertNull(Member::get()->filter('FriendlyTeamSubject', 'sub-8')->first());
    }

    public function testExternalBackUrlFallsBackToStartPage(): void
    {
        [$response] = $this->runCallback(
            [FriendlyTeamController::SESSION_KEY => [
                'state' => 'st', 'nonce' => 'no', 'verifier' => 'v', 'back' => '', 'expires' => time() + 60,
            ]],
            ['state' => 'st', 'code' => 'c'],
            ['sub' => 'sub-9', 'email' => 'f@example.org']
        );
        $this->assertNotSame('https://evil.example/', $response->getHeader('Location'));
        $controller = new class extends FriendlyTeamController {
            public function check(string $url): string
            {
                return $this->safeBackURL($url);
            }
        };
        $this->assertSame('', $controller->check('https://evil.example/'));
        $this->assertSame('', $controller->check('//evil.example/'));
        $this->assertSame('/spiele', $controller->check('/spiele'));
    }
}
