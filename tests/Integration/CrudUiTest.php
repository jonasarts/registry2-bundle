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

namespace jonasarts\Bundle\RegistryBundle\Tests\Integration;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\LogicException;
use jonasarts\Bundle\RegistryBundle\Form\Type\RegistryType;
use jonasarts\Bundle\RegistryBundle\Form\Type\SystemType;
use jonasarts\Bundle\RegistryBundle\Tests\Support\BundleKernelTestCase;
use jonasarts\Bundle\RegistryBundle\Tests\Support\InMemoryRedisClient;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Throwable;

/**
 * Stage 2: the optional CRUD UI end to end (routes, controllers, forms, Twig
 * templates, security, CSRF) with `registry.ui.enabled: true`.
 */
final class CrudUiTest extends BundleKernelTestCase
{
    /**
     * Every UI route with a request that would succeed for the admin.
     *
     * @var list<array{string, string, array<string, string>}>
     */
    private const array ROUTES = [
        ['GET', '/registry/', []],
        ['GET', '/registry/new', []],
        ['GET', '/registry/edit?user_id=1&key=app&name=theme&type=s', []],
        ['POST', '/registry/delete', ['user_id' => '1', 'key' => 'app', 'name' => 'theme', 'type' => 's']],
        ['GET', '/system/', []],
        ['GET', '/system/new', []],
        ['GET', '/system/edit?key=app&name=version&type=s', []],
        ['POST', '/system/delete', ['key' => 'app', 'name' => 'version', 'type' => 's']],
    ];

    /**
     * @param 'admin'|'user'|null $username       a user of TestKernel's in-memory provider
     *                                            (admin has the configured UI role, user only ROLE_USER)
     * @param 'doctrine'|'redis'  $engine
     * @param non-empty-string    $delimiter      registry.globals.delimiter
     * @param bool                $formCsrf       framework.form.csrf_protection
     * @param bool                $csrfDefaultOff a form type extension turns the csrf_protection default off
     */
    private function client(?string $username = 'admin', string $engine = 'doctrine', string $delimiter = ':', bool $formCsrf = true, bool $csrfDefaultOff = false): KernelBrowser
    {
        $client = self::createClient(['scenario' => ['ui' => true, 'engine' => $engine, 'delimiter' => $delimiter, 'form_csrf' => $formCsrf, 'csrf_default_off' => $csrfDefaultOff]]);
        // Keep the kernel (and its in-memory SQLite database or fake redis) across requests.
        $client->disableReboot();
        if ('doctrine' === $engine) {
            self::createSchema();
        }

        if (null !== $username) {
            // The firewall reloads the user from the provider on every request,
            // so the name must exist there.
            $roles = 'admin' === $username ? [TestKernel::ADMIN_ROLE] : ['ROLE_USER'];
            $client->loginUser(new InMemoryUser($username, $username, $roles));
        }

        return $client;
    }

    public function testAnonymousRequestsMustAuthenticate(): void
    {
        $client = $this->client(null);

        foreach (self::ROUTES as [$method, $uri, $parameters]) {
            $client->request($method, $uri, $parameters);
            $this->assertSame(401, $client->getResponse()->getStatusCode(), $method.' '.$uri);
        }
    }

    public function testUsersWithoutTheConfiguredRoleAreDenied(): void
    {
        $client = $this->client('user');

        foreach (self::ROUTES as [$method, $uri, $parameters]) {
            $client->request($method, $uri, $parameters);
            $this->assertSame(403, $client->getResponse()->getStatusCode(), $method.' '.$uri);
        }
    }

