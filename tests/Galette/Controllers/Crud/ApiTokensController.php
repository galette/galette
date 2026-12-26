<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\History;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\Navigation\MainMenu;
use Galette\Tests\GaletteRoutingTestCase;
use Psr\Http\Message\ResponseInterface;
use Safe\DateTimeImmutable;

use function Safe\preg_match_all;
use function Safe\strtotime;

/**
 * API tokens controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ApiTokensController extends GaletteRoutingTestCase
{
    protected int $seed = 20261217143000;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        //always set by web servers, shown in the creation form
        $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    /**
     * Turn the API on or off
     *
     * @param bool $setting Whether the API is enabled in the preferences
     */
    private function setApi(bool $setting = true): void
    {
        $this->assertTrue($this->preferences->updateApiEnabled($setting));
    }

    /**
     * Log member one in
     */
    private function logMemberOne(): \Galette\Entity\Adherent
    {
        $member = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        return $member;
    }

    /**
     * Store a token
     *
     * @param int     $id_adh     Member id
     * @param string  $name       Token name
     * @param ?string $expiration Expiration date, null for none
     */
    private function storeToken(int $id_adh, string $name, ?string $expiration = null): ApiToken
    {
        $token = (new ApiToken($this->zdb))
            ->setMemberId($id_adh)
            ->setName($name)
            ->setScopes([ApiToken::SCOPE_READ])
            ->setExpirationDate($expiration === null ? null : new DateTimeImmutable($expiration));
        $this->assertTrue($token->save());
        return $token;
    }

    /**
     * Count stored tokens
     */
    private function countTokens(): int
    {
        return count(ApiToken::getList($this->zdb));
    }

    /**
     * Tokens can be listed and revoked, not created, while the API is disabled; only
     * administrators are shown the way to them
     */
    public function testSettingOff(): void
    {
        $this->setApi(setting: false);
        $message = 'The REST API is disabled on this instance';
        $member = $this->logMemberOne();
        $token = $this->storeToken(self::notNull($member->id), 'Script');
        $this->assertNotContains('apiTokens', $this->routesOf('myaccount'));

        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($message, $body);
        $this->assertStringContainsString('Script', $body);
        $this->assertStringNotContainsString('id="token_name"', $body);

        $this->expectRedirect(
            $this->app->handle(
                $this->createRequest('doAddApiToken', [], 'POST')->withParsedBody(['name' => 'Other'])
            ),
            $this->routeparser->urlFor('apiTokens'),
            ['error_detected' => ['An API token cannot be created while the REST API is disabled.']]
        );
        $this->assertSame(1, $this->countTokens());

        $this->expectRedirect(
            $this->app->handle(
                $this->createRequest('doRemoveApiToken', ['id' => (string)$token->getId()], 'POST')
                    ->withParsedBody(['confirm' => '1'])
            ),
            $this->routeparser->urlFor('apiTokens'),
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertSame(0, $this->countTokens());
        $this->login->logOut();

        $this->logSuperAdmin();
        $this->assertContains('allApiTokens', $this->routesOf('configuration'));
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->expectOK($test_response);
        $this->assertStringContainsString($message, (string)$test_response->getBody());

        //no message once enabled
        $this->setApi();
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->assertStringNotContainsString($message, (string)$test_response->getBody());
    }

    /**
     * The super administrator cannot create a token while impersonating a member
     */
    public function testImpersonated(): void
    {
        $this->setApi();
        $member = $this->getMemberOne();
        $this->logSuperAdmin();
        $this->login->impersonate(self::notNull($member->id));
        $this->assertTrue($this->login->isImpersonated());

        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('id="token_name"', (string)$test_response->getBody());

        $this->expectRedirect(
            $this->app->handle(
                $this->createRequest('doAddApiToken', [], 'POST')->withParsedBody(['name' => 'Script'])
            ),
            $this->routeparser->urlFor('apiTokens'),
            ['error_detected' => ['An API token cannot be created on behalf of someone else.']]
        );
        $this->assertSame(0, $this->countTokens());
    }

    /**
     * A member creates a token, shown once, then listed without its value
     */
    public function testCreate(): void
    {
        $this->setApi();
        $member = $this->logMemberOne();
        $this->assertContains('apiTokens', $this->routesOf('myaccount'));

        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('You have no API token.', (string)$test_response->getBody());
        $this->assertStringContainsString('198.51.100.1', (string)$test_response->getBody());

        $test_response = $this->app->handle(
            $this->createRequest('doAddApiToken', [], 'POST')->withParsedBody([
                'name' => 'Synchronization',
                'expiration_date' => date('Y-m-d', strtotime('+1 month')),
                'allowed_addresses' => "192.0.2.10\r\n2001:db8::/32"
            ])
        );
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame(1, \Safe\preg_match('/value="(gal_[A-Za-z0-9_-]{43})"/', $body, $matches));
        $raw = self::notNull($matches[1] ?? null);

        $tokens = ApiToken::getList($this->zdb, self::notNull($member->id));
        $this->assertCount(1, $tokens);
        $token = self::notNull(array_shift($tokens));
        $this->assertSame('Synchronization', $token->getName());
        $this->assertSame([ApiToken::SCOPE_READ], $token->getScopes());
        $this->assertSame(date('Y-m-d', strtotime('+1 month')) . ' 23:59:59', $token->getExpirationDate());
        $this->assertSame(['192.0.2.10', '2001:db8::/32'], $token->getAllowedAddresses());
        $this->assertSame($token->getId(), ApiToken::findByToken($this->zdb, $raw)?->getId());

        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Synchronization', $body);
        $this->assertStringContainsString('2001:db8::/32', $body);
        $this->assertStringNotContainsString($raw, $body);
    }

    /**
     * Invalid values are reported, the form keeping what was submitted
     */
    public function testCreateErrors(): void
    {
        $this->setApi();
        $this->logMemberOne();

        $cases = [
            [['name' => '', 'expiration_date' => ''], 'Name is mandatory.'],
            [['name' => 'Script', 'expiration_date' => 'tomorrow'], 'Expiration date is invalid.'],
            [['name' => 'Script', 'expiration_date' => date('Y') . '-02-31'], 'Expiration date is invalid.'],
            [['name' => 'Script', 'expiration_date' => '2020-01-01'], 'Expiration date must be in the future.'],
        ];
        foreach ($cases as [$post, $error]) {
            $test_response = $this->app->handle(
                $this->createRequest('doAddApiToken', [], 'POST')->withParsedBody($post)
            );
            $this->assertSame(200, $test_response->getStatusCode());
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($error, $body);
            $this->assertStringContainsString('value="' . $post['expiration_date'] . '"', $body);
            $this->assertStringNotContainsString('Copy this token now', $body);
        }

        $test_response = $this->app->handle(
            $this->createRequest('doAddApiToken', [], 'POST')
                ->withParsedBody(['name' => 'Script', 'allowed_addresses' => '<b>example.org</b>'])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('is not a valid IP address or range.', $body);
        $this->assertStringContainsString('&lt;b&gt;example.org&lt;/b&gt;</textarea>', $body);
        $this->assertStringNotContainsString('<b>example.org', $body);
        $this->assertSame(0, $this->countTokens());
    }

    /**
     * A member revokes their own tokens only
     */
    public function testRevoke(): void
    {
        $this->setApi();
        $other = $this->storeToken(self::notNull($this->getMemberTwo()->id), 'Other');
        $member = $this->logMemberOne();
        $own = $this->storeToken(self::notNull($member->id), 'Mine');

        //the token of someone else does not exist, for them
        foreach (['removeApiToken' => 'GET', 'doRemoveApiToken' => 'POST'] as $route => $method) {
            $test_response = $this->app->handle(
                $this->createRequest($route, ['id' => (string)$other->getId()], $method)
                    ->withParsedBody(['confirm' => '1'])
            );
            $this->assertSame(404, $test_response->getStatusCode(), $route);
        }
        $this->assertSame(2, $this->countTokens());

        $test_response = $this->app->handle(
            $this->createRequest('removeApiToken', ['id' => (string)$own->getId()])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('Revoke API token Mine', (string)$test_response->getBody());

        $test_response = $this->app->handle(
            $this->createRequest('doRemoveApiToken', ['id' => (string)$own->getId()], 'POST')
                ->withParsedBody(['confirm' => '1'])
        );
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('apiTokens'),
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertSame([$other->getId()], array_keys(ApiToken::getList($this->zdb)));
    }

    /**
     * A member revokes a selection of their own tokens
     */
    public function testRevokeSelection(): void
    {
        $this->setApi();
        $member = $this->logMemberOne();
        $id_adh = self::notNull($member->id);
        $first = $this->storeToken($id_adh, 'First');
        $second = $this->storeToken($id_adh, 'Second');
        $kept = $this->storeToken($id_adh, 'Kept');
        $ids = [(string)$first->getId(), (string)$second->getId()];

        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($this->routeparser->urlFor('removeApiTokens', ['list' => 'own']), $body);
        $this->assertSame(3, substr_count($body, 'name="entries_sel[]" id='));

        //the same one twice is still one
        $test_response = $this->postSelection('removeApiTokens', 'own', ['entries_sel' => [...$ids, $ids[0]]]);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('You are about to revoke 2 API tokens.', $body);
        foreach ($ids as $id) {
            $this->assertStringContainsString('name="id[]" value="' . $id . '"', $body);
        }
        $this->assertSame(3, $this->countTokens());

        $test_response = $this->postSelection('doRemoveApiTokens', 'own', ['id' => $ids]);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('apiTokens'),
            ['error_detected' => ['Removal has not been confirmed!']]
        );
        $this->assertSame(3, $this->countTokens());

        $this->expectRedirect(
            $this->postSelection('doRemoveApiTokens', 'own', ['id' => $ids, 'confirm' => '1']),
            $this->routeparser->urlFor('apiTokens'),
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertSame([$kept->getId()], array_keys(ApiToken::getList($this->zdb)));
        $this->assertSame(
            [sprintf('#%d "First"', $first->getId()), sprintf('#%d "Second"', $second->getId())],
            $this->getRevocations()
        );
    }

    /**
     * A token an application has just replaced cannot be locked anymore
     */
    public function testLock(): void
    {
        $token = $this->storeToken(self::notNull($this->getMemberOne()->id), 'Website');
        $this->assertTrue($token->lock());
        $this->zdb->dbal->delete(PREFIX_DB . ApiToken::TABLE, [ApiToken::PK => $token->getId()]);
        $this->assertFalse($token->lock());
    }

    /**
     * Nothing is revoked when the selection holds a token of someone else, or
     * one that does not exist
     */
    public function testRevokeSelectionRefused(): void
    {
        $this->setApi();
        $other = $this->storeToken(self::notNull($this->getMemberTwo()->id), 'Other');
        $member = $this->logMemberOne();
        $own = $this->storeToken(self::notNull($member->id), 'Mine');
        $error = 'Nothing has been revoked: some of the selected API tokens no longer exist, or cannot be revoked by you. Reload the list, and try again.';

        $selections = [
            [$own->getId(), $other->getId()],
            [$other->getId()],
            [$own->getId(), $other->getId() + $own->getId()],
            []
        ];
        foreach ($selections as $ids) {
            //asking for the list of everyone does not give more rights
            foreach (['own' => 'apiTokens', 'all' => 'allApiTokens'] as $list => $route) {
                $this->expectRedirect(
                    $this->postSelection('doRemoveApiTokens', $list, ['id' => $ids, 'confirm' => '1']),
                    $this->routeparser->urlFor($route),
                    ['error_detected' => [$error]]
                );
                $this->assertSame(2, $this->countTokens());
            }
        }
        $this->assertSame([], $this->getRevocations());

        $this->expectRedirect(
            $this->postSelection('removeApiTokens', 'own', []),
            $this->routeparser->urlFor('apiTokens'),
            ['error_detected' => ['No API token was selected, please check at least one.']]
        );
    }

    /**
     * Those allowed to manage the API revoke a selection of tokens of everyone,
     * given to applications or not
     */
    public function testRevokeSelectionOfAll(): void
    {
        $this->setApi();
        $personal = $this->storeToken(self::notNull($this->getMemberOne()->id), 'Website');
        $client = (new OAuthClient($this->zdb))->setName('Agenda');
        $client->setRedirectUris('https://example.org/callback');
        $this->assertTrue($client->save());
        $application = (new ApiToken($this->zdb))
            ->setMemberId(self::notNull($this->getMemberTwo()->id))
            ->setClient($client)
            ->setScopes([ApiToken::SCOPE_READ]);
        $this->assertTrue($application->save());
        $ids = [$personal->getId(), $application->getId()];

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->expectOK($test_response);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('removeApiTokens', ['list' => 'all']),
            (string)$test_response->getBody()
        );

        $test_response = $this->postSelection('removeApiTokens', 'all', ['entries_sel' => $ids]);
        $this->expectOK($test_response);
        $this->assertStringContainsString('You are about to revoke 2 API tokens.', (string)$test_response->getBody());

        $this->expectRedirect(
            $this->postSelection('doRemoveApiTokens', 'all', ['id' => $ids, 'confirm' => '1']),
            $this->routeparser->urlFor('allApiTokens'),
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertSame(0, $this->countTokens());
        $this->assertCount(2, $this->getRevocations());
    }

    /**
     * Post a selection of tokens
     *
     * @param string              $route Route name
     * @param string              $list  List the tokens were selected in
     * @param array<string,mixed> $post  Posted values
     */
    private function postSelection(string $route, string $list, array $post): ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest($route, ['list' => $list], 'POST')->withParsedBody($post)
        );
    }

    /**
     * Get what the history says about revoked tokens
     *
     * @return list<string>
     */
    private function getRevocations(): array
    {
        $select = $this->zdb->select(History::TABLE);
        $select->where(['action_log' => 'API token revoked'])->order(History::PK);
        $revocations = [];
        foreach ($this->zdb->execute($select) as $row) {
            $revocations[] = (string)$row->text_log;
        }
        return $revocations;
    }

    /**
     * Tokens of all members are reserved to those allowed to manage the API
     */
    public function testAllTokens(): void
    {
        $this->setApi();
        $member = $this->getMemberOne();
        $token = $this->storeToken(self::notNull($member->id), 'Website');

        $this->logMemberOne();
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->expectAuthMiddlewareRefused($test_response);
        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->assertStringNotContainsString('See the tokens of all members', (string)$test_response->getBody());
        $this->flash_data = [];
        $this->login->logOut();

        $this->logSuperAdmin();
        $this->assertContains('allApiTokens', $this->routesOf('configuration'));
        $this->assertNotContains('apiTokens', $this->routesOf('myaccount'));
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Website', $body);
        $this->assertStringContainsString(self::notNull($member->sname), $body);

        //the super administrator is no member: no token of its own
        $test_response = $this->app->handle($this->createRequest('apiTokens'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('cannot own API tokens', (string)$test_response->getBody());
        $test_response = $this->app->handle(
            $this->createRequest('doAddApiToken', [], 'POST')->withParsedBody(['name' => 'Mine'])
        );
        $this->expectRedirect($test_response, $this->routeparser->urlFor('apiTokens'));

        $test_response = $this->app->handle(
            $this->createRequest('doRemoveApiToken', ['id' => (string)$token->getId()], 'POST')
                ->withParsedBody(['confirm' => '1'])
        );
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('allApiTokens'),
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertSame(0, $this->countTokens());
    }

    /**
     * Tokens of all members can be filtered on their owner, and on their status
     */
    public function testFilterAllTokens(): void
    {
        $this->setApi();
        $one = self::notNull($this->getMemberOne()->id);
        $two = self::notNull($this->getMemberTwo()->id);
        $this->storeToken($one, 'Lasting');
        $this->storeToken($one, 'Finished', '-1 day');
        $this->storeToken($two, 'Coming', '+1 day');
        //the one of an application is renewed: it is not seen as expired
        $client = (new OAuthClient($this->zdb))->setName('Agenda');
        $client->setRedirectUris('https://example.org/callback');
        $this->assertTrue($client->save());
        $this->assertTrue(
            (new ApiToken($this->zdb))
                ->setMemberId($two)
                ->setClient($client)
                ->setScopes([ApiToken::SCOPE_READ])
                ->setExpirationDate(new DateTimeImmutable('-1 hour'))
                ->save()
        );

        //reserved to those allowed to manage the API
        $this->logMemberOne();
        $this->expectAuthMiddlewareRefused(
            $this->app->handle($this->createRequest('filterAllApiTokens', [], 'POST'))
        );
        $this->flash_data = [];
        $this->login->logOut();

        $this->logSuperAdmin();
        $all = ['Lasting', 'Finished', 'Coming', 'Agenda'];
        $this->assertSame($all, $this->filterTokens([]));
        $this->assertSame(['Lasting', 'Finished'], $this->filterTokens(['member_filter' => (string)$one]));
        $this->assertSame(['Finished'], $this->filterTokens(['status_filter' => 'expired']));
        $this->assertSame(['Lasting', 'Coming', 'Agenda'], $this->filterTokens(['status_filter' => 'active']));
        $this->assertSame(
            ['Coming', 'Agenda'],
            $this->filterTokens(['member_filter' => (string)$two, 'status_filter' => 'active'])
        );
        $this->assertSame([], $this->filterTokens(['member_filter' => (string)$two, 'status_filter' => 'expired']));
        $body = (string)$this->app->handle($this->createRequest('allApiTokens'))->getBody();
        $this->assertStringContainsString('No API token matches these filters.', $body);
        $this->assertStringContainsString('<option value="' . $two . '" selected="selected">', $body);
        $this->assertStringContainsString('<option value="expired" selected="selected">', $body);

        //what makes no sense is ignored
        $this->assertSame($all, $this->filterTokens(['member_filter' => ['1'], 'status_filter' => ['expired']]));
        $this->assertSame($all, $this->filterTokens(['member_filter' => 'abc', 'status_filter' => 'none']));

        $this->filterTokens(['status_filter' => 'expired']);
        $this->assertSame($all, $this->filterTokens(['status_filter' => 'expired', 'clear_filter' => '']));
    }

    /**
     * Filter the tokens of all members
     *
     * @param array<string,mixed> $post Posted filters
     *
     * @return list<string> Names of the listed tokens
     */
    private function filterTokens(array $post): array
    {
        $this->expectRedirect(
            $this->app->handle($this->createRequest('filterAllApiTokens', [], 'POST')->withParsedBody($post)),
            $this->routeparser->urlFor('allApiTokens')
        );
        $test_response = $this->app->handle($this->createRequest('allApiTokens'));
        $this->expectOK($test_response);
        preg_match_all('/<label for="entry_sel_\d+">([^<]+)</', (string)$test_response->getBody(), $matches);
        return $matches[1];
    }

    /**
     * Routes the entries of a menu lead to, for the logged in account
     *
     * @param string $menu Menu key
     *
     * @return list<string>
     */
    private function routesOf(string $menu): array
    {
        $menus = $this->container->make(MainMenu::class)->getMenus();
        return isset($menus[$menu]) ? $menus[$menu]->getRouteNames() : [];
    }
}
