<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/** Writes vault/{env}.sig. The caller holds the vault lock. */
final readonly class ManifestSigner
{
    /** @param  ?\Closure(): \DateTimeImmutable  $now  clock for tests */
    public function __construct(private Vault $vault, private ?\Closure $now = null) {}

    /**
     * @param  ?string  $expectedSha256  the manifest hash the caller reviewed; a different current one aborts
     * @return array{env: string, kid: string, changed: bool, dropped: int} dropped = signatures removed because the manifest changed (a malformed file counts as 1)
     *
     * @throws VaultException
     * @throws \LogicException on a frozen vault: it holds old data and would write to the live directory
     */
    public function sign(string $env, SigningKey $key, ?string $expectedSha256 = null): array
    {
        $this->vault->assertWritable();

        $message = Manifest::build($this->vault, $env);
        $sha = Manifest::sha256($message);

        if ($expectedSha256 !== null && ! hash_equals($sha, $expectedSha256)) {
            throw VaultException::manifestChanged($env);
        }

        $path = $this->vault->signaturePath($env);
        $dropped = 0;

        try {
            $existing = SignatureFile::read($path);
        } catch (VaultException) {
            $existing = null;
            $dropped = 1; // malformed: replaced
        }

        if ($existing !== null && $existing->manifestSha256() !== $sha) {
            $dropped = count($existing->signatures());
        }

        $kid = $key->keyId();

        if ($existing !== null && $existing->manifestSha256() === $sha) {
            foreach ($existing->signatures() as $entry) {
                if ($entry['kid'] === $kid && SigningKey::verify($message, $entry['signature'], $key->publicKey())) {
                    return ['env' => $env, 'kid' => $kid, 'changed' => false, 'dropped' => 0];
                }
            }
        }

        $entry = [
            'kid' => $kid,
            'signature' => $key->sign($message),
            'signed_at' => ($this->now === null ? new \DateTimeImmutable : ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];

        $file = $existing === null ? SignatureFile::create($sha, $entry) : $existing->withSignature($sha, $entry);

        if ($existing !== null && $existing->manifestSha256() === $sha) {
            $kept = array_column($file->signatures(), 'kid');
            $dropped = count(array_filter($existing->signatures(), static fn (array $e): bool => ! in_array($e['kid'], $kept, true))); // only when the 16-entry limit forced a reset
        }

        // Backstop: never write what the parser would reject.
        try {
            SignatureFile::parse($file->render(), basename($path));
        } catch (\JsonException|VaultException) {
            throw VaultException::signingFailed('the signature file it would write is not valid');
        }

        $file->write($path);

        return ['env' => $env, 'kid' => $kid, 'changed' => true, 'dropped' => $dropped];
    }
}
