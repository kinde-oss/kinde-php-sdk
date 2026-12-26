<?php

namespace Kinde\KindeSDK\Tests\Unit\Agents;

use GuzzleHttp\Psr7\Response;
use Kinde\KindeSDK\Sdk\Agents\Client\AgentAuthException;
use Kinde\KindeSDK\Sdk\Agents\Client\AgentHttp;
use Kinde\KindeSDK\Sdk\Agents\Client\AgentOAuth;
use Kinde\KindeSDK\Sdk\Agents\Client\AgentStore;
use Kinde\KindeSDK\Sdk\Agents\Client\ClientMetadataDocument;
use Kinde\KindeSDK\Sdk\Agents\Client\FileAgentStore;
use Kinde\KindeSDK\Sdk\Agents\Client\KindeAgentClient;
use Kinde\KindeSDK\Sdk\Agents\Client\KindeAgentClientOptions;
use Kinde\KindeSDK\Sdk\Agents\Client\TokenStorageException;
use PHPUnit\Framework\TestCase;

class KindeAgentClientTest extends TestCase
{
    use AgentTestKit;

    private const ISSUER = 'https://acme.kinde.com/oauth2/agents/agent-app';
    private const CIMD = 'https://agent.example.com/oauth/client.json';

    private AgentStore $store;

    protected function setUp(): void
    {
        $this->store = new class () implements AgentStore {
            public array $data = [];
            public bool $failTokenWrites = false;
            public bool $failAfterTokenWrite = false;
            public bool $failTokenReads = false;
            public bool $failAfterTokenRemove = false;

            public function get(string $key): ?string
            {
                if ($this->failTokenReads && strpos($key, 'kinde-agent:tokens:') === 0) {
                    throw new \RuntimeException('Token read unavailable');
                }
                return $this->data[$key] ?? null;
            }

            public function set(string $key, string $value): void
            {
                if ($this->failTokenWrites && strpos($key, 'kinde-agent:tokens:') === 0) {
                    throw new \RuntimeException('Token storage unavailable');
                }
                $this->data[$key] = $value;
                if ($this->failAfterTokenWrite && strpos($key, 'kinde-agent:tokens:') === 0) {
                    throw new \RuntimeException('Token storage unavailable');
                }
            }

            public function remove(string $key): void
            {
                unset($this->data[$key]);
                if ($this->failAfterTokenRemove && strpos($key, 'kinde-agent:tokens:') === 0) {
                    throw new \RuntimeException('Token removal interrupted');
                }
            }

            public function withLock(string $key, callable $callback)
            {
                return $callback();
            }
        };
    }

    private static function serverMetadata(array $overrides = []): Response
    {
        return self::json($overrides + [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token',
            'registration_endpoint' => self::ISSUER . '/register',
            'revocation_endpoint' => self::ISSUER . '/revoke',
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
        ]);
    }

    private static function tokens(array $overrides = []): Response
    {
        return self::json($overrides + ['access_token' => 'at-1', 'refresh_token' => 'rt-1', 'token_type' => 'Bearer', 'expires_in' => 3600]);
    }

    private function client(array $responses, array $config = []): KindeAgentClient
    {
        return new KindeAgentClient(new KindeAgentClientOptions($config + [
            'domain' => 'https://acme.kinde.com',
            'agent_application_id' => 'agent-app',
            'redirect_uri' => 'http://127.0.0.1:8765/callback',
            'resource_url' => 'https://api.example.com/mcp',
            'session_key' => 'test-user',
            'allow_private_networks' => true,
        ]), $this->store, $this->http($responses));
    }

    private function signIn(KindeAgentClient $client): void
    {
        $request = $client->createAuthorizationRequest();
        $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
    }

