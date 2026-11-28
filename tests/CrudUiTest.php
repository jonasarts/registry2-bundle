<?php

declare(strict_types=1);

/*
 * This file is part of the Registry bundle package.
 *
 * (c) Jonas Hauser <symfony@jonasarts.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace jonasarts\Bundle\RegistryBundle\Tests;

use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Form\Type\RegistryType;
use jonasarts\Bundle\RegistryBundle\Form\Type\SystemType;
use LogicException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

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
     * @param 'admin'|'user'|null $username  a user of TestKernel's in-memory provider
     *                                       (admin has the configured UI role, user only ROLE_USER)
     * @param 'doctrine'|'redis'  $engine
     * @param non-empty-string    $delimiter registry.globals.delimiter
     * @param bool                $formCsrf  framework.form.csrf_protection
     */
    private function client(?string $username = 'admin', string $engine = 'doctrine', string $delimiter = ':', bool $formCsrf = true): KernelBrowser
    {
        $client = self::createClient(['scenario' => ['ui' => true, 'engine' => $engine, 'delimiter' => $delimiter, 'form_csrf' => $formCsrf]]);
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
        $this->assertSame('blue', $form['registry[value]']->getValue());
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

    public function testInvalidKeyReferencesAreNotFound(): void
    {
        $client = $this->client();

        foreach ([
            '/registry/edit',
            '/registry/edit?user_id=1&key=app&name=theme&type=zz',
            '/registry/edit?user_id=1&key=&name=theme&type=s',
            '/system/edit?key=app&name=&type=s',
            '/system/edit?key=app&name=version&type=zz',
        ] as $uri) {
            $client->request('GET', $uri);
            $this->assertSame(404, $client->getResponse()->getStatusCode(), $uri);
        }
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
     * A name containing ':' (the registry's own delimiter) or the configured
     * delimiter is a form error on new, for registry and system keys, with
     * both engines; nothing is written. A key may contain the delimiter.
     */
    public function testNewRejectsANameContainingADelimiter(): void
    {
        foreach ([['doctrine', ':'], ['redis', ':'], ['redis', '|'], ['redis', '::']] as [$engine, $delimiter]) {
            self::ensureKernelShutdown();
            $client = $this->client('admin', $engine, $delimiter);
            $registry = self::registry();

            $names = array_values(array_unique(['a:b', ':', 'a'.$delimiter.'b', $delimiter.'s', 'a'.$delimiter]));
            foreach ($names as $name) {
                $context = sprintf('engine %s, delimiter "%s", name "%s"', $engine, $delimiter, $name);
                $error = sprintf('The name must not contain &quot;%s&quot;.', str_contains($name, ':') ? ':' : $delimiter);

                $crawler = $client->request('GET', '/registry/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'registry[user_id]' => '3',
                    'registry[key]' => 'app',
                    'registry[name]' => $name,
                    'registry[type]' => RegistryKeyType::STRING->value,
                    'registry[value]' => 'x',
                ]));
                $this->assertResponseStatusCodeSame(422, $context);
                $this->assertStringContainsString($error, (string) $client->getResponse()->getContent(), $context);

                $crawler = $client->request('GET', '/system/new');
                $client->submit($crawler->selectButton('Save')->form([
                    'system[key]' => 'app',
                    'system[name]' => $name,
                    'system[type]' => RegistryKeyType::STRING->value,
                    'system[value]' => 'x',
                ]));
                $this->assertResponseStatusCodeSame(422, $context);
                $this->assertStringContainsString($error, (string) $client->getResponse()->getContent(), $context);
            }

            $this->assertSame([], $registry->registryAll(), $engine.' '.$delimiter);
            $this->assertSame([], $registry->systemAll(), $engine.' '.$delimiter);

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
            RegistryKeyType::FLOAT->value => [['0', '1.5', '-2', '1e3'], ['', 'abc', '1,5']],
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
