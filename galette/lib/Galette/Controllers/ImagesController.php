<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Core\Picture;
use Galette\Core\PictureSize;
use Galette\Entity\Adherent;

use function Safe\file_get_contents;
use function Safe\filemtime;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\preg_replace;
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
     * Browsers keep pictures, but ask each time whether they can use them: rights are checked again,
     * and contents are sent only when they have changed.
     *
     * @param Response    $response Response
     * @param Picture     $picture  Picture to send
     * @param PictureSize $size     Size to send it at
     * @param ?Request    $request  Request, to send nothing when the browser already has the picture
     */
    protected function sendResponse(
        Response $response,
        Picture $picture,
        PictureSize $size,
        ?Request $request = null
    ): Response {
        $path = $picture->getPath($size);
        $contents = file_get_contents($path);
        $etag = '"' . hash('xxh128', $contents) . '"';

        $response = $response
            //sent even without contents: PHP would tell it is HTML
            ->withHeader('Content-Type', $picture->getMime())
            ->withHeader('Cache-Control', 'private, no-cache')
            //replace the ones PHP sends along with the session
            ->withHeader('Expires', '0')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('ETag', $etag)
            ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', filemtime($path)) . ' GMT');

        if ($request !== null && $this->isKnown($request, $etag)) {
            return $response->withStatus(304);
        }

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        return $response
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withBody(new \Slim\Psr7\Stream($stream));
    }

    /**
     * Does the browser already have these contents?
     *
     * If-Modified-Since is not looked at: the picture sent depends on rights, and the default one is
     * older than the photo it stands for.
     *
     * @param Request $request Request
     * @param string  $etag    Tag of the contents to send
     */
    private function isKnown(Request $request, string $etag): bool
    {
        foreach (explode(',', $request->getHeaderLine('If-None-Match')) as $known) {
            //servers mark tags as weak when they compress contents
            if (preg_replace('/^W\//', '', trim($known)) === $etag) {
                return true;
            }
        }
        return false;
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
     * @param Request  $request  Request
     * @param Response $response Response
     * @param ?string  $size     Requested size
     */
    #[Route(
        name: 'logo',
        pattern: '/logo[/{size:thumb|thumb2x|full}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function logo(Request $request, Response $response, ?string $size = null): Response
    {
        return $this->sendResponse(
            response: $response,
            picture: $this->logo,
            size: $this->getSize($size),
            request: $request
        );
    }

    /**
     * Print logo route
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param ?string  $size     Requested size
     */
    #[Route(
        name: 'printLogo',
        pattern: '/print-logo[/{size:thumb|thumb2x|full}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function printLogo(Request $request, Response $response, ?string $size = null): Response
    {
        return $this->sendResponse(
            response: $response,
            picture: $this->print_logo,
            size: $this->getSize($size),
            request: $request
        );
    }

    /**
     * Photos
     *
     * @param Request  $request  Request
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
        Request $request,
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
            return $this->sendResponse(
                response: $response,
                picture: $adh->getPicture(),
                size: $requested,
                request: $request
            );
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

        return $this->sendResponse(response: $response, picture: $picture, size: $requested, request: $request);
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
