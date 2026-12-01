<?php

namespace Comhon\EntityRequester\EntityRequest;

use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\Interfaces\EntityRequestAuthorizerInterface;

class Validator
{
    public function __construct(
        private Importer $importer,
        private LimitChecker $limitChecker,
        private EntityRequestAuthorizerInterface $authorizer,
        private ConsistencyChecker $consistencyChecker,
    ) {}

    /**
     * @param  array<string, mixed>  $data  raw entity request inputs
     */
    public function validate(array $data, ?string $modelClass = null): EntityRequest
    {
        $entityRequest = $this->importer->import($data, $modelClass);
        $this->limitChecker->validate($entityRequest);
        $this->authorizer->authorize($entityRequest);
        $this->consistencyChecker->validate($entityRequest);

        return $entityRequest;
    }
}
