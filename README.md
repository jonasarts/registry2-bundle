# registry2-bundle

A key-value data store for Symfony, persisted by the Doctrine entity manager
(default) or, optionally, a Redis store. The Redis engine uses the phpredis
extension (a native `\Redis` service, e.g. from
[SncRedisBundle](https://github.com/snc/SncRedisBundle)) and has no hard
dependency on a bundle that provides it.

[![Latest Stable Version](https://poser.pugx.org/jonasarts/registry2-bundle/v)](https://packagist.org/packages/jonasarts/registry2-bundle)
[![Total Downloads](https://poser.pugx.org/jonasarts/registry2-bundle/downloads)](https://packagist.org/packages/jonasarts/registry2-bundle)
[![License](https://poser.pugx.org/jonasarts/registry2-bundle/license)](https://packagist.org/packages/jonasarts/registry2-bundle)
[![CI](https://github.com/jonasarts/registry2-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/jonasarts/registry2-bundle/actions/workflows/ci.yml)

Requires PHP 8.3+ and Symfony `^7.4 || ^8.0`.

## Installation

All installation instructions are in the [documentation](docs/index.md).

## Documentation

* [Documentation index](docs/index.md)
* [Upgrade from 8.x to 9.0](UPGRADE-9.0.md)
* [Upgrade from 7.x to 8.0](UPGRADE-8.0.md)
* [Change log](CHANGELOG.md)

## License

This bundle is released under the MIT license. See [LICENSE](LICENSE).
