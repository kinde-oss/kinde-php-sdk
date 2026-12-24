<?php

namespace Kinde\KindeSDK\Tests\Unit;

use GuzzleHttp\Client;
use Kinde\KindeSDK\KindeManagementClient;
use Kinde\KindeSDK\Sdk\Utils\HttpClient;
use Kinde\KindeSDK\Tests\Support\KindeTestCase;
use ReflectionObject;

/**
 * @covers \Kinde\KindeSDK\Sdk\Utils\HttpClient
 */
class HttpClientTest extends KindeTestCase
{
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

    private function assertTimeLimits(Client $client, string $name = ''): void
    {
        $config = (fn () => $this->config)->call($client);
        $this->assertSame(5, $config['connect_timeout'] ?? null, $name);
        $this->assertSame(15, $config['timeout'] ?? null, $name);
    }
}
