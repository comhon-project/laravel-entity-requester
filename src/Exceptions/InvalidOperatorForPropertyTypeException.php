<?php

namespace Comhon\EntityRequester\Exceptions;

use Comhon\EntityRequester\Enums\ConditionOperator;

class InvalidOperatorForPropertyTypeException extends InvalidEntityRequestException
{
    /**
     * @param  ConditionOperator[]  $allowedOperators
     */
    public function __construct(ConditionOperator $operator, string $propertyType, array $allowedOperators)
    {
        $values = implode(', ', array_map(fn ($op) => $op->value, $allowedOperators));
        $message = empty($allowedOperators) ? 'operator_not_valid_for_type_without_alternative' : 'operator_not_valid_for_type';

        parent::__construct($message, [
            'operator' => $operator->value,
            'type' => $propertyType,
            'values' => $values,
        ]);
    }
}
