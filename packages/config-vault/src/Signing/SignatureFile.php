<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\VaultException;

/**
 * vault/{env}.sig: {"version":1,"manifest_sha256":"<hex>","signatures":[{"kid","signature","signed_at"}]}.
 *
 * manifest_sha256 is a hint (it tells "stale" from "invalid") and is never trusted; signed_at is not authenticated
 * and informational only. Parsing is strict: what a reviewer reads is exactly what the tool uses.
 *
 * @phpstan-type Entry array{kid: string, signature: string, signed_at: string}
 */
final readonly class SignatureFile
{
    public const int VERSION = 1;

    public const int MAX_SIGNATURES = 16;

    private const array TOP_LEVEL_KEYS = ['version', 'manifest_sha256', 'signatures'];

    private const array ENTRY_KEYS = ['kid', 'signature', 'signed_at'];

    /** @param  list<Entry>  $signatures */
    private function __construct(private string $manifestSha256, private array $signatures) {}

    /** @throws VaultException when the file exists but is invalid or unreadable */
    public static function read(string $path): ?self
    {
        if (! file_exists($path)) {
            return null;
        }

        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read the file');
        }

        return self::parse($content, basename($path));
    }

    /** @throws VaultException when the content is invalid (the message names $fileName) */
    public static function parse(string $json, string $fileName): self
    {
        try {
            $data = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw VaultException::invalidFile($fileName, 'not valid JSON (a merge conflict?)');
        }

        if (! $data instanceof \stdClass) {
            throw VaultException::invalidFile($fileName, 'expected a JSON object');
        }

        // json_decode keeps the last of two equal keys silently. A tokenizer counts every key as written; the decoded
        // value has fewer keys exactly when one was collapsed, so the counts must be equal.
        if (self::countKeys($data) !== array_sum(array_map(count(...), Recipients::objectKeys($json)))) {
            throw VaultException::invalidFile($fileName, 'duplicate key');
        }

        self::assertKeys($data, self::TOP_LEVEL_KEYS, $fileName, 'top level');

        if (($data->version ?? null) !== self::VERSION) {
            throw VaultException::invalidFile($fileName, sprintf('unsupported version (this tool reads version %d)', self::VERSION));
        }

        $hash = $data->manifest_sha256;

        if (! is_string($hash) || preg_match('/^[0-9a-f]{64}\z/', $hash) !== 1) {
            throw VaultException::invalidFile($fileName, 'manifest_sha256 must be a sha256 hex digest');
        }

        $raw = $data->signatures;

        if (! is_array($raw) || ! array_is_list($raw)) {
            throw VaultException::invalidFile($fileName, 'signatures must be a list');
        }

        if ($raw === [] || count($raw) > self::MAX_SIGNATURES) {
            throw VaultException::invalidFile($fileName, sprintf('signatures must hold 1 to %d entries', self::MAX_SIGNATURES));
        }

        $signatures = [];

        foreach ($raw as $item) {
            if (! $item instanceof \stdClass) {
                throw VaultException::invalidFile($fileName, 'every signature must be an object');
            }

            self::assertKeys($item, self::ENTRY_KEYS, $fileName, 'a signature');

            if (! is_string($item->kid) || preg_match('/^[0-9a-f]{8}\z/', $item->kid) !== 1) {
                throw VaultException::invalidFile($fileName, 'kid must be 8 hex characters');
            }

            if (! is_string($item->signature) || SigningKey::decodeBase64($item->signature, SODIUM_CRYPTO_SIGN_BYTES) === null) {
                throw VaultException::invalidFile($fileName, sprintf('signature must be base64 of %d bytes', SODIUM_CRYPTO_SIGN_BYTES));
            }

            if (! is_string($item->signed_at) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $item->signed_at) !== 1) {
                throw VaultException::invalidFile($fileName, 'signed_at must be an ISO-8601 UTC time (YYYY-MM-DDTHH:MM:SSZ)');
            }

            $signatures[] = ['kid' => $item->kid, 'signature' => $item->signature, 'signed_at' => $item->signed_at];
        }

        return new self($hash, $signatures);
    }

    public function manifestSha256(): string
    {
        return $this->manifestSha256;
    }

    /** @return list<Entry> */
    public function signatures(): array
    {
        return $this->signatures;
    }

    /**
     * A file for the manifest hash with one more signature. Signatures of another manifest hash are dropped.
     * Existing entries of the same kid are replaced in place (the first) and removed (the others). If that would
     * exceed MAX_SIGNATURES (only a hand-crafted file can get there), the result keeps only the new signature: the
     * other entries cannot be checked without their public keys, and a file the parser rejects must never be written.
     *
     * @param  Entry  $entry
     */
    public function withSignature(string $manifestSha256, array $entry): self
    {
        $kept = $manifestSha256 === $this->manifestSha256 ? $this->signatures : [];
        $result = [];
        $placed = false;

        foreach ($kept as $existing) {
            if ($existing['kid'] !== $entry['kid']) {
                $result[] = $existing;
            } elseif (! $placed) {
                $result[] = $entry;
                $placed = true;
            }
        }

        if (! $placed) {
            $result[] = $entry;
        }

        return new self($manifestSha256, count($result) > self::MAX_SIGNATURES ? [$entry] : $result);
    }

    /** The first signature for a manifest hash. @param  Entry  $entry */
    public static function create(string $manifestSha256, array $entry): self
    {
        return new self($manifestSha256, [$entry]);
    }

    public function render(): string
    {
        return json_encode([
            'version' => self::VERSION,
            'manifest_sha256' => $this->manifestSha256,
            'signatures' => $this->signatures,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    public function write(string $path): void
    {
        AtomicFile::write($path, $this->render(), 0644);
    }

    /** @param  list<string>  $allowed */
    private static function assertKeys(\stdClass $object, array $allowed, string $fileName, string $where): void
    {
        $keys = array_map(strval(...), array_keys(get_object_vars($object)));

        foreach ($keys as $key) {
            if (! in_array($key, $allowed, true)) {
                throw VaultException::invalidFile($fileName, sprintf('unknown key%s in %s', self::keyLabel($key), $where));
            }
        }

        if (array_diff($allowed, $keys) !== []) {
            throw VaultException::invalidFile($fileName, sprintf('%s lacks "%s"', $where, array_values(array_diff($allowed, $keys))[0]));
        }
    }

    /** Names a key only when it looks harmless (the file is pusher-controlled and the message reaches terminals). */
    private static function keyLabel(string $key): string
    {
        return preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $key) === 1 ? sprintf(': %s', $key) : '';
    }

    private static function countKeys(mixed $value): int
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);

            return count($vars) + array_sum(array_map(self::countKeys(...), $vars));
        }

        return is_array($value) ? array_sum(array_map(self::countKeys(...), $value)) : 0;
    }
}
