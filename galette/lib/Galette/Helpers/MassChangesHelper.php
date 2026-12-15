<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Galette\DynamicFields\Boolean;
use Galette\DynamicFields\DynamicField;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Mass changes in controllers
 *
 * Controllers using it must extend AbstractController.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
trait MassChangesHelper
{
    /**
     * Posted key of each dynamic field
     *
     * @param array<int, DynamicField> $fields Dynamic fields
     *
     * @return array<string, true> Posted key as key
     */
    private function getDynamicFieldsMassKeys(array $fields): array
    {
        $keys = [];
        foreach ($fields as $field) {
            $keys['info_field_' . $field->getId() . '_1'] = true;
        }
        return $keys;
    }

    /**
     * Dynamic fields changes chosen on the mass change form
     *
     * A yes/no field is changed even without a posted value: an unchecked box is not posted.
     *
     * @param array<int, DynamicField> $fields Dynamic fields
     * @param array<string, mixed>     $post   Posted data
     *
     * @return array<string, array<string, mixed>>
     */
    private function getDynamicFieldsMassChanges(array $fields, array $post): array
    {
        $changes = [];
        foreach ($fields as $field) {
            $mass_id = 'mass_info_field_' . $field->getId();
            $field_id = 'info_field_' . $field->getId() . '_1';
            if (
                isset($post[$mass_id])
                && (isset($post[$field_id]) || $field instanceof Boolean)
            ) {
                $changes[$field_id] = [
                    'label' => $field->getName(),
                    'value' => $post[$field_id] ?? 0
                ];
            }
        }
        return $changes;
    }

    /**
     * Flash mass change result
     *
     * @param int           $mass    Number of changed entries
     * @param array<string> $errors  Errors
     * @param string        $success Success message, when entries have been changed
     *
     * @return array<string> Flashed errors
     */
    private function flashMassChangeResult(int $mass, array $errors, string $success): array
    {
        if ($mass !== 0) {
            $this->flash->addMessage(
                'success_detected',
                $success
            );
        } elseif (!count($errors)) {
            $errors[] = _T('Something went wrong during mass edition!');
        }

        foreach ($errors as $error) {
            $this->flash->addMessage(
                'error_detected',
                $error
            );
        }

        return $errors;
    }

    /**
     * Mass change response: a redirection, or a JSON result for AJAX requests
     *
     * @param Request       $request      PSR Request
     * @param Response      $response     PSR Response
     * @param string        $redirect_url Redirection URL
     * @param array<string> $errors       Errors
     */
    private function getMassChangeResponse(Request $request, Response $response, string $redirect_url, array $errors): Response
    {
        if (!$this->isAjax($request)) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $redirect_url);
        }

        return $this->withJson(
            $response,
            [
                'success' => count($errors) === 0
            ]
        );
    }
}
