<?php

namespace Kinde\KindeSDK\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kinde\KindeSDK\KindeClientSDK;
use Kinde\KindeSDK\KindeManagementClient;
use Kinde\KindeSDK\Sdk\Enums\GrantType;
use Kinde\KindeSDK\Sdk\Enums\StorageEnums;
use Kinde\KindeSDK\Sdk\Storage\Storage;
use Kinde\KindeSDK\Sdk\Utils\HttpClient;
use Kinde\KindeSDK\Tests\Support\KindeTestCase;
use Kinde\KindeSDK\Tests\Support\MockTokenGenerator;
use ReflectionObject;

/**
 * @covers \Kinde\KindeSDK\Sdk\Utils\HttpClient
 * @covers \Kinde\KindeSDK\KindeClientSDK::requestToken
 */
class HttpClientTest extends KindeTestCase
{
    private array $serverBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testClientHasTimeLimits(): void
    {
        $this->assertTimeLimits(HttpClient::create());
    }

    public function testEveryManagementApiHasTimeLimits(): void
    {
        $management = new KindeManagementClient(
            self::TEST_DOMAIN,
            self::TEST_CLIENT_ID,
            self::TEST_CLIENT_SECRET,
            'test_access_token'
        );

        $checked = 0;
        foreach (get_object_vars($management) as $name => $api) {
            if (!is_object($api) || strpos(get_class($api), 'Kinde\KindeSDK\Api\\') !== 0) {
                continue;
            }
            $client = (new ReflectionObject($api))->getProperty('client');
            $client->setAccessible(true);
            $this->assertTimeLimits($client->getValue($api), $name);
            $checked++;
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function testCodeExchangeHasTimeLimits(): void
    {
        $client = $this->createClientWithStubbedNetwork();
        Storage::setState('test_state');
        $_SERVER['HTTP_HOST'] = 'localhost:8000';
        $_SERVER['REQUEST_URI'] = '/callback?code=test_code&state=test_state';

        $client->getToken();

        $this->assertTokenRequest($client, ['grant_type' => 'authorization_code', 'code' => 'test_code']);
    }

    public function testRefreshHasTimeLimits(): void
    {
        $client = $this->createClientWithStubbedNetwork();
        $_COOKIE['kinde_' . StorageEnums::TOKEN] = json_encode(['access_token' => '', 'refresh_token' => 'old_refresh_token']);

        $this->assertTrue($client->isAuthenticated);

        $this->assertTokenRequest($client, ['grant_type' => 'refresh_token', 'refresh_token' => 'old_refresh_token']);
    }

    /**
     * A client whose token request is the real one, with only the network replaced. $sent records each request
     * with the options Guzzle applied to it.
     */
    private function createClientWithStubbedNetwork(): KindeClientSDK
    {
        $this->seedJwksCache();
        return new class(
            self::TEST_DOMAIN,
            self::TEST_REDIRECT_URI,
            self::TEST_CLIENT_ID,
            self::TEST_CLIENT_SECRET,
            GrantType::authorizationCode,
            self::TEST_LOGOUT_REDIRECT_URI
        ) extends KindeClientSDK {
            public array $sent = [];

            protected function createHttpClient(): Client
            {
                $stack = HandlerStack::create(new MockHandler([
                    new Response(200, [], json_encode(MockTokenGenerator::createTokenResponse())),
                ]));
                $stack->push(Middleware::history($this->sent));
                $config = (fn () => $this->config)->call(parent::createHttpClient());

                return new Client(['handler' => $stack] + $config);
            }
        };
    }

    private function assertTokenRequest(KindeClientSDK $client, array $expectedParams): void
    {
        $this->assertCount(1, $client->sent);
        ['request' => $request, 'options' => $options] = $client->sent[0];
        parse_str((string) $request->getBody(), $params);

        $this->assertSame(self::TEST_DOMAIN . '/oauth2/token', (string) $request->getUri());
        $this->assertSame($expectedParams, array_intersect_key($params, $expectedParams));
        $this->assertSame(5, $options['connect_timeout'] ?? null);
        $this->assertSame(15, $options['timeout'] ?? null);
    }

    private function assertTimeLimits(Client $client, string $name = ''): void
    {
        $config = (fn () => $this->config)->call($client);
        $this->assertSame(5, $config['connect_timeout'] ?? null, $name);
        $this->assertSame(15, $config['timeout'] ?? null, $name);
    }
}
