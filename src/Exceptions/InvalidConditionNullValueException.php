<?php

namespace Comhon\EntityRequester\Exceptions;

use Comhon\EntityRequester\Enums\ConditionOperator;

class InvalidConditionNullValueException extends InvalidEntityRequestException
{
    public function __construct(string $property, ConditionOperator $operator)
    {
        parent::__construct('condition_null_value', ['property' => $property, 'operator' => $operator->value]);
    }
}
