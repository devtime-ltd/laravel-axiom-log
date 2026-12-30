<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog;

/**
 * Reads the pairs in a .env file for the standalone sender, which runs
 * without Laravel and so without its Dotenv loader.
 */
class EnvFile
{
    private const NAME = '[A-Za-z_][A-Za-z0-9_.]*';

    /**
     * @param  array<string, string>  $environment  wins over the file when a value refers to ${NAME}
     * @return array<string, string>
     */
    public static function read(string $path, array $environment = []): array
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return [];
        }

        $lines = preg_split('/\R/', $contents) ?: [];
        $values = [];

        for ($i = 0; $i < count($lines); $i++) {
            if (! preg_match('/^\s*(?:export\s+)?('.self::NAME.')\s*=\s*(.*)$/', $lines[$i], $pair)) {
                continue;
            }

            [, $name, $raw] = $pair;
            $lookup = $environment + $values;

            if (str_starts_with($raw, '"')) {
                while (! preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/s', $raw, $quoted) && $i + 1 < count($lines)) {
                    $raw .= "\n".$lines[++$i];
                }
                $values[$name] = self::expand($quoted[1] ?? substr($raw, 1), $lookup, escapes: true);
            } elseif (preg_match("/^'([^']*)'/", $raw, $quoted)) {
                $values[$name] = $quoted[1];
            } else {
                $values[$name] = self::expand(trim((string) preg_replace('/(?:^|\s+)#.*$/', '', $raw)), $lookup);
            }
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $lookup
     */
    private static function expand(string $value, array $lookup, bool $escapes = false): string
    {
        $pattern = ($escapes ? '\\\\(.)|' : '').'\$\{('.self::NAME.')\}';

        return (string) preg_replace_callback('/'.$pattern.'/s', static function (array $match) use ($lookup, $escapes): string {
            if ($escapes && ($match[1] ?? '') !== '') {
                return ['n' => "\n", 'r' => "\r", 't' => "\t"][$match[1]] ?? $match[1];
            }

            return $lookup[$match[$escapes ? 2 : 1]] ?? $match[0];
        }, $value);
    }
}
