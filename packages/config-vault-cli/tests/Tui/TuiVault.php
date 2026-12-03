<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Matrix\Matrix;
use App\Matrix\VaultMatrix;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;

/**
 * Temporary vault directories for the terminal UI tests (and the pty fixture). Files are written as given; "{secret:ENV:NAME:VALUE}"
 * in a file becomes the ciphertext of VALUE for ENV (its public key is created; one key pair per directory, see pair()).
 * TuiVault::cleanup() removes every directory made.
 */
final class TuiVault
{
    /** The plaintext of the encrypted API_TOKEN in sample(): it must never appear on screen. */
    public const string SECRET = 'tui-plaintext-s3cret';

    /** The plaintext of the encrypted API_TOKEN in seed() (the fixture of the old TuiCommandTest). */
    public const string SEED_SECRET = 'tui-existing-secret-7d41';

    /** @var list<string> */
    private static array $dirs = [];

    /** @var array<string, KeyPair> directory => the key pair make() used for it */
    private static array $pairs = [];

    /**
     * @param  array<string, string>  $files  base name => content
     * @param  list<string>  $environments  environments that only get a public key
     */
    public static function make(array $files, array $environments = [], ?string $dir = null): string
    {
        if ($dir === null) {
            $dir = sys_get_temp_dir().'/vault-tui-'.bin2hex(random_bytes(4));
            mkdir($dir);
            self::$dirs[] = $dir;
        }

        $pair = self::$pairs[$dir] ??= KeyPair::generate();
        $vault = new Vault($dir);

        foreach ($environments as $env) {
            file_put_contents($dir.'/'.$env.'.public.key', $pair->publicKey());
        }

        foreach ($files as $name => $content) {
            $content = (string) preg_replace_callback('/\{secret:([^:]+):([^:]+):([^}]*)\}/', static function (array $m) use ($dir, $pair, $vault): string {
                file_put_contents($dir.'/'.$m[1].'.public.key', $pair->publicKey());

                return $vault->encrypt($m[1], $m[2], $m[3]);
            }, $content);
            file_put_contents($dir.'/'.$name, $content);
        }

        return $dir;
    }

    /**
     * default:     placeholder API_TOKEN, section App: APP_NAME, APP_DEBUG=0, EMPTY="", LONG, section Mail: placeholders
     * production:  key only
     * staging:     API_TOKEN (encrypted, TuiVault::SECRET, unassigned), section App: APP_DEBUG=1, section Mail: MAIL_HOST, MAIL_PORT
     * staging.web: section Mail: MAIL_HOST override (the layers carry the same structure: no drift)
     */
    public static function sample(?string $dir = null): string
    {
        return self::make([
            'default.env' => "# API_TOKEN=\n\n\n# == App ==\nAPP_NAME=Demo\nAPP_DEBUG=0\nEMPTY=\nLONG=\"a value much longer than any cell of the matrix\"\n\n\n# == Mail ==\n# MAIL_HOST=\n# MAIL_PORT=\n",
            'staging.env' => 'API_TOKEN={secret:staging:API_TOKEN:'.self::SECRET."}\n\n\n# == App ==\nAPP_DEBUG=1\n\n\n# == Mail ==\nMAIL_HOST=smtp.example.com\nMAIL_PORT=587\n",
            'staging.web.env' => "# == Mail ==\nMAIL_HOST=web.example.com\n",
        ], ['production'], $dir);
    }

    /**
     * The fixture of the old TuiCommandTest (tuiSeed()), with vault/.gitignore so a review shows no existing problem:
     * default:  section App: APP_NAME=Vault, and the empty section Mail (default.env carries the whole skeleton and a placeholder for every variable)
     * staging:  section Mail: MAIL_HOST=smtp.example.com, API_TOKEN (encrypted, TuiVault::SEED_SECRET)
     *
     * @param  array<string, string>  $files  more files, or replacements of the two above
     * @param  list<string>  $environments  more environments with only a public key (staging always has one)
     */
    public static function seed(array $files = [], array $environments = []): string
    {
        $dir = self::make([
            'default.env' => "# == App ==\nAPP_NAME=Vault\n\n\n# == Mail ==\n# MAIL_HOST=\n# API_TOKEN=\n",
            'staging.env' => "# == Mail ==\nMAIL_HOST=smtp.example.com\nAPI_TOKEN={secret:staging:API_TOKEN:".self::SEED_SECRET."}\n",
            ...$files,
        ], ['staging', ...$environments]);
        (new Vault($dir))->ensureGitignore();

        return $dir;
    }

    /** The key pair of every environment make() created keys for in $dir (one pair per directory). */
    public static function pair(string $dir): KeyPair
    {
        return self::$pairs[$dir] ?? throw new \LogicException('No vault was made in '.$dir);
    }

    public static function matrix(string $dir): Matrix
    {
        return VaultMatrix::build(new Vault($dir));
    }

    public static function cleanup(): void
    {
        foreach (self::$dirs as $dir) {
            array_map(unlink(...), array_filter(glob($dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
            @rmdir($dir);
        }

        self::$dirs = [];
        self::$pairs = [];
    }
}
