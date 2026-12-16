# Resolving values: shared defaults, origin and stored form

Since 8.4 the registry can tell **where** a value comes from and **how** it is
stored, and it writes a user's value and its clean-up in one atomic step. This
is meant for per-user settings with a shared default: user 0 holds the default
for everybody (e.g. the operator's or customer's default), a user stores a
value only where it differs from it. Since 9.0 the shared default can also
come from the caller, e.g. a settings catalog with defaults in code (see
[A default from the caller](#a-default-from-the-caller)).

## Inject the resolving registry

`ResolvingRegistryInterface` extends `RegistryInterface` and is aliased to the
configured registry (Doctrine or Redis), so it autowires the same service:

```php
use jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface;

public function __construct(private readonly ResolvingRegistryInterface $registry) {}
```

## Resolve one value

```php
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;

$resolved = $this->registry->registryResolve($userId, 'ui', 'theme', 's');

$resolved->value;        // the effective value, decoded like registryRead() does
$resolved->source;       // RegistryValueSource::USER | USER_ZERO | DEFAULTS_FILE | NONE
$resolved->raw;          // stored form of the effective value (null for DEFAULTS_FILE / NONE)
$resolved->userRaw;      // stored form of the user's own value, or null
$resolved->userZeroRaw;  // stored form of user 0's value, or null
```

The order is the one of `registryRead()`: the user's value, else user 0's
value, else the [defaults file](01-install.md#create-the-default-keyname-values),
else none. Which one wins depends on whether a value is **stored**, not on what
it decodes to. For user 0 itself, its own row is reported as `USER` (and both
raw fields hold it).

| `source` | meaning |
|---|---|
| `USER` | the user has an own value |
| `USER_ZERO` | the user has none; user 0's value (the shared default) applies |
| `DEFAULTS_FILE` | neither has one; the defaults file's value applies |
| `NONE` | no value anywhere (`value` is `null`) |
| `CALLER_DEFAULT` | neither has one; the caller's default applies (only from the [`*Default()` methods](#a-default-from-the-caller)) |

Both raw values come back in the same round trip, so a settings page can show
"your value" next to "the default" without a second query.

## Resolve many values in one query

```php
$settings = $this->registry->registryResolveMany($userId, [
    'theme'   => ['ui', 'theme', 's'],
    'columns' => ['grid', 'columns', 'a'],
    'compact' => ['ui', 'compact', 'b'],
]);

$settings['theme']->value;
```

The result keeps the keys and the order of the request. The Doctrine engine
reads all entries in **one** SQL query (`UNION ALL` of one indexed lookup
`userid IN (:user, 0)` per entry; a request with more than 500 entries is split
into one query per 500). The Redis engine reads them in one Lua script.

## JSON objects stay objects

Type `a` decodes JSON into associative arrays, so the JSON object `{}` and the
JSON list `[]` both come back as an empty array. That stays as it is. Pass
`json_objects: true` to get JSON objects as `\stdClass`:

```php
$this->registry->registryWrite(0, 'grid', 'columns', 'a', ['filters' => new \stdClass(), 'order' => []]);

$columns = $this->registry->registryResolve($userId, 'grid', 'columns', 'a', json_objects: true)->value;
// $columns is a \stdClass; $columns->filters is a \stdClass, $columns->order is []
json_encode($columns); // {"filters":{},"order":[]}
```

To store an empty object, write `new \stdClass()` (an empty PHP array is stored
as `[]`). The option affects type `a` only.

## Writing: the clean-up compares the stored form

`registryWrite()` for a user other than 0 does not store a value that equals
the shared default (user 0's value, else the defaults file's value); it deletes
the user's own value instead, so the user follows the default again. Since 8.4
"equal" means: **the same stored string** (`ValueCodec::encode()`), with the
same type.

| user 0 | user writes | type | result |
|---|---|---|---|
| `true` | `'1'` | `b` | equal (both stored as `1`): user's value removed |
| `1.0` | `1` | `f` | equal (both `1`): removed |
| `{}` | `[]` | `a` | different: stored |
| `false` | `'0'` | `b` | different (empty string vs `0`): stored |
| `{"a":1,"b":2}` | `{"b":2,"a":1}` | `a` | different (key order): stored |

`registryWrite()` returns `false` only when the value equals the default and
the user had no own value (nothing changed), as before.

### Atomic, without flushing

- **Doctrine**: the write is a DBAL upsert on the unique index
  (`ON CONFLICT (userid, registrykey, name) DO UPDATE` on PostgreSQL and SQLite,
  `ON DUPLICATE KEY UPDATE` on MySQL / MariaDB; other platforms: `UPDATE`, then
  `INSERT` if nothing matched). Comparison and write run in one transaction that
  reads user 0's value with a shared lock (`FOR SHARE` / `LOCK IN SHARE MODE`);
  inside an open transaction of the application it runs in a savepoint. The
  EntityManager is **not** flushed: pending changes of other entities stay
  pending. `registryDelete()`, `systemWrite()` and `systemDelete()` work the
  same way. A managed registry or system entity of the written entry is detached,
  so the next read in the same request loads the stored state.
- **Redis**: comparison and write run as one Lua script (`EVAL` via
  phpredis' `rawCommand()`). With `RedisCluster` (the user's and user 0's
  hashes lie in different slots) the same steps run one by one: same result,
  not atomic.

## A default from the caller

A settings catalog often keeps its defaults in code, not in the defaults
file. Since 9.0 the caller can pass that default along. The `*Default()`
methods use it **in place of the defaults file**: the shared default is user
0's value, else the caller's default. The defaults file is not consulted.

```php
// a user other than 0 picks the theme the catalog has as default:
$this->registry->registryWriteDefault($userId, 'ui', 'theme', 's', 'light', default: 'light');
// nothing is stored (or the user's own value is deleted), atomically

$resolved = $this->registry->registryResolveDefault($userId, 'ui', 'theme', 's', default: 'light');
$resolved->source; // RegistryValueSource::CALLER_DEFAULT (no value of the user or of user 0)
$resolved->value;  // 'light'
$resolved->raw;    // 'light' (the stored form of the default)
```

The caller's default behaves exactly as if user 0 had stored it:

- **Write:** `registryWriteDefault()` compares the stored form
  (`ValueCodec::encode()`) with user 0's value, else with the default's stored
  form. The step is atomic like `registryWrite()`: in one transaction with a
  shared lock on user 0's row (Doctrine), or in one Lua script (Redis). For
  user 0 itself the value is always stored and the default is ignored. The
  return value is the one of `registryWrite()`.
- **Resolve:** `value` is the default's stored form, decoded. Whether a value
  was stored or cleaned up, the reader gets the same value. A default
  `'1'` for a `b` key resolves to `true`, `1` for an `f` key to `1.0`, a
  `DateTimeInterface` for `d` / `t` to its timestamp, and with `json_objects`
  an object stays a `\stdClass`.
- **`null` is a real default.** It is stored as the empty string, like
  `registryWrite(…, null)` stores it. So a value with the stored form `''`
  equals it: `null` and `''`, and `false` for a `b` key. It resolves to that
  stored form decoded: `''` for `s`, `0` for `i`, `false` for `b`. To resolve
  without a caller's default, use `registryResolve()` / `registryResolveMany()`.

In `registryResolveManyDefault()` the default is an optional **fourth element**
per entry. An entry that has one resolves with it, `null` included. An entry
without one resolves like in `registryResolveMany()`, with the defaults file.
So entries with and without a default in code go into one query:

```php
$settings = $this->registry->registryResolveManyDefault($userId, [
    'theme'   => ['ui', 'theme', 's', 'light'],   // caller's default
    'printer' => ['ui', 'printer', 's', null],    // caller's default null
    'legacy'  => ['app', 'legacy', 'i'],          // defaults file, as before
]);
```

## The codec

`jonasarts\Bundle\RegistryBundle\Value\ValueCodec` is the one place that turns a
PHP value into its stored string (`encode()`) and back (`decode()`). Use it to
compare a value with a stored one exactly as the registry does.

## For engine authors

The built-in engines implement `Engine\AtomicRegistryEngineInterface`
(`registryReadRaw()`, `registryWriteRaw()`). A custom engine that implements
only `RegistryEngineInterface` keeps working: the registry then runs the same
steps through the plain methods (two reads per entry, not atomic).

[Return to the index.](index.md)
