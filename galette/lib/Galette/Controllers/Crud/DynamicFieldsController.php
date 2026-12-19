<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Galette\Core\Galette;
use Galette\Core\Preferences;
use Galette\Interfaces\AccessManagementInterface;
use Galette\Interfaces\DynamicsInterface;
use Galette\IO\File;
use Galette\Controllers\Attributes\Route;
use Galette\Repository\DynamicFieldsSet;
use Throwable;
use Galette\Controllers\CrudController;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\DynamicFields\DynamicField;
use Galette\DynamicFields\File as FileField;
use Analog\Analog;
use Galette\Core\Logs;

use function Safe\file_get_contents;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rename;
use function Safe\rewind;

/**
 * Galette dynamic fields controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeDynamicField',
    pattern: '/fields/dynamic/remove/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveDynamicField',
    pattern: '/fields/dynamic/remove/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class DynamicFieldsController extends CrudController
{
    // CRUD - Create

    /**
     * Add page
     *
     * @param ?string $form_name Form name
     */
    #[Route(
        name: 'addDynamicField',
        pattern: '/fields/dynamic/add/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response, ?string $form_name = null): Response
    {
        $params = [
            'page_title'        => _T("Add field"),
            'form_name'         => $form_name,
            'action'            => 'add',
            'perm_names'        => DynamicField::getPermissionsList(),
            'mode'              => (($this->isAjax($request)) ? 'ajax' : ''),
            'field_type_names'  => DynamicField::getFieldsTypesNames()
        ];

        if ($this->session->dynamicfieldtype) {
            $params['df'] = $this->session->dynamicfieldtype;
            $this->session->dynamicfieldtype = null;
        }

        // display page
        $this->view->render(
            $response,
            'pages/configuration_dynamic_field_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Add action
     *
     * @param string $form_name Form name
     */
    #[Route(
        name: 'doAddDynamicField',
        pattern: '/fields/dynamic/add/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response, string $form_name = 'adh'): Response
    {
        $post = $this->getPostedData($request);
        $post['form_name'] = $form_name;

        $error_detected = [];
        $warning_detected = [];
        $success_detected = [];

        if (isset($post['cancel'])) {
            return $this->redirectToCancelUri($request, $response);
        }

        $df = DynamicField::getFieldType($this->zdb, (int)$post['field_type']);

        try {
            $df->store($post);
            $error_detected = $df->getErrors();
            $warning_detected = $df->getWarnings();
        } catch (Throwable $e) {
            $msg = 'An error occurred adding new dynamic field.';
            Logs::exception($e, $msg, Analog::ERROR);
            if (Galette::isDebugEnabled()) {
                throw $e;
            }
            $error_detected[] = _T('An error occurred adding dynamic field :(');
        }

        if (count($error_detected) === 0) {
            $success_detected[] = _T('Dynamic field has been successfully stored!');
        }

        //handle redirections
        if (count($error_detected) > 0) {
            //something went wrong :'(
            $this->session->dynamicfieldtype = $df;
            $redirect_url = $this->routeparser->urlFor(
                'addDynamicField',
                ['form_name' => $form_name]
            );
        } elseif (!$df instanceof \Galette\DynamicFields\Separator) {
            $redirect_url = $this->routeparser->urlFor(
                'editDynamicField',
                [
                    'form_name' => $form_name,
                    'id'        => (string)$df->getId()
                ]
            );
        } else {
            $redirect_url = $this->routeparser->urlFor(
                'configureDynamicFields',
                ['form_name' => $form_name]
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            warnings: $warning_detected,
            errors: $error_detected
        );
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param string|null     $option    One of 'page' or 'order'
     * @param int|string|null $value     Value of the option
     * @param string          $form_name Form name
     */
    #[Route(
        name: 'configureDynamicFields',
        pattern: '/fields/dynamic/configure[/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}]',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        int|string|null $value = null,
        string $form_name = 'adh'
    ): Response {
        if (isset($_POST['form_name']) && isset(DynamicFieldsSet::getClasses()[$_POST['form_name']])) {
            $form_name = $_POST['form_name'];
        }
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $fields_list = $fields->getList($form_name, inaccessible: true);

        $params = [
            'fields_list'       => $fields_list,
            'form_name'         => $form_name,
            'form_title'        => DynamicField::getFormTitle($form_name),
            'page_title'        => _T("Dynamic fields"),
            'html_editor'       => true,
            'html_editor_active' => $this->preferences->pref_editor_enabled,
            'documentation'     => 'usermanual/configuration.html#dynamic-fields'

        ];

        $tpl = 'pages/configuration_dynamic_fields.html.twig';
        //Render directly template if we called from ajax,
        //render in a full page otherwise
        if (
            ($this->isAjax($request))
            || isset($request->getQueryParams()['ajax'])
            && $request->getQueryParams()['ajax'] == 'true'
        ) {
            $tpl = 'elements/edit_dynamic_fields.html.twig';
        } else {
            $all_forms = DynamicField::getFormsNames();
            $params['all_forms'] = $all_forms;
        }

        // display page
        $this->view->render(
            $response,
            $tpl,
            $params
        );
        return $response;
    }

    /**
     * Filtering
     */
    public function filter(Request $request, Response $response): Response
    {
        //no filtering
        return $response;
    }

    /**
     * Get a dynamic file
     *
     * @param string $form_name Form name
     * @param int    $id        Object ID
     * @param int    $fid       Dynamic fields ID
     * @param int    $pos       Dynamic field position
     * @param string $name      File name
     */
    #[Route(
        name: 'getDynamicFile',
        pattern: '/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}/{id:\d+}/file/{fid:\d+}/{pos:\d+}/{name}',
        methods: ['GET']
    )]
    public function getDynamicFile(
        Response $response,
        string $form_name,
        int $id,
        int $fid,
        int $pos,
        string $name
    ): Response {
        $object = $this->getDynamicFileObject($form_name, $id);
        $field = $object?->getDynamicFields()->getFields()[$fid] ?? null;

        //object cannot be reached, field does not exist or is not a file
        if ($object === null || !$field instanceof FileField) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->getDynamicFileRedirectUrl($form_name, $id)
            );
        }

        $filename = $field->getFileName($id, $pos);
        if (DynamicFieldsSet::getFormProvider($form_name) === null) {
            //plugin forms never had old names
            $this->renameLegacyDynamicFile(field: $field, id: $id, pos: $pos, form_name: $form_name);
        }

        //a file left on disk once its value is gone is not sent
        $stored = $this->isDynamicFileStored($object, $fid, $pos);

        if ($stored && file_exists(GALETTE_FILES_PATH . $filename)) {
            $type = File::getMimeType(GALETTE_FILES_PATH . $filename);

            $response = $response->withHeader('Content-Description', 'File Transfer')
                ->withHeader('Content-Type', $type)
                ->withHeader('Content-Disposition', 'attachment;filename="' . $name . '"')
                ->withHeader('Pragma', 'no-cache')
                ->withHeader('Content-Transfer-Encoding', 'binary')
                ->withHeader('Expires', '0')
                ->withHeader('Cache-Control', 'must-revalidate')
                ->withHeader('Pragma', 'public');

            $stream = fopen('php://memory', 'r+');
            fwrite($stream, file_get_contents(GALETTE_FILES_PATH . $filename));
            rewind($stream);

            return $response->withBody(new \Slim\Psr7\Stream($stream));
        } else {
            Analog::log(
                'A request has been made to get a dynamic file named `'
                . $filename . '` that does not exists.',
                Analog::WARNING
            );

            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("The file does not exists or cannot be read :(")],
                redirect_url: $this->getDynamicFileRedirectUrl($form_name, $id)
            );
        }
    }

    /**
     * Get the object a dynamic file belongs to, if the current user can reach it
     *
     * @param string $form_name Form name
     * @param int    $id        Object ID
     */
    private function getDynamicFileObject(string $form_name, int $id): ?DynamicsInterface
    {
        $provider = DynamicFieldsSet::getFormProvider($form_name);
        if ($provider !== null) {
            //plugins load their objects, and tell whether the user can see them
            $object = $provider->getDynamicFormObject($form_name, $id, $this->login);
            $object_class = DynamicFieldsSet::getClasses()[$form_name];
            //a subclass may belong to a form of its own, the provider did not open
            return $object instanceof $object_class && $object->getFormName() === $form_name ? $object : null;
        }

        $object_class = DynamicFieldsSet::getCoreClasses()[$form_name] ?? null;
        if ($object_class === null) {
            return null;
        }
        if ($object_class === Preferences::class) {
            //settings are a single object, nothing to load but its dynamic fields,
            //that are restricted according to the current login: a settings file
            //goes to whoever can see its field
            return $this->factory->make(Preferences::class, ['load' => false]);
        }

        $object = $this->factory->make($object_class);
        //objects the current user cannot reach are not loaded; files also require access to their object
        $loaded = $object
            ->disableAllDeps()
            ->enableDep('dynamics')
            ->load($id);
        return $loaded && $object instanceof AccessManagementInterface && $object->canShow($this->login) ? $object : null;
    }

    /**
     * Rename a dynamic file still stored under its old name, of the member form
     *
     * @param FileField $field     File field
     * @param int       $id        Object ID
     * @param int       $pos       Dynamic field position
     * @param string    $form_name Form name
     */
    private function renameLegacyDynamicFile(FileField $field, int $id, int $pos, string $form_name): void
    {
        $filename = $field->getFileName($id, $pos);
        if ($form_name === 'member' || file_exists(GALETTE_FILES_PATH . $filename)) {
            return;
        }

        //handle old names for non adh dynamic files
        $test_filename = $field->getFileName($id, $pos, 'member');
        if (file_exists(GALETTE_FILES_PATH . $test_filename)) {
            //rename old file to new name
            rename(GALETTE_FILES_PATH . $test_filename, GALETTE_FILES_PATH . $filename);
        }
    }

    /**
     * Does an object still hold a value for a dynamic file occurrence?
     *
     * @param DynamicsInterface $object Object the file belongs to
     * @param int               $fid    Dynamic field ID
     * @param int               $pos    Dynamic field position
     */
    private function isDynamicFileStored(DynamicsInterface $object, int $fid, int $pos): bool
    {
        $dynamics = $object->getDynamicFields();
        if (!in_array($pos, $dynamics->getValueIndexes($fid), strict: true)) {
            return false;
        }
        foreach ($dynamics->getValues($fid) as $value) {
            if ((int)$value['val_index'] === $pos && (string)$value['field_val'] !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * URL to go back to when a dynamic file cannot be sent
     *
     * @param string $form_name Form name
     * @param int    $id        Object ID
     */
    private function getDynamicFileRedirectUrl(string $form_name, int $id): string
    {
        $provider = DynamicFieldsSet::getFormProvider($form_name);
        if ($provider !== null) {
            return $provider->getDynamicFormReturnUrl($form_name, $id, $this->routeparser);
        }

        return match ($form_name) {
            //contributions and transactions have no display page
            'contrib' => $this->routeparser->urlFor('contributions', ['type' => 'contributions']),
            'trans' => $this->routeparser->urlFor('contributions', ['type' => 'transactions']),
            'prefs' => $this->routeparser->urlFor($this->accessControl->can('config:preferences') ? 'preferences' : 'slash'),
            'adh' => $this->routeparser->urlFor('member', ['id' => (string)$id]),
            default => $this->routeparser->urlFor('slash')
        };
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int     $id        Dynamic field id
     * @param ?string $form_name Form name
     */
    #[Route(
        name: 'editDynamicField',
        pattern: '/fields/dynamic/edit/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id, ?string $form_name = null): Response
    {
        if ($this->session->dynamicfieldtype) {
            $df = $this->session->dynamicfieldtype;
            $this->session->dynamicfieldtype = null;
        } else {
            $df = DynamicField::loadFieldType($this->zdb, $id);
            if ($df === false) {
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T("Unable to retrieve field information.")],
                    redirect_url: $this->routeparser->urlFor('configureDynamicFields')
                );
            }
        }

        $params = [
            'page_title'    => _T("Edit field"),
            'action'        => 'edit',
            'form_name'     => $form_name,
            'perm_names'    => DynamicField::getPermissionsList(),
            'mode'          => (($this->isAjax($request)) ? 'ajax' : ''),
            'df'            => $df,
            'label_is_core' => $this->l10n->isCoreString($df->getName(false)),
            'html_editor'   => true,
            'html_editor_active' => $this->preferences->pref_editor_enabled
        ];

        // display page
        $this->view->render(
            $response,
            'pages/configuration_dynamic_field_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int    $id        Dynamic field id
     * @param string $form_name Form name
     */
    #[Route(
        name: 'doEditDynamicField',
        pattern: '/fields/dynamic/edit/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id, string $form_name = 'adh'): Response
    {
        $post = $this->getPostedData($request);
        $post['form_name'] = $form_name;

        if (isset($post['cancel'])) {
            return $this->redirectToCancelUri($request, $response);
        }

        $success_detected = [];

        $field_id = $id;
        $df = DynamicField::loadFieldType($this->zdb, $field_id);
        if ($df === false) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Unable to retrieve field information.")],
                redirect_url: $this->routeparser->urlFor('configureDynamicFields')
            );
        }

        try {
            $df->store($post);
            $error_detected = $df->getErrors();
        } catch (Throwable $e) {
            $msg = 'An error occurred storing dynamic field ' . $df->getId() . '.';
            Logs::exception($e, $msg, Analog::ERROR);
            if (Galette::isDebugEnabled()) {
                throw $e;
            }

            $error_detected = $df->getErrors();
            if (count($error_detected) == 0) {
                $error_detected[] = _T('An error occurred editing dynamic field :(');
            }
        }

        //flash messages
        if (count($error_detected) === 0) {
            $success_detected[] = _T('Dynamic field has been successfully stored!');
        }

        $warning_detected = $df->getWarnings();

        //handle redirections
        if (count($error_detected) > 0) {
            //something went wrong :'(
            $this->session->dynamicfieldtype = $df;
            $redirect_url = $this->routeparser->urlFor(
                'editDynamicField',
                [
                    'form_name' => $form_name,
                    'id'        => (string)$id
                ]
            );
        } else {
            $redirect_url = $this->routeparser->urlFor(
                'configureDynamicFields',
                ['form_name' => $form_name]
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            warnings: $warning_detected,
            errors: $error_detected
        );
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('configureDynamicFields', ['form_name' => $args['form_name']]);
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveDynamicField',
            ['id' => $args['id'], 'form_name' => $args['form_name']]
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        $field = DynamicField::loadFieldType($this->zdb, (int)$args['id']);
        if ($field === false) {
            return _T("Requested field does not exists!");
        }

        return sprintf(
            _T('Remove dynamic field %1$s'),
            $field->getName()
        );
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $field_id = (int)$post['id'];
        $field = DynamicField::loadFieldType($this->zdb, $field_id);
        if ($field === false) {
            $this->flash->addMessage(
                'error_detected',
                _T("Requested field does not exists!")
            );
            Analog::log('Delete dynamic field #' . $field_id . ': field not found', Analog::INFO);
            return false;
        }
        return $field->remove();
    }

    // /CRUD - Delete
    // /CRUD

    /**
     * Move field
     *
     * @param int    $id        Field id
     * @param string $form_name Form name
     * @param string $direction One of DynamicField::MOVE_*
     */
    #[Route(
        name: 'moveDynamicField',
        pattern: '/fields/dynamic/move/{form_name:' . DynamicFieldsSet::FORMS_PLACEHOLDER . '}'
            . '/{direction:' . DynamicField::MOVE_UP . '|' . DynamicField::MOVE_DOWN . '}/{id:\d+}',
        methods: ['GET']
    )]
    public function move(
        Response $response,
        int $id,
        string $form_name,
        string $direction
    ): Response {
        $field = DynamicField::loadFieldType($this->zdb, $id);
        $redirect_url = $this->routeparser->urlFor('configureDynamicFields', ['form_name' => $form_name]);
        $error_detected = [];
        $success_detected = [];

        if ($field !== false && $field->move($direction)) {
            $success_detected[] = _T("Field has been successfully moved");
        } else {
            $error_detected[] = _T("An error occurred moving field :(");
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            errors: $error_detected
        );
    }
}
