# Resolving values: shared defaults, origin, stored form and listing

Since 8.4 the registry can tell **where** a value comes from and **how** it is
stored, and it writes a user's value and its clean-up in one atomic step. This
is meant for per-user settings with a shared default: user 0 holds the default
for everybody (e.g. the operator's or customer's default), a user stores a
value only where it differs from it. Since 9.0 the shared default can also
come from the caller, e.g. a settings catalog with defaults in code (see
[A default from the caller](#a-default-from-the-caller)). Since 9.1 it can
also list the names a user (or the system scope) has stored under a key (see
[List a user's own names](#list-a-users-own-names)).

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

## List a user's own names

An overview of a user's own settings needs to know which names the user has
stored, e.g. for keys built like `display.<node_id>.<field_id>`. Since 9.1
`ListingRegistryInterface` lists them. It extends `ResolvingRegistryInterface`
and is aliased to the configured registry (Doctrine or Redis) like it, so one
type-hint gives resolving, writing and listing:

```php
use jonasarts\Bundle\RegistryBundle\Registry\ListingRegistryInterface;

public function __construct(private readonly ListingRegistryInterface $registry) {}

$this->registry->registryWrite($userId, 'display', '12.34', 's', 'wide');
$this->registry->registryWrite($userId, 'display', '12.4', 'i', 3);

$this->registry->registryNames($userId, 'display'); // ['12.34', '12.4']
```

`registryNames(int $user_id, string $key): list<string>` returns the names of
the values **stored for exactly this user** under exactly this key:

- **No fallback.** User 0's values, the defaults file and the system scope do
  not count. A user who follows the shared default everywhere has no names.
  User 0 is an ordinary caller and gets its own names.
- **Stored means present.** A value stored as `''` is listed. A value that the
  clean-up of `registryWrite()` removed (it equalled the shared default) is not.
- **Names only, each once.** The Redis engine keeps one hash field per name
  and type, so a name can be stored with two types there; it is listed once.
  The type of a name is the one your code reads it with.
- **Sorted by byte order** (`strcmp`, like `sort($names, SORT_STRING)`), the
  same with every engine: `'10'` before `'9'`, `'B'` before `'a'`.
- **The key matches like it does for `registryRead()`**, exactly and not as a
  prefix: `'display'` does not list the names of `'display.x'`. With the
  Doctrine engine the database collation decides, so with MariaDB's default
  collation `'Display'` and `'display'` are the same key, as they are for
  `registryRead()`.
- A key with no stored value gives `[]`.

How the engines list:

- **Doctrine**: one query, `SELECT name FROM registry WHERE userid = ? AND
  registrykey = ?`, through DBAL (no hydration, nothing flushed). It is an
  index lookup on the unique index `(userid, registrykey, name)`; `userid` is
  bound as a 64-bit integer.
- **Redis**: one `HKEYS` on the user's hash of the key, with the type suffix cut
  off: never `KEYS` or `SCAN`, so it also works on `RedisCluster`. A client
  without `hKeys()` reads the field names with `HGETALL`.

### The system scope: `systemNames()`

`systemNames(string $key): list<string>` lists the names of the **system**
values stored under a key, by the same rules: no user values (not even user
0's), no defaults file, sorted by byte order, each name once, `[]` for a key
without system values. The key matches like it does for `systemRead()`.

```php
$this->registry->systemWrite('mail', 'host', 's', 'smtp.example.org');
$this->registry->systemWrite('mail', 'port', 'i', 587);

$this->registry->systemNames('mail'); // ['host', 'port']
```

Doctrine reads it with one query on the unique index `(systemkey, name)`
(`SELECT name FROM system WHERE systemkey = ?`), Redis with one `HKEYS` on the
system hash of the key.

### Interfaces

`DoctrineRegistryInterface` and `RedisRegistryInterface` do not extend
`ListingRegistryInterface` in 9.x (that would break classes of your own that
implement them). Type-hint and mock `ListingRegistryInterface` to list names.

## The codec

`jonasarts\Bundle\RegistryBundle\Value\ValueCodec` is the one place that turns a
PHP value into its stored string (`encode()`) and back (`decode()`). Use it to
compare a value with a stored one exactly as the registry does.

## For engine authors

The built-in engines implement `Engine\AtomicRegistryEngineInterface`
(`registryReadRaw()`, `registryWriteRaw()`). A custom engine that implements
only `RegistryEngineInterface` keeps working: the registry then runs the same
steps through the plain methods (two reads per entry, not atomic).

Likewise they implement `Engine\ListingRegistryEngineInterface`
(`registryNames()`, `systemNames()`; they may return the names in any order and
with duplicates, the registry sorts them and removes duplicates). Without it,
the registry takes the names from `registryAll()` (the entries that implement
`Entity\RegistryKeyInterface` and match user and key exactly) resp.
`systemAll()` (the `Entity\SystemKeyInterface` entries of the key). That gives
the same result but loads every stored value, so implement the interface in an
engine that holds many values.

[Return to the index.](index.md)
