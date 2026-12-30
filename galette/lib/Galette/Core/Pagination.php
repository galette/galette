<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Enums\SQLOrder;
use Slim\Routing\RouteParser;
use Analog\Analog;
use Doctrine\DBAL\Query\QueryBuilder;
use Laminas\Db\Sql\Select;
use Slim\Views\Twig;

use function Safe\preg_match;

/**
 * Pagination and ordering facilities
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property int        $current_page
 * @property int|string $orderby
 * @property SQLOrder   $ordered
 * @property int        $show
 * @property int        $pages
 * @property int        $counter
 */

abstract class Pagination
{
    /**
     * Records per page for a filter that has not been given preferences:
     * one restored from an older session, or a child class that does not
     * call the parent constructor. This is the installation value.
     */
    public const int FALLBACK_SHOW = 20;

    private int $current_page;
    private int|string $orderby;
    private SQLOrder $ordered;
    private int $show;
    private int $pages = 1;
    private ?int $counter = null;
    /** Records per page preference; filters live in session and cannot keep services */
    private ?int $default_show = null;
    protected ?Twig $view = null;
    protected ?RouteParser $routeparser = null;
    /** @var array<string> */
    protected array $errors = [];

    /** @var array<string> */
    protected array $pagination_fields = [
        'current_page',
        'orderby',
        'ordered',
        'show',
        'pages',
        'counter'
    ];

    /**
     * Default constructor
     *
     * @param Preferences $preferences Preferences instance, default values are read from
     */
    public function __construct(Preferences $preferences)
    {
        $this->default_show = $preferences->pref_numrows;
        $this->reinit();
    }

    /**
     * Restore from session
     *
     * Properties the class no longer has are dropped: left to PHP, they would
     * be created as dynamic ones, which is deprecated and ends as an error
     * while the session starts.
     *
     * @param array<string, mixed> $data Serialized properties
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $key => $value) {
            $parts = explode("\0", $key);
            $name = end($parts);
            //private properties are prefixed with their class, protected ones with a star
            $class = count($parts) === 3 && $parts[1] !== '*' ? $parts[1] : static::class;
            if (!class_exists($class) || !is_a($this, $class) || !property_exists($class, $name)) {
                Analog::log(
                    '[' . static::class . '|Pagination] Unknown property `' . $name . '` dropped from stored filter',
                    Analog::INFO
                );
                continue;
            }
            \Closure::bind(
                function () use ($name, $value): void {
                    $this->$name = $value;
                },
                $this,
                $class
            )();
        }
    }

    /**
     * Returns the field we want to default set order to
     */
    abstract protected function getDefaultOrder(): int|string;

    /**
     * Return the default direction for ordering
     */
    protected function getDefaultDirection(): SQLOrder
    {
        return SQLOrder::ASC;
    }

    /**
     * Reinit default parameters
     */
    public function reinit(): void
    {
        $this->current_page = 1;
        $this->orderby = $this->getDefaultOrder();
        $this->ordered = $this->getDefaultDirection();
        $this->show = $this->getDefaultShow();
    }

    /**
     * Get default number of records per page
     */
    protected function getDefaultShow(): int
    {
        if ($this->default_show === null) {
            Analog::log(
                '[' . static::class . '|Pagination] No default number of records per page: '
                . 'preferences must be given to the constructor. Using ' . self::FALLBACK_SHOW . '.',
                Analog::WARNING
            );
            return self::FALLBACK_SHOW;
        }

        return $this->default_show;
    }

    /**
     * Names of the fields the list can be filtered on
     *
     * @return array<string>
     */
    protected function getFilterFields(): array
    {
        return [];
    }

