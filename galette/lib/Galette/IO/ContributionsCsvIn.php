<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Logs;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Events\GaletteEvent;
use Galette\Repository\PaymentTypes;
use League\Event\EventDispatcher;
use Safe\Exceptions\FilesystemException;
use Throwable;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fread;
use function Safe\ftell;
use function Safe\preg_match;
use function Safe\rewind;

/**
 * Contributions CSV imports
 *
 * Columns are named by the header line of the file: any of the known ones,
 * in any order. A file is imported as a whole, or not at all.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ContributionsCsvIn extends Csv
{
    use FileTrait;

    public const string DEFAULT_DIRECTORY = GALETTE_IMPORTS_PATH;
    public const int DATA_IMPORT_ERROR = -10;

    /** Columns a member can be found from; last name comes with first name */
    public const array MEMBER_KEYS = ['id_adh', 'num_adh', 'email_adh', 'nom_adh'];

    /** Columns of the import model, all optional but the contribution type and one member key */
    public const array COLUMNS = [
        'id_adh',
        'num_adh',
        'email_adh',
        'nom_adh',
        'prenom_adh',
        'id_type_cotis',
        'montant_cotis',
        'type_paiement_cotis',
        'date_enreg',
        'date_debut_cotis',
        'date_fin_cotis',
        'duree_mois_cotis',
        'info_cotis'
    ];

    /** @var array<string> */
    protected array $extensions = ['csv', 'txt'];

    /** @var array<string, array<int|string, array<int>>> members identifiers, per key column then per value */
    private array $members;
    /** @var array<int, array{labels: array<string>}> */
    private array $types;
    /** @var array<int, array{labels: array<string>}> */
    private array $payment_types;
    /** @var array{rows: int, created: int} */
    private array $stats = ['rows' => 0, 'created' => 0];
    /** @var int Line the first record after header begins on */
    private int $first_line = 2;

    /**
     * Default constructor
     *
     * @param Db              $zdb         Database
     * @param Preferences     $preferences Preferences instance
     * @param Login           $login       Logged-in user
     * @param ObjectFactory   $factory     Objects factory
     * @param EventDispatcher $emitter     Event dispatcher
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly EventDispatcher $emitter
    ) {
        $this->init(
            dest: self::DEFAULT_DIRECTORY,
            extensions: $this->extensions,
            mimes: [
                'csv'    =>    'text/csv',
                'txt'    =>    'text/plain'
            ],
            maxlength: UploadSize::Imports->get($this->preferences)
        );

        parent::__construct(self::DEFAULT_DIRECTORY);
    }

    /**
     * Import contributions from CSV file
     *
     * Every row is checked and stored in a single transaction, rolled back if any
     * row is in error: rows of a same file must see each other, to find overlapping
     * membership fees and duplicates.
     *
     * @param string $filename CSV filename
     * @param bool   $dryrun   Run in dry run mode (do not store in database)
     */
    public function import(string $filename, bool $dryrun): bool|int
    {
        $this->resetErrors();
        $this->stats = ['rows' => 0, 'created' => 0];

        //only files from the imports directory can be imported
        if (!$this->isReadableFile($filename)) {
            $this->addError(
                sprintf(
                    //TRANS: parameter is the name of the file to import
                    _T('File %1$s cannot be open!'),
                    htmlspecialchars($filename)
                )
            );
            return self::INVALID_FILE;
        }

        try {
            $handle = fopen(self::DEFAULT_DIRECTORY . '/' . $filename, 'r');
        } catch (FilesystemException $e) {
            Logs::exception($e, 'File ' . $filename . ' cannot be open!', Analog::ERROR);
            $this->addError(
                sprintf(
                    //TRANS: parameter is the name of the file to import
                    _T('File %1$s cannot be open!'),
                    htmlspecialchars($filename)
                )
            );
            return self::INVALID_FILE;
        }

        try {
            $header = $this->readHeader($handle);
            if ($header === null) {
                return self::INVALID_FILE;
            }

            return $this->storeContributions(handle: $handle, header: $header, filename: $filename, dryrun: $dryrun) ? true : self::DATA_IMPORT_ERROR;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Get counters of the last import
     *
     * @return array{rows: int, created: int} rows read, and contributions created (or that would be, on dry run)
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    /**
     * Read next CSV record
     *
     * @param resource $handle File handle
     *
     * @return array<int, ?string>|false
     */
    private function readRecord($handle): array|false
    {
        return fgetcsv( //@phpstan-ignore theCodingMachineSafe.function
            stream: $handle,
            length: null,
            separator: self::DEFAULT_SEPARATOR,
            enclosure: self::DEFAULT_QUOTE,
            escape: self::DEFAULT_ESCAPE
        );
    }

    /**
     * Count lines a record spans, quoted values may contain new lines
     *
     * @param array<int, ?string> $data Record
     */
    private function countLines(array $data): int
    {
        return 1 + array_sum(array_map(
            fn(?string $value): int => substr_count((string)$value, "\n"),
            $data
        ));
    }

    /**
     * Read and check header line
     *
     * @param resource $handle File handle
     *
     * @return ?array<int, string> Column names, null if header is invalid
     */
    private function readHeader($handle): ?array
    {
        //spreadsheets, and Galette exports, begin UTF-8 files with a byte order mark
        if (fread($handle, strlen(CsvOut::UTF8_BOM)) !== CsvOut::UTF8_BOM) {
            rewind($handle);
        }

        $data = $this->readRecord($handle);
        if ($data === false || $data === [null]) {
            $this->addError(_T("File is empty!"));
            return null;
        }
        $this->first_line = 1 + $this->countLines($data);

        $header = [];
        foreach ($data as $column) {
            $column = mb_strtolower(trim((string)$column));
            if (!in_array($column, self::COLUMNS, strict: true)) {
                $this->addError(
                    sprintf(
                        //TRANS: parameter is a column name from the first line of an imported file
                        _T('Column "%1$s" is not known.'),
                        htmlspecialchars($column)
                    )
                );
            } elseif (in_array($column, $header, strict: true)) {
                $this->addError(
                    sprintf(
                        //TRANS: parameter is a column name from the first line of an imported file
                        _T('Column "%1$s" is present several times.'),
                        $column
                    )
                );
            }
            $header[] = $column;
        }

        if (in_array('nom_adh', $header, strict: true) !== in_array('prenom_adh', $header, strict: true)) {
            $this->addError(
                //TRANS: nom_adh and prenom_adh are column names, do not translate them
                _T('Columns "nom_adh" and "prenom_adh" come together.')
            );
        }

        if (count(array_intersect(self::MEMBER_KEYS, $header)) === 0) {
            $this->addError(
                sprintf(
                    //TRANS: parameter is a list of column names
                    _T('No column to find members from; add one of: %1$s.'),
                    implode(', ', self::MEMBER_KEYS)
                )
            );
        }

        if (!in_array(ContributionsTypes::PK, $header, strict: true)) {
            $this->addError(
                sprintf(
                    //TRANS: parameter is a column name
                    _T('Column "%1$s" is required.'),
                    ContributionsTypes::PK
                )
            );
        }

        return count($this->getErrors()) === 0 ? $header : null;
    }

    /**
     * Check and store contributions in database
     *
     * @param resource           $handle   File handle, header line already read
     * @param array<int, string> $header   Column names
     * @param string             $filename CSV filename
     * @param bool               $dryrun   Do not keep anything in database
     */
    private function storeContributions($handle, array $header, string $filename, bool $dryrun): bool
    {
        /** @var Contribution[] $created */
        $created = [];
        //quoted values may span several lines
        $next_line = $this->first_line;
        $line = $next_line - 1;

        try {
            $this->loadReferences();
            $this->zdb->beginTransaction();

            $next_position = ftell($handle);
            $position = $next_position;
            while (($data = $this->readRecord($handle)) !== false) {
                //where the last record read begins
                $position = $next_position;
                $next_position = ftell($handle);
                $line = $next_line;
                $next_line += $this->countLines($data);
                if (implode('', array_map(trim(...), array_map(strval(...), $data))) === '') {
                    //blank line, or one a spreadsheet left with empty cells only
                    continue;
                }
                $this->stats['rows']++;

                $contrib = $this->storeRow($header, $data, $line);
                if ($contrib !== null) {
                    $created[] = $contrib;
                }
            }

            $this->checkFileEnd($handle, $line, $position);

            $valid = count($this->getErrors()) === 0;
            if ($valid && !$dryrun) {
                $this->zdb->commit();
            } else {
                $this->zdb->rollback();
            }
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            Logs::exception(
                $e,
                'Contributions import from ' . $filename . ' failed at line ' . $line . ', changes have been rolled back',
                Analog::ERROR
            );
            $this->addError(
                sprintf(
                    //TRANS: parameter is a line number
                    _T('An error occurred storing contribution at line %1$s.'),
                    (string)$line
                )
            );
            return false;
        }

        if (!$valid) {
            return false;
        }

        $this->stats['created'] = count($created);
        if (!$dryrun) {
            //events were held back until nothing can be rolled back anymore
            foreach ($created as $contrib) {
                $this->notifyCreated($contrib);
            }
        }

        return true;
    }

    /**
     * Check file has been read until its end
     *
     * @param resource $handle   File handle
     * @param int      $line     Line of the last record read
     * @param int      $position Position where the last record read begins
     */
    private function checkFileEnd($handle, int $line, int $position): void
    {
        if ($line >= $this->first_line && $this->hasUnclosedQuote($handle, $position)) {
            //following lines have been read as part of that value
            $this->addLineError($line, _T('a quoted value is not closed'));
        }

        if ($this->stats['rows'] === 0) {
            //no data in file, just headers line
            $this->addError(_T("File is empty!"));
        }
    }

    /**
     * Send event for an imported contribution
     *
     * @param Contribution $contrib Imported contribution
     */
    private function notifyCreated(Contribution $contrib): void
    {
        $contrib->activateEvents();
        $event = $contrib->getAddEventName();
        if ($event === null) {
            return;
        }
        //contributions are stored: a failing listener must not prevent other ones from being notified
        try {
            $this->emitter->dispatch(new GaletteEvent($event, $contrib));
        } catch (Throwable $e) {
            Logs::exception($e, 'Notification of imported contribution #' . $contrib->id . ' failed', Analog::ERROR);
        }
    }

    /**
     * Check and store a row
     *
     * @param array<int, string>  $header Column names
     * @param array<int, ?string> $data   Row values
     * @param int                 $line   Line number, for error messages
     *
     * @return ?Contribution Stored contribution, null on error
     */
    private function storeRow(array $header, array $data, int $line): ?Contribution
    {
        $row = $this->readRow($header, $data, $line);
        if ($row === null) {
            return null;
        }

        //resolve everything, to report all errors of the row at once
        $member = $this->resolveMember($row, $line);
        $type = $this->resolveType($row[ContributionsTypes::PK], $line);
        $payment_type = $this->resolvePaymentType($row['type_paiement_cotis'] ?? '', $line);
        if ($member === null || $type === null || $payment_type === false) {
            return null;
        }

        $contrib = $this->factory->make(
            Contribution::class,
            ['login' => $this->login, 'args' => ['type' => $type, 'adh' => $member]]
        );
        $is_fee = $contrib->isFee();
        if (!$this->checkDuration($row, $contrib, $line)) {
            return null;
        }
        //events are sent once the whole file is stored; member is never notified by email
        $contrib->disableEvents();

        $values = $this->getContributionValues(
            row: $row,
            member: $member,
            type: $type,
            payment_type: $payment_type,
            is_fee: $is_fee
        );
        if (isset($values['date_debut_cotis']) && !isset($values['date_fin_cotis'])) {
            //end of membership follows its beginning, as in the form
            $contrib->setBeginDate($row['date_debut_cotis']);
        }

        $valid = $contrib->check(values: $values, required: $contrib->getRequired(), disabled: [], quiet: true);
        if ($valid !== true) {
            foreach ($valid as $error) {
                //entity messages are written for a form
                $this->addLineError($line, strip_tags(ltrim($error, '- ')));
            }
            return null;
        }

        //entity checks dates order only when memberships begin on a fixed date
        if ($is_fee && $contrib->raw_end_date <= $contrib->raw_begin_date) {
            $this->addLineError($line, ltrim(_T("- The end date must be after the start date!"), '- '));
            return null;
        }

        //a membership fee that comes with its dates cannot be stored twice, periods would overlap
        if ((!$is_fee || !isset($values['date_debut_cotis'])) && $this->contributionExists($contrib)) {
            $this->addLineError($line, _T('this contribution already exists'));
            return null;
        }

        $contrib->store();
        return $contrib;
    }

    /**
     * Read a row values, by column
     *
     * @param array<int, string>  $header Columns
     * @param array<int, ?string> $data   Row data
     * @param int                 $line   Line number
     *
     * @return ?array<string, string> null when row is invalid
     */
    private function readRow(array $header, array $data, int $line): ?array
    {
        if (count($data) !== count($header)) {
            $this->addLineError(
                $line,
                sprintf(
                    //TRANS: first parameter is the expected number of columns, second the number found
                    _T('there should be %1$s columns, and there are %2$s'),
                    (string)count($header),
                    (string)count($data)
                )
            );
            return null;
        }

        $row = [];
        foreach ($header as $index => $column) {
            $value = trim((string)$data[$index]);
            if (!mb_check_encoding($value, 'UTF-8')) {
                $this->addLineError($line, _T('file must be encoded in UTF-8'));
                return null;
            }
            $row[$column] = $value;
        }
        return $row;
    }

    /**
     * Check membership duration
     *
     * @param array<string, string> $row     Row values
     * @param Contribution          $contrib Contribution
     * @param int                   $line    Line number
     */
    private function checkDuration(array $row, Contribution $contrib, int $line): bool
    {
        if (($row['duree_mois_cotis'] ?? '') === '') {
            return true;
        }

        if (!$contrib->isFee() || !$contrib->hasMembershipExtension()) {
            $this->addLineError(
                $line,
                _T('a duration can only be set for a membership fee, when memberships are extended by a number of months')
            );
            return false;
        }
        if (preg_match('/^\d{1,3}\z/', $row['duree_mois_cotis']) !== 1 || (int)$row['duree_mois_cotis'] === 0) {
            $this->addLineError($line, ltrim(_T("- The duration must be a positive integer!"), '- '));
            return false;
        }
        if (($row['date_fin_cotis'] ?? '') !== '') {
            $this->addLineError($line, _T('a duration and an end date cannot be both set'));
            return false;
        }
        return true;
    }

    /**
     * Get values to check and store
     *
     * @param array<string, string> $row          Row values
     * @param int                   $member       Member id
     * @param int                   $type         Contribution type id
     * @param ?int                  $payment_type Payment type id
     * @param bool                  $is_fee       Is contribution a membership fee
     *
     * @return array<string, mixed>
     */
    private function getContributionValues(array $row, int $member, int $type, ?int $payment_type, bool $is_fee): array
    {
        $values = [
            Adherent::PK            => $member,
            ContributionsTypes::PK  => $type
        ];
        if ($payment_type !== null) {
            $values['type_paiement_cotis'] = $payment_type;
        }
        foreach (['montant_cotis', 'date_enreg', 'date_debut_cotis', 'date_fin_cotis', 'duree_mois_cotis', 'info_cotis'] as $field) {
            if (($row[$field] ?? '') !== '') {
                $values[$field] = $row[$field];
            }
        }
        if (!$is_fee && !isset($values['montant_cotis'])) {
            //a donation may come without an amount
            $values['montant_cotis'] = '0';
        }
        return $values;
    }

    /**
     * Add an error on a line
     *
     * @param int    $line  Line number
     * @param string $error Error message
     */
    private function addLineError(int $line, string $error): void
    {
        $this->addError(
            sprintf(
                //TRANS: first parameter is a line number, second the error found on that line
                _T('Line %1$s: %2$s'),
                (string)$line,
                $error
            )
        );
    }

    /**
     * Load members, contribution types and payment types rows are matched against
     */
    private function loadReferences(): void
    {
        $this->members = array_fill_keys(self::MEMBER_KEYS, []);
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'num_adh', 'email_adh', 'nom_adh', 'prenom_adh']);
        foreach ($this->zdb->execute($select) as $member) {
            $id = (int)$member->{Adherent::PK};
            $this->members[Adherent::PK][(string)$id][] = $id;
            foreach (['num_adh', 'email_adh'] as $key) {
                $value = $this->normalize((string)$member->$key);
                if ($value !== '') {
                    $this->members[$key][$value][] = $id;
                }
            }
            $this->members['nom_adh'][$this->getNameKey((string)$member->nom_adh, (string)$member->prenom_adh)][] = $id;
        }

        $this->types = [];
        foreach ((new ContributionsTypes($this->zdb))->getCompleteList() as $id => $type) {
            $this->types[$id] = [
                'labels' => [$this->normalize((string)$type['text_orig']), $this->normalize((string)$type['name'])]
            ];
        }

        $this->payment_types = [];
        $payment_types = new PaymentTypes($this->zdb, $this->preferences, $this->login);
        foreach ($payment_types->getList() as $id => $payment_type) {
            $this->payment_types[$id] = [
                'labels' => [
                    $this->normalize($payment_type->getName(translated: false)),
                    $this->normalize($payment_type->getName())
                ]
            ];
        }
    }

    /**
     * Normalize a value to compare it
     *
     * @param string $value Value
     */
    private function normalize(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    /**
     * Get the key a member is known with from their name
     *
     * @param string $name      Last name
     * @param string $firstname First name
     */
    private function getNameKey(string $name, string $firstname): string
    {
        return $this->normalize($name) . "\0" . $this->normalize($firstname);
    }

    /**
     * Find the member of a row
     *
     * Every key that is set must designate the same, single, member.
     *
     * @param array<string, string> $row  Row values, per column name
     * @param int                   $line Line number, for error messages
     *
     * @return ?int Member identifier, null on error
     */
    private function resolveMember(array $row, int $line): ?int
    {
        $found = [];
        $valid = true;

        foreach (self::MEMBER_KEYS as $key) {
            $lookup = $this->lookupMember($row, $key);
            if ($lookup === null) {
                continue;
            }

            [$label, $display, $ids] = $lookup;
            $id = $this->getSingleMember(ids: $ids, label: $label, display: $display, line: $line);
            if ($id === null) {
                $valid = false;
            } else {
                $found[$label] = $id;
            }
        }

        if (!$valid) {
            return null;
        }

        if (count($found) === 0) {
            $this->addLineError($line, _T('nothing to find the member from'));
            return null;
        }

        $first = array_key_first($found);
        foreach ($found as $label => $id) {
            if ($id !== $found[$first]) {
                $this->addLineError(
                    $line,
                    sprintf(
                        //TRANS: parameters are column names
                        _T('%1$s and %2$s are not those of the same member'),
                        $first,
                        $label
                    )
                );
                return null;
            }
        }

        return $found[$first];
    }

    /**
     * Find the members matching a key column of a row
     *
     * @param array<string, string> $row Row values, per column name
     * @param string                $key Key column
     *
     * @return ?array{string, string, array<int>} Key label, displayed value and members identifiers; null if the key is not set
     */
    private function lookupMember(array $row, string $key): ?array
    {
        if (!isset($row[$key])) {
            return null;
        }

        if ($key === 'nom_adh') {
            if ($row['nom_adh'] === '' && $row['prenom_adh'] === '') {
                return null;
            }
            return [
                'nom_adh, prenom_adh',
                trim($row['nom_adh'] . ' ' . $row['prenom_adh']),
                $this->members[$key][$this->getNameKey($row['nom_adh'], $row['prenom_adh'])] ?? []
            ];
        }

        if ($row[$key] === '') {
            return null;
        }
        return [
            $key,
            $row[$key],
            $this->members[$key][$this->normalize($row[$key])] ?? []
        ];
    }

    /**
     * Get the single member a key designates
     *
     * @param array<int> $ids     Members identifiers
     * @param string     $label   Key label, for error messages
     * @param string     $display Key value, for error messages
     * @param int        $line    Line number, for error messages
     *
     * @return ?int Member identifier, null on error
     */
    private function getSingleMember(array $ids, string $label, string $display, int $line): ?int
    {
        if (count($ids) === 0) {
            $this->addLineError(
                $line,
                sprintf(
                    //TRANS: first parameter is a column name, second its value
                    _T('no member found with %1$s "%2$s"'),
                    $label,
                    htmlspecialchars($display)
                )
            );
            return null;
        }

        if (count($ids) > 1) {
            $this->addLineError(
                $line,
                sprintf(
                    //TRANS: first parameter is a column name, second its value
                    _T('several members found with %1$s "%2$s", use another column instead'),
                    $label,
                    htmlspecialchars($display)
                )
            );
            return null;
        }

        return $ids[0];
    }

    /**
     * Find identifiers from an identifier or a label
     *
     * @param string                                   $value Identifier, raw label or translated label
     * @param array<int, array{labels: array<string>}> $list  Known entries
     *
     * @return array<int>
     */
    private function findByIdOrLabel(string $value, array $list): array
    {
        if (preg_match('/^\d+\z/', $value) === 1 && isset($list[(int)$value])) {
            return [(int)$value];
        }

        $value = $this->normalize($value);
        $ids = [];
        foreach ($list as $id => $entry) {
            if (in_array($value, $entry['labels'], strict: true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Find the contribution type of a row
     *
     * @param string $value Identifier or label
     * @param int    $line  Line number, for error messages
     *
     * @return ?int Contribution type identifier, null on error
     */
    private function resolveType(string $value, int $line): ?int
    {
        if ($value === '') {
            $this->addLineError($line, _T('contribution type is missing'));
            return null;
        }

        $ids = $this->findByIdOrLabel($value, $this->types);
        if (count($ids) === 1) {
            return $ids[0];
        }

        $this->addLineError(
            $line,
            sprintf(
                count($ids) === 0
                    //TRANS: parameter is a contribution type, as found in an imported file
                    ? _T('contribution type "%1$s" does not exist')
                    //TRANS: parameter is a contribution type, as found in an imported file
                    : _T('several contribution types are named "%1$s", use the identifier of one of them'),
                htmlspecialchars($value)
            )
        );
        return null;
    }

    /**
     * Find the payment type of a row
     *
     * @param string $value Identifier or label
     * @param int    $line  Line number, for error messages
     *
     * @return int|false|null Payment type identifier, null for the default one, false on error
     */
    private function resolvePaymentType(string $value, int $line): int|false|null
    {
        if ($value === '') {
            return null;
        }

        $ids = $this->findByIdOrLabel($value, $this->payment_types);
        if (count($ids) === 1) {
            return $ids[0];
        }

        $this->addLineError(
            $line,
            sprintf(
                count($ids) === 0
                    //TRANS: parameter is a payment type, as found in an imported file
                    ? _T('payment type "%1$s" does not exist')
                    //TRANS: parameter is a payment type, as found in an imported file
                    : _T('several payment types are named "%1$s", use the identifier of one of them'),
                htmlspecialchars($value)
            )
        );
        return false;
    }

    /**
     * Has the same contribution already been stored?
     *
     * Nothing prevents a donation from being stored twice. Neither does it for a
     * membership fee that comes without its dates: it begins when the current
     * membership ends, so read again, it would be a renewal. Such a fee is told
     * from the day it has been recorded.
     *
     * @param Contribution $contrib Checked contribution
     */
    private function contributionExists(Contribution $contrib): bool
    {
        $date_field = $contrib->isFee() ? 'date_enreg' : 'date_debut_cotis';
        $select = $this->zdb->select(Contribution::TABLE);
        $select->columns([Contribution::PK])
            ->where([
                Adherent::PK            => $contrib->member,
                ContributionsTypes::PK  => ($contrib->type ?? throw new \LogicException('Contribution type has not been set'))->id,
                'montant_cotis'         => number_format(
                    num: (float)$contrib->amount,
                    decimals: 2,
                    decimal_separator: '.',
                    thousands_separator: ''
                ),
                $date_field             => $contrib->getDate($date_field, translated: false)
            ])
            ->limit(1);

        return $this->zdb->execute($select)->count() > 0;
    }

    /**
     * Return textual error message
     *
     * @param int $code The error code
     *
     * @return string Localized message
     */
    public function getErrorMessage(int $code): string
    {
        if ($code === self::DATA_IMPORT_ERROR) {
            return _T("An error occurred while importing contributions");
        }

        return $this->getErrorMessageFromCode($code);
    }
}
