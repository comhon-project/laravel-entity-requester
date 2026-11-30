<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidToOneSortException extends InvalidEntityRequestException
{
    public function __construct(string $propertyName)
    {
        parent::__construct('to_one_sort_does_not_support_aggregation', ['property' => $propertyName]);
    }
}
