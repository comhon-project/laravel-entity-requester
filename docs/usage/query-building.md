# Query Building

The `EloquentBuilderFactory` converts requests into Eloquent query builders.

## From Validated Request

After validation, pass the `EntityRequest` to build the query:

```php
use Comhon\EntityRequester\Facades\EntityRequestValidator;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;

$entityRequest = EntityRequestValidator::validate($request->all());
$query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

// Use the query
$results = $query->get();
$paginated = $query->paginate(15);
```

## From Trusted Input

Build directly from a trusted array, skipping validation. Typical use cases:

- inputs defined by your own code (internal jobs, admin commands)
- an entity request saved in database after validation (see "Saving Requests for Later" in [Quick Start](../quick-start.md)), to avoid paying the validation cost again

```php
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;

// Entity resolved from the "entity" field
$query = EloquentBuilderFactory::fromInputs($savedFilter->payload);

// Entity resolved from provided model class
$query = EloquentBuilderFactory::fromInputs($savedFilter->payload, User::class);
```

> **Warning:** `fromInputs` only runs the Import step (structure parsing). It performs no authorization, no consistency check and no limit check. **Never pass raw user input** (e.g. `$request->all()`) to it: use [validation](validation.md) followed by `fromEntityRequest()` for incoming requests.

## How Filters Map to Queries

| Filter Type                  | Eloquent Method                                                                                                     |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| Condition `=`                | `where('col', '=', val)`                                                                                            |
| Condition `in`               | `whereIn('col', [...])`                                                                                             |
| Condition `like`             | `where('col', 'like', val)`                                                                                         |
| Condition `contains` (array) | `whereJsonContains('col', val)`                                                                                     |
| Condition `has_key` (object) | `whereJsonContainsKey('col->key')`                                                                                  |
| Group                        | `where(function ($q) { ... })` -- conditions inside use `where` (AND) or `orWhere` (OR) based on the group operator |
| EntityCondition `has`        | `whereHas('relation', ...)`                                                                                         |
| EntityCondition `has_not`    | `whereDoesntHave('relation', ...)`                                                                                  |
| MorphCondition `has`         | `whereHasMorph('relation', [...], ...)`                                                                             |
| Scope                        | `$query->scopeName(...params)`                                                                                      |

## How Sorting Works

Simple properties use `orderBy`. Each relationship sort is computed in its own subquery (aggregated per entity for to-many relationships), left joined on the requested model.

> **Warning:** relationship sorts can be slow on large datasets, especially to-many sorts combined with a very selective filter.
