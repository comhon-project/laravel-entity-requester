<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidConditionEnumValueException extends InvalidEntityRequestException
{
    public function __construct(string $property, string $enum)
    {
        parent::__construct('condition_invalid_enum_value', ['property' => $property, 'enum' => $enum]);
    }
}
