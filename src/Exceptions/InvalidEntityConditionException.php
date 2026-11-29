<?php

namespace Comhon\EntityRequester\Exceptions;

class InvalidEntityConditionException extends InvalidEntityRequestException
{
    /**
     * @param  array<string, mixed>  $params  translation parameters
     */
    public function __construct(string $message, array $params = [])
    {
        parent::__construct($message, $params);
    }
}
