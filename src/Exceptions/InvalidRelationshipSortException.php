<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidRelationshipSortException extends InvalidEntityRequestException
{
    public function __construct(string $propertyName)
    {
        parent::__construct('relationship_sort_requires_count', ['property' => $propertyName]);
    }
}
