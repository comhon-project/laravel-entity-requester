<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidConditionValueException extends InvalidEntityRequestException
{
    public function __construct(string $property, string $type)
    {
        parent::__construct('condition_invalid_value', ['property' => $property, 'type' => $type]);
    }
}
