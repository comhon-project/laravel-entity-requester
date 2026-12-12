<?php

namespace Comhon\EntityRequester\EntityRequest;

class JsonKeyPath
{
    private const SEGMENT = '[A-Za-z_][A-Za-z0-9_]*(?:\[(?:0|[1-9]\d{0,8})\])?';

    /**
     * a key path is a list of keys separated by '->', each key may end with an array index like 'key[0]'
     */
    public static function isValid(mixed $path): bool
    {
        return is_string($path) && preg_match('/^'.self::SEGMENT.'(?:->'.self::SEGMENT.')*$/D', $path) === 1;
    }

    /**
     * @return list<array{string, bool}> [key, has array index] for each segment
     */
    public static function segments(string $path): array
    {
        return array_map(
            fn (string $segment) => [explode('[', $segment)[0], str_contains($segment, '[')],
            explode('->', $path),
        );
    }

    /**
     * entity describing the keys reached through the given property, an indexed key reaches the array items
     *
     * @param  array<string, mixed>  $property
     */
    public static function childEntity(array $property, bool $hasIndex): ?string
    {
        return $hasIndex
            ? ($property['type'] === 'array' ? ($property['items']['entity'] ?? null) : null)
            : ($property['type'] === 'object' ? ($property['entity'] ?? null) : null);
    }
}
