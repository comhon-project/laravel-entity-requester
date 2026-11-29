<?php

namespace Comhon\EntityRequester\DTOs;

class Scope extends AbstractCondition
{
    /**
     * @param  ?list<mixed>  $parameters
     */
    public function __construct(private string $name, private ?array $parameters = null) {}

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return ?list<mixed>
     */
    public function getParameters(): ?array
    {
        return $this->parameters;
    }
}
