# Upgrade from 8.x to 9.0

Version 9.0 adds the caller's default to `ResolvingRegistryInterface` and makes
the classes final that 8.2 marked `@final`. The platform requirements are
unchanged (PHP 8.3+, Symfony `^7.4 || ^8.0`). An application that type-hints
the bundle's interfaces and uses the built-in registries needs no change.

## New methods in `ResolvingRegistryInterface`

`ResolvingRegistryInterface` has three new methods:

- `registryWriteDefault()`
- `registryResolveDefault()`
- `registryResolveManyDefault()`

See [Resolving values](docs/07-resolving.md#a-default-from-the-caller).

**Affected:** a class of your own that implements `ResolvingRegistryInterface`
without extending `AbstractRegistry`. Add the three methods. A class that
extends `AbstractRegistry` inherits them. A class of your own that implements
`DoctrineRegistryInterface` or `RedisRegistryInterface` without extending
`AbstractRegistry` needs all methods of `ResolvingRegistryInterface`, including
`registryResolve()` and `registryResolveMany()` from 8.4.

`DoctrineRegistryInterface` and `RedisRegistryInterface` now extend
`ResolvingRegistryInterface` (was: `RegistryInterface`). They describe the full
public API of the final registry classes, so you can type-hint and mock them.

`RegistryValueSource` has a new case, `CALLER_DEFAULT`. Only the new `*Default()`
methods return it: an exhaustive `match` over the results of `registryResolve()`
/ `registryResolveMany()` keeps working.

## Final classes

These classes were marked `@final` in 8.2 (Symfony's DebugClassLoader reported
extensions as deprecations). They are `final` now:

| Class | Instead of extending it |
|---|---|
| `Registry\DoctrineRegistry` | type-hint / mock `DoctrineRegistryInterface` (or `ResolvingRegistryInterface`) |
| `Registry\RedisRegistry` | type-hint / mock `RedisRegistryInterface` (or `ResolvingRegistryInterface`) |
| `Engine\DoctrineRegistryEngine` | type-hint / mock `RegistryEngineInterface` |
| `Engine\RedisRegistryEngine` | type-hint / mock `RegistryEngineInterface` |
| `Entity\RegistryKey` | type-hint `RegistryKeyInterface` |
| `Entity\SystemKey` | type-hint `SystemKeyInterface` |
| `Controller\RegistryController` | override its routes or templates |
| `Controller\SystemController` | override its routes or templates |
| `Form\Type\RegistryType` | use a form type extension |
| `Form\Type\SystemType` | use a form type extension |

A registry on an engine of your own still extends `AbstractRegistry`. The
Doctrine entities `RegistryKeyEntity` and `SystemKeyEntity` stay extensible
(Doctrine's proxies subclass them).

**Check:** if your application logs no deprecation "The … class is considered
final" from `jonasarts\Bundle\RegistryBundle` under 8.x, this part needs no
change.
