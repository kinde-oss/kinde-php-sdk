<?php

namespace Kinde\KindeSDK\Sdk\Agents;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\SimpleCache\CacheInterface;

/**
 * Verifies RS256 access tokens locally against Kinde's JWKS. Fast, but cannot see revocation;
 * a revoked token stays valid until it expires.
 *
 * Checks signature, alg, iss (the bare Kinde domain), aud (must contain the resource URL), exp
 * and nbf. Unlike Utils::parseJWT, issuer and audience are always enforced.
 */
final class JwtTokenVerifier implements TokenVerifier
{
    private const ALGORITHM = 'RS256';
    private const REFRESH_INTERVAL = 60;
    private const CACHE_TTL = 3600;

    private KindeAgentAuthOptions $options;
    private ClientInterface $http;
    private ?CacheInterface $cache;
    /** @var array<string, mixed>|null */
    private ?array $jwks = null;
    private int $lastAttempt = 0;
    private int $lastSuccess = 0;
    private ?bool $lastAttemptSucceeded = null;

    public function __construct(KindeAgentAuthOptions $options, ClientInterface $http, ?CacheInterface $cache = null)
    {
        $this->options = $options;
        $this->http = $http;
        $this->cache = $cache;
    }

    public function verify(string $accessToken): KindeAuthContext
    {
        $accessToken = trim($accessToken);
        if ($accessToken === '') {
            return KindeAuthContext::missingToken();
        }

        $segments = explode('.', $accessToken);
        $header = count($segments) === 3 ? json_decode((string) JWT::urlsafeB64Decode($segments[0]), true) : null;
        if (!is_array($header)) {
            return KindeAuthContext::invalid('The token is not a well-formed JWT.');
        }
        if (($header['alg'] ?? null) !== self::ALGORITHM) {
            return KindeAuthContext::invalid('The token must be signed with RS256.');
        }
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            return KindeAuthContext::invalid('The token header has no key ID.');
        }

        $jwks = $this->keySet(false);
        if ($jwks === null) {
            return KindeAuthContext::unavailable('Could not fetch the JSON Web Key Set from Kinde.');
        }
        if (!self::hasKey($jwks, $kid)) {
            // Kinde may have rotated keys; an outage cannot prove that a new key is invalid.
            $jwks = $this->keySet(true);
            if ($this->lastAttemptSucceeded === false && time() - $this->lastAttempt < self::REFRESH_INTERVAL) {
                return KindeAuthContext::unavailable('Could not refresh the JSON Web Key Set from Kinde.');
            }
        }
        if ($jwks === null) {
            return KindeAuthContext::unavailable('Could not fetch the JSON Web Key Set from Kinde.');
        }
        if (!self::hasKey($jwks, $kid)) {
            return KindeAuthContext::invalid('The token was signed with an unknown key.');
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = $this->options->getClockTolerance();
        try {
            $claims = json_decode(json_encode(JWT::decode($accessToken, JWK::parseKeySet($jwks, self::ALGORITHM))), true);
        } catch (\UnexpectedValueException | \LogicException | \DomainException $e) {
            return KindeAuthContext::invalid('The token failed verification: ' . $e->getMessage());
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        if (!is_array($claims) || !isset($claims['exp'])) {
            return KindeAuthContext::invalid('The token has no expiry.');
        }
        $issuer = $claims['iss'] ?? null;
        if (!is_string($issuer) || preg_replace('#/$#', '', $issuer) !== $this->options->getExpectedTokenIssuer()) {
            return KindeAuthContext::invalid('The token was not issued by the configured Kinde domain.');
        }

        $context = KindeAuthContext::fromClaims($claims, $accessToken);
        if (!in_array($this->options->getResourceUrl(), $context->getAudiences(), true)) {
            return KindeAuthContext::invalid('The token was not issued for this resource.');
        }

        return $context;
    }

    /**
     * Return cached keys, refreshing on rotation or expiry. Recent failures are throttled, while
     * stale keys are used only until their bounded cache lifetime ends.
     *
     * @return array<string, mixed>|null
     */
    private function keySet(bool $refresh): ?array
    {
        $cacheKey = 'kinde_agent_jwks_' . sha1($this->options->getJwksUrl());
        $attemptCacheKey = $cacheKey . '_attempt';
        $now = time();

        if ($this->jwks === null && $this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached) && isset($cached['keys'], $cached['fetched_at']) && is_array($cached['keys'])) {
                $this->jwks = $cached['keys'];
                $this->lastSuccess = (int) $cached['fetched_at'];
            }
            $attempt = $this->cache->get($attemptCacheKey);
            if (is_array($attempt) && isset($attempt['attempted_at'], $attempt['succeeded'])) {
                $this->lastAttempt = (int) $attempt['attempted_at'];
                $this->lastAttemptSucceeded = (bool) $attempt['succeeded'];
            } elseif ($this->lastSuccess > 0) {
                $this->lastAttempt = $this->lastSuccess;
                $this->lastAttemptSucceeded = true;
            }
        }

        if ($this->jwks !== null && $now - $this->lastSuccess >= self::CACHE_TTL) {
            $refresh = true;
        }
        if ($this->jwks !== null && !$refresh) {
            return $this->jwks;
        }
        if ($this->lastAttempt > 0 && $now - $this->lastAttempt < self::REFRESH_INTERVAL) {
            return $this->lastSuccess > 0 && $now - $this->lastSuccess < self::CACHE_TTL ? $this->jwks : null;
        }

        $this->lastAttempt = $now;
        if ($this->cache !== null) {
            $this->cache->set($attemptCacheKey, ['attempted_at' => $now, 'succeeded' => false], self::REFRESH_INTERVAL);
        }

        try {
            $response = $this->http->request('GET', $this->options->getJwksUrl(), [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => $this->options->getTimeout(),
                'connect_timeout' => $this->options->getTimeout(),
                'http_errors' => false,
            ]);
            $body = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;
        } catch (GuzzleException $e) {
            $body = null;
        }

        if (is_array($body) && isset($body['keys']) && is_array($body['keys'])) {
            $this->jwks = $body;
            $this->lastSuccess = time();
            $this->lastAttemptSucceeded = true;
            if ($this->cache !== null) {
                $this->cache->set($cacheKey, ['keys' => $this->jwks, 'fetched_at' => $this->lastSuccess], self::CACHE_TTL);
                $this->cache->set($attemptCacheKey, ['attempted_at' => $this->lastAttempt, 'succeeded' => true], self::REFRESH_INTERVAL);
            }
            return $this->jwks;
        }

        $this->lastAttemptSucceeded = false;
        if ($this->cache !== null) {
            $this->cache->set($attemptCacheKey, ['attempted_at' => $this->lastAttempt, 'succeeded' => false], self::REFRESH_INTERVAL);
        }
        return $this->lastSuccess > 0 && time() - $this->lastSuccess < self::CACHE_TTL ? $this->jwks : null;
    }

    private static function hasKey(?array $jwks, string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return true;
            }
        }
        return false;
    }
}
