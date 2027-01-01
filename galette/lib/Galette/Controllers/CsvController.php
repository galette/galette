<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Filters\ContributionsList;
use Galette\Filters\ScheduledPaymentsList;
use Galette\IO\ContributionsCsv;
use Galette\IO\ContributionsCsvIn;
use Galette\IO\ScheduledPaymentsCsv;
use Laminas\Db\ResultSet\ResultSet;
use Safe\Exceptions\FilesystemException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\ImportModel;
use Galette\Filters\MembersList;
use Galette\IO\Csv;
use Galette\IO\CsvIn;
use Galette\IO\CsvOut;
use Galette\IO\MembersCsv;
use Galette\IO\TablesCsv;
use Galette\Repository\DynamicFieldsSet;
use Galette\Repository\Groups;
use Analog\Analog;
use Galette\Core\Logs;
use Slim\Psr7\Stream;

use function Safe\file_get_contents;
use function Safe\fclose;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rewind;

/**
 * Galette CSV controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class CsvController extends AbstractController
{
    /** Occurrences offered in the import model for a field with no repeat limit */
    public const int UNLIMITED_IMPORT_OCCURRENCES = 10;
    /** Errors of a contributions import that are displayed, the others are counted */
    public const int MAX_IMPORT_ERRORS = 20;

    #[Inject]
    protected CsvIn $csvin;
    #[Inject]
    protected MembersCsv $members_csv;
    #[Inject]
    protected TablesCsv $tables_csv;
    #[Inject]
    protected ScheduledPaymentsCsv $scheduled_payments_csv;

    /**
     * Send response
     *
     * @param string $filepath File path on disk
     * @param string $filename File name for output
     *
     * @throws HttpNotFoundException
     */
    protected function sendResponse(Request $request, Response $response, string $filepath, string $filename): Response
    {
        if (!is_file($filepath)) {
            Analog::log(
                'A request has been made to get a CSV file named `'
                . $filename . '` that does not exists (' . $filepath . ').',
                Analog::WARNING
            );
            throw new HttpNotFoundException($request);
        }

        $response = $response->withHeader('Content-Description', 'File Transfer')
            ->withHeader('Content-Type', 'text/csv')
            ->withHeader('Content-Disposition', 'attachment;filename="' . $filename . '"')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Expires', '0')
            ->withHeader('Cache-Control', 'must-revalidate')
            ->withHeader('Pragma', 'public');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, file_get_contents($filepath));
        rewind($stream);

        return $response->withBody(new Stream($stream));
    }

    /**
     * Send a list export, and remove its file
     */
    private function sendListExport(Request $request, Response $response, CsvOut $csv): Response
    {
        try {
            return $this->sendResponse(
                request: $request,
                response: $response,
                filepath: $csv->getPath(),
                filename: $csv->getFileName()
            );
        } finally {
            $csv->removeExport();
        }
    }

    /**
     * Exports page
     */
    #[Route(
        name: 'export',
        pattern: '/export',
        methods: ['GET']
    )]
    public function export(Response $response, CsvOut $csv): Response
    {
        $tables_list = $this->tables_csv->getTables();
        $parameted = $csv->getParametedExports();
        $existing = $csv->getExisting();

        // display page
        $this->view->render(
            $response,
            'pages/export.html.twig',
            [
                'page_title'        => _T("Exports"),
                'tables_list'       => $tables_list,
                'written'           => $this->flash->getMessage('written_exports'),
                'existing'          => $existing,
                'parameted'         => $parameted,
                'documentation'     => 'usermanual/avancee.html#csv-exports'
            ]
        );
        return $response;
    }

    /**
     * Proceed exports
     */
    #[Route(
        name: 'doExport',
        pattern: '/export',
        methods: ['POST']
    )]
    public function doExport(Request $request, Response $response, CsvOut $csv): Response
    {
        $post = $this->getPostedData($request);
        $written = [];

        if (isset($post['export_tables']) && $post['export_tables'] != '') {
            $tables = $this->tables_csv->getTables();
            foreach ($post['export_tables'] as $table) {
                $entry = $this->exportTable($csv, $table, $tables);
                if ($entry !== null) {
                    $written[] = $entry;
                }
            }
        }

        if (isset($post['export_parameted']) && $post['export_parameted'] != '') {
            foreach ($post['export_parameted'] as $p) {
                $entry = $this->runParametedExport($csv, $p);
                if ($entry !== null) {
                    $written[] = $entry;
                }
            }
        }

        if (count($written)) {
            $this->flashWrittenExports($written);
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('export'));
    }

    /**
     * Flash links to written exports
     *
     * @param array<array{name: ?string, file: string}> $written Written exports
     */
    private function flashWrittenExports(array $written): void
    {
        foreach ($written as $ex) {
            $path = $this->routeparser->urlFor('getCsv', ['type' => 'export', 'file' => $ex['file']]);
            $this->flash->addMessage(
                'written_exports',
                '<a href="' . $path . '">' . $ex['name'] . ' (' . $ex['file'] . ')</a>'
            );
        }
    }

    /**
     * Export a whole table
     *
     * @param CsvOut        $csv    CSV instance
     * @param mixed         $table  Posted table name
     * @param array<string> $tables Tables that can be exported
     *
     * @return ?array{name: string, file: string} Written export, if any
     */
    private function exportTable(CsvOut $csv, mixed $table, array $tables): ?array
    {
        //only management data can be exported
        if (!in_array($table, $tables, strict: true)) {
            Analog::log(
                'Trying to export unknown table ' . (is_scalar($table) ? $table : gettype($table)),
                Analog::WARNING
            );
            return null;
        }
        $results = $this->zdb->execute($this->tables_csv->getSelect($table));

        if ($results->count() > 0) {
            $filename = $this->tables_csv->getTableFilename($table);
            $filepath = CsvOut::DEFAULT_DIRECTORY . $filename;
            try {
                $fp = fopen($filepath, 'w');
                $csv->export(
                    rs: $results,
                    separator: Csv::DEFAULT_SEPARATOR,
                    quote: Csv::DEFAULT_QUOTE,
                    titles: true,
                    file: $fp
                );
                fclose($fp);
                return [
                    'name' => $table,
                    'file' => $filename
                ];
            } catch (FilesystemException $e) {
                Logs::exception($e, 'Unable to write CSV export of table ' . $table, Analog::ERROR);
            }
        } else {
            $this->flash->addMessage(
                'warning_detected',
                sprintf(
                    //TRANS: parameter is the table name
                    _T('Table %1$s is empty, and has not been exported.'),
                    $table
                )
            );
        }

        return null;
    }

    /**
     * Run a parameted export
     *
     * @param CsvOut $csv CSV instance
     * @param string $p   Export id
     *
     * @return ?array{name: ?string, file: string} Written export, if any
     */
    private function runParametedExport(CsvOut $csv, string $p): ?array
    {
        $res = $csv->runParametedExport($this->zdb, $p);
        $pn = $csv->getParamedtedExportName($p);
        switch ($res) {
            case Csv::FILE_NOT_WRITABLE:
                $this->flash->addMessage(
                    'error_detected',
                    sprintf(
                        //TRANS: parameter is the export name
                        _T('Export file could not be write on disk for \'%1$s\'. Make sure web server can write in the exports directory.'),
                        $pn
                    )
                );
                break;
            case Csv::DB_ERROR:
                $this->flash->addMessage(
                    'error_detected',
                    sprintf(
                        //TRANS: parameter is the export name
                        _T('An error occurred running parameted export \'%1$s\'.'),
                        $pn
                    )
                );
                break;
            default:
                //no error, file has been written to disk
                return [
                    'name' => $pn,
                    'file' => (string)$res
                ];
        }

        return null;
    }

    /**
     * Imports page
     */
    #[Route(
        name: 'import',
        pattern: '/import',
        methods: ['GET']
    )]
    public function import(Response $response): Response
    {
        $existing = $this->csvin->getExisting();

        // display page
        $this->view->render(
            $response,
            'pages/import.html.twig',
            [
                'page_title'        => _T("Imports"),
                'existing'          => $existing,
                'dryrun'            => true,
                'import_file'       => $this->session->import_file,
                'can_import_members'        => $this->accessControl->can('member:import'),
                'can_import_contributions'  => $this->accessControl->can('contribution:import'),
                'import_homonyms'   => $this->session->import_homonyms ?? CsvIn::HOMONYMS_STOP,
                'documentation'     => 'usermanual/adherents.html#csv-imports'
            ]
        );
        return $response;
    }

    /**
     * Proceed imports
     */
    #[Route(
        name: 'doImport',
        pattern: '/import',
        methods: ['POST']
    )]
    public function doImports(Request $request, Response $response): Response
    {
        $csv = $this->csvin;
        $post = $this->getPostedData($request);
        $dryrun = isset($post['dryrun']);

        //store selected file to display again in UI
        $this->session->import_file = $post['import_file'];
        $homonyms = (string)($post['homonyms'] ?? CsvIn::HOMONYMS_STOP);
        $this->session->import_homonyms = $homonyms;

        //making members groups managers is not granted by imports permission,
        //and imported rows may name any group: a grant on some groups only is not enough
        if ($this->isImportingManagersDenied()) {
            Analog::log(
                'Trying to import groups managers without appropriate permissions',
                Analog::WARNING
            );
            $this->flash->addMessage(
                'error_detected',
                _T('You are not allowed to import groups managers; remove that column from the import model.')
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('import'));
        }

        $res = $csv->import(
            filename: $post['import_file'],
            members_fields: $this->members_fields,
            members_fields_cats: $this->members_fields_cats,
            dryrun: $dryrun,
            homonyms: $homonyms
        );
        foreach ($csv->getHomonyms() as $homonym) {
            $this->flash->addMessage('warning_detected', $homonym);
        }
        if ($res === true && $homonyms === CsvIn::HOMONYMS_SKIP && $csv->getHomonyms() !== []) {
            $skipped = count($csv->getHomonyms());
            $this->flash->addMessage(
                'warning_detected',
                sprintf(
                    //TRANS: %1$d is a number of rows
                    _Tn('%1$d row has been skipped.', '%1$d rows have been skipped.', $skipped),
                    $skipped
                )
            );
        }
        if ($res !== true) {
            $this->flashImportErrors($csv, $res);
        } else {
            if ($this->session->import_file && !$dryrun) {
                $this->session->import_file = null;
            }
            $this->flashImportSuccess($post['import_file'], $dryrun);
        }
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('import'));
    }

    /**
     * Is current user trying to import groups managers without being allowed to?
     *
     * Making members groups managers is not granted by imports permission,
     * and imported rows may name any group: a grant on some groups only is not enough
     */
    private function isImportingManagersDenied(): bool
    {
        $model = new ImportModel();
        return $model->load($this->zdb)
            && in_array(CsvIn::MANAGED_GROUPS_FIELD, $model->getFields() ?? [], strict: true)
            && $this->accessControl->getGroupScope('member:manage') !== null;
    }

    /**
     * Display import errors
     *
     * @param CsvIn    $csv CSV importer
     * @param bool|int $res Import result
     */
    private function flashImportErrors(CsvIn $csv, bool|int $res): void
    {
        if ($res < 0) {
            $this->flash->addMessage(
                'error_detected',
                $csv->getErrorMessage($res)
            );
            foreach ($csv->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("An error occurred importing the file :(")
            );
        }
    }

    /**
     * Display import success
     *
     * @param string $file   Imported file name
     * @param bool   $dryrun Was it a dry run?
     */
    private function flashImportSuccess(string $file, bool $dryrun): void
    {
        if ($dryrun) {
            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    //TRANS: %1$s is the file name
                    _T('File \'%1$s\' can be imported, nothing has been stored (dry run).'),
                    $file
                )
            );
        } else {
            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    _T('File \'%1$s\' has been successfully imported :)'),
                    $file
                )
            );
        }
    }

    /**
     * Proceed contributions imports
     */
    #[Route(
        name: 'doImportContributions',
        pattern: '/import/contributions',
        methods: ['POST']
    )]
    public function doImportContributions(Request $request, Response $response, ContributionsCsvIn $csv): Response
    {
        $post = $this->getPostedData($request);
        $dryrun = isset($post['dryrun']);
        $file = is_string($post['import_file'] ?? null) ? $post['import_file'] : '';

        //store selected file to display again in UI
        $this->session->import_file = $file;

        $res = $csv->import(filename: $file, dryrun: $dryrun);
        if ($res !== true) {
            $this->flash->addMessage(
                'error_detected',
                $csv->getErrorMessage((int)$res)
            );
            $errors = $csv->getErrors();
            foreach (array_slice($errors, 0, self::MAX_IMPORT_ERRORS) as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
            if (count($errors) > self::MAX_IMPORT_ERRORS) {
                $this->flash->addMessage(
                    'error_detected',
                    sprintf(
                        //TRANS: parameter is a number of errors
                        _Tn(
                            '... and %1$s more error.',
                            '... and %1$s more errors.',
                            count($errors) - self::MAX_IMPORT_ERRORS
                        ),
                        (string)(count($errors) - self::MAX_IMPORT_ERRORS)
                    )
                );
            }
        } else {
            $stats = $csv->getStats();
            if ($dryrun) {
                $this->flash->addMessage(
                    'success_detected',
                    sprintf(
                        //TRANS: %1$s is the file name, %2$s a number of contributions
                        _Tn(
                            'File \'%1$s\' can be imported: %2$s contribution would be created, nothing has been stored (dry run).',
                            'File \'%1$s\' can be imported: %2$s contributions would be created, nothing has been stored (dry run).',
                            $stats['created']
                        ),
                        htmlspecialchars($file),
                        (string)$stats['created']
                    )
                );
            } else {
                unset($this->session->import_file);
                $this->flash->addMessage(
                    'success_detected',
                    sprintf(
                        //TRANS: %1$s is the file name, %2$s a number of contributions
                        _Tn(
                            'File \'%1$s\' has been successfully imported: %2$s contribution created.',
                            'File \'%1$s\' has been successfully imported: %2$s contributions created.',
                            $stats['created']
                        ),
                        htmlspecialchars($file),
                        (string)$stats['created']
                    )
                );
            }
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('import'));
    }

    /**
     * Get CSV file (imports or exports)
     */
    #[Route(
        name: 'uploadImportFile',
        pattern: '/import/upload',
        methods: ['POST']
    )]
    public function uploadImportFile(Request $request, Response $response): Response
    {
        $request_files = $request->getUploadedFiles();
        $key = 'new_file';
        if (!$this->csvin->upload(request_files: $request_files, key: $key)) {
            foreach ($this->csvin->uploadErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
        } elseif (!isset($request_files[$key])) {
            $this->flash->addMessage(
                'warning_detected',
                _T("No file has been uploaded!")
            );
        } else {
            $this->flash->addMessage(
                'success_detected',
                _T("Your file has been successfully uploaded!")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('import'));
    }

    /**
     * Can current user handle imports or exports files?
     *
     * @param string $type File type, one of import or export
     */
    private function canHandleFiles(string $type): bool
    {
        if ($type === 'import') {
            //imports files are shared by members and contributions imports
            return $this->accessControl->can('member:import') || $this->accessControl->can('contribution:import');
        }

        return $this->accessControl->can('data:export');
    }

    /**
     * Refuse access to imports or exports files
     */
    private function refuseFiles(Response $response): Response
    {
        return $this->redirectWithErrors(
            response: $response,
            errors: [_T("You do not have permission for requested URL.")],
            redirect_url: $this->routeparser->urlFor('slash')
        );
    }

    /**
     * Get CSV file (imports or exports)
     *
     * @param string $file File name
     * @param string $type File type
     */
    #[Route(
        name: 'getCsv',
        pattern: '/{type:export|import}/get/{file}',
        methods: ['GET']
    )]
    public function getFile(Request $request, Response $response, string $file, string $type): Response
    {
        if (!$this->canHandleFiles($type)) {
            return $this->refuseFiles($response);
        }

        //let's ensure we do not have a path here
        $filename = basename($file);
        if ($type === 'export' && CsvOut::isFormerTableExport($filename)) {
            Analog::log(
                'A request has been made to get a former table export named `' . $filename . '`.',
                Analog::WARNING
            );
            throw new HttpNotFoundException($request);
        }
        $filepath = $type === 'export' ? CsvOut::DEFAULT_DIRECTORY : CsvIn::DEFAULT_DIRECTORY;
        $filepath .= $filename;
        return $this->sendResponse(
            request: $request,
            response: $response,
            filepath: $filepath,
            filename: $filename
        );
    }

    /**
     * Remove CSV file confirmation (imports or exports)
     *
     * @param string $file File name
     * @param string $type File type
     */
    #[Route(
        name: 'removeCsv',
        pattern: '/{type:export|import}/remove/{file}',
        methods: ['GET']
    )]
    public function confirmRemoveFile(
        Request $request,
        Response $response,
        string $file,
        string $type
    ): Response {
        if (!$this->canHandleFiles($type)) {
            return $this->refuseFiles($response);
        }

        $data = [
            'type' => $type,
            'file' => $file,
            'redirect_uri'  => $this->routeparser->urlFor($type)
        ];

        // display page
        $this->view->render(
            $response,
            'modals/confirm_removal.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    _T('Remove %1$s file %2$s'),
                    $type,
                    $file
                ),
                'form_url'      => $this->routeparser->urlFor(
                    'doRemoveCsv',
                    [
                        'type' => $type,
                        'file' => $file
                    ]
                ),
                'cancel_uri'    => $data['redirect_uri'],
                'data'          => $data
            ]
        );
        return $response;
    }

    /**
     * Remove CSV file (imports or exports)
     *
     * @param string $file File name
     * @param string $type File type
     */
    #[Route(
        name: 'doRemoveCsv',
        pattern: '/{type:export|import}/remove/{file}',
        methods: ['POST']
    )]
    public function removeFile(Request $request, Response $response, string $file, string $type): Response
    {
        if (!$this->canHandleFiles($type)) {
            return $this->refuseFiles($response);
        }

        $post = $this->getPostedData($request);
        $ajax = isset($post['ajax']) && $post['ajax'] === 'true';
        $success = false;

        $uri = $post['redirect_uri'] ?? $this->routeparser->urlFor('slash');

        if (!isset($post['confirm'])) {
            $this->flash->addMessage(
                'error_detected',
                _T("Removal has not been confirmed!")
            );
        } else {
            $csv = $type === 'export'
                ? new CsvOut() : $this->csvin;
            $res = $csv->remove($file);
            if ($res === true) {
                $success = true;
                $this->flash->addMessage(
                    'success_detected',
                    sprintf(
                        //TRANS: parameter is the export name
                        _T('\'%1$s\' file has been removed from disk.'),
                        $file
                    )
                );
            } else {
                $this->flash->addMessage(
                    'error_detected',
                    sprintf(
                        //TRANS: parameter is the export name
                        _T('Cannot remove \'%1$s\' from disk :/'),
                        $file
                    )
                );
            }
        }

        if (!$ajax) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $uri);
        } else {
            return $this->withJson(
                $response,
                [
                    'success'   => $success
                ]
            );
        }
    }

    /**
     * Get fields an import model can be built from
     *
     * @param DynamicFieldsSet $fieldset Dynamic fields set
     * @param array<string>    $fields   Fields of the current model
     *
     * @return array<string,mixed>
     */
    private function getImportableFields(DynamicFieldsSet $fieldset, array $fields): array
    {
        $import_fields = $this->members_form_fields;
        //get dynamic fields
        $dynamic_import_fields = [];
        $dfields = $fieldset->getList('adh');
        foreach ($dfields as $field) {
            if (!$field->hasData() || $field instanceof \Galette\DynamicFields\File) {
                continue;
            }

            $label = __($field->getName());
            if (!$field->isRepeatable()) {
                $dynamic_import_fields['dynfield_' . $field->getId()] = [
                    'label'     => $label
                ];
                continue;
            }

            //one column per occurrence; a field with no limit gets a workable default
            $occurrences = $field->getRepeat() > 0 ? $field->getRepeat() : self::UNLIMITED_IMPORT_OCCURRENCES;
            for ($i = 1; $i <= $occurrences; $i++) {
                $dynamic_import_fields['dynfield_' . $field->getId() . '_' . $i] = [
                    //TRANS: %1$s is a dynamic field name, %2$s the occurrence number
                    'label'     => sprintf(_T('%1$s (occurrence %2$s)'), $label, (string)$i)
                ];
            }
        }
        //we do not want to import id_adh. Never.
        unset($import_fields['id_adh']);
        $import_fields += $dynamic_import_fields;

        //groups pseudo fields, when there are groups to attach members to
        $groups_fields = [
            CsvIn::GROUPS_FIELD         => _T('Groups'),
            CsvIn::MANAGED_GROUPS_FIELD => _T('Managed groups')
        ];
        $has_groups = count(Groups::getNames($this->zdb)) > 0;
        foreach ($groups_fields as $key => $label) {
            if ($has_groups || in_array($key, $fields, strict: true)) {
                $import_fields[$key] = ['label' => $label];
            }
        }

        //parents pseudo field: identifiers of the members each row is attached to
        $import_fields[CsvIn::PARENTS_FIELD] = ['label' => _T('Parents')];

        return $import_fields;
    }

    /**
     * Import model page
     */
    #[Route(
        name: 'importModel',
        pattern: '/import/model',
        methods: ['GET']
    )]
    public function importModel(Request $request, Response $response, ImportModel $model, DynamicFieldsSet $fieldset): Response
    {
        $model->load($this->zdb);

        /** FIXME:
         * - set fields that should not be part of import
         */
        $fields = $model->getFields();
        $defaults = $this->csvin->getDefaultFields();
        $defaults_loaded = false;

        if ($fields === null) {
            $fields = $defaults;
            $defaults_loaded = true;
        }

        $import_fields = $this->getImportableFields($fieldset, $fields);

        //Active tab on page
        $tab = $request->getQueryParams()['tab'] ?? 'current';

        // display page
        $this->view->render(
            $response,
            'pages/import_model.html.twig',
            [
                'page_title'        => _T("CSV import model"),
                'fields'            => $fields,
                'model'             => $model,
                'defaults'          => $defaults,
                'members_fields'    => $import_fields,
                'defaults_loaded'   => $defaults_loaded,
                'tab'               => $tab,
                'documentation'     => 'usermanual/adherents.html#model'
            ]
        );
        return $response;
    }

    /**
     * Get CSV import model file
     */
    #[Route(
        name: 'getImportModel',
        pattern: '/import/model/get',
        methods: ['GET']
    )]
    public function getImportModel(Response $response, ImportModel $model): Response
    {
        $model->load($this->zdb);

        $fields = $model->getFields();
        $defaults = $this->csvin->getDefaultFields();

        $fields ??= $defaults;

        return $this->sendModel($response, $fields, _T("galette_import_model.csv"));
    }

    /**
     * Get contributions CSV import model file
     */
    #[Route(
        name: 'getContributionsImportModel',
        pattern: '/import/contributions/model',
        methods: ['GET']
    )]
    public function getContributionsImportModel(Response $response): Response
    {
        return $this->sendModel(
            $response,
            ContributionsCsvIn::COLUMNS,
            'galette_contributions_import_model.csv'
        );
    }

    /**
     * Send an import model: a CSV file with its header line only
     *
     * @param array<string> $fields   Column names
     * @param string        $filename File name for output
     */
    private function sendModel(Response $response, array $fields, string $filename): Response
    {
        $ocsv = new CsvOut();
        $res = $ocsv->export(
            rs: new ResultSet(),
            separator: Csv::DEFAULT_SEPARATOR,
            quote: Csv::DEFAULT_QUOTE,
            titles: $fields
        );

        $response = $response->withHeader('Content-Description', 'File Transfer')
            ->withHeader('Content-Type', 'text/csv')
            ->withHeader('Content-Disposition', 'attachment;filename="' . $filename . '"')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Expires', '0')
            ->withHeader('Cache-Control', 'must-revalidate')
            ->withHeader('Pragma', 'public');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $res);
        rewind($stream);

        return $response->withBody(new Stream($stream));
    }

    /**
     * Store CSV model
     */
    #[Route(
        name: 'storeImportModel',
        pattern: '/import/model/store',
        methods: ['POST']
    )]
    public function storeModel(
        Request $request,
        Response $response,
        ImportModel $model,
        DynamicFieldsSet $fieldset
    ): Response {
        $model->load($this->zdb);

        $posted = $this->getPostedData($request)['fields'] ?? [];
        if (!is_array($posted)) {
            $posted = [];
        }
        $importable = $this->getImportableFields($fieldset, $model->getFields() ?? $this->csvin->getDefaultFields());
        $fields = [];
        foreach ($posted as $field) {
            if (!is_string($field) || !isset($importable[$field])) {
                Analog::log(
                    sprintf(
                        'User %1$s attempted to store non importable field "%2$s" in import model',
                        $this->login->login,
                        is_scalar($field) ? (string)$field : gettype($field)
                    ),
                    Analog::WARNING
                );
                continue;
            }
            $fields[] = $field;
        }

        $model->setFields($fields);
        $res = $model->store($this->zdb);
        if ($res === true) {
            $this->flash->addMessage(
                'success_detected',
                _T("Import model has been successfully stored :)")
            );
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("Import model has not been stored :(")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('importModel'));
    }

    /**
     * Remove CSV model, and go back to defaults
     */
    #[Route(
        name: 'removeImportModel',
        pattern: '/import/model/remove',
        methods: ['POST']
    )]
    public function removeModel(Response $response, ImportModel $model): Response
    {
        $model->remove($this->zdb);

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('importModel'));
    }

    /**
     * Members CSV exports
     */
    #[Route(
        name: 'csv-memberslist',
        pattern: '/members/export/csv',
        methods: ['GET', 'POST']
    )]
    public function membersExport(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:export')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $filters = $this->getRequestedSessionFilter(
            $request,
            $this->getFilterName(Crud\MembersController::getDefaultFilterName()),
            MembersList::class
        );

        if (count($filters->selected) === 0) {
            Analog::log('No member selected to export', Analog::INFO);
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No member was selected, please check at least one name.")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }

        $this->members_csv->exportMembers($filters);
        return $this->sendListExport($request, $response, $this->members_csv);
    }

    /**
     * Contributions CSV exports
     */
    #[Route(
        name: 'csv-contributionslist',
        pattern: '/contributions/export/csv',
        methods: ['GET', 'POST']
    )]
    public function contributionsExport(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('contribution:export')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $filters = $this->getRequestedSessionFilter(
            $request,
            $this->getFilterName('contributions', ['suffix' => 'csvexport']),
            ContributionsList::class
        );

        $csv = $this->factory->make(ContributionsCsv::class);
        $csv->exportContributions($filters);

        return $this->sendListExport($request, $response, $csv);
    }

    /**
     * Scheduled payments CSV exports
     */
    #[Route(
        name: 'csv-scheduledPaymentslist',
        pattern: '/scheduled-payments/export/csv',
        methods: ['GET', 'POST']
    )]
    public function scheduledPaymentsExport(Request $request, Response $response): Response
    {
        $filters = $this->getRequestedSessionFilter(
            $request,
            $this->getFilterName(Crud\ScheduledPaymentController::getDefaultFilterName(), ['suffix' => 'csvexport']),
            ScheduledPaymentsList::class
        );

        $this->scheduled_payments_csv->exportScheduledPayments($filters);
        return $this->sendListExport($request, $response, $this->scheduled_payments_csv);
    }
}
