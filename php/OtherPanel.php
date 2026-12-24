<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;

/**
 * Another Pterodactyl or Pelican panel, asked with the client key of a person. Only questions are sent (GET), so nothing changes there.
 * The key lives as long as the request it came with. What the other panel answers is not trusted: types and lengths are checked.
 */
final readonly class OtherPanel
{
    private const int MOST_BYTES = 4 * 1024 * 1024;

    private string $origin;

    public function __construct(string $address, private string $key)
    {
        $address = trim($address);
        $this->origin = Outside::origin(str_contains($address, '://') ? $address : "https://$address");
        if ($this->origin === '') {
            throw new Refused('address_https');
        }
        if (str_starts_with($key, 'ptla_') || str_starts_with($key, 'papp_')) {
            throw new Refused('key_kind');
        }
        if (preg_match('/^[\x21-\x7e]{16,200}$/', $key) !== 1) {
            throw new Refused('key_wrong');
        }
    }

    public function host(): string
    {
        return (string) parse_url($this->origin, PHP_URL_HOST);
    }

    /** @return list<array{id: string, name: string, node: string}> */
    public function servers(): array
    {
        $servers = [];
        for ($page = 1; $page <= 10; $page++) {
            $answer = $this->ask('', ['per_page' => 50, 'page' => $page]);
            foreach (self::list($answer) as $one) {
                $id = self::text($one, 'identifier', 40);
                if (preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id) === 1) {
                    $servers[] = ['id' => $id, 'name' => self::text($one, 'name') ?: $id, 'node' => self::text($one, 'node')];
                }
            }
            if ($page >= (int) data_get($answer, 'meta.pagination.total_pages', 1)) {
                break;
            }
        }

        return $servers;
    }

    /**
     * Everything about one server there that helps with moving it. A part the key may not see is left empty.
     *
     * @return array<string, mixed>
     */
    public function server(string $id): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id) === 1, 422);
        $answer = $this->ask("/servers/$id");
        $server = is_array($answer['attributes'] ?? null) ? $answer['attributes'] : throw new Refused('panel_strange');
        $account = $this->ask('/account')['attributes'] ?? [];
        $ports = $variables = $databases = [];
        foreach (array_slice(self::list(data_get($server, 'relationships.allocations')), 0, 100) as $one) {
            $port = (int) ($one['port'] ?? 0);
            if ($port > 0 && $port < 65536) {
                $ports[] = ['ip' => self::text($one, 'ip'), 'alias' => self::text($one, 'ip_alias'), 'port' => $port, 'main' => ($one['is_default'] ?? false) === true];
            }
        }
        foreach (array_slice(self::list(data_get($server, 'relationships.variables')), 0, 200) as $one) {
            $variables[] = ['env' => self::text($one, 'env_variable'), 'name' => self::text($one, 'name'), 'value' => self::text($one, 'server_value', 4000) ?: (array_key_exists('server_value', $one) && $one['server_value'] !== null ? '' : self::text($one, 'default_value', 4000))];
        }
        try {
            foreach (array_slice(self::list($this->ask("/servers/$id/databases")), 0, 50) as $one) {
                $databases[] = ['name' => self::text($one, 'name'), 'user' => self::text($one, 'username'), 'host' => mb_substr(is_scalar($host = data_get($one, 'host.address')) ? (string) $host : '', 0, 191), 'port' => (int) data_get($one, 'host.port', 3306)];
            }
        } catch (Refused) {
            // A key may be allowed less than its owner.
        }

        return [
            'panel' => $this->host(),
            'id' => $id,
            'name' => self::text($server, 'name') ?: $id,
            'host' => mb_substr((string) (is_scalar($ip = data_get($server, 'sftp_details.ip')) ? $ip : ''), 0, 253),
            'port' => (int) data_get($server, 'sftp_details.port', 2022),
            'user' => self::text(is_array($account) ? $account : [], 'username').'.'.$id,
            'ports' => $ports,
            'variables' => $variables,
            'databases' => $databases,
        ];
    }

    /**
     * The variables of the other panel next to ours. Only those a person may see and change here.
     *
     * @param  array<array-key, mixed>  $there
     * @return list<array{env: string, name: string, here: string, there: string, secret: bool, fits: bool}>
     */
    public static function compare(Server $server, array $there): array
    {
        $values = array_column($there, 'value', 'env');
        $all = [];
        foreach ($server->variables()->where('user_viewable', true)->where('user_editable', true)->get() as $variable) {
            /** @var EggVariable $variable */
            $here = (string) ($variable->server_value ?? $variable->default_value);
            $theirs = $values[$variable->env_variable] ?? null;
            if (is_string($theirs) && $theirs !== $here) {
                // A password or token is compared, but not shown.
                $secret = self::secret("$variable->env_variable $variable->name", $theirs) || self::secret('', $here);
                $all[] = ['env' => $variable->env_variable, 'name' => $variable->name, 'here' => $secret ? '' : $here, 'there' => $secret ? '' : $theirs, 'secret' => $secret, 'fits' => self::fits($variable, $theirs)];
            }
        }

        return $all;
    }

    /** By its name or by what it looks like. In doubt it counts as a secret: a covered value can still be taken over. */
    public static function secret(string $name, string $value): bool
    {
        return preg_match('/PASS|PW|SECRET|TOKEN|KEY|AUTH|CRED|PRIVATE|API|LICEN|WEBHOOK|SALT|HASH|SIGN|CERT|COOKIE|SESSION|DSN|\bPIN\b|_PIN\b|\bPIN_/i', $name) === 1
            // An address with a login or with anything behind a question mark, or a long row of letters and digits.
            || preg_match('~://[^/\s]*@|://\S*\?~', $value) === 1
            || preg_match('~(?=[A-Za-z0-9_+/=-]*\d)(?=[A-Za-z0-9_+/=-]*[A-Za-z])[A-Za-z0-9_+/=-]{20,}~', $value) === 1
            || str_contains($value, '-----BEGIN');
    }

    /** The rules of the egg, as the panel itself applies them. */
    public static function fits(EggVariable $variable, string $value): bool
    {
        $rules = (string) $variable->rules;

        return Validator::make(['value' => $value === '' ? null : $value], ['value' => str_starts_with($rules, 'regex:') ? [$rules] : explode('|', $rules)])->passes();
    }

    /**
     * @param  array<string, int>  $query
     * @return array<array-key, mixed>
     */
    private function ask(string $path, array $query = []): array
    {
        $url = "$this->origin/api/client$path";
        try {
            $answer = Outside::to($url, 15)->withToken($this->key)->accept('application/json')->withOptions([
                'progress' => fn (int|float $all, int|float $loaded): int => max($all, $loaded) > self::MOST_BYTES ? 1 : 0,
            ])->get($url, $query);
        } catch (ConnectionException) {
            throw new Refused('panel_silent');
        }
        $body = $answer->json();
        if (! $answer->successful() || ! is_array($body)) {
            throw new Refused(match (true) {
                $answer->status() === 401 => 'key_wrong',
                $answer->status() === 403 => 'key_refused',
                $answer->status() === 429 => 'panel_busy',
                $answer->status() === 404 && $path !== '' => 'panel_gone',
                $answer->redirect() => 'panel_moved',
                default => 'panel_strange',
            });
        }

        return $body;
    }

    /** @return list<array<string, mixed>> the attributes of what a list holds */
    private static function list(mixed $answer): array
    {
        $data = is_array($answer) && is_array($answer['data'] ?? null) ? $answer['data'] : [];

        return array_values(array_filter(array_map(fn (mixed $one): mixed => is_array($one) ? ($one['attributes'] ?? null) : null, $data), is_array(...)));
    }

    /** @param array<string, mixed> $from */
    private static function text(array $from, string $key, int $most = 191): string
    {
        $value = $from[$key] ?? '';

        return is_scalar($value) ? mb_substr(mb_scrub(is_bool($value) ? ($value ? '1' : '0') : (string) $value), 0, $most) : '';
    }
}
