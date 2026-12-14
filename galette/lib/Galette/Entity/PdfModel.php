<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Galette\Core\Login;
use Slim\Routing\RouteParser;
use Throwable;
use Galette\Core\Db;
use Galette\Core\I18n;
use Galette\Core\Preferences;
use Galette\Features\Replacements;
use Galette\Repository\PdfModels;
use Galette\Util\Html;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;

use function Safe\preg_replace_callback;

/**
 * PDF Model
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property       ?int     $id
 * @property       string   $name
 * @property       int      $type
 * @property-read  string   $header
 * @property-write ?string  $header
 * @property-read  string   $hheader
 * @property-read  string   $footer
 * @property-write ?string  $footer
 * @property-read  string   $hfooter
 * @property-read  string   $title
 * @property-write ?string  $title
 * @property-read  string   $htitle
 * @property-read  string   $subtitle
 * @property-write ?string  $subtitle
 * @property-read  string   $hsubtitle
 * @property-read  string   $body
 * @property-write ?string  $body
 * @property-read  string   $hbody
 * @property-read  string   $styles
 * @property-write ?string  $styles
 * @property       string   $hstyles
 * @property       ?PdfMain $parent
 */

abstract class PdfModel
{
    use Replacements;

    public const string TABLE = 'pdfmodels';
    public const string PK = 'model_id';

    public const int MAIN_MODEL = 1;
    public const int INVOICE_MODEL = 2;
    public const int RECEIPT_MODEL = 3;
    public const int ADHESION_FORM_MODEL = 4;

    private ?int $id = null;
    private string $name;
    private ?string $header = null;
    private ?string $footer = null;
    private ?string $title = null;
    private ?string $subtitle = null;
    private ?string $body = null;
    private ?string $styles = '';
    private ?PdfModel $parent = null;

    /**
     * Main constructor
     *
     * @param Db                                      $zdb         Database instance
     * @param Preferences                             $preferences Galette preferences
     * @param Login                                   $login       Login instance
     * @param I18n                                    $i18n        I18n instance
     * @param RouteParser                             $routeparser Route parser
     * @param int                                     $type        Model type
     * @param ArrayObject<string,int|string>|int|null $args        Arguments
     */
    public function __construct(
        Db $zdb,
        Preferences $preferences,
        Login $login,
        I18n $i18n,
        RouteParser $routeparser,
        private int $type,
        ArrayObject|int|null $args = null
    ) {
        $this->preferences = $preferences;
        $this
            ->setDb($zdb)
            ->setLogin($login)
            ->setI18n($i18n)
            ->setRouteparser($routeparser);

        if (is_int($args)) {
            $this->load($args);
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        } else {
            $this->load($this->type);
        }

        $this->setPatterns($this->getMainPatterns() + $this->getDocumentsPatterns());
        $this->setMain()->setDocuments();
    }

    /**
     * Load a Model from its identifier
     *
     * @param int  $id   Identifier
     * @param bool $init Init data if required model is missing
     */
    protected function load(int $id, bool $init = true): void
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->limit(1)
                ->where([self::PK => $id]);

            $results = $this->zdb->execute($select);

