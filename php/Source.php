<?php

declare(strict_types=1);

namespace Importer;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\User;

/**
 * Where files come from, as the program on the node wants it. Holds passwords: it is stored encrypted only, and never sent to a browser.
 */
final readonly class Source
{
    private const array SECRETS = ['password', 'key', 'passphrase'];

    /** @param array<string, mixed> $data */
    public function __construct(public array $data) {}

    /** @param array<array-key, mixed> $in */
    public static function from(array $in): self
    {
        foreach (['host' => " []\t\r\n", 'address' => " \t\r\n", 'user' => " \t\r\n"] as $key => $around) {
            if (is_string($in[$key] ?? null)) {
                $in[$key] = trim($in[$key], $around);
            }
        }
        $kind = $in['kind'] ?? null;
        $host = ['required', 'string', 'max:253', 'regex:/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$|^\[?[0-9a-f:.]+\]?$/i'];
        $secret = ['nullable', 'string', 'max:1000'];
        $rules = ['kind' => ['required', Rule::in(['sftp', 'ftp', 'archive', 'git'])]] + match ($kind) {
            'sftp' => ['host' => $host, 'port' => ['required', 'integer', 'between:1,65535'], 'user' => ['required', 'string', 'max:255'], 'password' => $secret, 'key' => ['nullable', 'string', 'max:20000'], 'passphrase' => $secret],
            'ftp' => ['host' => $host, 'port' => ['required', 'integer', 'between:1,65535'], 'user' => ['required', 'string', 'max:255'], 'password' => $secret, 'tls' => ['required', Rule::in(['explicit', 'implicit', 'none'])]],
            'archive' => ['address' => ['required', 'string', 'max:2048', 'starts_with:https://']],
            'git' => ['address' => ['required', 'string', 'max:2048', 'starts_with:https://'], 'branch' => ['nullable', 'string', 'max:255'], 'user' => ['nullable', 'string', 'max:255'], 'password' => $secret],
            default => [],
        };
        $names = array_map(fn (string $key): string => Rules::say("field_$key"), array_combine(array_keys($rules), array_keys($rules)));
        $data = Validator::make($in, $rules, ['address.starts_with' => Rules::say('address_https')], $names)->validate();
        if ($kind === 'ftp' && $data['tls'] === 'none' && ! Rules::get('open_ftp')) {
            throw new Refused('open_ftp');
        }
        if (isset($data['address']) && isset(parse_url($data['address'])['user'])) {
            // It would be shown in lists and logs.
            throw new Refused('address_login');
        }
        if (isset($data['port'])) {
            $data['port'] = (int) $data['port'];
        }

        return new self(array_filter($data, fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    public function kind(): string
    {
        return $this->data['kind'];
    }

    /** SFTP and FTP: there is something to look around in, and to compare with. */
    public function hasFolders(): bool
    {
        return in_array($this->kind(), ['sftp', 'ftp'], true);
    }

    /** For people and logs: no name to sign in with, and nothing after a question mark. */
    public function label(): string
    {
        if ($this->hasFolders()) {
            return $this->data['host'];
        }
        $parts = parse_url($this->data['address']) ?: [];

        return mb_substr(mb_scrub(($parts['host'] ?? '').rawurldecode($parts['path'] ?? '')), 0, 255);
    }

    /** @return array<string, mixed> what the browser may know of it */
    public function shown(): array
    {
        $shown = array_diff_key($this->data, array_flip([...self::SECRETS, 'host_key', 'certificate']));
        if (isset($shown['address'])) {
            $shown['address'] = strtok($shown['address'], '?#');
        }

        return $shown + ['has_secret' => array_any(self::SECRETS, fn (string $key): bool => isset($this->data[$key]))];
    }

    /** Without what is secret. Asking again is then the only way to use it. */
    public function bare(): self
    {
        $data = array_diff_key($this->data, array_flip(self::SECRETS));
        // What follows the question mark is often a key.
        if ($this->kind() === 'archive' && strpbrk($data['address'], '?#') !== false) {
            unset($data['address']);
        }

        return new self($data);
    }

    /** Can this be used without asking the person again? */
    public function isWhole(): bool
    {
        return match ($this->kind()) {
            'archive' => isset($this->data['address']),
            'git' => ! isset($this->data['user']) || isset($this->data['password']),
            default => isset($this->data['password']) || isset($this->data['key']),
        };
    }

    /** The same place with new secrets from the person. @param array<array-key, mixed> $in */
    public function with(array $in): self
    {
        return self::from(array_filter(array_intersect_key($in, array_flip([...self::SECRETS, ...($this->kind() === 'archive' ? ['address'] : [])]))) + $this->data)->trusted($this->data);
    }

    /** @param array<string, mixed> $data */
    private function trusted(array $data): self
    {
        return new self($this->data + array_intersect_key($data, ['host_key' => 1, 'certificate' => 1]));
    }

    /** What went wrong on the other side, with what to check. Everything else the program says well enough itself. */
    public function said(string $reason, string $folder = ''): ?Refused
    {
        $host = $this->data['host'] ?? (string) parse_url($this->data['address'] ?? '', PHP_URL_HOST);
        $word = match ($reason) {
            'sign_in' => $this->kind() === 'git' ? 'look_sign_in_git' : (isset($this->data['key']) ? 'look_sign_in_key' : 'look_sign_in'),
            'no_connection' => $this->hasFolders() ? 'look_no_connection' : 'look_slow',
            'address_unknown' => 'look_unknown',
            'address_private' => 'address_private',
            'address' => 'address_https',
            'too_slow' => 'look_slow',
            'not_found', 'not_folder' => $this->hasFolders() ? 'look_no_folder' : 'look_no_address',
            default => null,
        };

        return $word === null ? null : new Refused($word, ['host' => $host, 'port' => (int) ($this->data['port'] ?? 443), 'folder' => $folder === '' ? '/' : $folder]);
    }

    /**
     * Looks at the other side with the key of the machine this person confirmed earlier.
     *
     * @param  string|null  $confirm  the key the person has just confirmed
     * @return array{Source, array<string, mixed>} the source with its key, and what lies there
     */
    public function look(Program $program, User $user, string $folder = '', ?string $confirm = null, bool $changed = false): array
    {
        $source = $this;
        $field = $this->kind() === 'sftp' ? 'host_key' : 'certificate';
        if ($this->hasFolders()) {
            $known = Machine::known($user, $this);
            // A key that is known is only given up for another when the person was told about the change.
            $key = $confirm !== null && ($known === null || $known === $confirm || $changed) ? $confirm : $known;
            $source = new self(array_diff_key($this->data, [$field => 1]) + ($key === null ? [] : [$field => $key]));
        }
        try {
            $seen = $program->look($source->data, $folder);
        } catch (Trouble $trouble) {
            if (in_array($trouble->reason, ['host_unknown', 'host_changed', 'certificate_unknown', 'certificate_changed'], true)) {
                throw new Unconfirmed($trouble, $field === 'host_key', $source->data[$field] ?? null);
            }
            throw $this->said($trouble->reason, $folder) ?? $trouble;
        }
        if ($this->hasFolders() && $confirm !== null && ($source->data[$field] ?? null) === $confirm) {
            Machine::remember($user, $this, $confirm);
        }

        return [$source, $seen];
    }
}
