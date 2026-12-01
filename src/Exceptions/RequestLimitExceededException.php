<?php

namespace Comhon\EntityRequester\Exceptions;

class RequestLimitExceededException extends InvalidEntityRequestException
{
    public function __construct(string $message, int $max)
    {
        parent::__construct($message, ['max' => $max]);
    }
}
