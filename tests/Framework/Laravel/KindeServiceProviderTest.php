<?php

namespace Kinde\KindeSDK\Tests\Framework\Laravel;

use Kinde\KindeSDK\KindeClientSDK;
use Kinde\KindeSDK\KindeManagementClient;
use PHPUnit\Framework\TestCase;

/**
 * Test class for Kinde Laravel Service Provider Integration
 * 
 * Note: Full service provider tests require a Laravel application test harness.
 * These tests verify that the SDK classes required for Laravel integration exist.
 * 
 * @group framework
 * @group laravel
 */
class KindeServiceProviderTest extends TestCase
{
    /**
     * Test that the service provider file exists.
     * We can't test class_exists because it requires Laravel's ServiceProvider.
     */
    public function testServiceProviderFileExists(): void
    {
        $providerPath = __DIR__ . '/../../../lib/Frameworks/Laravel/KindeServiceProvider.php';
        
        $this->assertFileExists(
            $providerPath,
            'KindeServiceProvider.php file should exist'
        );
    }

    /**
     * Test that SDK classes that would be registered are available.
     */
    public function testRequiredSdkClassesAvailable(): void
    {
        $this->assertTrue(class_exists(KindeClientSDK::class));
        $this->assertTrue(class_exists(KindeManagementClient::class));
    }

    public function testEncodedMetadataPathsMatchLaravelRequests(): void
    {
        if (!class_exists(\Illuminate\Foundation\Application::class)) {
            $this->markTestSkipped('Laravel is not installed.');
        }

        $previousApp = \Illuminate\Container\Container::getInstance();
        $previousFacadeApp = \Illuminate\Support\Facades\Facade::getFacadeApplication();
        $app = new \Illuminate\Foundation\Application();
        $clientId = 'https://agent.example.com/client%20metadata.json';
        $app->instance('config', new \Illuminate\Config\Repository(['kinde' => ['agents' => [
            'domain' => 'https://acme.kinde.com',
            'client_id' => 'agent-app',
            'resource_url' => 'https://api.example.com/my%20resource',
            'client_metadata' => ['client_id' => $clientId],
        ]]]));
        $router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher($app), $app);
        $app->instance('router', $router);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);

        try {
            $provider = new class ($app) extends \Kinde\KindeSDK\Frameworks\Laravel\KindeServiceProvider {
                public function registerMetadataForTest(): void
                {
                    $this->registerAgentMetadataRoute();
                }
            };
            $provider->registerMetadataForTest();

            foreach (['GET' => 'protectedResource', 'OPTIONS' => 'preflight'] as $method => $action) {
                $request = \Illuminate\Http\Request::create('/.well-known/oauth-protected-resource/my%20resource', $method);
                $this->assertStringEndsWith('@' . $action, $router->getRoutes()->match($request)->getActionName());
            }
            $request = \Illuminate\Http\Request::create('/client%20metadata.json', 'GET');
            $this->assertStringEndsWith('@clientMetadata', $router->getRoutes()->match($request)->getActionName());
            $document = \Kinde\KindeSDK\Sdk\Agents\Client\ClientMetadataDocument::build(
                $clientId,
                'Agent',
                ['https://agent.example.com/callback']
            );
            $this->assertSame($clientId, $document['client_id']);
        } finally {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($previousFacadeApp);
            \Illuminate\Container\Container::setInstance($previousApp);
        }
    }
}
