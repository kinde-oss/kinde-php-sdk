<?php

namespace Kinde\KindeSDK\Tests\Unit;

use Kinde\KindeSDK\Model\Frontend\GetFeatureFlagsResponse;
use Kinde\KindeSDK\ObjectSerializer;
use PHPUnit\Framework\TestCase;

class FeatureFlagsResponseTest extends TestCase
{
    public function testFlagValuesSurviveDeserialization(): void
    {
        $response = ObjectSerializer::deserialize(json_encode([
            'data' => [
                'feature_flags' => [
                    ['key' => 'on', 'type' => 'Boolean', 'value' => true],
                    ['key' => 'off', 'type' => 'Boolean', 'value' => false],
                    ['key' => 'theme', 'type' => 'String', 'value' => 'dark'],
                    ['key' => 'maxUsers', 'type' => 'Integer', 'value' => 100],
                ],
            ],
        ]), GetFeatureFlagsResponse::class);

        $values = array_map(fn ($flag) => $flag->getValue(), $response->getData()->getFeatureFlags());

        $this->assertSame([true, false, 'dark', 100], $values);
    }
}
