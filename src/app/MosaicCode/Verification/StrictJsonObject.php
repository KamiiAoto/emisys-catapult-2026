<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * Unambiguous representation of a decoded JSON object (distinguished from JSON arrays).
 */
final readonly class StrictJsonObject
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function __construct(
        public array $properties,
    ) {}

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(
            static fn (int|string $key): string => (string) $key,
            array_keys($this->properties),
        );
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->properties);
    }

    public function get(string $key): mixed
    {
        return $this->properties[$key] ?? null;
    }
}
