<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\tests\units;

use Galette\Access\AccessControl;
use Galette\Access\Ownership;
use Galette\Access\Roles;
use Galette\Core\AuthThrottle;
use Galette\Core\GaletteMail;
use Galette\Core\ParentInvitations;
use Galette\Entity\Adherent;
use Galette\Tests\Fixtures\RecordsMails;
use Galette\Tests\GaletteRoutingTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Family page and invitations between parents tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FamilyControllerTest extends GaletteRoutingTestCase
{
    use RecordsMails;

    protected int $seed = 20261231101112;
    private Adherent $one;
    private Adherent $two;
    private Adherent $child;
    private ParentInvitations $invitations;

    /**
     * Set up tests: member one has a child, member two is not related to them
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->one = clone $this->getMemberOne();
        $this->two = clone $this->getMemberTwo();
        $this->child = clone $this->createMember([
            'nom_adh' => 'Doe',
            'prenom_adh' => 'Johny',
            'parents' => [$this->one->id],
            'login_adh' => 'child.johny.doe' . $this->seed,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->invitations = new ParentInvitations($this->zdb);
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->recordMails();
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(AuthThrottle::TABLE);
        $delete->where(['scope' => AuthThrottle::SCOPE_PARENT_INVITATION]);
        $this->zdb->execute($delete);
        parent::tearDown();
    }

    /**
     * Log a member in
     *
     * @param bool $two Whether member two logs in, member one otherwise
     */
    private function log(bool $two = false): void
    {
        $this->login->logOut();
        $data = $two ? $this->dataAdherentTwo() : $this->dataAdherentOne();
        $this->assertTrue($this->login->login($data['login_adh'], $data['mdp_adh']));
    }

    /**
     * Post to a route
     *
     * @param string               $route Route name
     * @param array<string,mixed>  $post  Posted values
     * @param array<string,string> $args  Route arguments
     */
    private function post(string $route, array $post = [], array $args = []): ResponseInterface
    {
        return $this->app->handle($this->createRequest($route, $args, 'POST')->withParsedBody($post));
    }

    /**
     * Invite someone as a parent of the child
     *
     * @param string $email Email address
     * @param string $right Right to give
     * @param ?int   $child Child identifier, the one of member one per default
     */
    private function invite(string $email, string $right = '1', ?int $child = null): ResponseInterface
    {
        return $this->post('inviteParent', ['child' => (string)($child ?? $this->child->id), 'email' => $email, 'right' => $right]);
    }

    /**
     * Get the family page
     */
    private function page(): string
    {
        $test_response = $this->app->handle($this->createRequest('myFamily'));
        $this->expectOK($test_response);
        return (string)$test_response->getBody();
    }

    /**
     * Get the message an invitation answers with
     *
     * @param string $email Email address
     *
     * @return array<string, string[]>
     */
    private function invited(string $email): array
    {
        return [
            'success_detected' => [
                'If ' . $email . ' is the email address of a member, they are now invited to become a parent of '
                . $this->child->sname . '.'
            ]
        ];
    }

    /**
     * Get route arguments of the invitation of member two
     *
     * @return array<string, string>
     */
    private function received(): array
    {
        $received = $this->invitations->getReceived((int)$this->two->id);
        $this->assertCount(1, $received);
        return ['id' => (string)$received[0]['id']];
    }

    /**
     * Get the URL of the family page
     */
    private function url(): string
    {
        return $this->routeparser->urlFor('myFamily');
    }

    /**
     * Read the child again
     */
    private function child(): Adherent
    {
        $child = $this->container->make(Adherent::class);
        $this->assertTrue($child->load((int)$this->child->id));
        return $child;
    }

    /**
     * Get stored rights of the parents of the child
     *
     * @return array<int, bool>
     */
    private function parents(): array
    {
        return $this->child()->getStoredParentsRights();
    }

    /**
     * A parent invites another member, who accepts
     */
    public function testInviteAndAccept(): void
    {
        $one = (int)$this->one->id;
        $two = (int)$this->two->id;
        $this->log();
        $page = $this->page();
        $this->assertStringContainsString('id="family_children"', $page);
        $this->assertStringContainsString('Invite another parent', $page);
        $this->assertStringNotContainsString('id="family_sent"', $page);

        //nothing tells whether a member has the address: same answer, and the invitation waits the same way
        $this->expectRedirect($this->invite('nobody@example.com'), $this->url(), $this->invited('nobody@example.com'));
        $sent = $this->invitations->getSent($one);
        $this->assertCount(1, $sent);
        $this->assertSame('nobody@example.com', $sent[0]['email']);
        $this->assertNull($sent[0]['parent']);
        $this->assertSame([], $this->getRecordedMails());
        $this->assertTrue($this->invitations->cancel($sent[0]['id'], $one));

        $email = mb_strtoupper((string)$this->two->email);
        $this->expectRedirect($this->invite($email), $this->url(), $this->invited($email));
        $sent = $this->invitations->getSent($one);
        $this->assertCount(1, $sent);
        $this->assertSame(
            [
                'child' => (int)$this->child->id,
                'email' => (string)$this->two->email,
                'parent' => $two,
                'inviter' => $one,
                'can_edit' => true,
                'expiration' => ParentInvitations::getExpirationDate()
            ],
            array_slice($sent[0], 1)
        );
        $this->assertSame($sent, $this->invitations->getReceived($two));
        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([$this->two->email], $mails[0]['recipients']);
        $this->assertStringContainsString($this->one->sname, $mails[0]['body']);
        $this->assertStringContainsString($this->child->sname, $mails[0]['body']);
        $this->assertStringNotContainsString('{', $mails[0]['subject'] . $mails[0]['body']);

        //once is enough
        $this->expectRedirect($this->invite((string)$this->two->email, '0'), $this->url(), $this->invited((string)$this->two->email));
        $this->assertSame($sent, $this->invitations->getSent($one));
        $this->assertCount(1, $this->getRecordedMails());
        $page = $this->page();
        $this->assertStringContainsString('id="family_sent"', $page);
        //listed by its address, not by the name of who has it
        $this->assertStringNotContainsString($this->two->sname, $page);

        //an invitation grants nothing
        $this->log(two: true);
        $this->assertSame([], (new Ownership($this->zdb))->childrenIds($two));
        $this->assertFalse($this->container->get(AccessControl::class)->can('member:read', $this->child));
        $this->assertTrue($this->invitations->concerns($two));
        $page = $this->page();
        $this->assertStringContainsString('invites you to become a parent of', $page);
        $this->assertStringNotContainsString((string)$this->one->email, $page);

        //announced on every page, until it is hidden: the family page still shows it
        $announced = $this->invitations->getAnnounced($this->login);
        $this->assertCount(1, $announced);
        $this->assertStringContainsString(
            $announced[0]['inviter'] . ' invites you to become a parent of ' . $announced[0]['child'],
            $page
        );
        $this->assertTrue($announced[0]['can_edit']);
        $this->assertSame(
            [],
            $this->invitations->getAnnounced($this->login, [ParentInvitations::COOKIE . $announced[0]['id'] => '1'])
        );
        $this->assertStringNotContainsString('family-invitation-hide', $page);
        $this->assertStringContainsString(
            'family-invitation-hide',
            $this->container->get(\Slim\Views\Twig::class)->fetch(
                'pages/desktop.html.twig',
                [
                    'show_dashboard' => '1',
                    'has_news' => false,
                    'hide_telemetry' => true,
                    'telemetry_reminder' => false,
                    'mails_need_url' => false
                ]
            )
        );

        $args = $this->received();
        $this->expectRedirect(
            $this->post('acceptParentInvitation', [], $args),
            $this->url(),
            ['success_detected' => ['You are now a parent of ' . $this->child->sname . '.']]
        );
        $this->assertSame([$one => true, $two => true], $this->parents());
        $this->assertSame([], $this->invitations->getReceived($two));
        $this->assertTrue($this->container->get(AccessControl::class)->can('member:edit', $this->child()));

        //nothing left to answer
        $this->expectRedirect(
            $this->post('acceptParentInvitation', [], $args),
            $this->url(),
            ['error_detected' => ['This invitation is no longer valid.']]
        );
        $this->expectRedirect(
            $this->post('refuseParentInvitation', [], $args),
            $this->url(),
            ['error_detected' => ['This invitation is no longer valid.']]
        );
    }

    /**
     * An invited parent may only see the child; invitations are refused or cancelled
     */
    public function testReadOnlyRefuseAndCancel(): void
    {
        $one = (int)$this->one->id;
        $two = (int)$this->two->id;
        $email = (string)$this->two->email;

        $this->log();
        $this->invite($email, '0');
        $args = $this->received();
        $this->log(two: true);
        //only who sent it cancels it
        $this->expectFlashData($this->invited($email));
        $this->expectRedirect(
            $this->post('cancelParentInvitation', [], $args),
            $this->url(),
            ['error_detected' => ['This invitation is no longer valid.']]
        );
        $this->expectRedirect(
            $this->post('refuseParentInvitation', [], $args),
            $this->url(),
            ['success_detected' => ['The invitation has been refused.']]
        );
        $this->assertSame([$one => true], $this->parents());
        $this->assertFalse($this->invitations->concerns($two));

        $this->log();
        $this->invite($email, '0');
        $this->expectFlashData($this->invited($email));
        //only who received it refuses it
        $this->expectRedirect(
            $this->post('refuseParentInvitation', [], $this->received()),
            $this->url(),
            ['error_detected' => ['This invitation is no longer valid.']]
        );
        $this->expectRedirect(
            $this->post('cancelParentInvitation', [], $this->received()),
            $this->url(),
            ['success_detected' => ['The invitation has been cancelled.']]
        );
        $this->assertSame([], $this->invitations->getReceived($two));

        $this->invite($email, '0');
        $this->flash_data = [];
        $this->log(two: true);
        $this->post('acceptParentInvitation', [], $this->received());
        $this->flash_data = [];
        $this->assertSame([$one => true, $two => false], $this->parents());
        $access = $this->container->get(AccessControl::class);
        $this->assertTrue($access->can('member:read', $this->child()));
        $this->assertFalse($access->can('member:edit', $this->child()));

        //who can only see a child does not invite
        $this->assertStringNotContainsString('id="family_invite"', $this->page());
        $this->assertSame(404, $this->invite('nobody@example.com')->getStatusCode());
    }

    /**
     * Who cannot invite, and who cannot be invited
     */
    public function testNotAllowed(): void
    {
        $one = (int)$this->one->id;
        $email = (string)$this->two->email;
        $attached = $this->createMember([
            'nom_adh' => 'Doe',
            'prenom_adh' => 'Jane',
            'email_adh' => 'jane.doe' . $this->seed . '@example.com',
            'parents' => [$this->two->id],
            'login_adh' => 'child.jane.doe' . $this->seed,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->assertSame([(int)$this->two->id], $attached->getStoredParentIds());

        //not a parent of the child
        $this->log(two: true);
        $this->assertSame(404, $this->invite((string)$this->one->email)->getStatusCode());
        //they invite for their own child only
        $page = $this->page();
        $this->assertStringContainsString('<option value="' . $attached->id . '"', $page);
        $this->assertStringNotContainsString('<option value="' . $this->child->id . '"', $page);

        //the super administrator is not a member
        $this->logSuperAdmin();
        $this->assertSame(404, $this->app->handle($this->createRequest('myFamily'))->getStatusCode());
        $this->assertSame(404, $this->invite($email)->getStatusCode());

        //parents invite as long as their role lets them
        $this->revokeFromRole(Roles::MEMBER, 'member:invite-parent');
        try {
            $this->log();
            $this->assertStringNotContainsString('id="family_invite"', $this->page());
            $this->assertSame(404, $this->invite($email)->getStatusCode());
        } finally {
            $this->grantToRole(Roles::MEMBER, 'member:invite-parent');
        }

        $this->log();
        $this->expectRedirect(
            $this->invite('not an address'),
            $this->url(),
            ['error_detected' => ['Please enter the email address of the member to invite.']]
        );
        //themselves, their child, and a member who is attached to a parent have nothing to answer
        foreach ([(string)$this->one->email, (string)$attached->email] as $address) {
            $this->expectRedirect($this->invite($address), $this->url(), $this->invited($address));
        }
        $this->assertSame([null, null], array_column($this->invitations->getSent($one), 'parent'));
        $this->assertSame([], $this->invitations->getReceived((int)$attached->id));
        $this->assertSame([], $this->getRecordedMails());

        //an inactive member cannot log in to answer
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['activite_adh' => false])->where([Adherent::PK => $this->two->id]);
        $this->zdb->execute($update);
        $this->expectRedirect($this->invite($email), $this->url(), $this->invited($email));
        $this->assertSame([], $this->invitations->getReceived((int)$this->two->id));
        $this->assertSame([], $this->getRecordedMails());
    }

    /**
     * An invitation expires, and is worth nothing once whoever sent it cannot change the child
     */
    public function testExpiredAndRevoked(): void
    {
        $one = (int)$this->one->id;
        $two = (int)$this->two->id;
        $gone = ['error_detected' => ['This invitation is no longer valid.']];

        $this->log();
        $this->invite((string)$this->two->email);
        $this->flash_data = [];
        $args = $this->received();
        $update = $this->zdb->update(ParentInvitations::TABLE);
        $update->set(['creation_date' => date('Y-m-d H:i:s', time() - (ParentInvitations::VALIDITY + 1) * 86400)]);
        $this->zdb->execute($update);
        $this->log(two: true);
        $this->expectRedirect($this->post('acceptParentInvitation', [], $args), $this->url(), $gone);
        $this->assertSame([$one => true], $this->parents());

        $this->log();
        $this->invite((string)$this->two->email);
        $this->flash_data = [];
        $args = $this->received();
        $update = $this->zdb->update(Adherent::PARENTS_TABLE);
        $update->set(['can_edit' => false])->where([Adherent::PK => $this->child->id]);
        $this->zdb->execute($update);
        $this->log(two: true);
        $this->expectRedirect($this->post('acceptParentInvitation', [], $args), $this->url(), $gone);
        $this->assertSame([$one => false], $this->parents());
        $this->assertSame([], $this->invitations->getReceived($two));
    }

    /**
     * Few invitations wait for a child, and few are sent in an hour
     */
    public function testLimits(): void
    {
        $child = (int)$this->child->id;
        $this->log();
        for ($i = 0; $i < ParentInvitations::MAX_PENDING; ++$i) {
            $member = $this->createMember([
                'nom_adh' => 'Doe',
                'prenom_adh' => 'Parent ' . $i,
                'email_adh' => 'parent' . $i . '.' . $this->seed . '@example.com',
                'login_adh' => 'parent' . $i . '.doe' . $this->seed,
                'fingerprint' => 'FAKER' . $this->seed
            ]);
            $this->assertFalse($this->invitations->isFull($child));
            $this->assertSame(
                (int)$member->id,
                $this->invitations->invite(
                    child: $this->child,
                    inviter_id: (int)$this->one->id,
                    email: (string)$member->email,
                    can_edit: true
                )
            );
        }
        $this->assertTrue($this->invitations->isFull($child));
        $this->expectRedirect(
            $this->invite((string)$this->two->email),
            $this->url(),
            ['error_detected' => ['Too many invitations are waiting for ' . $this->child->sname . '. Cancel one, or wait for an answer.']]
        );
        $this->assertSame([], $this->invitations->getReceived((int)$this->two->id));

        for ($i = 1; $i < 10; ++$i) {
            $this->assertSame(301, $this->invite('nobody' . $i . '@example.com')->getStatusCode());
        }
        $this->flash_data = [];
        $this->expectRedirect(
            $this->invite('nobody@example.com'),
            $this->url(),
            ['error_detected' => ['Too many requests. Please try again later.']]
        );
    }

    /**
     * Members who have a family are shown the way to it
     */
    public function testNavigation(): void
    {
        $routes = function (): array {
            $entries = $this->container->make(\Galette\Navigation\Dashboards::class)->getMyEntries();
            return array_map(static fn($entry): string => (string)$entry->route?->name, $entries);
        };

        $this->log();
        $this->assertContains('myFamily', $routes());
        $this->log(two: true);
        $this->assertNotContains('myFamily', $routes());

        $this->assertNotNull(
            $this->invitations->invite(
                child: $this->child,
                inviter_id: (int)$this->one->id,
                email: (string)$this->two->email,
                can_edit: true
            )
        );
        $this->assertContains('myFamily', $routes());

        //from the card of their child
        $this->log();
        $test_response = $this->app->handle($this->createRequest('member', ['id' => (string)$this->child->id]));
        $this->expectOK($test_response);
        $this->assertStringContainsString('?child=' . $this->child->id . '#family_invite', (string)$test_response->getBody());
    }
}
