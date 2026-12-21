<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command\Api;

use Galette\Console\Command\Api\ApiTokenCreate;
use Galette\Console\Command\Api\ApiTokenList;
use Galette\Console\Command\Api\ApiTokenRevoke;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Consents;
use Galette\Tests\GaletteTestCase;
use Safe\DateTimeImmutable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_match;

/**
 * API tokens commands tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ApiTokenCommands extends GaletteTestCase
{
    protected int $seed = 20261217124500;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue($this->preferences->updateApiEnabled(enabled: true));
    }

    /**
     * Run a command
     *
     * @param class-string<Command> $class     Command class
     * @param array<string, mixed>  $arguments Command arguments and options
     */
    private function runCommand(string $class, array $arguments): CommandTester
    {
        $command = $this->container->make($class, ['basepath' => GALETTE_ROOT]);
        $tester = new CommandTester($command);
        $tester->execute($arguments, ['interactive' => false]);
        return $tester;
    }

    /**
     * Create, list then revoke a token
     */
    public function testLifecycle(): void
    {
        $member = $this->getMemberOne();
        $login = (string)$member->login;

        $tester = $this->runCommand(
            ApiTokenCreate::class,
            ['login' => $login, '--name' => 'n8n', '--expires' => '+30 days', '--allow-ip' => ['192.0.2.10', '2001:db8::/32']]
        );
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertSame(1, preg_match('/(gal_[A-Za-z0-9_-]{43})/', $display, $matches));
        $plain = self::notNull($matches[1] ?? null);

        $token = self::notNull(ApiToken::findByToken($this->zdb, $plain));
        $this->assertSame((int)$member->id, $token->getMemberId());
        $this->assertSame('n8n', $token->getName());
        $this->assertSame(['read'], $token->getScopes());
        $this->assertSame(['192.0.2.10', '2001:db8::/32'], $token->getAllowedAddresses());
        $this->assertNotNull($token->getExpirationDate());

        //recorded in history
        $select = $this->zdb->select(\Galette\Core\History::TABLE);
        $select->where(['action_log' => 'API token created']);
        $this->assertCount(1, $this->zdb->execute($select));

        $tester = $this->runCommand(ApiTokenList::class, []);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('n8n', $tester->getDisplay());
        $this->assertStringContainsString($login, $tester->getDisplay());
        $this->assertStringContainsString('2001:db8::/32', $tester->getDisplay());
        //the token itself is never listed
        $this->assertStringNotContainsString($plain, $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenList::class, ['--login' => $login]);
        $this->assertStringContainsString('n8n', $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenRevoke::class, ['id' => (string)$token->getId()]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertNull(ApiToken::findByToken($this->zdb, $plain));

        $tester = $this->runCommand(ApiTokenList::class, []);
        $this->assertStringContainsString('No API token.', $tester->getDisplay());
    }

    /**
     * Revoking the token of an application also takes back what the member agreed to,
     * the application would silently get another one
     */
    public function testRevokeApplicationToken(): void
    {
        $id_adh = (int)$this->getMemberOne()->id;
        $client = self::notNull(OAuthClient::findByClientId($this->zdb, 'galette-mobile'));
        $token = (new ApiToken($this->zdb))
            ->setMemberId($id_adh)
            ->setName('Galette Mobile')
            ->setScopes([ApiToken::SCOPE_READ])
            ->setClient($client);
        $this->assertTrue($token->save());
        $this->zdb->dbal->insert(PREFIX_DB . Consents::TABLE, [
            'id_client' => $client->getId(),
            'id_adh' => $id_adh,
            'scopes' => ApiToken::SCOPE_READ,
            'consent_date' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $tester = $this->runCommand(ApiTokenRevoke::class, ['id' => (string)$token->getId()]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $count = fn(string $table): int => (int)$this->zdb->dbal->fetchOne('SELECT COUNT(*) FROM ' . PREFIX_DB . $table);
        $this->assertSame(0, $count(ApiToken::TABLE));
        $this->assertSame(0, $count(Consents::TABLE));
    }

    /**
     * Tokens can be listed and revoked, not created, while the API is disabled
     */
    public function testApiDisabled(): void
    {
        $login = (string)$this->getMemberOne()->login;
        $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'n8n']);
        $tokens = ApiToken::getList($this->zdb);
        $this->assertCount(1, $tokens);
        $this->assertTrue($this->preferences->updateApiEnabled(enabled: false));

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'other']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('galette:api:enable', $tester->getDisplay());
        $this->assertCount(1, ApiToken::getList($this->zdb));

        $tester = $this->runCommand(ApiTokenList::class, []);
        $this->assertStringContainsString('n8n', $tester->getDisplay());
        $tester = $this->runCommand(ApiTokenRevoke::class, ['id' => (string)array_key_first($tokens)]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame([], ApiToken::getList($this->zdb));
    }

    /**
     * Invalid input is refused
     */
    public function testErrors(): void
    {
        $login = (string)$this->getMemberOne()->login;

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => 'nobody', '--name' => 'test']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('No member with login "nobody".', $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Name is mandatory.', $tester->getDisplay());

        //the second one is a day that does not exist
        foreach (['not a date', (date('Y') + 1) . '-02-30'] as $expires) {
            $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'x', '--expires' => $expires]);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $expires);
            $this->assertStringContainsString('Invalid expiration date', $tester->getDisplay());
        }

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'x', '--expires' => '-1 day']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Expiration date must be in the future.', $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'x', '--scope' => ['admin']]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid scopes.', $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => 'x', '--allow-ip' => ['localhost']]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('"localhost" is not a valid IP address or range.', $tester->getDisplay());

        $tester = $this->runCommand(ApiTokenList::class, ['--login' => 'nobody']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());

        foreach (['abc', '0', '999999'] as $id) {
            $tester = $this->runCommand(ApiTokenRevoke::class, ['id' => $id]);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $id);
        }

        $this->assertSame([], ApiToken::getList($this->zdb));
    }

    /**
     * Revoke every API access at once
     */
    public function testRevokeAll(): void
    {
        $member = $this->getMemberOne();
        $login = (string)$member->login;
        foreach (['First', 'Second'] as $name) {
            $tester = $this->runCommand(ApiTokenCreate::class, ['login' => $login, '--name' => $name]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        }

        //one or the other
        $tester = $this->runCommand(ApiTokenRevoke::class, ['id' => '1', '--all' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Give a token id, or --all, not both.', $tester->getDisplay());
        $this->assertCount(2, ApiToken::getList($this->zdb));

        //not confirmed
        $command = $this->container->make(ApiTokenRevoke::class, ['basepath' => GALETTE_ROOT]);
        $tester = new CommandTester($command);
        $tester->setInputs(['no']);
        $tester->execute(['--all' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('2 API accesses will be revoked', $tester->getDisplay());
        $this->assertCount(2, ApiToken::getList($this->zdb));

        $tester = $this->runCommand(ApiTokenRevoke::class, ['--all' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('2 API accesses have been revoked.', $tester->getDisplay());
        $this->assertSame([], ApiToken::getList($this->zdb));

        $tester = $this->runCommand(ApiTokenRevoke::class, ['--all' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('There is no API access to revoke.', $tester->getDisplay());
    }
}
