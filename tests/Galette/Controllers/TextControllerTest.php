<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Entity\Texts;
use Galette\Tests\GaletteRoutingTestCase;

use function Safe\json_decode;

/**
 * Emails texts controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TextControllerTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261219190512;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->zdb->execute($this->zdb->delete(Texts::TABLE));
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get stored texts
     *
     * @return array<int, array<string, mixed>>
     */
    private function getStored(): array
    {
        return $this->zdb->execute($this->zdb->select(Texts::TABLE))->toArray();
    }

    /**
     * Store a text
     *
     * @param string $subject Subject
     * @param string $body    Body
     * @param string $ref     Ref code
     */
    private function store(string $subject, string $body, string $ref = 'pwd'): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle(
            $this->createRequest('storeText', [], 'POST')->withParsedBody([
                'cur_lang'      => 'fr_FR',
                'cur_ref'       => $ref,
                'text_subject'  => $subject,
                'text_body'     => $body
            ])
        );
    }

    /**
     * Assert a text has been stored, and reset flash messages
     *
     * @param \Psr\Http\Message\ResponseInterface $test_response Response
     */
    private function expectStored(\Psr\Http\Message\ResponseInterface $test_response): void
    {
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('editText', ['lang' => 'fr_FR', 'ref' => 'pwd']),
            ['success_detected' => ["Email: 'Lost password email' has been successfully modified."]]
        );
    }

    /**
     * Get content of a page
     *
     * @param string               $route Route name
     * @param array<string,string> $args  Route arguments
     */
    private function getPage(string $route, array $args): string
    {
        $test_response = $this->app->handle($this->createRequest($route, $args));
        $this->expectOK($test_response);
        return (string)$test_response->getBody();
    }

    /**
     * Texts are for those who can edit templates
     */
    public function testAccess(): void
    {
        $args = ['lang' => 'fr_FR', 'ref' => 'pwd'];
        $this->expectLogin($this->app->handle($this->createRequest('texts')));

        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $requests = [
            $this->createRequest('texts'),
            $this->createRequest('changeText', [], 'POST')->withParsedBody(['sel_lang' => 'fr_FR']),
            $this->createRequest('editText', $args),
            $this->createRequest('storeText', [], 'POST')->withParsedBody([]),
            $this->createRequest('confirmResetText', $args),
            $this->createRequest('resetText', $args, 'POST')->withParsedBody(['confirm' => '1']),
        ];
        foreach ($requests as $request) {
            $this->expectAuthMiddlewareRefused($this->app->handle($request));
        }
    }

    /**
     * List texts of a language, with their state
     */
    public function testList(): void
    {
        $this->logSuperAdmin();

        $body = $this->getPage('texts', ['lang' => 'fr_FR']);
        $this->assertStringContainsString('All texts are the default ones', $body);
        $this->assertStringContainsString($this->routeparser->urlFor('editText', ['lang' => 'fr_FR', 'ref' => 'pwd']), $body);
        //labels are in the language of the user, not in the one of the texts
        $this->assertStringContainsString('Lost password email', $body);

        $this->expectRedirect(
            $this->app->handle($this->createRequest('changeText', [], 'POST')->withParsedBody(['sel_lang' => 'fr_FR'])),
            $this->routeparser->urlFor('texts', ['lang' => 'fr_FR'])
        );

        $this->expectStored($this->store('Mon sujet', 'Mon texte'));
        $body = $this->getPage('texts', ['lang' => 'fr_FR']);
        $this->assertStringContainsString('Customized texts: 1 of 18', $body);
        $this->assertStringContainsString('All texts are the default ones', $this->getPage('texts', ['lang' => 'en_US']));
    }

    /**
     * Edit a text, then go back to the default one
     */
    public function testEdit(): void
    {
        $this->logSuperAdmin();
        $args = ['lang' => 'fr_FR', 'ref' => 'pwd'];
        $edit_url = $this->routeparser->urlFor('editText', $args);
        $reset_url = $this->routeparser->urlFor('confirmResetText', $args);

        $body = $this->getPage('editText', $args);
        $default = $this->container->get(Texts::class)->getDefault('pwd', 'fr_FR');
        $this->assertNotNull($default);
        $this->assertStringContainsString(htmlspecialchars($default['tbody']), $body);
        $this->assertStringNotContainsString($reset_url, $body);

        $this->expectStored($this->store('Mon sujet', "Un\r\ndeux"));
        $this->assertCount(1, $this->getStored());
        $body = $this->getPage('editText', $args);
        $this->assertStringContainsString('Mon sujet', $body);
        $this->assertStringContainsString("Un\ndeux", $body);
        $this->assertStringContainsString($reset_url, $body);
        $this->assertStringNotContainsString('The default text has changed', $body);

        //default text has changed since then
        $update = $this->zdb->update(Texts::TABLE);
        $this->zdb->execute($update->set(['tdefault_sum' => 'former'])->where(['tref' => 'pwd']));
        $this->assertStringContainsString('The default text has changed', $this->getPage('editText', $args));

        //saved again: it is kept
        $this->expectStored($this->store('Mon sujet', "Un\r\ndeux"));
        $this->assertStringNotContainsString('The default text has changed', $this->getPage('editText', $args));

        $this->assertStringContainsString('will be lost', $this->getPage('confirmResetText', $args));
        $this->assertCount(1, $this->getStored());

        //not confirmed
        $this->expectRedirect(
            $this->app->handle($this->createRequest('resetText', $args, 'POST')->withParsedBody([])),
            $edit_url,
            ['error_detected' => ['Removal has not been confirmed!']]
        );
        $this->assertCount(1, $this->getStored());

        $test_response = $this->app->handle(
            $this->createRequest('resetText', $args, 'POST')->withParsedBody(['confirm' => '1', 'ajax' => 'true'])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['success' => true], json_decode((string)$test_response->getBody(), associative: true));
        $this->expectFlashData(['success_detected' => ["The default text is used again for email 'Lost password email'."]]);
        $this->assertCount(0, $this->getStored());
    }

    /**
     * Saving the default text stores nothing
     */
    public function testStoreDefault(): void
    {
        $this->logSuperAdmin();
        $default = $this->container->get(Texts::class)->getDefault('pwd', 'fr_FR');
        $this->assertNotNull($default);
        $this->expectRedirect(
            $this->store($default['tsubject'], str_replace("\n", "\r\n", $default['tbody'])),
            $this->routeparser->urlFor('editText', ['lang' => 'fr_FR', 'ref' => 'pwd']),
            ['success_detected' => ["Email 'Lost password email' is the same as the default one, and will follow its updates."]]
        );
        $this->assertCount(0, $this->getStored());
    }

    /**
     * Unknown languages and texts are not found
     */
    public function testUnknown(): void
    {
        $this->logSuperAdmin();
        $requests = [
            $this->createRequest('texts', ['lang' => 'xx_XX']),
            $this->createRequest('editText', ['lang' => 'xx_XX', 'ref' => 'pwd']),
            $this->createRequest('editText', ['lang' => 'fr_FR', 'ref' => 'unknown']),
            $this->createRequest('confirmResetText', ['lang' => 'fr_FR', 'ref' => 'unknown']),
        ];
        foreach ($requests as $request) {
            $this->assertSame(404, $this->app->handle($request)->getStatusCode());
        }
        $this->assertSame(404, $this->store('Sujet', 'Texte', 'unknown')->getStatusCode());
        $this->assertCount(0, $this->getStored());
    }
}
