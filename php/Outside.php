<?php

declare(strict_types=1);

namespace Importer;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    /** A request to this address only: checked, bound to the address that was checked, without being sent on. */
    public static function to(string $url, int $seconds = 15): PendingRequest
    {
        $parts = parse_url($url) ?: [];
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $inside = in_array(self::origin($url), self::privateOrigins(), true);
        if ((! $inside && ($parts['scheme'] ?? '') !== 'https') || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new Refused('address_https');
        }
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        $address = self::address($host, $inside);

        return Http::withHeaders(['User-Agent' => 'Byteprint-Importer/1.0'])
            ->timeout($seconds)
            ->connectTimeout(5)
            ->withOptions([
                'allow_redirects' => false,
                // The name is not looked up a second time, so it cannot change its mind in between.
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)]],
                'proxy' => '',
            ]);
    }

    /** `https://panel.example.com:8443` of any address below it, or '' */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return '';
        }

        return $parts['scheme'].'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Panels inside the owner's own network that may be asked all the same. They come from the environment of the panel only
     * (IMPORTER_PRIVATE_ORIGINS, separated by commas), never from a form.
     *
     * @return list<string>
     */
    private static function privateOrigins(): array
    {
        return preg_split('/[\s,]+/', strtolower((string) getenv('IMPORTER_PRIVATE_ORIGINS')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The file behind an address, for Wings: it follows no redirects and wants to know the size.
     *
     * @return array{url: string, name: string, size: int}
     */
    public static function file(string $given): array
    {
        $url = $given;
        for ($step = 0; $step < 6; $step++) {
            $answer = self::headers('HEAD', $url);
            if (! self::leads($answer) && ($answer->getStatusCode() !== 200 || (int) $answer->getHeaderLine('Content-Length') < 1)) {
                // Some hosts do not know HEAD, or are only honest with a real request. It ends after the headers.
                $answer = self::headers('GET', $url);
            }
            if (self::leads($answer)) {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($answer->getHeaderLine('Location')));

                continue;
            }
            if ($answer->getStatusCode() !== 200) {
                throw new Refused('address_status', ['status' => $answer->getStatusCode()]);
            }
            $size = (int) $answer->getHeaderLine('Content-Length');
            if ($size < 1) {
                throw new Refused('address_size');
            }
            foreach ([$answer->getHeaderLine('Content-Disposition'), (string) parse_url($given, PHP_URL_PATH), (string) parse_url($url, PHP_URL_PATH)] as $name) {
                if (preg_match('/\.(zip|tar|tar\.gz|tgz)(?=["\s;]|$)/i', $name, $found)) {
                    return ['url' => $url, 'name' => 'importer-archive.'.strtolower($found[1]), 'size' => $size];
                }
            }
            throw new Refused('address_kind');
        }

        throw new Refused('address_steps');
    }

    private static function leads(ResponseInterface $answer): bool
    {
        return in_array($answer->getStatusCode(), [301, 302, 303, 307, 308], true) && $answer->getHeaderLine('Location') !== '';
    }

    private static function headers(string $method, string $url): ResponseInterface
    {
        $headers = null;
        try {
            self::to($url, 10)->send($method, $url, ['on_headers' => function (ResponseInterface $answer) use (&$headers): void {
                $headers = $answer;
                throw new Refused('address_silent');
            }]);
        } catch (Refused $problem) {
            $headers ?? throw $problem;
        } catch (ConnectionException) {
            $headers ?? throw new Refused('address_silent');
        } catch (Throwable $problem) {
            $headers ?? throw $problem;
        }

        return $headers ?? throw new Refused('address_silent');
    }

    private static function address(string $host, bool $inside): string
    {
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if ($all === [] && $inside && ($found = gethostbyname($host)) !== $host) {
            // Names of a closed network often live in /etc/hosts.
            $all = [$found];
        }
        foreach ($inside ? [] : $all as $address) {
            if (! self::isPublic($address)) {
                throw new Refused('address_private');
            }
        }

        return $all[0] ?? throw new Refused('address_unknown');
    }

    public static function isPublic(string $address): bool
    {
        $raw = inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // Addresses of whole groups, in both kinds.
        if ($raw !== false && (strlen($raw) === 4 ? ord($raw[0]) >= 224 : $raw[0] === "\xff")) {
            return false;
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
