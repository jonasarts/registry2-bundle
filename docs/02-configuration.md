# Configure the bundle

The bundle works out of the box with the **Doctrine** engine and no
configuration. All options below are optional.

## Full configuration reference

```yaml
# config/packages/registry.yaml
registry:
    # persistence engine: 'doctrine' (default) or 'redis'
    engine: doctrine

    globals:
        # path to the default key/name-values file (null = disabled)
        default_values: '%kernel.project_dir%/config/registry_defaults.yaml'
        # separator between <key> and <name> in storage and in the defaults file
        delimiter: ':'

    redis:
        # prefix for redis keys (avoids collisions when several projects share
        # one redis instance)
        prefix: 'registry'
        # service id of the redis client to inject when engine = redis
        client_service: 'snc_redis.registry'

    ui:
        # enable the built-in CRUD controllers (default: false)
        enabled: false
        # layout the bundle templates extend
        base_template: 'base.html.twig'
        # role required to access the CRUD controllers
        role: 'ROLE_REGISTRY_ADMIN'
```

## Names and the delimiter

A **name** must not contain the configured `globals.delimiter` (default `:`):
the defaults file uses `<key><delimiter><name>` paths and the Redis engine
stores each value in a hash field `<name><delimiter><type>`. The rule is the
same for both engines: `registryWrite()` / `systemWrite()` throw a
`RuntimeException` ("delimiter is not allowed in name"; the bundle's
`Exception\RuntimeException`, see [Exceptions](03-basic-usage.md#exceptions)) and
write nothing. Any
other character is allowed — with `delimiter: '|'`, `a:b` is a valid name and
`a|b` is not. A **key** may contain the delimiter. The CRUD UI reports such a
name as a form error.

Changing the delimiter changes which names are valid. Entries whose name
contains the configured delimiter (stored before 8.2, or before the delimiter
was changed) are still read, listed by `registryAll()` / `systemAll()` and
deleted correctly. The CRUD UI lists them and deletes them, but does not edit
them (they could not be written back): their row has no edit link, and edit
answers 404.

Redis fields that do not end in `<delimiter><type>` (for example written by
another client) are skipped by `registryAll()` / `systemAll()` instead of
breaking the listing.

## Using the Redis engine

The Redis engine is optional and has **no** hard dependency on
`snc/redis-bundle`. Select it and point `client_service` at a phpredis client
service — a native `\Redis` of your own or the `snc_redis.registry` service:

```yaml
registry:
    engine: redis
    redis:
        client_service: snc_redis.registry
```

If you use [SncRedisBundle](https://github.com/snc/SncRedisBundle), configure a
client and reference its service:

```yaml
# config/packages/snc_redis.yaml
snc_redis:
    clients:
        registry:
            type: phpredis
            alias: registry
            dsn: '%env(REDIS_URL)%'
```

phpredis (`\Redis`) is the supported and tested client. Predis is not
supported: it sends its commands through `__call()`, so the engine rejects it
("Unsupported redis client"). With phpredis the write with its clean-up and the
resolution of a user's and user 0's values run as Lua scripts (`rawCommand()`):
atomic, one round trip ([details](07-resolving.md#atomic-without-flushing)).
`RedisCluster` runs the same steps one by one.

## Using both engines at once

`registry.engine` selects a single engine, which is bound to
`RegistryInterface`. If you need the Doctrine **and** Redis registries side by
side, register the second concrete service yourself and inject it by class — see
[UPGRADE-8.0.md](../UPGRADE-8.0.md#running-both-engines-at-once-optional).

## That's all

[Return to the index.](index.md)
