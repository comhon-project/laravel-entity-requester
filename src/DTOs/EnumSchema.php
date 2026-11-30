<?php

namespace Comhon\EntityRequester\DTOs;

class EnumSchema
{
    /**
     * @var array<string, mixed>
     */
    private array $data;

    /**
     * @param  array<string, mixed>  $data  decoded enum schema
     */
    public function __construct(array $data)
    {
        $indexed = [];
        foreach ($data['cases'] ?? [] as $case) {
            $indexed[$case['id']] = $case;
        }
        $data['cases'] = $indexed;

        $this->data = $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    public function getId(): string
    {
        return $this->data['id'];
    }

    public function getType(): string
    {
        return $this->data['type'];
    }

    /**
     * @return array<string|int, array<string, mixed>>
     */
    public function getCases(): array
    {
        return $this->data['cases'];
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getCase(string|int $caseId): ?array
    {
        return $this->data['cases'][$caseId] ?? null;
    }

    public function hasCase(string|int $caseId): bool
    {
        return isset($this->data['cases'][$caseId]);
    }
}