    public function testSessionKeyMustBeExplicitNonEmptyString(): void
    {
        $config = [
            'domain' => 'https://acme.kinde.com',
            'agent_application_id' => 'agent-app',
            'redirect_uri' => 'http://127.0.0.1:8765/callback',
        ];
        foreach ([[], ['session_key' => null], ['session_key' => ' '], ['session_key' => 42], ['session_key' => []]] as $extra) {
            try {
                new KindeAgentClientOptions($extra + $config);
                $this->fail('Invalid session key accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('session_key is required', $e->getMessage());
            }
        }
        $this->assertSame('0', (new KindeAgentClientOptions(['session_key' => '0'] + $config))->sessionKey);
    }

    public function testCallbackStorageFailureExposesIssuedTokensWithoutAllowingReplay(): void
    {
        foreach (['failTokenWrites', 'failAfterTokenWrite'] as $failure) {
            $this->setUp();
            $client = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD]);
            $request = $client->createAuthorizationRequest();
            $this->store->$failure = true;
            try {
                $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
                $this->fail('Token write failure was not reported');
            } catch (TokenStorageException $e) {
                $this->assertSame('at-1', $e->getTokens()->accessToken);
                $this->assertSame('rt-1', $e->getTokens()->refreshToken);
                $this->assertSame('Token storage unavailable', $e->getPrevious()->getMessage());
            }
            $this->store->$failure = false;
            $stored = $client->getTokens();
            $this->assertSame($failure === 'failAfterTokenWrite' ? 'at-1' : null, $stored === null ? null : $stored->accessToken);
            try {
                $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
                $this->fail('Callback replay accepted');
            } catch (AgentAuthException $e) {
                $this->assertSame('invalid_state', $e->getErrorCode());
            }
            $this->assertCount(2, $this->history);
        }
    }

    public function testDifferentSessionKeysIsolateTokensAndPendingCallbacks(): void
    {
        $first = $this->client([self::serverMetadata(), self::tokens(), self::tokens(['access_token' => 'at-2'])], ['cimd_client_id' => self::CIMD, 'session_key' => 'user-a']);
        $this->signIn($first);
        $request = $first->createAuthorizationRequest();
        $second = $this->client([], ['cimd_client_id' => self::CIMD, 'session_key' => 'user-b']);

        $this->assertNull($second->getAccessToken());
        $this->assertNull($second->disconnect());
        try {
            $second->handleCallback(['state' => $request->state, 'code' => 'code-1']);
            $this->fail('Another session accepted the callback');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_state', $e->getErrorCode());
        }
        $this->assertSame('at-1', $first->getAccessToken());
        $this->assertSame('at-2', $first->handleCallback(['state' => $request->state, 'code' => 'code-2'])->accessToken);
    }

    public function testParsesBearerChallengeAmongOthersWithQuotedCommas(): void
    {
        $params = AgentOAuth::parseWwwAuthenticate(
            'DPoP algs="ES256 PS256", Bearer error="invalid_token", error_description="expired, \"really\"", resource_metadata="https://api.example.com/.well-known/oauth-protected-resource/mcp"'
        );

        $this->assertSame([
            'error' => 'invalid_token',
            'error_description' => 'expired, "really"',
            'resource_metadata' => 'https://api.example.com/.well-known/oauth-protected-resource/mcp',
        ], $params);
        $this->assertNull(AgentOAuth::parseWwwAuthenticate('Basic realm="x"'));
    }

    public function testDiscoveryFallsBackToRootMetadataAndAcceptsParentResource(): void
    {
        $oauth = new AgentOAuth($this->http([
            new Response(404),
            self::json(['resource' => 'https://api.example.com', 'authorization_servers' => [self::ISSUER], 'scopes_supported' => ['offline', 'openid']]),
            self::serverMetadata(),
        ]), true);

        $discovery = $oauth->discoverFromResource('https://api.example.com/mcp');

        $this->assertSame('https://api.example.com/.well-known/oauth-protected-resource/mcp', $this->sentUrl(0));
        $this->assertSame('https://api.example.com/.well-known/oauth-protected-resource', $discovery['resource_metadata_url']);
        $this->assertSame('https://acme.kinde.com/.well-known/oauth-authorization-server/oauth2/agents/agent-app', $this->sentUrl(2));
        $this->assertSame('offline', $discovery['scope']);
    }

    public function testDiscoveryRejectsMetadataForAnotherResource(): void
    {
        $oauth = new AgentOAuth($this->http([self::json(['resource' => 'https://api.example.com/other', 'authorization_servers' => [self::ISSUER]])]), true);

        try {
            $oauth->discoverFromResource('https://api.example.com/mcp', 'Bearer resource_metadata="https://api.example.com/.well-known/oauth-protected-resource/mcp"');
            $this->fail('Accepted metadata for another resource');
        } catch (AgentAuthException $e) {
            $this->assertSame('resource_mismatch', $e->getErrorCode());
        }
    }

    public function testServerMetadataMustMatchIssuerAndSupportS256(): void
    {
        $cases = [
            'issuer_mismatch' => self::serverMetadata(['issuer' => 'https://evil.example.com']),
            'invalid_response' => self::serverMetadata(['code_challenge_methods_supported' => ['plain']]),
        ];
        foreach ($cases as $code => $response) {
            try {
                (new AgentOAuth($this->http([$response]), true))->discoverKinde('https://acme.kinde.com', 'agent-app');
                $this->fail("Expected {$code}");
            } catch (AgentAuthException $e) {
                $this->assertSame($code, $e->getErrorCode());
            }
        }
    }

    public function testCimdSignInNeverRegistersOrSendsASecret(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD, 'scopes' => 'profile']);

        $request = $client->createAuthorizationRequest();
        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);
        $this->assertSame(self::CIMD, $query['client_id']);
        $this->assertSame('offline profile', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://api.example.com/mcp', $query['resource']);

        $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
        $form = $this->sentForm(1);
        $this->assertCount(2, $this->history);
        $this->assertSame(self::ISSUER . '/token', $this->sentUrl(1));
        $this->assertSame(self::CIMD, $form['client_id']);
        $this->assertArrayNotHasKey('client_secret', $form);
        $this->assertSame('https://api.example.com/mcp', $form['resource']);
        $this->assertSame('at-1', $client->getAccessToken());
    }

    public function testFallsBackToDcrAndUsesTheIssuedSecret(): void
    {
        $client = $this->client([
            self::serverMetadata(['client_id_metadata_document_supported' => false]),
            self::json(['client_id' => 'dcr-client', 'client_secret' => 'dcr-secret', 'token_endpoint_auth_method' => 'client_secret_post', 'client_secret_expires_at' => time() + 30 * 86400], 201),
            self::tokens(),
        ], ['cimd_client_id' => self::CIMD]);

        $this->signIn($client);

        $registration = json_decode((string) $this->history[1]['request']->getBody(), true);
        $this->assertSame(self::ISSUER . '/register', $this->sentUrl(1));
        $this->assertSame('none', $registration['token_endpoint_auth_method']);
        $this->assertSame(['http://127.0.0.1:8765/callback'], $registration['redirect_uris']);
        $this->assertSame(['dcr-client', 'dcr-secret'], [$this->sentForm(2)['client_id'], $this->sentForm(2)['client_secret']]);
    }

    public function testRegistrationExpiringWithinADayIsRenewed(): void
    {
        $client = $this->client([
            self::serverMetadata(['client_id_metadata_document_supported' => false]),
            self::json(['client_id' => 'dcr-1', 'client_secret' => 's', 'client_secret_expires_at' => time() + 3600], 201),
            self::json(['client_id' => 'dcr-2', 'client_secret' => 's', 'client_secret_expires_at' => time() + 30 * 86400], 201),
        ]);

        $this->assertSame('dcr-1', $client->createAuthorizationRequest()->clientId);
        $this->assertSame('dcr-2', $client->createAuthorizationRequest()->clientId);
        $this->assertSame('dcr-2', $client->createAuthorizationRequest()->clientId);
        $this->assertCount(3, $this->history);
    }

    public function testInvalidClientOnRefreshForgetsTheRegistration(): void
    {
        $client = $this->client([
            self::serverMetadata(['client_id_metadata_document_supported' => false]),
            self::json(['client_id' => 'dcr-1', 'client_secret' => 's', 'client_secret_expires_at' => 0], 201),
            self::tokens(),
            self::json(['error' => 'invalid_client'], 401),
            self::json(['client_id' => 'dcr-2', 'client_secret' => 's', 'client_secret_expires_at' => 0], 201),
        ]);
        $this->signIn($client);

        $this->assertNull($client->getAccessToken(true));
        $this->assertNull($client->getTokens());
        $this->assertSame('dcr-2', $client->createAuthorizationRequest()->clientId);
    }

    public function testOnlyTokenEndpointInvalidClientForgetsRegistrationDuringCallback(): void
    {
        $client = $this->client([
            self::serverMetadata(['client_id_metadata_document_supported' => false]),
            self::json(['client_id' => 'dcr-1', 'client_secret' => 's', 'client_secret_expires_at' => 0], 201),
            self::json(['error' => 'invalid_client'], 401),
            self::json(['client_id' => 'dcr-2', 'client_secret' => 's', 'client_secret_expires_at' => 0], 201),
        ]);
        $request = $client->createAuthorizationRequest();
        try {
            $client->handleCallback(['state' => $request->state, 'error' => 'invalid_client']);
            $this->fail('error callback accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_client', $e->getErrorCode());
        }

        $request = $client->createAuthorizationRequest();
        $this->assertSame('dcr-1', $request->clientId);
        $this->assertCount(2, $this->history);
        try {
            $client->handleCallback(['state' => $request->state, 'code' => 'code']);
            $this->fail('token endpoint rejection accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_client', $e->getErrorCode());
        }
        $this->assertSame('dcr-2', $client->createAuthorizationRequest()->clientId);
        $this->assertCount(4, $this->history);
    }

    public function testOpenIdIsRefused(): void
    {
        try {
            $this->client([], ['scopes' => 'openid offline']);
            $this->fail('openid accepted in options');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('openid', $e->getMessage());
        }

        $this->expectException(AgentAuthException::class);
        (new AgentOAuth($this->http([])))->createAuthorizationRequest(
            json_decode((string) self::serverMetadata()->getBody(), true),
            self::CIMD,
            null,
            'http://127.0.0.1/callback',
            ['openid']
        );
    }

    public function testCallbackStateMismatchIsRejectedAndNotReplayable(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD]);
        $request = $client->createAuthorizationRequest();

        try {
            $client->handleCallback(['state' => 'forged', 'code' => 'c']);
            $this->fail('forged callback accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_state', $e->getErrorCode());
        }
        $this->assertSame('at-1', $client->handleCallback(['state' => $request->state, 'code' => 'c'])->accessToken);
        try {
            $client->handleCallback(['state' => $request->state, 'code' => 'c']);
            $this->fail('callback replay accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_state', $e->getErrorCode());
        }
        $this->assertCount(2, $this->history);
    }

    public function testRefreshKeepsTheOldRefreshTokenUnlessANewOneIsIssued(): void
    {
        $client = $this->client([
            self::serverMetadata(),
            self::tokens(['scope' => 'read write']),
            self::json(['access_token' => 'at-2', 'expires_in' => 3600]),
            self::tokens(['access_token' => 'at-3', 'refresh_token' => 'rt-3']),
        ], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);

        $this->assertSame('at-2', $client->getAccessToken(true));
        $this->assertSame('rt-1', $this->sentForm(2)['refresh_token']);
        $this->assertSame('rt-1', $client->getTokens()->refreshToken);
        $this->assertSame('read write', $client->getTokens()->scope);

        $this->assertSame('at-3', $client->getAccessToken(true));
        $this->assertSame('rt-3', $client->getTokens()->refreshToken);
    }

    public function testRefreshScopeDefaultsToRequestedOrPreviouslyGrantedScope(): void
    {
        $oauth = new \Kinde\KindeSDK\Sdk\Agents\Client\AgentOAuth($this->http([
            self::json(['access_token' => 'at-2']),
            self::json(['access_token' => 'at-3']),
            self::json(['access_token' => 'at-4', 'scope' => 'write']),
        ]), true);
        $tokens = new \Kinde\KindeSDK\Sdk\Agents\Client\TokenSet('at-1', 'rt-1', time() + 3600, 'Bearer', 'read write', 'client', null);

        $tokens = $oauth->refresh('https://acme.kinde.com/token', $tokens);
        $this->assertSame('read write', $tokens->scope);
        $tokens = $oauth->refresh('https://acme.kinde.com/token', $tokens, null, ['read']);
        $this->assertSame('read', $this->sentForm(1)['scope']);
        $this->assertSame('read', $tokens->scope);
        $tokens = $oauth->refresh('https://acme.kinde.com/token', $tokens, null, ['read']);
        $this->assertSame('write', $tokens->scope);
    }

    public function testRefreshIgnoresNonStringResponseScopes(): void
    {
        foreach ([['read'], 123, false, null] as $scope) {
            $oauth = new AgentOAuth($this->http([self::json(['access_token' => 'at-2', 'scope' => $scope])]), true);
            $tokens = new \Kinde\KindeSDK\Sdk\Agents\Client\TokenSet('at-1', 'rt-1', time() + 3600, 'Bearer', 'read write', 'client', null);

            $this->assertSame('read', $oauth->refresh('https://acme.kinde.com/token', $tokens, null, ['read'])->scope);
            $this->assertSame('read write', $tokens->scope);
        }
    }

    public function testFileStoreDistinguishesMissingAndUnreadableRecords(): void
    {
        $directory = sys_get_temp_dir() . '/kinde-agent-store-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/' . hash('sha256', 'record') . '.json';
        $store = new FileAgentStore($directory);

        try {
            $this->assertNull($store->get('record'));
            symlink($directory . '/missing', $path);
            try {
                $store->get('record');
                $this->fail('Unreadable record was treated as absent');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Could not read', $e->getMessage());
            }
        } finally {
            if (is_link($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testFileStoreThrowsWhenAnExistingFileCannotBeRead(): void
    {
        $directory = sys_get_temp_dir() . '/kinde-agent-store-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/' . hash('sha256', 'record') . '.json';
        file_put_contents($path, 'stored');
        chmod($path, 0000);
        clearstatcache(true, $path);

        try {
            if (is_readable($path)) {
                $this->markTestSkipped('The current user can read files without permissions.');
            }
            $this->expectException(\RuntimeException::class);
            (new FileAgentStore($directory))->get('record');
        } finally {
            chmod($path, 0600);
            unlink($path);
            rmdir($directory);
        }
    }

    public function testFileStoreDoesNotTreatAnInaccessibleDirectoryAsAnAbsentRecord(): void
    {
        $directory = sys_get_temp_dir() . '/kinde-agent-store-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $store = new FileAgentStore($directory . '/nested');
        $this->assertNull($store->get('record'));
        chmod($directory, 0000);
        clearstatcache();

        try {
            if (is_executable($directory)) {
                $this->markTestSkipped('The current user can search directories without permissions.');
            }
            $this->expectException(\RuntimeException::class);
            $store->get('record');
        } finally {
            chmod($directory, 0700);
            rmdir($directory);
        }
    }

    public function testRefreshRetriesFailedTokenPersistenceWithoutAnotherRefresh(): void
    {
        $client = $this->client([
            self::serverMetadata(),
            self::tokens(),
            self::tokens(['access_token' => 'at-2', 'refresh_token' => 'rt-2']),
        ], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $this->store->failTokenWrites = true;
        try {
            $client->getAccessToken(true);
            $this->fail('failed token save was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token storage unavailable', $e->getMessage());
        }
        try {
            $client->getTokens();
            $this->fail('failed token retry was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token storage unavailable', $e->getMessage());
        }

        $this->store->failTokenWrites = false;
        $this->assertSame('at-2', $client->getAccessToken(true));
        $this->assertSame('rt-2', $client->getTokens()->refreshToken);
        $this->assertSame('at-2', $client->getAccessToken());
        $this->assertCount(3, $this->history);
    }

    public function testRefreshRecoverySurvivesTokenReadFailure(): void
    {
        $client = $this->client([
            self::serverMetadata(),
            self::tokens(),
            self::tokens(['access_token' => 'at-2', 'refresh_token' => 'rt-2']),
        ], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $this->store->failTokenWrites = true;
        try {
            $client->getAccessToken(true);
            $this->fail('failed token save was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token storage unavailable', $e->getMessage());
        }

        $this->store->failTokenWrites = false;
        $this->store->failTokenReads = true;
        try {
            $client->getTokens();
            $this->fail('failed token read was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token read unavailable', $e->getMessage());
        }
        $this->store->failTokenReads = false;
        $this->assertSame('rt-2', $client->getTokens()->refreshToken);
        $this->assertCount(3, $this->history);
    }

    public function testPendingRefreshDoesNotOverwriteNewerOrRemovedSession(): void
    {
        foreach (['newer', 'removed'] as $change) {
            $this->setUp();
            $client = $this->client([
                self::serverMetadata(),
                self::tokens(),
                self::tokens(['access_token' => 'at-2', 'refresh_token' => 'rt-2']),
            ], ['cimd_client_id' => self::CIMD]);
            $this->signIn($client);
            $this->store->failTokenWrites = true;
            try {
                $client->getAccessToken(true);
                $this->fail('failed token save was not reported');
            } catch (\RuntimeException $e) {
                $this->assertSame('Token storage unavailable', $e->getMessage());
            }

            foreach ($this->store->data as $key => $value) {
                if (strpos($key, 'kinde-agent:tokens:') === 0) {
                    if ($change === 'removed') {
                        unset($this->store->data[$key]);
                    } else {
                        $record = json_decode($value, true);
                        $record['accessToken'] = 'at-newer';
                        $record['refreshToken'] = 'rt-newer';
                        $this->store->data[$key] = (string) json_encode($record);
                    }
                }
            }
            $this->store->failTokenWrites = false;
            $tokens = $client->getTokens();
            $this->assertSame($change === 'newer' ? 'rt-newer' : null, $tokens === null ? null : $tokens->refreshToken);
            $this->assertCount(3, $this->history);
        }
    }

    public function testRefreshRecoveryRecognizesAWriteThatSucceededBeforeAnError(): void
    {
        $client = $this->client([
            self::serverMetadata(),
            self::tokens(),
            self::tokens(['access_token' => 'at-2', 'refresh_token' => 'rt-2']),
        ], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $this->store->failAfterTokenWrite = true;
        try {
            $client->getAccessToken(true);
            $this->fail('failed token save was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token storage unavailable', $e->getMessage());
        }

        $this->assertSame('at-2', $client->getAccessToken(true));
        $this->assertSame('rt-2', $client->getTokens()->refreshToken);
        $this->assertCount(3, $this->history);
    }

    public function testDisconnectRevokesPendingRefreshWithoutPersistingIt(): void
    {
        $client = $this->client([
            self::serverMetadata(),
            self::tokens(),
            self::tokens(['access_token' => 'at-2', 'refresh_token' => 'rt-2']),
            new Response(503),
        ], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $this->store->failTokenWrites = true;
        try {
            $client->getAccessToken(true);
            $this->fail('failed token save was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token storage unavailable', $e->getMessage());
        }

        $unrevoked = $client->disconnect();
        $this->assertSame('rt-2', $unrevoked->refreshToken);
        $this->assertSame('rt-2', $this->sentForm(3)['token']);
        $this->assertNull($client->getTokens());
    }

    public function testDisconnectRevokesTheRefreshTokenAndClearsTokens(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens(), new Response(503)], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);

        $unrevoked = $client->disconnect();

        $this->assertSame(self::ISSUER . '/revoke', $this->sentUrl(2));
        $this->assertSame(['token' => 'rt-1', 'token_type_hint' => 'refresh_token', 'client_id' => self::CIMD], $this->sentForm(2));
        $this->assertSame('rt-1', $unrevoked->refreshToken);
        $this->assertSame(self::CIMD, $unrevoked->clientId);
        $this->assertNull($client->getTokens());
    }

    public function testDisconnectClearsTokensWhenDiscoveryFails(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $client = $this->client([new Response(503)], ['cimd_client_id' => self::CIMD]);

        $unrevoked = $client->disconnect();

        $this->assertSame('rt-1', $unrevoked->refreshToken);
        $this->assertNull($client->getTokens());
    }

    public function testDisconnectReturnsNullAfterSuccessfulRevocation(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens(), new Response(200)], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);

        $this->assertNull($client->disconnect());
        $this->assertNull($client->getTokens());
    }

    public function testDisconnectReturnsTokensWhenRevocationIsUnsupported(): void
    {
        $client = $this->client([self::serverMetadata(['revocation_endpoint' => null]), self::tokens()], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);

        $unrevoked = $client->disconnect();
        $this->assertSame('rt-1', $unrevoked->refreshToken);
        $this->assertNull($client->getTokens());
    }

    public function testSessionsAreIsolatedByConfiguredClient(): void
    {
        $first = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD]);
        $this->signIn($first);
        $second = $this->client([], ['cimd_client_id' => 'https://other.example.com/client.json']);
        $third = $this->client([], ['client_id' => 'another-client', 'client_secret' => 'secret']);

        $this->assertSame('at-1', $first->getAccessToken());
        $this->assertNull($second->getAccessToken());
        $this->assertNull($third->getAccessToken());
        $this->assertNull($second->disconnect());
        $this->assertSame('at-1', $first->getAccessToken());
    }

    public function testClientMetadataDocumentRules(): void
    {
        $document = ClientMetadataDocument::build(self::CIMD, 'Agent', ['https://agent.example.com/callback', 'http://127.0.0.1:8765/callback']);
        $this->assertSame('none', $document['token_endpoint_auth_method']);

        $invalid = [
            'other host' => [self::CIMD, ['https://evil.example.com/callback']],
            'custom scheme' => [self::CIMD, ['myagent://callback']],
            'no path' => ['https://agent.example.com', ['https://agent.example.com/callback']],
            'query' => [self::CIMD . '?v=1', ['https://agent.example.com/callback']],
        ];
        foreach ($invalid as $name => [$clientId, $redirects]) {
            try {
                ClientMetadataDocument::build($clientId, 'Agent', $redirects);
                $this->fail("Accepted {$name}");
            } catch (AgentAuthException $e) {
                $this->assertSame('invalid_client_metadata', $e->getErrorCode(), $name);
            }
        }
    }

    public function testDisconnectClearsAnOutstandingCallback(): void
    {
        $client = $this->client([self::serverMetadata()], ['cimd_client_id' => self::CIMD]);
        $request = $client->createAuthorizationRequest();

        $client->disconnect();

        try {
            $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
            $this->fail('callback survived disconnect');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_state', $e->getErrorCode());
        }
        $this->assertNull($client->getTokens());
        $this->assertCount(1, $this->history);
    }

    public function testInterruptedDisconnectCannotLeaveAnOutstandingCallback(): void
    {
        $client = $this->client([self::serverMetadata(), self::tokens()], ['cimd_client_id' => self::CIMD]);
        $this->signIn($client);
        $request = $client->createAuthorizationRequest();
        $this->store->failAfterTokenRemove = true;

        try {
            $client->disconnect();
            $this->fail('interrupted logout was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('Token removal interrupted', $e->getMessage());
        }
        try {
            $client->handleCallback(['state' => $request->state, 'code' => 'code-1']);
            $this->fail('callback survived interrupted disconnect');
        } catch (AgentAuthException $e) {
            $this->assertSame('invalid_state', $e->getErrorCode());
        }
        $this->assertNull($client->getTokens());
        $this->assertCount(2, $this->history);
    }

    public function testRejectedOldRegistrationDoesNotDeleteNewRegistration(): void
    {
        $client = $this->client([
            self::serverMetadata(['client_id_metadata_document_supported' => false]),
            self::json(['client_id' => 'dcr-1', 'client_secret' => 's', 'client_secret_expires_at' => 0], 201),
            self::tokens(),
            self::json(['error' => 'invalid_client'], 401),
        ]);
        $this->signIn($client);

        $registrationKey = 'kinde-agent:registration:' . sha1(self::ISSUER . "\n" . 'http://127.0.0.1:8765/callback');
        $this->store->data[$registrationKey] = (string) json_encode([
            'client_id' => 'dcr-2',
            'client_secret' => 'new-secret',
            'client_secret_expires_at' => 0,
        ]);

        $this->assertNull($client->getAccessToken(true));
        $this->assertSame('dcr-2', $client->createAuthorizationRequest()->clientId);
        $this->assertCount(4, $this->history);
    }

    public function testPostEndpointsRespectThePrivateNetworkSetting(): void
    {
        $transport = new AgentHttp($this->http([]));
        foreach ([
            static function (AgentHttp $http): void { $http->postForm('https://127.0.0.1/token', ['token' => 'x'], 'token'); },
            static function (AgentHttp $http): void { $http->postJson('https://127.0.0.1/register', ['client_name' => 'x'], 'register'); },
        ] as $post) {
            try {
                $post($transport);
                $this->fail('private endpoint accepted');
            } catch (AgentAuthException $e) {
                $this->assertSame('private_network_blocked', $e->getErrorCode());
            }
        }
        $this->assertSame([], $this->history);

        $allowed = new AgentHttp($this->http([self::json([]), self::json([])]));
        $allowed->postForm('https://127.0.0.1/token', ['token' => 'x'], 'token', true);
        $allowed->postJson('https://127.0.0.1/register', ['client_name' => 'x'], 'register', true);
        $this->assertCount(2, $this->history);
    }

    public function testDnsValidationChecksEveryAddressBeforeSending(): void
    {
        $transport = new AgentHttp(
            $this->http([]),
            10.0,
            static function (string $host): array { return ['8.8.8.8', '10.0.0.1']; }
        );

        try {
            $transport->getJson('https://metadata.example.test/document', 'metadata');
            $this->fail('mixed public and private DNS answers accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('private_network_blocked', $e->getErrorCode());
        }
        $this->assertSame([], $this->history);
    }

    public function testIpv4MappedIpv6AddressesUseIpv4NetworkPolicy(): void
    {
        foreach (['::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.5', '::ffff:169.254.1.1'] as $address) {
            $transport = new AgentHttp(
                $this->http([]),
                10.0,
                static function (string $host) use ($address): array { return [$address]; }
            );
            foreach (['https://[' . $address . ']/document', 'https://metadata.example.test/document'] as $url) {
                try {
                    $transport->getJson($url, 'metadata');
                    $this->fail('private mapped IPv6 address accepted');
                } catch (AgentAuthException $e) {
                    $this->assertSame('private_network_blocked', $e->getErrorCode());
                }
            }
        }

        $transport = new AgentHttp(
            $this->http([self::json(['ok' => true]), self::json(['ok' => true])]),
            10.0,
            static function (string $host): array { return ['::ffff:8.8.8.8']; }
        );
        [$literalStatus] = $transport->getJson('https://[::ffff:808:808]/document', 'metadata');
        [$dnsStatus] = $transport->getJson('https://metadata.example.test/document', 'metadata');
        $this->assertSame(200, $literalStatus);
        $this->assertSame(200, $dnsStatus);
        $this->assertCount(2, $this->history);
    }

    public function testSharedIpv4RangeIsBlockedForLiteralAndResolvedAddresses(): void
    {
        foreach (['100.64.0.0', '100.127.255.255', '::ffff:100.64.0.1', '::ffff:647f:ffff'] as $address) {
            $transport = new AgentHttp(
                $this->http([]),
                10.0,
                static function (string $host) use ($address): array { return [$address]; }
            );
            $literal = strpos($address, ':') === false ? $address : '[' . $address . ']';
            foreach (['https://' . $literal . '/document', 'https://metadata.example.test/document'] as $url) {
                try {
                    $transport->getJson($url, 'metadata');
                    $this->fail('shared address accepted');
                } catch (AgentAuthException $e) {
                    $this->assertSame('private_network_blocked', $e->getErrorCode());
                }
            }
        }
        $this->assertSame([], $this->history);
        $this->assertFalse(AgentHttp::isPrivateHost('100.63.255.255'));
        $this->assertFalse(AgentHttp::isPrivateHost('100.128.0.0'));
    }

    public function testMalformedRedirectIsAHandledDiscoveryFailure(): void
    {
        $transport = new AgentHttp($this->http([new Response(302, ['Location' => 'http://:80'])]));
        try {
            $transport->getJson('https://metadata.example.test/document', 'metadata', true);
            $this->fail('malformed redirect accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('discovery_failed', $e->getErrorCode());
            $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    public function testDiscoveryFallsBackAfterMalformedRedirect(): void
    {
        $oauth = new AgentOAuth($this->http([
            new Response(302, ['Location' => 'http://:80']),
            self::json(['resource' => 'https://api.example.com', 'authorization_servers' => [self::ISSUER]]),
            self::serverMetadata(),
        ]), true);

        $discovery = $oauth->discoverFromResource('https://api.example.com/mcp');
        $this->assertSame('https://api.example.com/.well-known/oauth-protected-resource', $discovery['resource_metadata_url']);
    }

    public function testPublicDnsAddressIsPinnedAndResponseIsBounded(): void
    {
        if (!defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('cURL is required to pin the resolved address.');
        }
        $transport = new AgentHttp(
            $this->http([self::json(['ok' => true])]),
            10.0,
            static function (string $host): array { return ['8.8.8.8']; }
        );

        [$status, $body] = $transport->getJson('https://metadata.example.test/document', 'metadata');

        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertFalse($this->history[0]['options']['stream']);
        $this->assertContains('metadata.example.test:443:8.8.8.8', $this->history[0]['options']['curl'][CURLOPT_RESOLVE]);
        $this->assertTrue($this->history[0]['options']['curl'][CURLOPT_FRESH_CONNECT]);
    }

    public function testOversizedResponseIsStoppedAfterTheLimit(): void
    {
        $response = new Response(200, [], str_repeat('x', 1048577));
        $transport = new AgentHttp($this->http([$response]));

        try {
            $transport->getJson('https://metadata.example.test/document', 'metadata', true);
            $this->fail('oversized response accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('response_too_large', $e->getErrorCode(), $e->getMessage());
        }
    }

    public function testPublicIpv6LiteralSkipsDnsAndPrivateIpv6IsBlocked(): void
    {
        $transport = new AgentHttp(
            $this->http([self::json(['ok' => true])]),
            10.0,
            static function (string $host): array {
                throw new \RuntimeException('IP literals must not be resolved.');
            }
        );
        [$status] = $transport->getJson('https://[2606:4700:4700::1111]/document', 'metadata');
        $this->assertSame(200, $status);

        try {
            $transport->getJson('https://[::1]/document', 'metadata');
            $this->fail('private IPv6 address accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('private_network_blocked', $e->getErrorCode());
        }
        $this->assertCount(1, $this->history);
    }

    public function testResponseReadFailureIsNetworkError(): void
    {
        $body = \GuzzleHttp\Psr7\FnStream::decorate(\GuzzleHttp\Psr7\Utils::streamFor('{}'), [
            'read' => static function (int $length): string {
                throw new \RuntimeException('read failed');
            },
        ]);
        $transport = new AgentHttp($this->http([new Response(200, [], $body)]));

        try {
            $transport->getJson('https://metadata.example.test/document', 'metadata', true);
            $this->fail('read failure accepted');
        } catch (AgentAuthException $e) {
            $this->assertSame('network_error', $e->getErrorCode());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
    }

    public function testDefaultCurlTransportEnforcesResponseSizeDuringTransfer(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is required for the local HTTP server.');
        }
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) { fwrite(STDERR, $error); exit(1); }
echo stream_socket_get_name($server, false), "\n";
$client = stream_socket_accept($server, 10);
if ($client === false) { exit(2); }
while (($line = fgets($client)) !== false && trim($line) !== '') {}
fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n");
$payload = '{"v":"' . str_repeat('x', (int) $argv[1] - 8) . '"}';
for ($offset = 0; $offset < strlen($payload);) {
    $written = @fwrite($client, substr($payload, $offset, 8192));
    if ($written === false || $written === 0) { break; }
    $offset += $written;
}
fclose($client);
fclose($server);
PHP;
        foreach ([1048576, 1048577] as $size) {
            $process = proc_open([PHP_BINARY, '-r', $serverCode, (string) $size], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($process);
            try {
                $address = trim((string) fgets($pipes[1]));
                $this->assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);
                $oauth = new AgentOAuth(null, true, 5.0);
                $property = new \ReflectionProperty(AgentOAuth::class, 'http');
                if (PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }
                $transport = $property->getValue($oauth);
                try {
                    [$status, $body] = $transport->getJson('http://' . $address . '/document', 'metadata', true);
                    $this->assertSame(1048576, $size, 'oversized response accepted');
                    $this->assertSame(200, $status);
                    $this->assertSame($size - 8, strlen($body['v']));
                } catch (AgentAuthException $e) {
                    $this->assertSame(1048577, $size, $e->getMessage());
                    $this->assertSame('response_too_large', $e->getErrorCode(), $e->getMessage());
                }
            } finally {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testDefaultCurlTransportPinsTheConnectionAddress(): void
    {
        if (gethostbyname('agent-rebinding.test') !== '127.0.0.1') {
            $this->markTestSkipped('Requires agent-rebinding.test mapped to loopback.');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, $error);
        try {
            $address = stream_socket_get_name($server, false);
            $port = (int) substr(strrchr($address, ':'), 1);
            $oauth = new AgentOAuth(null, false, 1.0);
            $httpProperty = new \ReflectionProperty(AgentOAuth::class, 'http');
            $resolverProperty = new \ReflectionProperty(AgentHttp::class, 'resolver');
            if (PHP_VERSION_ID < 80100) {
                $httpProperty->setAccessible(true);
                $resolverProperty->setAccessible(true);
            }
            $transport = $httpProperty->getValue($oauth);
            $resolverProperty->setValue($transport, static function (string $host): array {
                return ['8.8.8.8'];
            });
            try {
                $transport->getJson('https://agent-rebinding.test:' . $port . '/document', 'metadata');
                $this->fail('unexpected response from pinned address');
            } catch (AgentAuthException $e) {
                $this->assertSame('network_error', $e->getErrorCode());
            }
            $connection = @stream_socket_accept($server, 0);
            if (is_resource($connection)) {
                fclose($connection);
                $this->fail('the transport connected to the rebinding address');
            }
            $this->assertFalse($connection);
        } finally {
            fclose($server);
        }
    }
}
