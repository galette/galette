<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Slim\Psr7\Response;
use Galette\Core\Picture;
use Galette\Core\PictureSize;
use Galette\Entity\Adherent;

use function Safe\file_get_contents;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rewind;

/**
 * Galette images controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ImagesController extends AbstractController
{
    /**
     * Send response
     *
     * @param Response    $response Response
     * @param Picture     $picture  Picture to send
     * @param PictureSize $size     Size to send it at
     */
    protected function sendResponse(Response $response, Picture $picture, PictureSize $size): Response
    {
        $response = $response->withHeader('Content-Type', $picture->getMime())
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Expires', '0')
            ->withHeader('Cache-Control', 'must-revalidate')
            ->withHeader('Pragma', 'public');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, file_get_contents($picture->getPath($size)));
        rewind($stream);

        return $response->withBody(new \Slim\Psr7\Stream($stream));
    }

    /**
     * Get the size a picture is asked at
     *
     * @param ?string $size Size from the route; the displayed one when missing
     */
    private function getSize(?string $size): PictureSize
    {
        return PictureSize::tryFrom((string)$size) ?? PictureSize::Thumb;
    }

    /**
     * Logo route
     *
     * @param Response $response Response
     * @param ?string  $size     Requested size
     */
    #[Route(
        name: 'logo',
        pattern: '/logo[/{size:thumb|thumb2x|full}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function logo(Response $response, ?string $size = null): Response
    {
        return $this->sendResponse($response, $this->logo, $this->getSize($size));
    }

    /**
     * Print logo route
     *
     * @param Response $response Response
     * @param ?string  $size     Requested size
     */
    #[Route(
        name: 'printLogo',
        pattern: '/print-logo[/{size:thumb|thumb2x|full}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function printLogo(Response $response, ?string $size = null): Response
    {
        return $this->sendResponse($response, $this->print_logo, $this->getSize($size));
    }

    /**
     * Photos
     *
     * @param Response $response Response
     * @param int      $id       Member id
     * @param Adherent $adh      Member
     * @param Picture  $picture  Picture sent when the member's one cannot be seen
     * @param ?string  $size     Requested size
     */
    #[Route(
        name: 'photo',
        pattern: '/photo/{id:\d+}[/{size:thumb|thumb2x|full}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function photo(
        Response $response,
        int $id,
        Adherent $adh,
        Picture $picture,
        ?string $size = null
    ): Response {
        $adh->disableDep('dues');
        if (!$this->login->isGroupManager()) {
            //if logged-in user is a group manager, we have to check
            //he manages a group requested member belongs to.
            $adh->disableDep('groups');
        }
        $adh->load($id);

        $requested = $this->getSize($size);
        if ($adh->canShowPhoto($this->login)) {
            return $this->sendResponse($response, $adh->getPicture(), $requested);
        }

        if ($this->isInPublicGallery($adh)) {
            //galleries display small pictures: the stored one is not handed to their visitors
            if ($requested === PictureSize::Full) {
                $requested = PictureSize::Thumb2x;
            }
            $stored = $adh->getPicture();
            //not even when its smaller version cannot be made
            if ($stored->fitsIn($requested) || $stored->getPath($requested) !== $stored->getPath()) {
                $picture = $stored;
            }
        }

        return $this->sendResponse($response, $picture, $requested);
    }

    /**
     * Is member displayed in one of the galleries current user can see?
     *
     * Same criteria as public lists, see {@link \Galette\Repository\Members}
     *
     * @param Adherent $adh Member
     */
    private function isInPublicGallery(Adherent $adh): bool
    {
        if (!$adh->appearsInMembersList()) {
            return false;
        }

        if (
            $this->preferences->showPublicPage($this->login, 'pref_publicpages_visibility_membersgallery')
            && $adh->isActive()
            && $adh->isUp2Date()
        ) {
            return true;
        }

        return $this->preferences->showPublicPage($this->login, 'pref_publicpages_visibility_staffgallery')
            && ($adh->isStaff()
                || $this->preferences->pref_bool_groupsmanagers_are_staff
                    && $adh->getManagedGroups() !== []);
    }
}
