<?php

return [
    /*
    | determine if schemas should be cached
    */
    'use_cache' => env('ENTITY_REQUESTER_CACHE', false),

    /*
    | determine in which directory entities schemas are stored
    | by default, files are stored in the "schemas/entities" directory at the root of the project
    */
    'entity_schema_directory' => null,

    /*
    | determine in which directory enums schemas are stored
    | by default, files are stored in the "schemas/enums" directory at the root of the project
    */
    'enum_schema_directory' => null,

    /*
    | determine in which directory requests schemas are stored
    | by default, files are stored in the "schemas/requests" directory at the root of the project
    */
    'request_schema_directory' => null,

    /*
    | limits applied when validating entity requests, null means unlimited
    | depth: nested entity conditions, sort path segments after the first one plus the sort filter depth
    | json object properties are counted like relationships, groups and has_key paths are not counted
    | values per condition: number of values in each in / not_in / contains / not_contains list, a scalar contains value counts as one
    */
    'limits' => [
        'max_depth' => null,
        'max_conditions' => null,
        'max_values_per_condition' => null,
        'max_sorts' => null,
    ],
];
