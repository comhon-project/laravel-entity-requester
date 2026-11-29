<?php

namespace Comhon\EntityRequester\Exceptions;

use Comhon\EntityRequester\Enums\ConditionOperator;

class InvalidConditionOperatorException extends InvalidEntityRequestException
{
    /**
     * @param  ConditionOperator[]  $supportedOperators
     */
    public function __construct(string $propertyName, array $supportedOperators)
    {
        $values = implode(', ', array_map(fn ($op) => $op->value, $supportedOperators));

        parent::__construct('property_invalid_operator', ['property' => $propertyName, 'values' => $values]);
    }
}
