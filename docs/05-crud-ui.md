# Built-in CRUD UI (optional, default off)

The bundle ships optional `RegistryController` and `SystemController` providing a
minimal CRUD interface for registry/system keys. It is **disabled by default**:
the controllers are not registered as services unless you enable them, so even if
their routes are imported they cannot be instantiated.

## Enabling

```yaml
# config/packages/registry.yaml
registry:
    ui:
        enabled: true
        base_template: base.html.twig      # layout the bundle templates extend
        role: ROLE_REGISTRY_ADMIN          # role required to access the UI
```

Requires `symfony/form`, `symfony/twig-bundle` and `symfony/security-csrf`.

## Importing the routes

Import the controller routes **only when the UI is enabled**:

```yaml
# config/routes/registry.yaml
registry_bundle:
    resource: '@RegistryBundle/src/Controller/'
    type: attribute
```

Routes exposed: `registry_index`, `registry_new`, `registry_edit`,
`registry_delete`, and the `system_*` equivalents.

## Security model

- **Authorization.** Every action calls `denyAccessUnlessGranted()` with the
  configured `ui.role`. Configure your security so that role is only granted to
  trusted administrators.
- **Delete is POST + CSRF only.** The `*_delete` routes accept `POST` exclusively
  and validate a CSRF token (`registry_delete` / `system_delete`). The list views
  render a small POST form per row instead of a delete link.
- **No raw entity deserialization.** `edit`/`delete` identify a key through
  discrete, validated parameters (`user_id`, `key`, `name`, `type`) rather than a
  client-supplied serialized entity. Unknown/invalid references yield 404.

## Validation

- The user id is required and must be `>= 0`.
- A name must not contain `:` or the configured `registry.globals.delimiter`
  (see [configuration](02-configuration.md#names-and-the-delimiter)); a key may.
- The value must match the type, i.e. read back as that type:

  | Type | Accepted values |
  |------|-----------------|
  | Integer (`i`) | an integer literal in the 64-bit range (`42`, `-5`; not `1.5` or `1e3`) |
  | Float (`f`) | any number (`1.5`, `-2`, `1e3`) |
  | Boolean (`b`) | `1` (true), `0` or empty (false) |
  | Date/Time (`d`, `t`) | a unix timestamp or anything `strtotime()` understands (`2026-11-29`, `12:30:00`) |
  | Array (`a`) | a JSON array or object (`[1, 2]`, `{"a": 1}`) |
  | String (`s`) | anything, including empty |

  An empty value is stored as an empty string (this is also how boolean
  `false` is stored).

Invalid submissions re-render the form with the errors (HTTP 422); nothing is
written.

## Customizing the layout

The templates extend `ui.base_template`. Provide a layout that defines the
`title` and `body` blocks, e.g.:

```twig
{# templates/base.html.twig #}
<!DOCTYPE html>
<html>
    <head><title>{% block title %}{% endblock %}</title></head>
    <body>{% block body %}{% endblock %}</body>
</html>
```
