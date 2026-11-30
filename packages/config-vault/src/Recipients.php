<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * Named age recipients of an environment: the committed manifest vault/{env}.recipients.json.
 *
 * `{"version": 1, "envelope_sha256": "...", "recipients": {"name": "age1..."}}`. The hash ties the manifest to the
 * {env}.decrypt.key.age it was written with (CRLF normalised to LF). The manifest is an unauthenticated repository file:
 * whoever can push can edit it, so every re-wrap shows the complete list and asks first.
 */
final readonly class Recipients
{
    public const int VERSION = 1;

    /** Starts with a letter: a numeric name would become an int key in a PHP array and be renumbered or merged. */
    public const string NAME_PATTERN = '/^[a-z][a-z0-9._-]*\z/';

    private const array TOP_LEVEL_KEYS = ['version', 'envelope_sha256', 'recipients'];

    /**
     * @param  array<string, string>  $map  name => recipient
     * @param  string|null  $envelopeSha256  hash recorded in the manifest (null for a set that was not read from a file)
     * @param  string|null  $fileSha256  sha256 of the raw manifest file this was read from: what a plan was made against
     */
    public function __construct(private array $map, private ?string $envelopeSha256 = null, private ?string $fileSha256 = null) {}

    /**
     * @param  array<string, string>  $map
     *
     * @throws VaultException on an invalid name or recipient, a duplicate recipient or an empty set
     */
    public static function fromMap(array $map): self
    {
        $normalised = [];
        $seen = [];

        foreach ($map as $name => $recipient) {
            $name = (string) $name;
            $recipient = (string) $recipient;

            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new VaultException(sprintf('Vault: invalid recipient name "%s" (a lowercase letter, then lowercase letters, digits, ".", "_" and "-").', $name));
            }

            Age::assertRecipients([$recipient]);

            if (isset($seen[$recipient])) {
                throw new VaultException(sprintf('Vault: the recipient of "%s" is already listed as "%s".', $name, $seen[$recipient]));
            }

            $seen[$recipient] = $name;
            $normalised[$name] = $recipient;
        }

        if ($normalised === []) {
            throw new VaultException('Vault: at least one recipient is needed.');
        }

        uksort($normalised, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));

        return new self($normalised);
    }

    /** Hash of an envelope as the manifest records it. */
    public static function hashOf(string $envelope): string
    {
        return hash('sha256', str_replace("\r\n", "\n", $envelope));
    }

    /** @throws VaultException when the file is missing or invalid (the message names it) */
    public static function read(string $path): self
    {
        $file = basename($path);
        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw VaultException::invalidFile($file, 'cannot read the file');
        }

        return self::parse($content, $file);
    }

    /** @throws VaultException when the content is invalid (the message names $file) */
    public static function parse(string $content, string $file): self
    {
        try {
            $data = json_decode($content, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw VaultException::invalidFile($file, 'not valid JSON (a merge conflict? fix it, then run vault:access sync)');
        }

        if (! $data instanceof \stdClass) {
            throw VaultException::invalidFile($file, 'expected a JSON object');
        }

        // json_decode keeps the last of two equal keys silently: what a reviewer reads has to be exactly what the tool uses
        $keys = self::objectKeys($content);

        foreach (['' => 'top level', '/recipients' => 'recipients'] as $path => $where) {
            $duplicates = array_keys(array_filter(array_count_values(array_map(strval(...), $keys[$path] ?? [])), static fn (int $n): bool => $n > 1));

            if ($duplicates !== []) {
                throw VaultException::invalidFile($file, sprintf('duplicate key "%s" in %s', $duplicates[0], $where));
            }
        }

        foreach ($keys[''] ?? [] as $key) {
            if (! in_array($key, self::TOP_LEVEL_KEYS, true)) {
                throw VaultException::invalidFile($file, sprintf('unknown key "%s"', $key));
            }
        }

        if (($data->version ?? null) !== self::VERSION) {
            throw VaultException::invalidFile($file, sprintf('unsupported version (this tool reads version %d)', self::VERSION));
        }

        $hash = $data->envelope_sha256 ?? null;

        if (! is_string($hash) || preg_match('/^[0-9a-f]{64}\z/', $hash) !== 1) {
            throw VaultException::invalidFile($file, 'envelope_sha256 must be a sha256 hex digest');
        }

        $raw = $data->recipients ?? null;

        if (! $raw instanceof \stdClass) {
            throw VaultException::invalidFile($file, 'recipients must be an object of name => recipient');
        }

        $map = [];

        foreach (get_object_vars($raw) as $name => $recipient) {
            if (! is_string($recipient)) {
                throw VaultException::invalidFile($file, sprintf('the recipient of "%s" must be a string', $name));
            }

            $map[$name] = $recipient;
        }

        try {
            $recipients = self::fromMap($map);
        } catch (VaultException $e) {
            throw VaultException::invalidFile($file, preg_replace('/^Vault: /', '', $e->getMessage()) ?? $e->getMessage());
        }

        return new self($recipients->map, $hash, hash('sha256', $content));
    }

    /**
     * Keys of every object of an already validated JSON text, by path ('' = top level, '/recipients' = its member).
     *
     * @return array<string, list<string>>
     */
    private static function objectKeys(string $json): array
    {
        $keys = [];
        /** @var list<array{0: string, 1: string, 2: bool}> $stack type 'o'/'a', path, expecting a key */
        $stack = [];
        $pending = null;
        $length = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $c = $json[$i];

            if ($c === '"') {
                $end = $i + 1;

                while ($json[$end] !== '"') {
                    $end += $json[$end] === '\\' ? 2 : 1;
                }

                $string = (string) json_decode(substr($json, $i, $end - $i + 1));
                $i = $end;
                $top = count($stack) - 1;

                if ($top >= 0 && $stack[$top][0] === 'o' && $stack[$top][2]) {
                    $keys[$stack[$top][1]][] = $string;
                    $pending = $string;
                    $stack[$top][2] = false;
                }
            } elseif ($c === '{' || $c === '[') {
                $top = count($stack) - 1;
                $path = $top < 0 ? '' : ($stack[$top][0] === 'o' && $pending !== null ? $stack[$top][1].'/'.$pending : $stack[$top][1].'/*');
                $stack[] = [$c === '{' ? 'o' : 'a', $path, $c === '{'];
                $pending = null;
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
                $pending = null;
            } elseif ($c === ',' && $stack !== [] && $stack[count($stack) - 1][0] === 'o') {
                $stack[count($stack) - 1][2] = true;
                $pending = null;
            }
        }

        return $keys;
    }

    /** sha256 of the raw manifest file this was read from (null when it was built in memory). */
    public function fileSha256(): ?string
    {
        return $this->fileSha256;
    }

    /** The manifest file content for an envelope. */
    public function render(string $envelope): string
    {
        $json = json_encode([
            'version' => self::VERSION,
            'envelope_sha256' => self::hashOf($envelope),
            'recipients' => (object) $this->map,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $json."\n";
    }

    /** @return array<string, string> name => recipient, sorted by name */
    public function all(): array
    {
        $out = [];

        foreach ($this->map as $name => $recipient) {
            $out[(string) $name] = $recipient;
        }

        return $out;
    }

    /** @return list<string> */
    public function values(): array
    {
        return array_values($this->map);
    }

    public function count(): int
    {
        return count($this->map);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->map);
    }

    /** The hash recorded in the manifest it was read from. */
    public function envelopeSha256(): ?string
    {
        return $this->envelopeSha256;
    }

    /** @throws VaultException on a duplicate name or recipient, an invalid name or recipient */
    public function with(string $name, string $recipient): self
    {
        if ($this->has($name)) {
            throw new VaultException(sprintf('Vault: a recipient named "%s" already exists.', $name));
        }

        $map = $this->all();
        $map[$name] = $recipient;

        return self::fromMap($map);
    }

    /** @throws VaultException on an unknown name or when it is the last recipient */
    public function without(string $name): self
    {
        if (! $this->has($name)) {
            throw new VaultException(sprintf('Vault: there is no recipient named "%s".', $name));
        }

        if ($this->count() === 1) {
            throw new VaultException('Vault: cannot remove the last recipient (nobody could read the private key any more).');
        }

        return self::fromMap(array_diff_key($this->all(), [$name => true]));
    }

    /** @param  list<string>  $recipients */
    public function sameSet(array $recipients): bool
    {
        $mine = $this->values();
        sort($mine);
        $theirs = array_values(array_unique($recipients));
        sort($theirs);

        return $mine === $theirs;
    }
}