    public function testAdminCreatesEditsAndDeletesARegistryKey(): void
    {
        $client = $this->client();
        $registry = self::registry();

        $crawler = $client->request('GET', '/registry/new');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Save')->form([
            'registry[user_id]' => '3',
            'registry[key]' => 'app',
            'registry[name]' => 'color',
            'registry[type]' => RegistryKeyType::STRING->value,
            'registry[value]' => 'blue',
        ]));
        $this->assertResponseRedirects('/registry/');
        $this->assertSame('blue', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));

        $crawler = $client->request('GET', '/registry/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Registry Key List');
        $this->assertStringContainsString('blue', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/registry/edit?user_id=3&key=app&name=color&type=s');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Save')->form();
        $valueField = $form['registry[value]'];
        $this->assertInstanceOf(FormField::class, $valueField);
        $this->assertSame('blue', $valueField->getValue());
        $client->submit($form, ['registry[value]' => 'green']);
        $this->assertResponseRedirects('/registry/');
        $this->assertSame('green', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));

        $crawler = $client->request('GET', '/registry/');
        $client->submit($crawler->selectButton('Delete')->form());
        $this->assertResponseRedirects('/registry/');
        $this->assertFalse($registry->registryExists(3, 'app', 'color', RegistryKeyType::STRING));
    }

    public function testAdminCreatesEditsAndDeletesASystemKey(): void
    {
        $client = $this->client();
        $registry = self::registry();

        $crawler = $client->request('GET', '/system/new');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Save')->form([
            'system[key]' => 'app',
            'system[name]' => 'limit',
            'system[type]' => RegistryKeyType::INTEGER->value,
            'system[value]' => '10',
        ]));
        $this->assertResponseRedirects('/system/');
        $this->assertSame(10, $registry->systemRead('app', 'limit', RegistryKeyType::INTEGER));

        $crawler = $client->request('GET', '/system/edit?key=app&name=limit&type=i');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Save')->form(), ['system[value]' => '20']);
        $this->assertResponseRedirects('/system/');
        $this->assertSame(20, $registry->systemRead('app', 'limit', RegistryKeyType::INTEGER));

        $crawler = $client->request('GET', '/system/');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Delete')->form());
        $this->assertResponseRedirects('/system/');
        $this->assertFalse($registry->systemExists('app', 'limit', RegistryKeyType::INTEGER));
    }

    public function testDeleteRequiresAValidCsrfToken(): void
    {
        $client = $this->client();
        $registry = self::registry();
        $registry->registryWrite(1, 'app', 'theme', RegistryKeyType::STRING, 'x');
        $registry->systemWrite('app', 'version', RegistryKeyType::STRING, 'x');

        foreach ([
            ['/registry/delete', ['user_id' => '1', 'key' => 'app', 'name' => 'theme', 'type' => 's']],
            ['/system/delete', ['key' => 'app', 'name' => 'version', 'type' => 's']],
        ] as [$uri, $parameters]) {
            foreach (['', 'forged'] as $token) {
                $client->request('POST', $uri, $parameters + ['_token' => $token]);
                $this->assertSame(403, $client->getResponse()->getStatusCode(), $uri.' with token "'.$token.'"');
            }
        }

        $this->assertTrue($registry->registryExists(1, 'app', 'theme', RegistryKeyType::STRING));
        $this->assertTrue($registry->systemExists('app', 'version', RegistryKeyType::STRING));
    }

    public function testDeleteAcceptsPostOnly(): void
    {
        $client = $this->client();

        foreach (['/registry/delete', '/system/delete'] as $uri) {
            $client->request('GET', $uri);
            $this->assertSame(405, $client->getResponse()->getStatusCode(), $uri);
        }
    }

    /**
     * The edit form renders the identity fields only for display: a POST that
     * carries a different user id, key or name must still write exactly the key
     * named in the URL, and must not touch the key named in the body.
     */
    public function testEditWritesOnlyTheKeyNamedInTheUrl(): void
    {
        $client = $this->client();
        $registry = self::registry();
        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->registryWrite(99, 'other', 'evil', RegistryKeyType::INTEGER, 7);
        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('other', 'evil', RegistryKeyType::INTEGER, 7);

        $crawler = $client->request('GET', '/registry/edit?user_id=3&key=app&name=color&type=s');
        $token = $crawler->filter('input[name="registry[_token]"]')->attr('value');
        $client->request('POST', '/registry/edit?user_id=3&key=app&name=color&type=s', ['registry' => [
            'user_id' => '99',
            'key' => 'other',
            'name' => 'evil',
            'value' => 'pwn',
            '_token' => $token,
        ]]);
        $this->assertResponseRedirects('/registry/');
        $this->assertSame('pwn', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));
        $this->assertSame(7, $registry->registryRead(99, 'other', 'evil', RegistryKeyType::INTEGER));
        $this->assertFalse($registry->registryExists(99, 'other', 'evil', RegistryKeyType::STRING));

        $crawler = $client->request('GET', '/system/edit?key=app&name=color&type=s');
        $token = $crawler->filter('input[name="system[_token]"]')->attr('value');
        $client->request('POST', '/system/edit?key=app&name=color&type=s', ['system' => [
            'key' => 'other',
            'name' => 'evil',
            'value' => 'pwn',
            '_token' => $token,
        ]]);
        $this->assertResponseRedirects('/system/');
        $this->assertSame('pwn', $registry->systemRead('app', 'color', RegistryKeyType::STRING));
        $this->assertSame(7, $registry->systemRead('other', 'evil', RegistryKeyType::INTEGER));
        $this->assertFalse($registry->systemExists('other', 'evil', RegistryKeyType::STRING));
    }

    /**
     * An empty or negative user id is a form error (re-rendered form, nothing
     * written), not a 500 from setUserId(int).
     */
    public function testNewRejectsAMissingOrNegativeUserId(): void
    {
        $client = $this->client();
        $registry = self::registry();

        foreach ([
            '' => 'This value should not be null.',
            '-1' => 'This value should be either positive or zero.',
        ] as $userId => $error) {
            $userId = (string) $userId;
            $crawler = $client->request('GET', '/registry/new');
            $client->submit($crawler->selectButton('Save')->form([
                'registry[user_id]' => $userId,
                'registry[key]' => 'app',
                'registry[name]' => 'color',
                'registry[type]' => RegistryKeyType::STRING->value,
                'registry[value]' => 'blue',
            ]));
            $this->assertResponseStatusCodeSame(422, 'user_id "'.$userId.'"');
            $this->assertStringContainsString($error, (string) $client->getResponse()->getContent(), 'user_id "'.$userId.'"');
            $this->assertSame([], $registry->registryAll(), 'user_id "'.$userId.'"');
        }
    }

    /**
     * An empty value is a value (an empty string, or boolean false), not a 500
     * from an uninitialized entity property: on new and on edit, for registry
     * and system keys.
     */
    public function testAnEmptyValueIsStoredAsAnEmptyString(): void
    {
        $client = $this->client();
        $registry = self::registry();

        $crawler = $client->request('GET', '/registry/new');
        $client->submit($crawler->selectButton('Save')->form([
            'registry[user_id]' => '3',
            'registry[key]' => 'app',
            'registry[name]' => 'color',
            'registry[type]' => RegistryKeyType::STRING->value,
            'registry[value]' => '',
        ]));
        $this->assertResponseRedirects('/registry/');
        $this->assertSame('', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));

        $crawler = $client->request('GET', '/system/new');
        $client->submit($crawler->selectButton('Save')->form([
            'system[key]' => 'app',
            'system[name]' => 'color',
            'system[type]' => RegistryKeyType::STRING->value,
            'system[value]' => '',
        ]));
        $this->assertResponseRedirects('/system/');
        $this->assertSame('', $registry->systemRead('app', 'color', RegistryKeyType::STRING));

        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $crawler = $client->request('GET', '/registry/edit?user_id=3&key=app&name=color&type=s');
        $client->submit($crawler->selectButton('Save')->form(), ['registry[value]' => '']);
        $this->assertResponseRedirects('/registry/');
        $this->assertSame('', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));

        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');
        $crawler = $client->request('GET', '/system/edit?key=app&name=color&type=s');
        $client->submit($crawler->selectButton('Save')->form(), ['system[value]' => '']);
        $this->assertResponseRedirects('/system/');
        $this->assertSame('', $registry->systemRead('app', 'color', RegistryKeyType::STRING));
    }

    /**
     * A malformed key reference is 404 on GET and on POST (with a valid CSRF
     * token, so the form itself would accept the submission), and the POST
     * writes nothing.
     */
    public function testInvalidKeyReferencesAreNotFound(): void
    {
        $client = $this->client();
        $registry = self::registry();
        $registry->registryWrite(1, 'app', 'theme', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('app', 'version', RegistryKeyType::STRING, 'blue');

        $crawler = $client->request('GET', '/registry/edit?user_id=1&key=app&name=theme&type=s');
        $tokens = ['registry' => $crawler->filter('input[name="registry[_token]"]')->attr('value')];
        $crawler = $client->request('GET', '/system/edit?key=app&name=version&type=s');
        $tokens['system'] = $crawler->filter('input[name="system[_token]"]')->attr('value');

        foreach ([
            ['/registry/edit', 'registry'],
            ['/registry/edit?user_id=1&key=app&name=theme&type=zz', 'registry'],
            ['/registry/edit?user_id=1&key=&name=theme&type=s', 'registry'],
            ['/system/edit?key=app&name=&type=s', 'system'],
            ['/system/edit?key=app&name=version&type=zz', 'system'],
        ] as [$uri, $form]) {
            $client->request('GET', $uri);
            $this->assertSame(404, $client->getResponse()->getStatusCode(), 'GET '.$uri);

            $client->request('POST', $uri, [$form => ['value' => 'changed', '_token' => $tokens[$form]]]);
            $this->assertSame(404, $client->getResponse()->getStatusCode(), 'POST '.$uri);
        }

        $this->assertCount(1, $registry->registryAll());
        $this->assertSame('blue', $registry->registryRead(1, 'app', 'theme', RegistryKeyType::STRING));
        $this->assertCount(1, $registry->systemAll());
        $this->assertSame('blue', $registry->systemRead('app', 'version', RegistryKeyType::STRING));
    }

    /**
     * A well-formed reference to a key that does not exist is 404 on GET and
     * POST, and the POST creates nothing. Each reference differs from an
     * existing key in exactly one identity component.
     */
    public function testEditOfAnUnknownKeyIsNotFound(): void
    {
        $client = $this->client();
        $registry = self::registry();
        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');

        $crawler = $client->request('GET', '/registry/edit?user_id=3&key=app&name=color&type=s');
        $registryToken = $crawler->filter('input[name="registry[_token]"]')->attr('value');
        $crawler = $client->request('GET', '/system/edit?key=app&name=color&type=s');
        $systemToken = $crawler->filter('input[name="system[_token]"]')->attr('value');

        $unknown = [
            ['/registry/edit?user_id=4&key=app&name=color&type=s', 'registry', $registryToken],
            ['/registry/edit?user_id=3&key=ap&name=color&type=s', 'registry', $registryToken],
            ['/registry/edit?user_id=3&key=app&name=colour&type=s', 'registry', $registryToken],
            ['/registry/edit?user_id=3&key=app&name=color&type=i', 'registry', $registryToken],
            ['/system/edit?key=ap&name=color&type=s', 'system', $systemToken],
            ['/system/edit?key=app&name=colour&type=s', 'system', $systemToken],
            ['/system/edit?key=app&name=color&type=i', 'system', $systemToken],
        ];

        foreach ($unknown as [$uri, $form, $token]) {
            $client->request('GET', $uri);
            $this->assertSame(404, $client->getResponse()->getStatusCode(), 'GET '.$uri);

            $client->request('POST', $uri, [$form => ['value' => '5', '_token' => $token]]);
            $this->assertSame(404, $client->getResponse()->getStatusCode(), 'POST '.$uri);
        }

        $this->assertCount(1, $registry->registryAll());
        $this->assertSame('blue', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));
        $this->assertCount(1, $registry->systemAll());
        $this->assertSame('blue', $registry->systemRead('app', 'color', RegistryKeyType::STRING));
    }

    /**
     * The UI applies the registry's name rule: a name containing the configured
     * delimiter is a form error on new (422, nothing written), any other name
     * (including one with ':' when another delimiter is configured) is saved;
     * a key may contain the delimiter. Swept over delimiters and engines, for
     * registry and system keys.
     */
    public function testNewRejectsOnlyANameContainingTheConfiguredDelimiter(): void
    {
        foreach ([':', '|', '::'] as $delimiter) {
            foreach (['doctrine', 'redis'] as $engine) {
                self::ensureKernelShutdown();
                $client = $this->client('admin', $engine, $delimiter);
                $registry = self::registry();

                $names = BundleWiringTest::nameCandidates($delimiter);
                foreach ($names as $name) {
                    $context = sprintf('engine %s, delimiter "%s", name "%s"', $engine, $delimiter, $name);
                    $rejected = str_contains($name, $delimiter);

                    $crawler = $client->request('GET', '/registry/new');
                    $client->submit($crawler->selectButton('Save')->form([
                        'registry[user_id]' => '3',
                        'registry[key]' => 'app',
                        'registry[name]' => $name,
                        'registry[type]' => RegistryKeyType::STRING->value,
                        'registry[value]' => 'x',
                    ]));
                    $this->assertNameRuleResponse($client, $rejected, $delimiter, '/registry/', 'registry: '.$context);
                    $this->assertSame($rejected ? false : 'x', $registry->registryRead(3, 'app', $name, RegistryKeyType::STRING) ?? false, 'registry: '.$context);

                    $crawler = $client->request('GET', '/system/new');
                    $client->submit($crawler->selectButton('Save')->form([
                        'system[key]' => 'app',
                        'system[name]' => $name,
                        'system[type]' => RegistryKeyType::STRING->value,
                        'system[value]' => 'x',
                    ]));
                    $this->assertNameRuleResponse($client, $rejected, $delimiter, '/system/', 'system: '.$context);
                    $this->assertSame($rejected ? false : 'x', $registry->systemRead('app', $name, RegistryKeyType::STRING) ?? false, 'system: '.$context);
                }

                $this->assertCount(\count(array_filter($names, static fn (string $n): bool => !str_contains($n, $delimiter))), $registry->registryAll(), $engine.' '.$delimiter);
                $this->assertCount(\count($registry->registryAll()), $registry->systemAll(), $engine.' '.$delimiter);

                $key = 'x'.$delimiter.'y';
                $crawler = $client->request('GET', '/registry/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'registry[user_id]' => '3',
                    'registry[key]' => $key,
                    'registry[name]' => 'n',
                    'registry[type]' => RegistryKeyType::STRING->value,
                    'registry[value]' => 'x',
                ]));
                $this->assertResponseRedirects('/registry/');
                $this->assertSame('x', $registry->registryRead(3, $key, 'n', RegistryKeyType::STRING));

                $crawler = $client->request('GET', '/system/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'system[key]' => $key,
                    'system[name]' => 'n',
                    'system[type]' => RegistryKeyType::STRING->value,
                    'system[value]' => 'x',
                ]));
                $this->assertResponseRedirects('/system/');
                $this->assertSame('x', $registry->systemRead($key, 'n', RegistryKeyType::STRING));

                // and the list views show them
                $client->request('GET', '/registry/');
                $this->assertResponseIsSuccessful();
                $client->request('GET', '/system/');
                $this->assertResponseIsSuccessful();
            }
        }
    }

    /**
     * Store an entry the way a release before 8.2 could have: with a name that
     * contains the configured delimiter, bypassing the facade's name check.
     *
     * @param 'doctrine'|'redis' $engine
     */
    private function storeLegacyEntry(string $engine, string $delimiter, ?int $userId, string $key, string $name, string $value): void
    {
        if ('redis' === $engine) {
            $redis = self::getContainer()->get('test.redis_client');
            $this->assertInstanceOf(InMemoryRedisClient::class, $redis);
            $scope = null === $userId ? 'system' : 'registry'.$delimiter.$userId;
            $redis->hSet('registry'.$delimiter.$scope.$delimiter.$key, $name.$delimiter.RegistryKeyType::STRING->value, $value);

            return;
        }

        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->assertInstanceOf(EntityManagerInterface::class, $em);
        if (null === $userId) {
            $em->getConnection()->insert('`system`', ['systemkey' => $key, 'name' => $name, 'type' => RegistryKeyType::STRING->value, 'value' => $value]);
        } else {
            $em->getConnection()->insert('registry', ['userid' => $userId, 'registrykey' => $key, 'name' => $name, 'type' => RegistryKeyType::STRING->value, 'value' => $value]);
        }
    }

    /**
     * The list row whose name cell is $name.
     */
    private function listRow(Crawler $crawler, string $name, int $nameColumn): Crawler
    {
        $rows = $crawler->filter('tbody tr')->reduce(static fn (Crawler $row): bool => $row->filter('td')->eq($nameColumn)->text('', false) === $name);
        $this->assertCount(1, $rows, 'list row of name "'.$name.'"');

        return $rows;
    }

    /**
     * Entries whose name contains the configured delimiter (stored before the
     * name check existed) cannot be written back: they are listed without an
     * edit link, edit answers 404 on GET and POST, and they can be deleted.
     * An ordinary entry next to them stays editable. Swept over engines,
     * delimiters and such names, for registry and system keys.
     */
    public function testEntriesWithTheDelimiterInTheNameAreListedAndDeletableButNotEditable(): void
    {
        foreach ([':', '|'] as $delimiter) {
            foreach (['doctrine', 'redis'] as $engine) {
                foreach (['a'.$delimiter.'b', $delimiter, 'a'.$delimiter.'s'] as $legacyName) {
                    $context = sprintf('engine %s, delimiter "%s", name "%s"', $engine, $delimiter, $legacyName);

                    self::ensureKernelShutdown();
                    $client = $this->client('admin', $engine, $delimiter);
                    $registry = self::registry();
                    $registry->registryWrite(3, 'app', 'ok', RegistryKeyType::STRING, 'ordinary');
                    $registry->systemWrite('app', 'ok', RegistryKeyType::STRING, 'ordinary');
                    $this->storeLegacyEntry($engine, $delimiter, 3, 'app', $legacyName, 'legacy');
                    $this->storeLegacyEntry($engine, $delimiter, null, 'app', $legacyName, 'legacy');

                    $crawler = $client->request('GET', '/registry/edit?user_id=3&key=app&name=ok&type=s');
                    $registryToken = $crawler->filter('input[name="registry[_token]"]')->attr('value');
                    $crawler = $client->request('GET', '/system/edit?key=app&name=ok&type=s');
                    $systemToken = $crawler->filter('input[name="system[_token]"]')->attr('value');

                    foreach ([
                        ['/registry/', 2, '/registry/edit?'.http_build_query(['user_id' => 3, 'key' => 'app', 'name' => $legacyName, 'type' => 's']), 'registry', $registryToken],
                        ['/system/', 1, '/system/edit?'.http_build_query(['key' => 'app', 'name' => $legacyName, 'type' => 's']), 'system', $systemToken],
                    ] as [$index, $nameColumn, $editUri, $form, $token]) {
                        $crawler = $client->request('GET', $index);
                        $this->assertResponseIsSuccessful($context.', '.$index);
                        $this->assertCount(1, $this->listRow($crawler, 'ok', $nameColumn)->selectLink('Edit'), $context.', '.$index.': ordinary row');
                        $legacyRow = $this->listRow($crawler, $legacyName, $nameColumn);
                        $this->assertCount(0, $legacyRow->selectLink('Edit'), $context.', '.$index.': legacy row');
                        $this->assertCount(1, $legacyRow->selectButton('Delete'), $context.', '.$index.': legacy row');

                        $client->request('GET', $editUri);
                        $this->assertSame(404, $client->getResponse()->getStatusCode(), $context.', GET '.$editUri);
                        $client->request('POST', $editUri, [$form => ['value' => 'changed', '_token' => $token]]);
                        $this->assertSame(404, $client->getResponse()->getStatusCode(), $context.', POST '.$editUri);

                        $client->submit($legacyRow->selectButton('Delete')->form());
                        $this->assertResponseRedirects($index, null, $context.', delete');
                    }

                    $this->assertFalse($registry->registryExists(3, 'app', $legacyName, RegistryKeyType::STRING), $context);
                    $this->assertFalse($registry->systemExists('app', $legacyName, RegistryKeyType::STRING), $context);
                    $this->assertSame('ordinary', $registry->registryRead(3, 'app', 'ok', RegistryKeyType::STRING), $context);
                    $this->assertSame('ordinary', $registry->systemRead('app', 'ok', RegistryKeyType::STRING), $context);
                    $this->assertCount(1, $registry->registryAll(), $context);
                    $this->assertCount(1, $registry->systemAll(), $context);
                }
            }
        }
    }

    private function assertNameRuleResponse(KernelBrowser $client, bool $rejected, string $delimiter, string $index, string $context): void
    {
        $error = sprintf('The name must not contain &quot;%s&quot;.', $delimiter);
        if ($rejected) {
            $this->assertSame(422, $client->getResponse()->getStatusCode(), $context);
            $this->assertStringContainsString($error, (string) $client->getResponse()->getContent(), $context);
        } else {
            $this->assertSame(302, $client->getResponse()->getStatusCode(), $context);
            $this->assertResponseRedirects($index, null, $context);
        }
    }

    /**
     * Valid and invalid form values per type, following how AbstractRegistry
     * decodes a stored string: (int) for i, (float) for f, (bool) for b, a unix
     * timestamp or strtotime() for d/t, json_decode() for a.
     *
     * @return array<string, array{list<string>, list<string>}> type value => [valid, invalid]
     */
    private function typedValues(): array
    {
        return [
            RegistryKeyType::INTEGER->value => [['0', '-5', '42', '+7', (string) \PHP_INT_MAX], ['', 'abc', '1.5', '1e3', '99999999999999999999']],
            RegistryKeyType::FLOAT->value => [['0', '1.5', '-2', '1e3', '1.7976931348623157e308', '-1e-320'], ['', 'abc', '1,5', '1e999', '-1e999', '1e309', 'INF', 'NAN']],
            RegistryKeyType::BOOLEAN->value => [['', '0', '1'], ['true', 'false', 'yes', '2']],
            RegistryKeyType::DATE->value => [['2026-11-29', 'tomorrow', '1764374400'], ['', 'not a date', '2026-13-45']],
            RegistryKeyType::TIME->value => [['12:30:00', '1764374400'], ['', '25:99', 'abc']],
            RegistryKeyType::ARRAY->value => [['[]', '{}', '[1,2]', '{"a":1}'], ['', 'abc', '5', '"x"', 'null', '{']],
            RegistryKeyType::STRING->value => [['', 'anything', '{'], []],
        ];
    }

    /**
     * A value that the registry cannot read back as its type is a form error
     * (422, nothing written); a valid one is saved. Swept over every type, for
     * registry and system keys.
     */
    public function testNewValidatesTheValueAgainstTheType(): void
    {
        $client = $this->client();
        $registry = self::registry();

        foreach ($this->typedValues() as $typeValue => [$valid, $invalid]) {
            $type = RegistryKeyType::from($typeValue);
            foreach ([...array_map(static fn (string $v): array => [$v, true], $valid), ...array_map(static fn (string $v): array => [$v, false], $invalid)] as [$value, $isValid]) {
                $context = sprintf('type %s, value "%s"', $typeValue, $value);

                $crawler = $client->request('GET', '/registry/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'registry[user_id]' => '3',
                    'registry[key]' => 'app',
                    'registry[name]' => 'n',
                    'registry[type]' => $typeValue,
                    'registry[value]' => $value,
                ]));
                $this->assertSame($isValid ? 302 : 422, $client->getResponse()->getStatusCode(), 'registry: '.$context);
                $this->assertSame($isValid, $registry->registryExists(3, 'app', 'n', $type), 'registry: '.$context);
                if (!$isValid) {
                    $this->assertStringContainsString('The value is not a valid', (string) $client->getResponse()->getContent(), 'registry: '.$context);
                }

                $crawler = $client->request('GET', '/system/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'system[key]' => 'app',
                    'system[name]' => 'n',
                    'system[type]' => $typeValue,
                    'system[value]' => $value,
                ]));
                $this->assertSame($isValid ? 302 : 422, $client->getResponse()->getStatusCode(), 'system: '.$context);
                $this->assertSame($isValid, $registry->systemExists('app', 'n', $type), 'system: '.$context);
                if (!$isValid) {
                    $this->assertStringContainsString('The value is not a valid', (string) $client->getResponse()->getContent(), 'system: '.$context);
                }

                $registry->registryDelete(3, 'app', 'n', $type);
                $registry->systemDelete('app', 'n', $type);
            }
        }
    }

    /**
     * Edit validates against the key's type (from the URL) as well, and the
     * value the edit form pre-fills passes that validation for every type.
     */
    public function testEditValidatesTheValueAgainstTheType(): void
    {
        $client = $this->client();
        $registry = self::registry();

        $stored = [
            RegistryKeyType::INTEGER->value => -5,
            RegistryKeyType::FLOAT->value => 1.5,
            RegistryKeyType::BOOLEAN->value => false,
            RegistryKeyType::DATE->value => '2026-11-29',
            RegistryKeyType::TIME->value => '12:30:00',
            RegistryKeyType::ARRAY->value => ['a' => 1],
            RegistryKeyType::STRING->value => 'blue',
        ];

        foreach ($this->typedValues() as $typeValue => [, $invalid]) {
            $type = RegistryKeyType::from($typeValue);
            $registry->registryWrite(3, 'app', 'n', $type, $stored[$typeValue]);
            $registry->systemWrite('app', 'n', $type, $stored[$typeValue]);
            $before = [$registry->registryRead(3, 'app', 'n', $type), $registry->systemRead('app', 'n', $type)];

            foreach ([
                ['/registry/edit?user_id=3&key=app&name=n&type='.$typeValue, 'registry', '/registry/'],
                ['/system/edit?key=app&name=n&type='.$typeValue, 'system', '/system/'],
            ] as [$uri, $form, $index]) {
                foreach ($invalid as $value) {
                    $crawler = $client->request('GET', $uri);
                    $client->submit($crawler->selectButton('Save')->form(), [$form.'[value]' => $value]);
                    $this->assertResponseStatusCodeSame(422, sprintf('%s, value "%s"', $uri, $value));
                }

                // the pre-filled value round-trips unchanged
                $crawler = $client->request('GET', $uri);
                $client->submit($crawler->selectButton('Save')->form());
                $this->assertResponseRedirects($index, null, $uri);
            }

            $this->assertEquals($before, [$registry->registryRead(3, 'app', 'n', $type), $registry->systemRead('app', 'n', $type)], $typeValue);
            $registry->registryDelete(3, 'app', 'n', $type);
            $registry->systemDelete('app', 'n', $type);
        }
    }

    /**
     * Opening the edit form and saving it unchanged must not change the value:
     * the read-back after the save is identical to the read-back before it.
     * Swept over every type (dates/times with a time of day, on days other
     * than today, written as DateTime objects; the integer range limits;
     * large, small and negative floats; ...), for registry and system keys,
     * with both engines. All points in time are absolute (no "today").
     */
    public function testEditSavedUnchangedRoundTripsTheValue(): void
    {
        $utc = new DateTimeZone('UTC');
        $zurich = new DateTimeZone('Europe/Zurich');
        $values = [
            RegistryKeyType::DATE->value => [
                new DateTimeImmutable('2026-11-29 15:45:00', $utc),
                new DateTimeImmutable('1999-12-31 23:59:59', $zurich),
                new DateTime('2020-02-29 00:00:01', $utc),
                new DateTimeImmutable('2038-01-19 03:14:08', $utc),
                new DateTimeImmutable('1969-07-20 20:17:40', $utc),
                '2024-03-31 02:30:00 UTC',
                1_764_431_100,
            ],
            RegistryKeyType::TIME->value => [
                new DateTimeImmutable('2020-01-01 12:30:00', $utc),
                new DateTimeImmutable('2001-09-09 01:46:40', $zurich),
                new DateTime('1970-01-01 00:00:00', $utc),
                new DateTimeImmutable('2026-03-29 02:30:00', $zurich),
                '1999-12-31 23:59:59 UTC',
            ],
            RegistryKeyType::INTEGER->value => [\PHP_INT_MIN, \PHP_INT_MIN + 1, -1, 0, 1, \PHP_INT_MAX - 1, \PHP_INT_MAX],
            RegistryKeyType::FLOAT->value => [1e25, -1e25, 1.5e-10, -1.5e-10, -0.5, 0.0, -2.0, 3.25, \PHP_FLOAT_MAX, -\PHP_FLOAT_MAX],
            RegistryKeyType::BOOLEAN->value => [true, false],
            RegistryKeyType::STRING->value => ['', 'blue', '0', '{"a":1}', 'Grüezi ✓', "multi\nline", 'a <b> & "c"', ' padded ', "\tindented\n"],
            RegistryKeyType::ARRAY->value => [[], [1, 2, 3], ['a' => 1], ['nested' => ['x' => [true, null, 1.5, 'y']]]],
        ];

        foreach (['doctrine', 'redis'] as $engine) {
            self::ensureKernelShutdown();
            $client = $this->client('admin', $engine);
            $registry = self::registry();

            foreach ($values as $typeValue => $typeValues) {
                $type = RegistryKeyType::from($typeValue);
                foreach ($typeValues as $i => $value) {
                    $context = sprintf('%s engine, type %s, value #%d (%s)', $engine, $typeValue, $i, get_debug_type($value));

                    $registry->registryWrite(3, 'rt', 'n', $type, $value);
                    $registry->systemWrite('rt', 'n', $type, $value);
                    $before = [$registry->registryRead(3, 'rt', 'n', $type), $registry->systemRead('rt', 'n', $type)];
                    $this->assertNotNull($before[0], $context);

                    foreach ([
                        ['/registry/edit?user_id=3&key=rt&name=n&type='.$typeValue, '/registry/'],
                        ['/system/edit?key=rt&name=n&type='.$typeValue, '/system/'],
                    ] as [$uri, $index]) {
                        $crawler = $client->request('GET', $uri);
                        $this->assertResponseIsSuccessful($context.', GET '.$uri);
                        $client->submit($crawler->selectButton('Save')->form());
                        $this->assertResponseRedirects($index, null, $context.', POST '.$uri);
                    }

                    $this->assertSame($before, [$registry->registryRead(3, 'rt', 'n', $type), $registry->systemRead('rt', 'n', $type)], $context);

                    $registry->registryDelete(3, 'rt', 'n', $type);
                    $registry->systemDelete('rt', 'n', $type);
                }
            }
        }
    }

    /**
     * New and edit need the form's CSRF token: a POST without one or with a
     * forged one re-renders the form (422) and writes nothing.
     */
    public function testNewAndEditRequireAValidCsrfToken(): void
    {
        $client = $this->client();
        $registry = self::registry();
        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');

        foreach ([null, '', 'forged'] as $token) {
            $context = null === $token ? 'without token' : 'with token "'.$token.'"';
            $requests = [
                ['/registry/new', ['registry' => ['user_id' => '4', 'key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
                ['/registry/edit?user_id=3&key=app&name=color&type=s', ['registry' => ['value' => 'x']]],
                ['/system/new', ['system' => ['key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
                ['/system/edit?key=app&name=color&type=s', ['system' => ['value' => 'x']]],
            ];
            foreach ($requests as [$uri, $parameters]) {
                if (null !== $token) {
                    $parameters[array_key_first($parameters)]['_token'] = $token;
                }

                $client->request('POST', $uri, $parameters);
                $this->assertResponseStatusCodeSame(422, $uri.' '.$context);
                $this->assertStringContainsString('The CSRF token is invalid.', (string) $client->getResponse()->getContent(), $uri.' '.$context);
            }
        }

        $this->assertFalse($registry->registryExists(4, 'app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));
        $this->assertFalse($registry->systemExists('app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->systemRead('app', 'color', RegistryKeyType::STRING));

        // The forms use their own token ids, not the form name or the delete ids.
        $factory = self::getContainer()->get('form.factory');
        $this->assertInstanceOf(FormFactoryInterface::class, $factory);
        foreach ([RegistryType::class => 'registry_key_form', SystemType::class => 'system_key_form'] as $type => $tokenId) {
            foreach (['new', 'edit'] as $mode) {
                $config = $factory->create($type, null, ['mode' => $mode])->getConfig();
                $this->assertTrue($config->getOption('csrf_protection'), $type.' '.$mode);
                $this->assertSame($tokenId, $config->getOption('csrf_token_id'), $type.' '.$mode);
            }
        }
    }

    /**
     * CSRF protection of new/edit does not depend on the application's form
     * defaults: with a form type extension that turns the `csrf_protection`
     * default off for every form, a POST without a valid token is still
     * rejected (422) and writes nothing.
     */
    public function testNewAndEditStayProtectedWhenTheApplicationTurnsTheCsrfDefaultOff(): void
    {
        $client = $this->client('admin', 'doctrine', ':', true, true);
        $registry = self::registry();
        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');

        // the scenario is effective: an ordinary form has no CSRF protection
        $factory = self::getContainer()->get('form.factory');
        $this->assertInstanceOf(FormFactoryInterface::class, $factory);
        $this->assertFalse($factory->create(FormType::class)->getConfig()->getOption('csrf_protection'));

        foreach ([null, '', 'forged'] as $token) {
            $context = null === $token ? 'without token' : 'with token "'.$token.'"';
            foreach ([
                ['/registry/new', ['registry' => ['user_id' => '4', 'key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
                ['/registry/edit?user_id=3&key=app&name=color&type=s', ['registry' => ['value' => 'x']]],
                ['/system/new', ['system' => ['key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
                ['/system/edit?key=app&name=color&type=s', ['system' => ['value' => 'x']]],
            ] as [$uri, $parameters]) {
                if (null !== $token) {
                    $parameters[array_key_first($parameters)]['_token'] = $token;
                }

                $client->request('POST', $uri, $parameters);
                $this->assertResponseStatusCodeSame(422, $uri.' '.$context);
                $this->assertStringContainsString('The CSRF token is invalid.', (string) $client->getResponse()->getContent(), $uri.' '.$context);
            }
        }

        $this->assertFalse($registry->registryExists(4, 'app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));
        $this->assertFalse($registry->systemExists('app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->systemRead('app', 'color', RegistryKeyType::STRING));
    }

    /**
     * The forms refuse to build when a caller turns CSRF protection off
     * explicitly, for both form types and modes.
     */
    public function testTheFormsRefuseToBuildWithCsrfProtectionTurnedOff(): void
    {
        $this->client();
        $factory = self::getContainer()->get('form.factory');
        $this->assertInstanceOf(FormFactoryInterface::class, $factory);

        foreach ([RegistryType::class, SystemType::class] as $type) {
            foreach (['new', 'edit'] as $mode) {
                $thrown = null;

                try {
                    $factory->create($type, null, ['mode' => $mode, 'csrf_protection' => false]);
                } catch (Throwable $e) {
                    $thrown = $e;
                }

                $this->assertInstanceOf(LogicException::class, $thrown, $type.' '.$mode.' was built without CSRF protection');
                $this->assertSame(LogicException::class, $thrown::class, $type.' '.$mode);
                $this->assertInstanceOf(\LogicException::class, $thrown, $type.' '.$mode);
                $this->assertSame(sprintf('The registry CRUD UI requires CSRF protection for forms: install symfony/security-csrf and enable framework.csrf_protection and framework.form.csrf_protection (%s).', $type), $thrown->getMessage(), $type.' '.$mode);
            }
        }
    }

    /**
     * CSRF protection of new/edit does not depend on the application's form
     * defaults: with `framework.form.csrf_protection: false` the forms refuse
     * to work (fail closed) instead of accepting a POST without token.
     */
    public function testNewAndEditFailClosedWithoutFormCsrfSupport(): void
    {
        $client = $this->client('admin', 'doctrine', ':', false);
        $client->catchExceptions(false);

        $registry = self::registry();
        $registry->registryWrite(3, 'app', 'color', RegistryKeyType::STRING, 'blue');
        $registry->systemWrite('app', 'color', RegistryKeyType::STRING, 'blue');

        foreach ([
            ['/registry/new', ['registry' => ['user_id' => '4', 'key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
            ['/registry/edit?user_id=3&key=app&name=color&type=s', ['registry' => ['value' => 'x']]],
            ['/system/new', ['system' => ['key' => 'app', 'name' => 'new', 'type' => 's', 'value' => 'x']]],
            ['/system/edit?key=app&name=color&type=s', ['system' => ['value' => 'x']]],
        ] as [$uri, $parameters]) {
            try {
                $client->request('POST', $uri, $parameters);
                $this->fail($uri.' accepted a POST without CSRF protection (HTTP '.$client->getResponse()->getStatusCode().')');
            } catch (LogicException $e) {
                $this->assertStringContainsString('CSRF protection for forms', $e->getMessage(), $uri);
            }
        }

        $this->assertFalse($registry->registryExists(4, 'app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->registryRead(3, 'app', 'color', RegistryKeyType::STRING));
        $this->assertFalse($registry->systemExists('app', 'new', RegistryKeyType::STRING));
        $this->assertSame('blue', $registry->systemRead('app', 'color', RegistryKeyType::STRING));
    }
}
