<?php

declare(strict_types=1);

namespace Kanti\Secrets;

use Exception;
use RuntimeException;
use SodiumException;

use function base64_decode;
use function base64_encode;
use function file_exists;
use function file_get_contents;
use function getenv;
use function json_decode;
use function str_starts_with;
use function substr;

use const SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
use const SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

final class Secrets
{
    private static ?string $cacheFile = null;

    /**
     * @var array<string, string>|null
     */
    private static ?array $cache = null;

    public static function setCacheFile(string $file): void
    {
        self::$cacheFile = $file;
    }

    public static function generateKey(): string
    {
        return 'ksk-' . self::base64UrlEncode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES));
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Automatically encrypts the string literal inside the convert function
     * and replaces the function name with decrypt
     * Secrets::convert("password") -> Secrets::decrypt('d0Fcuh2UcsMJe-j7ELUGKaq9NfflO_RH')
     *
     * @throws Exception
     * @internal (not really internal) but we should not commit a function call on this class.
     */
    public static function convert(string $data): string
    {
        $e = new Exception('Not implemented');
        $callStack = $e->getTrace()[0] ?? throw new Exception('Could not get call stack');
        $file = $callStack['file'] ?? throw new Exception('Could not get file name from call stack');
        $line = $callStack['line'] ?? throw new Exception('Could not get line number from call stack');

        $lines = file($file) ?: throw new Exception('Could not read file ' . $file);
        $lineContent = $lines[$line - 1] ?? throw new Exception('Could not read line ' . $line);
        // find something like this:
        // $secret = Secrets::convert('t');
        // if the part inside convert is a literal we can encrypt it and replace the function name with decrypt
        // otherwise we throw an exception
        if (!preg_match('/::convert\(([\'"].+[\'"])\)/', $lineContent, $matches)) {
            throw new Exception('Only string literals are allowed inside Secrets::convert');
        }

        $encrypted = self::encrypt($data);
        $lines[$line - 1] = str_replace('convert', 'decrypt', $lineContent);
        //replace content of the litaral with the encrypted string
        $lines[$line - 1] = str_replace($matches[1], "'" . $encrypted . "'", $lines[$line - 1]);

        file_put_contents($file, implode('', $lines));
        return $data;
    }

    /**
     * @throws SodiumException
     */
    public static function encrypt(string $data): string
    {
        $key = self::getKey();
        $key = substr($key, 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        $nonce = substr($key, -SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::base64UrlEncode(sodium_crypto_secretbox($data, $nonce, $key));
    }

    private static function getKey(): string
    {
        $key = $_ENV['KSK_KEY'] ?? getenv('KSK_KEY') ?: throw new Exception('KSK_KEY not set');
        if (!str_starts_with((string)$key, 'ksk-')) {
            throw new Exception('KSK_KEY must start with ksk-');
        }

        return self::base64UrlDecode(substr((string)$key, 4));
    }

    private static function base64UrlDecode(string $data): string
    {
        $result = base64_decode(str_pad(strtr($data, '-_', '+/'), strlen($data) % 4, '='), true);
        if ($result === false) {
            throw new RuntimeException('Base64 decode failed');
        }

        return $result;
    }

    /**
     * @throws SodiumException
     * @throws RuntimeException
     */
    public static function decrypt(string $data): string
    {
        if ($fromCache = self::getFromCache($data)) {
            return $fromCache;
        }

        $key = self::getKey();
        $key = substr($key, 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        $nonce = substr($key, -SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $result = sodium_crypto_secretbox_open(self::base64UrlDecode($data), $nonce, $key);
        if ($result === false) {
            throw new RuntimeException('Decryption failed incorrect KSK_KEY?');
        }

        self::writeToCache($data, $result);
        return $result;
    }

    private static function getFromCache(string $data): ?string
    {
        self::$cache ??= self::loadCache();
        return self::$cache[$data] ?? null;
    }

    private static function writeToCache(string $data, string $result): void
    {
        $fileName = self::$cacheFile ??= self::findCacheFileLocation();
        self::$cache[$data] = $result;
        file_put_contents($fileName, json_encode(self::$cache, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, string>
     */
    private static function loadCache(): array
    {
        $fileName = self::$cacheFile ??= self::findCacheFileLocation();
        $content = file_exists($fileName) ? file_get_contents($fileName) : null;
        if (!$content) {
            return [];
        }

        return json_decode($content, true) ?: [];
    }

    private static function findCacheFileLocation(): string
    {
        $possible = [
            './var/cache/ksk-secrets.json',
            './storage/framework/cache/ksk-secrets.json',
            './writable/cache/ksk-secrets.json',
            './runtime/cache/ksk-secrets.json',
            './data/cache/ksk-secrets.json',
            './storage/cache/ksk-secrets.json',
            './app/cache/ksk-secrets.json',
            '/tmp/ksk-secrets.json',
            './ksk-secrets.json',
        ];
        foreach ($possible as $file) {
            if (is_writable(dirname($file))) {
                return $file;
            }
        }

        throw new RuntimeException('Could not find a writable cache file location you can set it via Secrets::setCacheFile()');
    }
}
