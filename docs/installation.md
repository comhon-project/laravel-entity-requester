# Installation

## Requirements

- PHP >= 8.2
- Laravel 11.x, 12.x or 13.x

## Install

```bash
composer require comhon-project/laravel-entity-requester
```

## Publish Configuration

```bash
php artisan vendor:publish --tag="entity-requester-config"
```

This publishes `config/entity-requester.php`.

## Configuration Options

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| `use_cache` | `bool` | `false` | Enable schema caching (recommended in production) |
| `entity_schema_directory` | `?string` | `null` | Custom path for entity schemas. Default: `base_path('schemas/entities')` |
| `enum_schema_directory` | `?string` | `null` | Custom path for enum schemas. Default: `base_path('schemas/enums')` |
| `request_schema_directory` | `?string` | `null` | Custom path for request schemas. Default: `base_path('schemas/requests')` |
| `limits.max_depth` | `?int` | `null` | Maximum depth of the request (see below). `null` means unlimited |
| `limits.max_conditions` | `?int` | `null` | Maximum number of conditions, entity conditions and scopes in a request, sort filters included. Groups are not counted. `null` means unlimited |
| `limits.max_values_per_condition` | `?int` | `null` | Maximum number of values in each `in` / `not_in` / `contains` / `not_contains` list, a scalar `contains` / `not_contains` value counts as one. Each `in` / `not_in` value is a query parameter, databases reject queries with too many of them (65,535 for MySQL and PostgreSQL), and each `contains` / `not_contains` value is checked against every row. Combined with `max_conditions`, it roughly bounds the whole query to `max_values_per_condition` × `max_conditions` parameters, except that a morph condition repeats its filter for each entity and a scope binds its own parameters. `null` means unlimited |
| `limits.max_sorts` | `?int` | `null` | Maximum number of sort elements. `null` means unlimited |

The depth is measured the same way for filters and sorts:

- Nested entity conditions: a condition = 0, `has posts` = 1, `has posts > has tags` = 2
- Sort paths: number of segments after the first one (`name` = 0, `posts.name` = 1, `posts.tags.name` = 2), plus the depth of the sort filter, which applies at the end of the path
- JSON `object` properties are counted like relationships, groups and `has_key` paths are not counted (a path stays in a single JSON column)

Limits are checked by the [validation pipeline](usage/validation.md) only. Setting them is recommended when requests come from untrusted clients, to protect the database against oversized queries.

## Default Directory Structure

After generating schemas, your project will have:

```
your-project/
└── schemas/
    ├── entities/     # Entity schema JSON files
    ├── enums/        # Enum schema JSON files
    └── requests/     # Request schema JSON files
```
