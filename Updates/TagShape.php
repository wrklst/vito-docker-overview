<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

/**
 * Tells version tags from other tags and finds the newer ones of the same kind.
 *
 * "v4.20.3", "2.7.1", "18", "8-alpine" and "v6.2.0-arm" are versions; "latest", "stable" and "main" are not. A
 * newer tag of the same kind has the same prefix, the same suffix and as many numbers: 2.8.0 for 2.7.1, 9-alpine
 * for 8-alpine, 19 for 18. A tag of fewer numbers moves by itself ("18" is always the newest 18.x), which the
 * comparison of digests finds; so for "18" only 19 and above are newer versions.
 */
final class TagShape
{
    /**
     * @return array{prefix: string, numbers: list<int>, suffix: string}|null
     */
    public static function parse(string $tag): ?array
    {
        if (preg_match('/\A(v?)(\d{1,9}(?:\.\d{1,9}){0,3})((?:[-_+][A-Za-z][A-Za-z0-9._+-]*)?)\z/', $tag, $match) !== 1) {
            return null;
        }

        return ['prefix' => $match[1], 'numbers' => array_map('intval', explode('.', $match[2])), 'suffix' => $match[3]];
    }

    public static function isVersion(string $tag): bool
    {
        return self::parse($tag) !== null;
    }

    /**
     * The tags of the same kind that are above the current one, newest first.
     *
     * @param  iterable<mixed>  $tags
     * @return list<string>
     */
    public static function newer(string $current, iterable $tags): array
    {
        $shape = self::parse($current);

        if ($shape === null) {
            return [];
        }

        $newer = [];

        foreach ($tags as $tag) {
            $other = is_string($tag) ? self::parse($tag) : null;

            if ($other === null
                || $other['prefix'] !== $shape['prefix']
                || $other['suffix'] !== $shape['suffix']
                || count($other['numbers']) !== count($shape['numbers'])
                // A date such as 20240101 next to versions such as 8 is another way of counting, not a newer version.
                || strlen((string) $other['numbers'][0]) >= max(6, strlen((string) $shape['numbers'][0]) + 3)
                || ($other['numbers'] <=> $shape['numbers']) <= 0) {
                continue;
            }

            $newer[$tag] = $other['numbers'];
        }

        uasort($newer, fn (array $a, array $b): int => $b <=> $a);

        return array_map('strval', array_keys($newer));
    }

    /**
     * What to ask Docker Hub's search for, so that the answer holds tags of this kind: the suffix, where there is one.
     */
    public static function hint(string $tag): ?string
    {
        $suffix = self::parse($tag)['suffix'] ?? '';

        return $suffix === '' ? null : $suffix;
    }
}
