<?php

namespace Kinde\KindeSDK\Sdk\Agents\Client;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport for the agent client. Every URL must be https (plain http only on loopback),
 * redirects are followed by hand so each hop is re-checked, and response bodies are capped.
 *
 * @internal
 */
final class AgentHttp
{
    private const MAX_REDIRECTS = 5;
    private const MAX_RESPONSE_BYTES = 1048576;
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];
    private const PRIVATE_SUFFIXES = ['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'];

    private ClientInterface $http;
    private float $timeout;
    /** @var callable|null */
    private $resolver;

    public function __construct(ClientInterface $http, float $timeout = 10.0, ?callable $resolver = null)
    {
        $this->http = $http;
        $this->timeout = $timeout;
        $this->resolver = $resolver;
    }

    /**
     * @return array{0: int, 1: array<string, mixed>|null, 2: ResponseInterface}
     */
    public function getJson(string $url, string $label, bool $allowPrivateNetworks = false): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            self::assertAllowedUrl($url, $label, $allowPrivateNetworks);
            $response = $this->send('GET', $url, ['headers' => ['Accept' => 'application/json']], $label, $allowPrivateNetworks);
            $status = $response->getStatusCode();
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                return [$status, $this->decode($response, $label), $response];
            }
            $location = $response->getHeaderLine('Location');
            $response->getBody()->close();
            if ($location === '') {
                throw new AgentAuthException('discovery_failed', "{$label} redirected without a Location header.", $status);
            }
            try {
                $url = (string) \GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($url), new \GuzzleHttp\Psr7\Uri($location));
            } catch (\InvalidArgumentException $e) {
                throw new AgentAuthException('discovery_failed', "{$label} redirected to an invalid Location.", $status, $e);
            }
        }
        throw new AgentAuthException('discovery_failed', "{$label} redirected more than " . self::MAX_REDIRECTS . ' times.');
    }

    /**
     * @param array<string, string> $form
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    public function postForm(string $url, array $form, string $label, bool $allowPrivateNetworks = false): array
    {
        self::assertAllowedUrl($url, $label, $allowPrivateNetworks);
        $response = $this->send('POST', $url, ['form_params' => $form, 'headers' => ['Accept' => 'application/json']], $label, $allowPrivateNetworks);
        return [$response->getStatusCode(), $this->decode($response, $label)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    public function postJson(string $url, array $body, string $label, bool $allowPrivateNetworks = false): array
    {
        self::assertAllowedUrl($url, $label, $allowPrivateNetworks);
        $response = $this->send('POST', $url, ['json' => $body, 'headers' => ['Accept' => 'application/json']], $label, $allowPrivateNetworks);
        return [$response->getStatusCode(), $this->decode($response, $label)];
    }

    public static function assertAllowedUrl(string $url, string $label, bool $allowPrivateNetworks): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !($scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true)))) {
            throw new AgentAuthException('insecure_url', "{$label} must be an absolute https URL, but was '{$url}'.");
        }
        if (!$allowPrivateNetworks && self::isPrivateHost($host)) {
            throw new AgentAuthException('private_network_blocked', "{$label} points to a private or local address.");
        }
    }

    public static function isPrivateHost(string $host): bool
    {
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return !self::isPublicIp($host);
        }
        if (strpos($host, '.') === false) {
            return true;
        }
        foreach (self::PRIVATE_SUFFIXES as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }
        return false;
    }

    private static function isPublicIp(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
            $address = inet_ntop($packed);
            if ($address === false) {
                return false;
            }
        }
        if (strlen($packed) === 4 && ord($packed[0]) === 100 && (ord($packed[1]) & 0xc0) === 0x40) {
            return false;
        }
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function send(string $method, string $url, array $options, string $label, bool $allowPrivateNetworks): ResponseInterface
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!$allowPrivateNetworks && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $records = $this->resolver !== null
                ? call_user_func($this->resolver, $host)
                : @dns_get_record($host, DNS_A | DNS_AAAA);
            $addresses = [];
            foreach (is_array($records) ? $records : [] as $record) {
                if (is_string($record)) {
                    $addresses[] = $record;
                    continue;
                }
                foreach (['ip', 'ipv6'] as $field) {
                    if (isset($record[$field]) && is_string($record[$field])) {
                        $addresses[] = $record[$field];
                    }
                }
            }
            $addresses = array_values(array_unique($addresses));
            if ($addresses === []) {
                throw new AgentAuthException('host_resolution_failed', "Could not resolve the public address for {$label}.");
            }
            foreach ($addresses as $resolvedAddress) {
                if (!self::isPublicIp($resolvedAddress)) {
                    throw new AgentAuthException('private_network_blocked', "{$label} resolves to a private or reserved address.");
                }
            }
        }

        if (isset($addresses) && $addresses !== []) {
            if (!defined('CURLOPT_RESOLVE')) {
                throw new AgentAuthException('secure_transport_unavailable', 'Private-network protection requires the PHP cURL extension.');
            }
            $port = (int) ($parts['port'] ?? 443);
            $resolvedAddresses = array_map(static function (string $address): string {
                return strpos($address, ':') !== false ? '[' . $address . ']' : $address;
            }, $addresses);
            $resolved = $host . ':' . $port . ':' . implode(',', $resolvedAddresses);
            $options['curl'] = ($options['curl'] ?? []) + [
                CURLOPT_RESOLVE => [$resolved],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ];
        }

        $sink = \GuzzleHttp\Psr7\Utils::streamFor();
        $bytesWritten = 0;
        $tooLarge = false;
        $boundedSink = \GuzzleHttp\Psr7\FnStream::decorate($sink, [
            'write' => static function (string $chunk) use ($sink, &$bytesWritten, &$tooLarge, $label): int {
                if ($bytesWritten + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    throw new AgentAuthException('response_too_large', "{$label} response exceeded " . self::MAX_RESPONSE_BYTES . ' bytes.');
                }
                $written = $sink->write($chunk);
                $bytesWritten += $written;
                return $written;
            },
        ]);
        if (!$allowPrivateNetworks) {
            $options['proxy'] = '';
        }

        try {
            return $this->http->request($method, $url, $options + [
                'timeout' => $this->timeout,
                'connect_timeout' => $this->timeout,
                'allow_redirects' => false,
                'http_errors' => false,
                'stream' => false,
                'sink' => $boundedSink,
            ]);
        } catch (GuzzleException $e) {
            if ($tooLarge) {
                throw new AgentAuthException('response_too_large', "{$label} response exceeded " . self::MAX_RESPONSE_BYTES . ' bytes.', null, $e);
            }
            throw new AgentAuthException('network_error', "{$label} request failed: " . $e->getMessage(), null, $e);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(ResponseInterface $response, string $label): ?array
    {
        $body = $response->getBody();
        $text = '';
        try {
            if ($body->isSeekable()) {
                try {
                    $body->rewind();
                } catch (\RuntimeException $e) {
                    throw new AgentAuthException('network_error', "{$label} response read failed: " . $e->getMessage(), null, $e);
                }
            }
            while (!$body->eof() && strlen($text) <= self::MAX_RESPONSE_BYTES) {
                $remaining = self::MAX_RESPONSE_BYTES + 1 - strlen($text);
                try {
                    $chunk = $body->read(min(8192, $remaining));
                } catch (\RuntimeException $e) {
                    throw new AgentAuthException('network_error', "{$label} response read failed: " . $e->getMessage(), null, $e);
                }
                if ($chunk === '') {
                    break;
                }
                $text .= $chunk;
            }
            if (strlen($text) > self::MAX_RESPONSE_BYTES) {
                throw new AgentAuthException('response_too_large', "{$label} response exceeded " . self::MAX_RESPONSE_BYTES . ' bytes.');
            }
            $data = json_decode($text, true);
            return is_array($data) ? $data : null;
        } finally {
            $body->close();
        }
    }
}
