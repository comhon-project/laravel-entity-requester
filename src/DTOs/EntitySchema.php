<?php

namespace Comhon\EntityRequester\DTOs;

class EntitySchema
{
    /**
     * @var array<string, mixed>
     */
    private array $data;

    /**
     * @var array<string, EntitySchema>
     */
    private array $entities = [];

    /**
     * @param  array<string, mixed>  $data  decoded entity schema
     */
    public function __construct(array $data)
    {
        $indexArray = function (array $array) {
            $indexed = [];
            foreach ($array as $value) {
                $key = is_string($value) ? $value : $value['id'];
                $indexed[$key] = $value;
            }

            return $indexed;
        };

        $data['properties'] = $indexArray($data['properties'] ?? []);
        $data['scopes'] = $indexArray($data['scopes'] ?? []);

        foreach ($data['entities'] ?? [] as $localId => $entityData) {
            $entityData['id'] = $data['id'].'.'.$localId;
            $this->entities[$localId] = new EntitySchema($entityData);
        }
        unset($data['entities']);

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

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getProperties(): array
    {
        return $this->data['properties'];
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getProperty(string $propertyId): ?array
    {
        return $this->data['properties'][$propertyId] ?? null;
    }

    public function hasProperty(string $propertyId): bool
    {
        return isset($this->data['properties'][$propertyId]);
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getScope(string $scopeId): ?array
    {
        return $this->data['scopes'][$scopeId] ?? null;
    }

    public function hasScope(string $scopeId): bool
    {
        return isset($this->data['scopes'][$scopeId]);
    }

    /**
     * @return array<string, EntitySchema>
     */
    public function getEntities(): array
    {
        return $this->entities;
    }

    /**
     * @return ?list<array<string, mixed>>
     */
    public function getNaturalSort(): ?array
    {
        return $this->data['natural_sort'] ?? null;
    }
}
