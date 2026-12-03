<?php

declare(strict_types=1);

namespace Lyxvo\Security;

/**
 * Keeps the PHP runtime patched.
 *
 * - At boot, compares PHP_VERSION with the newest security release this
 *   Lyxvo version knows about and reports it to Lyxvo Server's log.
 * - `php lyxvo security:check` asks php.net for the current release of your
 *   branch, so the check stays correct between Lyxvo releases.
 */
final class PhpVersionGuard
{
    public const string MINIMUM = '8.6.0';

    /** Newest release per branch when this Lyxvo version was published. */
    public const array KNOWN_LATEST = [
        '8.6' => '8.6.0',
        '8.5' => '8.5.13',
        '8.4' => '8.4.28',
        '8.3' => '8.3.37',
        '8.2' => '8.2.36',
    ];

    public const string KNOWN_AS_OF = '2026-11-19';

    private const string RELEASES_URL = 'https://www.php.net/releases/index.php?json&version=';

    /**
     * @param array<string, string>|null $latest branch => newest version
     * @return list<string> problems, empty when the runtime is fine
     */
    public static function check(string $version = PHP_VERSION, ?array $latest = null): array
    {
        $latest ??= self::KNOWN_LATEST;
        $problems = [];
        $clean = (string) preg_replace('/[-+].*$/', '', $version);
        if (version_compare($clean, self::MINIMUM, '<')) {
            $problems[] = "PHP {$version} is older than Lyxvo's minimum " . self::MINIMUM . '. Upgrade PHP.';
        }
        if ($clean !== $version) {
            $problems[] = "PHP {$version} is a development or pre-release build; do not run it in production.";
        }
        $branch = self::branch($clean);
        if (isset($latest[$branch]) && version_compare($clean, $latest[$branch], '<')) {
            $problems[] = "PHP {$version} is missing security fixes: {$latest[$branch]} is out for the {$branch} branch. Update PHP.";
        }
        return $problems;
    }

    /**
     * php.ini settings that weaken a production server.
     *
     * @return list<string>
     */
    public static function iniProblems(bool $production): array
    {
        $problems = [];
        $on = static fn (string $key): bool => filter_var(ini_get($key), FILTER_VALIDATE_BOOL);
        if ($on('allow_url_include')) {
            $problems[] = 'allow_url_include is on: remote code can be included. Turn it off in php.ini.';
        }
        if ($production) {
            if ($on('expose_php')) {
                $problems[] = 'expose_php is on: the PHP version is advertised. Turn it off in php.ini.';
            }
            $display = strtolower((string) ini_get('display_errors'));
            if ($display !== 'stderr' && $on('display_errors')) {
                $problems[] = 'display_errors is on: error details can reach visitors. Turn it off in php.ini.';
            }
        }
        return $problems;
    }

    /**
     * Ask php.net for the newest release of the given branch.
     */
    public static function fetchLatest(string $branch, float $timeout = 5.0): ?string
    {
        $ctx = stream_context_create([
            'http' => ['timeout' => $timeout, 'header' => "User-Agent: lyxvo-security-check\r\n", 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $raw = @file_get_contents(self::RELEASES_URL . rawurlencode($branch), false, $ctx);
        if (!is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);
        $v = is_array($data) ? ($data['version'] ?? null) : null;
        return is_string($v) && preg_match('/^\d+\.\d+\.\d+$/D', $v) === 1 ? $v : null;
    }

    public static function branch(string $version): string
    {
        $parts = explode('.', $version);
        return ($parts[0] ?? '0') . '.' . ($parts[1] ?? '0');
    }
}
