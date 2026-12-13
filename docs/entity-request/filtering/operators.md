# Operators Reference

## Condition Operators

| Operator | Name | Value Type | Compatible Property Types | SQL Equivalent |
|----------|------|-----------|--------------------------|----------------|
| `=` | Equal | Scalar or `null` | All scalar types | `WHERE col = val` / `WHERE col IS NULL` |
| `<>` | Not Equal | Scalar or `null` | All scalar types | `WHERE col <> val` / `WHERE col IS NOT NULL` |
| `<` | Less Than | Scalar | All scalar types | `WHERE col < val` |
| `<=` | Less Than or Equal | Scalar | All scalar types | `WHERE col <= val` |
| `>` | Greater Than | Scalar | All scalar types | `WHERE col > val` |
| `>=` | Greater Than or Equal | Scalar | All scalar types | `WHERE col >= val` |
| `in` | In | List of scalars | All scalar types | `WHERE col IN (...)` |
| `not_in` | Not In | List of scalars | All scalar types | `WHERE col NOT IN (...)` |
| `like` | Like | String | All scalar types | `WHERE col LIKE val` |
| `not_like` | Not Like | String | All scalar types | `WHERE col NOT LIKE val` |
| `ilike` | Case-insensitive Like | String | All scalar types | `WHERE col ILIKE val` (PostgreSQL only) |
| `not_ilike` | Case-insensitive Not Like | String | All scalar types | `WHERE col NOT ILIKE val` (PostgreSQL only) |
| `contains` | Contains | Scalar or List | `array` | `whereJsonContains(col, val)` (SQLite: `json_each`, SQL Server: `openjson` subquery) |
| `not_contains` | Not Contains | Scalar or List | `array` | `whereJsonDoesntContain(col, val)` (SQLite: `json_each`, SQL Server: `openjson` subquery) |
| `has_key` | Has Key | Key path | `object` | `whereJsonContainsKey(col->key)` |
| `has_not_key` | Has Not Key | Key path | `object` | `whereJsonDoesntContainKey(col->key)` |

**Scalar types:** `string`, `integer`, `float`, `boolean`, `datetime`, `date`, `time`

**Values:**
- Must match the property type (`integer` → int or integer string, `float` → int, float or numeric string, `boolean` → bool, `'0'` or `'1'`, `string` and dates → string), or the `items` type for `contains` / `not_contains`. Numeric strings are not accepted for `contains` / `not_contains` nor inside JSON objects, where values are compared with their JSON type. `like` patterns are strings whatever the property type.
- Must be a case of the property enum, or of the `items` enum for `contains` / `not_contains`.
- `null` is only accepted by `=`, `<>`, `contains` and `not_contains`.
- Strings must be valid UTF-8 without null characters, floats must be finite.

**Key paths:** `has_key` and `has_not_key` take a key, or keys separated by `->` to reach nested values, each key may target an array element with an index (`address->city`, `tags[0]->name`). Keys are identifiers (letters, digits and `_`, not starting with a digit), indexes have at most 9 digits. Known difference: on MySQL and MariaDB, a path ending with an index (`tags[0]`) also matches a `null` or non-array value, which these databases treat as a one-element array. The object must be described in the entity schema and every key must be a filtrable property of it: an intermediate key must be a described object, or an array of described objects when indexed (see [entity schema](../../schemas/entity-schema.md)).

**JSON arrays:** `contains` and `not_contains` expect the stored value to be a JSON array of scalars, as declared in the schema, they are not valid on arrays of objects. Other JSON values may give different results depending on the database. On SQLite, `true` and `false` match `1` and `0`, other databases keep them apart. Known differences: on SQL Server, a column holding a JSON scalar (not an array or an object) makes the query fail; MariaDB compares numbers as doubles with a small tolerance, so integers above 2^53 or very close decimals may match.

**Empty lists:** `in` matches one of the values and `contains` requires all of them, so an empty list gives `in []` → no row, `not_in []` → every row, `contains []` → every row, `not_contains []` → no row. On MySQL, MariaDB and PostgreSQL, rows whose value is SQL `NULL` (not JSON `null`) are excluded from `contains` and `not_contains` whatever the list, SQLite and SQL Server treat them as empty arrays.

## Operator-Type Compatibility

| Property Type | Allowed Operators |
|--------------|------------------|
| `string` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `integer` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `float` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `boolean` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `datetime` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `date` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `time` | `=`, `<>`, `<`, `<=`, `>`, `>=`, `in`, `not_in`, `like`, `not_like`, `ilike`, `not_ilike` |
| `array` | `contains`, `not_contains` |
| `object` | `has_key`, `has_not_key` |
| `relationship` | none, use [entity conditions](entity-conditions.md) |

Using an incompatible operator throws `InvalidOperatorForPropertyTypeException`.

## Entity Condition Operators

| Operator | Description | Eloquent Method |
|----------|------------|----------------|
| `has` | Relationship exists | `whereHas()` |
| `has_not` | Relationship doesn't exist | `whereDoesntHave()` |

## Count Operators (Math Operators)

Used with `count_operator` in entity conditions:

| Operator | Description |
|----------|------------|
| `=` | Equal to count |
| `<>` | Not equal to count |
| `<` | Less than count |
| `<=` | Less than or equal to count |
| `>` | Greater than count |
| `>=` | Greater than or equal to count |

## Aggregation Functions

Used in sorting on to-many relationships:

| Function | Description |
|----------|------------|
| `count` | Count of related records |
| `sum` | Sum of a related property |
| `avg` | Average of a related property |
| `min` | Minimum of a related property |
| `max` | Maximum of a related property |