            $count = $results->count();
            if ($count === 0) {
                if ($init === true) {
                    $models = new PdfModels($this->zdb, $this->preferences, $this->login);
                    $models->installInit();
                    $this->load($id, init: false);
                } else {
                    throw new \RuntimeException('Model not found!');
                }
            } else {
                /** @var ArrayObject<string, int|string> $result */
                $result = $results->current();
                $this->loadFromRS($result);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred loading model #' . $id);
            throw $e;
        }
    }

    /**
     * Load model from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs ResultSet
     */
    protected function loadFromRS(ArrayObject $rs): void
    {
        $pk = self::PK;
        $this->id = (int)$rs->$pk;

        $callback = (fn($matches) => _T($matches[1]));
        $this->name = preg_replace_callback(
            '/_T\("([^\"]+)"\)/',
            $callback,
            $rs->model_name
        );

        $this->title = $rs->model_title;
        $this->subtitle = $rs->model_subtitle;
        $this->header = $rs->model_header;
        $this->footer = $rs->model_footer;
        $this->body = $rs->model_body;
        $this->styles .= $rs->model_styles;

        if ($this->id > self::MAIN_MODEL) {
            $this->parent = new PdfMain(
                zdb: $this->zdb,
                preferences: $this->preferences,
                login: $this->login,
                i18n: $this->i18n,
                routeparser: $this->routeparser,
                args: (int)$rs->model_parent
            );
        }
    }

    /**
     * Store model in database
     */
    public function store(): bool
    {
        $title = $this->title;
        if ($title === null || trim($title) === '') {
            $title = new Expression('NULL');
        }

        $subtitle = $this->subtitle;
        if ($subtitle === null || trim($subtitle) === '') {
            $subtitle = new Expression('NULL');
        }

        $data = [
            'model_header'      => $this->header,
            'model_footer'      => $this->footer,
            'model_type'        => $this->type,
            'model_title'       => $title,
            'model_subtitle'    => $subtitle,
            'model_body'        => $this->body,
            'model_styles'      => $this->styles
        ];

        try {
            if ($this->id !== null) {
                $update = $this->zdb->update(self::TABLE);
                $update->set($data)->where(
                    [self::PK => $this->id]
                );
                $this->zdb->execute($update);
            } else {
                $data['model_name'] = $this->name;
                $insert = $this->zdb->insert(self::TABLE);
                $insert->values($data);
                $add = $this->zdb->execute($insert);
                if ($add->count() <= 0) {
                    Analog::log('Not stored!', Analog::ERROR);
                    return false;
                }
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, "An error occurred storing model:\n" . print_r($data, return: true));
            throw $e;
        }
    }

    /**
     * Get object class for specified type
     *
     * @param int $type Type
     *
     * @return class-string<PdfModel>
     */
    public static function getTypeClass(int $type): string
    {
        return match ($type) {
            self::INVOICE_MODEL => PdfInvoice::class,
            self::RECEIPT_MODEL => PdfReceipt::class,
            self::ADHESION_FORM_MODEL => PdfAdhesionFormModel::class,
            default => PdfMain::class,
        };
    }

    /**
     * Check length
     *
     * @param string $value The value
     * @param int    $chars Length
     * @param string $field Field name
     * @param bool   $empty Can value be empty
     */
    protected function checkChars(string $value, int $chars, string $field, bool $empty = false): void
    {
        if (trim($value) !== '') {
            if (mb_strlen($value) > $chars) {
                throw new \LengthException(
                    sprintf(
                        //TRANS: first parameter is a field name, second its maximum length
                        _T('%1$s should be less than %2$s characters long.'),
                        $field,
                        (string)$chars,
                    )
                );
            }
        } elseif ($empty === false) {
            throw new \UnexpectedValueException(
                sprintf(
                    //TRANS: parameter is a field name
                    _T('%1$s should not be empty!'),
                    $field,
                )
            );
        }
    }

    /**
     * Getter
     *
     * @param string $name Property name
     */
    public function __get(string $name): mixed
    {
        switch ($name) {
            case 'id':
                return (int)$this->$name;
            case 'name':
            case 'header':
            case 'footer':
            case 'body':
            case 'title':
            case 'subtitle':
            case 'type':
            case 'styles':
            case 'patterns':
            case 'replaces':
                return $this->$name ?? '';
            case 'hstyles':
                $value = '';

                //get header and footer from parent if not defined in current model
                if (
                    $this->id > self::MAIN_MODEL
                    && $this->parent !== null
                ) {
                    $value = $this->parent->styles;
                }

                $value .= $this->styles;
                return $value;
            case 'hheader':
            case 'hfooter':
            case 'htitle':
            case 'hsubtitle':
            case 'hbody':
                $pname = substr($name, 1);
                $prop_value = $this->$pname ?? '';

                //get header and footer from parent if not defined in current model
                if (
                    $this->id > self::MAIN_MODEL
                    && $this->parent !== null
                    && ($pname === 'footer'
                    || $pname === 'header')
                    && trim($prop_value) === ''
                ) {
                    $prop_value = $this->parent->$pname ?? '';
                }

                return $this->proceedReplacements($prop_value);
        }

        throw new \RuntimeException(
            sprintf(
                'Unable to get property "%s::%s"!',
                static::class,
                $name
            )
        );
    }

    /**
     * Isset
     * Required for twig to access properties via __get
     *
     * @param string $name Property name
     */
    public function __isset(string $name): bool
    {
        return match ($name) {
            'id', 'name', 'header', 'footer', 'body', 'title', 'subtitle', 'type', 'styles', 'patterns', 'replaces', 'hstyles', 'hheader', 'hfooter', 'htitle', 'hsubtitle', 'hbody' => true,
            default => false,
        };
    }

    /**
     * Setter
     *
     * @param string $name  Property name
     * @param mixed  $value Property value
     */
    public function __set(string $name, mixed $value): void
    {
        switch ($name) {
            case 'type':
                if (
                    $value === self::MAIN_MODEL
                    || $value === self::INVOICE_MODEL
                    || $value === self::RECEIPT_MODEL
                    || $value === self::ADHESION_FORM_MODEL
                ) {
                    $this->$name = $value;
                } else {
                    throw new \UnexpectedValueException(
                        sprintf(
                            //TRANS: parameter is the PDF model type
                            _T('Unknown type %1$s!'),
                            $value
                        )
                    );
                }
                break;
            case 'name':
                $this->checkChars($value, 50, _T("Name"));
                $this->$name = $value;
                break;
            case 'title':
            case 'subtitle':
                $field = $name == 'title' ? _T("Title") : _T("Subtitle");
                $this->checkChars(value: $value, chars: 100, field: $field, empty: true);
                $this->$name = $value;
                break;
            case 'header':
            case 'footer':
            case 'body':
                $this->checkRequiredMarkup($name, $value);

                //these three are markup, and reach TCPDF as such. Their ids
                //are load-bearing: `styles` selects on them
                $this->$name = $value === null ? null : Html::clean((string)$value, keep_ids: true);
                break;
            case 'styles':
                //CSS, not HTML: purifying it would turn a `>` selector into
                //`&gt;`. It is never rendered outside a PDF
                $this->styles = $value;
                break;
            default:
                Analog::log(
                    'Unable to set PdfModel property ' . $name,
                    Analog::WARNING
                );
                break;
        }
    }

    /**
     * Check header, footer or body is not empty when model requires it
     *
     * @param string $name  Property name
     * @param mixed  $value Property value
     */
    private function checkRequiredMarkup(string $name, mixed $value): void
    {
        if ($value !== null && trim((string)$value) !== '') {
            return;
        }

        if ($name !== 'body' && static::class === PdfMain::class) {
            throw new \UnexpectedValueException(
                _T("header and footer should not be empty!")
            );
        } elseif ($name === 'body' && static::class !== PdfMain::class) {
            throw new \UnexpectedValueException(
                _T("body should not be empty!")
            );
        }
    }
}
