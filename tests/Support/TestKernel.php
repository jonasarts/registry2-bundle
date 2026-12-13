<?php

declare(strict_types=1);

/*
 * This file is part of the jonasarts/registry2-bundle package.
 *
 * (c) Jonas Hauser <symfony@jonasarts.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace jonasarts\Bundle\RegistryBundle\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use jonasarts\Bundle\RegistryBundle\RegistryBundle;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Test kernel for the bundle wiring.
 *
 * Scenario options (see BundleKernelTestCase):
 *  - engine: 'doctrine' (default; DoctrineBundle on in-memory SQLite) or 'redis'
 *    (an in-memory fake client registered as `test.redis_client`)
 *  - ui: true to enable the CRUD controllers (adds Twig, Security, forms, CSRF
 *    and the attribute routes)
 *  - delimiter: `registry.globals.delimiter` (default ':')
 *  - form_csrf: false to disable CSRF protection for forms application-wide
 *    (`framework.form.csrf_protection`; CSRF itself stays on for the UI)
 *  - csrf_default_off: true to register a form type extension that sets the
 *    `csrf_protection` default of every form to false (form CSRF support stays
 *    installed)
 *
 * `test.registry_consumer` stands in for an application service that gets
 * RegistryInterface through autowiring.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public const string ADMIN_ROLE = 'ROLE_REGISTRY_ADMIN';

    /** @var array{engine: 'doctrine'|'redis', ui: bool, delimiter: string, form_csrf: bool, csrf_default_off: bool} */
    private readonly array $scenario;

    /**
     * @param array{engine?: 'doctrine'|'redis', ui?: bool, delimiter?: string, form_csrf?: bool, csrf_default_off?: bool} $scenario
     */
    public function __construct(string $environment, bool $debug, array $scenario = [])
    {
        $this->scenario = [
            'engine' => $scenario['engine'] ?? 'doctrine',
            'ui' => $scenario['ui'] ?? false,
            'delimiter' => $scenario['delimiter'] ?? ':',
            'form_csrf' => $scenario['form_csrf'] ?? true,
            'csrf_default_off' => $scenario['csrf_default_off'] ?? false,
        ];

        parent::__construct($environment, $debug);
    }

    #[Override]
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();

        if ('doctrine' === $this->scenario['engine']) {
            yield new DoctrineBundle();
        }

        if ($this->scenario['ui']) {
            yield new TwigBundle();
            yield new SecurityBundle();
        }

        yield new RegistryBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $ui = $this->scenario['ui'];

        $container->extension('framework', [
            'secret' => 'registry-test',
            'test' => true,
            'http_method_override' => false,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            'session' => $ui ? ['storage_factory_id' => 'session.storage.factory.mock_file'] : false,
            'csrf_protection' => $ui,
            'form' => $ui ? ['enabled' => true, 'csrf_protection' => ['enabled' => $this->scenario['form_csrf']]] : ['enabled' => false],
            'validation' => ['enabled' => true],
        ]);

        if ('doctrine' === $this->scenario['engine']) {
            $container->extension('doctrine', [
                'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
                // As in an application with the Symfony recipe: the bundle's
                // entities must be picked up by auto-mapping, without any
                // explicit mapping configuration.
                'orm' => ['auto_mapping' => true],
            ]);
        } else {
            $container->services()
                ->set('test.redis_client', InMemoryRedisClient::class)
                ->public();
        }

        if ($this->scenario['csrf_default_off']) {
            // After FrameworkBundle's CSRF extension (priority 0), so its
            // default wins, as an application's own extension would.
            $container->services()
                ->set('test.csrf_default_off', CsrfDefaultOffTypeExtension::class)
                ->tag('form.type_extension', ['priority' => -10]);
        }

        // An application service that type-hints RegistryInterface (autowiring).
        $container->services()
            ->set('test.registry_consumer', RegistryConsumer::class)
            ->autowire()
            ->public();

        $container->extension('registry', [
            'engine' => $this->scenario['engine'],
            'globals' => [
                // The defaults file uses the configured delimiter in its paths.
                'default_values' => __DIR__.'/../fixtures/registry_defaults'
                    .(':' === $this->scenario['delimiter'] ? '' : '_'.bin2hex($this->scenario['delimiter'])).'.yaml',
                'delimiter' => $this->scenario['delimiter'],
            ],
            'redis' => ['client_service' => 'test.redis_client'],
            'ui' => [
                'enabled' => $ui,
                'base_template' => 'base.html.twig',
                'role' => self::ADMIN_ROLE,
            ],
        ]);

        if ($ui) {
            $container->extension('twig', [
                'default_path' => __DIR__.'/../fixtures/templates',
                // No compiled-template cache: Twig's freshness check compares
                // mtimes, so a template restored with an older mtime (git
                // checkout/stash, a reverted mutation) would stay stale.
                'cache' => false,
            ]);
            $container->extension('security', [
                'password_hashers' => [\Symfony\Component\Security\Core\User\InMemoryUser::class => 'plaintext'],
                'providers' => ['users' => ['memory' => ['users' => [
                    'admin' => ['password' => 'admin', 'roles' => [self::ADMIN_ROLE]],
                    'user' => ['password' => 'user', 'roles' => ['ROLE_USER']],
                ]]]],
                'firewalls' => ['main' => ['http_basic' => true, 'provider' => 'users']],
            ]);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->scenario['ui']) {
            // Exactly the import documented in docs/01-install.md and
            // docs/05-crud-ui.md (the bundle path is the package root).
            $routes->import('@RegistryBundle/src/Controller/', 'attribute');
        }
    }

    /**
     * Keep the kernel's project (and thus config) dir out of the bundle root: in
     * debug mode FrameworkBundle dumps `<project>/config/reference.php`, which
     * would otherwise land in this repo's `config/` and ship with the dist.
     */
    #[Override]
    public function getProjectDir(): string
    {
        return $this->tempDir();
    }

    #[Override]
    public function getCacheDir(): string
    {
        return $this->tempDir().'/cache/'.$this->environment;
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->tempDir().'/logs';
    }

    /**
     * Temp dir unique per checkout, PHP version, installed dependency set and
     * scenario. The compiled container is not invalidated when vendor/ changes,
     * so a shared dir lets one checkout load a container compiled by another
     * (other PHP or Symfony version) and fail with missing classes.
     */
    private function tempDir(): string
    {
        $root = \dirname(__DIR__, 2);
        $installed = $root.'/vendor/composer/installed.json';
        $key = hash('xxh128', $root.'|'.\PHP_VERSION.'|'.(is_file($installed) ? (string) filemtime($installed) : ''));

        $scenario = $this->scenario['engine']
            .($this->scenario['ui'] ? '-ui' : '')
            .(':' === $this->scenario['delimiter'] ? '' : '-'.bin2hex($this->scenario['delimiter']))
            .($this->scenario['form_csrf'] ? '' : '-no-form-csrf')
            .($this->scenario['csrf_default_off'] ? '-csrf-default-off' : '');

        return sys_get_temp_dir().'/registry2-bundle/'.$key.'/'.$scenario;
    }
}