    /**
     * Is the list filtered? Order and number of records do not matter.
     */
    public function hasFilters(): bool
    {
        $default = clone $this;
        $default->reinit();
        foreach ($this->getFilterFields() as $field) {
            //loose comparison: forms send strings, and an empty one is no filter
            if ($this->__get($field) != $default->__get($field)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Invert sort order
     */
    public function invertorder(): void
    {
        $actual = $this->ordered;
        if ($actual === SQLOrder::ASC) {
            $this->ordered = SQLOrder::DESC;
        }
        if ($actual === SQLOrder::DESC) {
            $this->ordered = SQLOrder::ASC;
        }
    }

    /**
     * Get current sort direction
     */
    public function getDirection(): string
    {
        return $this->ordered->value;
    }

    /**
     * Set sort direction
     *
     * @param SQLOrder|string|null $direction Order direction
     */
    public function setDirection(SQLOrder|string|null $direction): self
    {
        $direction ??= $this->getDefaultDirection();
        if ($direction instanceof SQLOrder) {
            $this->ordered = $direction;
            return $this;
        }

        try {
            $odirection = SQLOrder::from($direction);
            $this->ordered = $odirection;
        } catch (\ValueError $e) {
            Logs::exception($e, '[' . static::class . '|Pagination] Invalid direction', Analog::INFO);
        }

        return $this;
    }

    /**
     * Add limits so we retrieve only relavant rows
     *
     * @param Select|QueryBuilder $select Original select
     */
    public function setLimits(Select|QueryBuilder $select): void
    {
        if ($this->show !== 0) {
            if ($select instanceof QueryBuilder) {
                $select->setMaxResults($this->show)
                    ->setFirstResult(($this->current_page - 1) * $this->show);
                return;
            }
            $select->limit($this->show);
            $select->offset(
                ($this->current_page - 1) * $this->show
            );
        }
    }

    /**
     * Set counter
     *
     * @param int $c Count
     */
    public function setCounter(int $c): void
    {
        $this->counter = $c;
        $this->countPages();
    }

    /**
     * Update or set pages count
     */
    protected function countPages(): void
    {
        if ($this->show !== 0) {
            if ($this->counter % $this->show == 0) {
                $this->pages = (int)($this->counter / $this->show);
            } else {
                $this->pages = (int)($this->counter / $this->show) + 1;
            }
        } else {
            $this->pages = 0;
        }
        if ($this->pages === 0) {
            $this->pages = 1;
        }
        if ($this->current_page > $this->pages) {
            $this->current_page = $this->pages;
        }
    }

    /**
     * Choices of records per page
     *
     * The current number is listed even when it is not one of the usual ones,
     * so that a list, or the settings page, never shows another one as
     * selected; the default preference (30) is such a number.
     *
     * @param int $current Current records per page, 0 for all
     *
     * @return array<int, string>
     */
    public static function getShowOptions(int $current): array
    {
        $options = [];
        foreach ([10, 20, 50, 100] as $number) {
            $options[$number] = (string)$number;
        }
        if ($current > 0 && !isset($options[$current])) {
            $options[$current] = (string)$current;
            ksort($options);
        }
        return $options;
    }

    /**
     * Creates pagination links and assign some useful variables to the template
     *
     * @param RouteParser $routeparser Application instance
     * @param Twig        $view        View instance
     * @param bool        $restricted  Do not permit displaying all
     */
    public function setViewPagination(RouteParser $routeparser, Twig $view, bool $restricted = true): void
    {
        $is_paginated = true;
        $paginate = null;
        $this->view = $view;
        $this->routeparser = $routeparser;

        //Create pagination links
        $idepart = $this->current_page < 11 ? 1 : $this->current_page - 10;
        $ifin = $this->current_page + 10 < $this->pages ? $this->current_page + 10 : $this->pages;

        $next = $this->current_page + 1;
        $previous = $this->current_page - 1;

        if ($this->current_page != 1) {
            $paginate .= $this->getLink(
                '<i class="fast backward small icon" aria-hidden="true"></i>',
                $this->getHref(1),
                _T('First page')
            );

            $paginate .= $this->getLink(
                '<i class="step backward small icon" aria-hidden="true"></i>',
                $this->getHref($previous),
                sprintf(_T('Previous page (%1$s)'), (string)$previous)
            );
        }

        for ($i = $idepart; $i <= $ifin; $i++) {
            if ($i == $this->current_page) {
                $paginate .= $this->getLink(
                    content: "$i",
                    url: $this->getHref($this->current_page),
                    title: sprintf(_T('Current page (%1$s)'), (string)$this->current_page),
                    current: true
                );
            } else {
                $paginate .= $this->getLink(
                    (string)$i,
                    $this->getHref($i),
                    sprintf(_T('Page %1$s'), (string)$i)
                );
            }
        }
        if ($this->current_page != $this->pages) {
            $paginate .= $this->getLink(
                '<i class="step forward small icon" aria-hidden="true"></i>',
                $this->getHref($next),
                sprintf(_T('Next page (%1$s)'), (string)$next)
            );

            $paginate .= $this->getLink(
                '<i class="fast forward small icon" aria-hidden="true"></i>',
                $this->getHref($this->pages),
                sprintf(_T('Last page (%1$s)'), (string)$this->pages)
            );
        }
        if ($this->current_page == 1 && $this->current_page == $this->pages) {
            $is_paginated = false;
        }

        $options = self::getShowOptions($this->show);

        if ($restricted === false) {
            $options[0] = _T("All");
        }

        //Now, we assign common variables to template
        $view->getEnvironment()->addGlobal('nb_pages', $this->pages);
        $view->getEnvironment()->addGlobal('page', $this->current_page);
        $view->getEnvironment()->addGlobal('numrows', $this->show);
        $view->getEnvironment()->addGlobal('is_paginated', $is_paginated);
        $view->getEnvironment()->addGlobal('pagination', $paginate);
        $view->getEnvironment()->addGlobal('nbshow_options', $options);

        //resetting prevents following error:
        //PHP Fatal error:  Uncaught Exception: Serialization of '[...]' is not allowed in [no active file]:0
        $this->view = null;
        $this->routeparser = null;
    }

    /**
     * Get a pagination link
     *
     * @param string $content Links content
     * @param string $url     URL the link to point on
     * @param string $title   Link's title
     * @param bool   $current Is current page
     */
    private function getLink(string $content, string $url, string $title, bool $current = false): string
    {
        $active = $current === true ? "active " : "";
        return "<a href=\"" . $url . "\" "
            . "title=\"" . $title . "\" class=\"" . $active . "item\">" . $content . "</a>\n";
    }

    /**
     * Build href
     *
     * @param int $page Page
     */
    protected function getHref(int $page): string
    {
        $args = [
            'option'    => 'page',
            'value'     => (string)$page
        ];

        if ($this->view === null || $this->routeparser === null) {
            throw new \LogicException('Pagination view has not been set');
        }

        if ($this->view->getEnvironment()->getGlobals()['cur_subroute']) {
            $args['type'] = $this->view->getEnvironment()->getGlobals()['cur_subroute'];
        }

        return $this->routeparser->urlFor(
            $this->view->getEnvironment()->getGlobals()['cur_route'],
            $args
        );
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     *
     * @return mixed the called property
     */
    public function __get(string $name): mixed
    {
        if ($name === 'ordered') {
            Analog::log(
                '[' . static::class
                . '|Pagination] ' . $name . ' is deprecated, use getDirection() instead',
                Analog::WARNING
            );
            return $this->getDirection();
        }

        if (in_array($name, $this->pagination_fields)) {
            return $this->$name;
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
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        if (in_array($name, $this->pagination_fields)) {
            return true;
        }
        return property_exists($this, $name);
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        switch ($name) {
            case 'ordered':
                Analog::log(
                    '[' . static::class
                    . '|Pagination] ' . $name . ' is deprecated, use setDirection() instead',
                    Analog::WARNING
                );
                $this->setDirection($value);
                break;
            case 'orderby':
                if ($this->$name == $value) {
                    $this->invertorder();
                } else {
                    $this->$name = $value;
                    $this->setDirection($this->getDefaultDirection());
                }
                break;
            case 'current_page':
            case 'counter':
            case 'pages':
                if (is_int($value) && $value > 0) {
                    $this->$name = $value;
                } else {
                    Analog::log(
                        '[' . static::class
                        . '|Pagination] Value for field `'
                        . $name . '` should be a positive integer - ('
                        . gettype($value) . ')' . $value . ' given',
                        Analog::WARNING
                    );
                }
                break;
            case 'show':
                if (
                    $value == 'all'
                    || preg_match('/[[:digit:]]/', (string)$value)
                    && $value >= 0
                ) {
                    $this->$name = (int)$value;
                } else {
                    Analog::log(
                        '[' . static::class . '|Pagination] Value for `'
                        . $name . '` should be a positive integer or \'all\' - ('
                        . gettype($value) . ')' . $value . ' given',
                        Analog::WARNING
                    );
                }
                break;
            default:
                Analog::log(
                    '[' . static::class
                    . '|Pagination] Unable to set property `' . $name . '`',
                    Analog::WARNING
                );
                break;
        }
    }
}
