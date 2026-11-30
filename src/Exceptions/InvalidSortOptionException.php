<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidSortOptionException extends InvalidEntityRequestException
{
    public function __construct(string $propertyName)
    {
        parent::__construct('sort_options_require_relationship', ['property' => $propertyName]);
    }
}
