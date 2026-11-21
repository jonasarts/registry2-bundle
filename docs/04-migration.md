# Database migrations

Schema changes of the Doctrine engine, newest first. Every application that uses
the Doctrine engine (`registry.engine: doctrine`, the default) must migrate its
schema when upgrading across one of these releases. The Redis engine has no
schema and is not affected.

> Table names: the registry table is `registry`; the system table is a reserved
> word and is quoted — `` `system` `` on MariaDB/MySQL, `"system"` on PostgreSQL.

## 8.1: `registry.userid` becomes `BIGINT`

User ids may span the full positive 64-bit range (`0 … 2^63−1`), e.g. when an
application derives integer ids from UUIDs. The `userid` column was mapped as
`integer` (32 bit), which breaks for every id `>= 2^31`:

- **PostgreSQL**: every access fails with `value "…" is out of range for type
  integer` (SQLSTATE 22003).
- **MariaDB/MySQL, strict mode**: every insert fails with error 1264 (`Out of
  range value for column 'userid'`); stored values are never found.
- **MariaDB/MySQL, non-strict mode**: the id is silently clamped to
  `2147483647`, all such users share one row and the second one hits
  `uix_userid_key_name` (error 1062).

The column is now mapped as:

```php
#[ORM\Column(name: 'userid', type: 'bigint')]
private int $user_id;
```

The PHP API is unchanged (`int $user_id`). Existing data stays valid; the unique
index `uix_userid_key_name` is kept. The table is rebuilt by the `ALTER`, which
is uncritical at the usual registry size.

### PostgreSQL

```sql
ALTER TABLE registry ALTER COLUMN userid TYPE BIGINT;
```

### MariaDB / MySQL

```sql
ALTER TABLE registry MODIFY userid BIGINT NOT NULL;
```

### Doctrine migration (doctrine/migrations)

`bin/console doctrine:migrations:diff` generates exactly this change, or use:

```php
public function up(Schema $schema): void
{
    $schema->getTable('registry')->getColumn('userid')->setType(Type::getType(Types::BIGINT));
}

public function down(Schema $schema): void
{
    // only safe while no stored user id exceeds 2147483647
    $schema->getTable('registry')->getColumn('userid')->setType(Type::getType(Types::INTEGER));
}
```

(with `use Doctrine\DBAL\Types\Type;` and `use Doctrine\DBAL\Types\Types;`).

After migrating, `bin/console doctrine:schema:validate` reports the mapping and
the database in sync.

## 8.0: `value` becomes `NOT NULL DEFAULT ''`

Up to and including the previous release, the `value` column of the `registry`
and `system` tables was mapped as `nullable: true`, while the PHP property was a
non-nullable `string`. A `NULL` value read from the database therefore produced a
`TypeError`. As of this release the column is mapped as:

```php
#[ORM\Column(name: 'value', type: 'text', nullable: false, options: ['default' => ''])]
private string $value = '';
```

Values are always persisted as strings; the empty string is used instead of
`NULL`. Existing schemas must be migrated.

> The unique constraints `uix_userid_key_name` (registry) and `uix_key_name`
> (system) are unaffected by this change.

### PostgreSQL (18)

```sql
-- registry
UPDATE registry SET value = '' WHERE value IS NULL;
ALTER TABLE registry ALTER COLUMN value SET DEFAULT '';
ALTER TABLE registry ALTER COLUMN value SET NOT NULL;

-- system (reserved word -> double-quoted)
UPDATE "system" SET value = '' WHERE value IS NULL;
ALTER TABLE "system" ALTER COLUMN value SET DEFAULT '';
ALTER TABLE "system" ALTER COLUMN value SET NOT NULL;
```

### MariaDB / MySQL

```sql
-- registry
UPDATE registry SET value = '' WHERE value IS NULL;
ALTER TABLE registry MODIFY value LONGTEXT NOT NULL DEFAULT '';

-- system (reserved word -> backtick-quoted)
UPDATE `system` SET value = '' WHERE value IS NULL;
ALTER TABLE `system` MODIFY value LONGTEXT NOT NULL DEFAULT '';
```

### Doctrine migration (doctrine/migrations)

If your application uses `doctrine/migrations`, generate a migration with
`bin/console doctrine:migrations:diff` after upgrading the bundle, or copy the
template below. It is written platform-agnostically by delegating the column
change to the connected platform; only the data backfill is issued as raw SQL.

```php
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class VersionRegistryValueNotNull extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'registry/system: value NOT NULL DEFAULT ""';
    }

    public function up(Schema $schema): void
    {
        $system = $this->connection->getDatabasePlatform()->quoteIdentifier('system');

        // backfill existing NULLs before tightening the constraint
        $this->addSql("UPDATE registry SET value = '' WHERE value IS NULL");
        $this->addSql("UPDATE {$system} SET value = '' WHERE value IS NULL");

        $registry = $schema->getTable('registry');
        $registry->getColumn('value')->setNotnull(true)->setDefault('');

        $system = $schema->getTable('system');
        $system->getColumn('value')->setNotnull(true)->setDefault('');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('registry')->getColumn('value')->setNotnull(false)->setDefault(null);
        $schema->getTable('system')->getColumn('value')->setNotnull(false)->setDefault(null);
    }
}
```
