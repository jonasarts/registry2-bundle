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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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
     * @param 'admin'|'user'|null $username a user of TestKernel's in-memory provider
     *                                      (admin has the configured UI role, user only ROLE_USER)
     */
    private function client(?string $username = 'admin'): KernelBrowser
    {
        $client = self::createClient(['scenario' => ['ui' => true]]);
        // Keep the kernel (and its in-memory SQLite database) across requests.
        $client->disableReboot();
        self::createSchema();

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
}
