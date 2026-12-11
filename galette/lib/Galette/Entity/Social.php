<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use Galette\Core\ObjectFactory;
use ArrayObject;
use Galette\Core\GaletteMail;
use Galette\Features\I18n;
use Laminas\Db\Sql\Expression;
use Throwable;
use Galette\Core\Db;
use Galette\Core\RowsCache;
use Analog\Analog;
use Galette\Core\Logs;

/**
 * Social networks/Contacts
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property string    $url
 * @property string    $type
 * @property int       $id
 * @property ?int      $id_adh
 * @property ?Adherent $member
 */

class Social
{
    use I18n;

    public const string TABLE = 'socials';
    public const string PK = 'id_social';

    public const string MASTODON = 'mastodon';
    public const string TWITTER = 'twitter';
    public const string FACEBOOK = 'facebook';
    public const string LINKEDIN = 'linkedin';
    public const string VIADEO = 'viadeo';
    public const string JABBER = 'jabber';
    public const string ICQ = 'icq';
    public const string WEBSITE = 'website';
    public const string BLOG = 'blog';
    public const string DISCORD = 'discord';

    private int $id;
    private string $type;
    private string $url;
    private ?int $id_adh = null;
    private ?Adherent $member = null;

    /**
     * Main constructor
     *
     * @param Db                                      $zdb  Database instance
     * @param int|ArrayObject<string,int|string>|null $args Arguments
     */
    public function __construct(
        private Db $zdb,
        int|ArrayObject|null $args = null
    ) {
        if (is_int($args)) {
            $this->load($args);
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Load a social from its identifier
     *
     * @param int $id Identifier
     */
    private function load(int $id): void
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->limit(1)->where([self::PK => $id]);

            $results = $this->zdb->execute($select);
            /** @var ArrayObject<string, int|string> $res */
            $res = $results->current();
            $this->loadFromRS($res);
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred loading social #' . $id);
        }
    }

    /**
     * Get socials for a member
     *
     * @param int|null    $id_adh Member id
     * @param string|null $type   Type to retrieve
     *
     * @return array<int,Social>
     *
     * @throws Throwable
     */
    public static function getListForMember(?int $id_adh = null, ?string $type = null): array
    {
        global $zdb;

        try {
            if ($id_adh === null) {
                //association networks are read by preferences, signatures and replacements: read them once
                $results = RowsCache::query(
                    self::TABLE,
                    'association',
                    function () use ($zdb): iterable {
                        $select = $zdb->select(self::TABLE);
                        $select->where(Adherent::PK . ' IS NULL')->order(self::PK);
                        return $zdb->execute($select);
                    }
                );
                if ($type !== null) {
                    $results = array_filter($results, fn(ArrayObject $r): bool => $r->type === $type);
                }
            } else {
                $select = $zdb->select(self::TABLE);
                $select->where([Adherent::PK => $id_adh]);
                if ($type !== null) {
                    $select->where(['type' => $type]);
                }
                $select->order(self::PK);
                $results = $zdb->execute($select);
            }

            $socials = [];
            foreach ($results as $r) {
                $socials[$r->{self::PK}] = new Social($zdb, $r);
            }
            return $socials;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred loading socials for member #' . $id_adh);
            throw $e;
        }
    }

    /**
     * Load social from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs ResultSet
     */
    private function loadFromRS(ArrayObject $rs): void
    {
        $this->id = (int)$rs->{self::PK};
        $this->setLinkedMember((int)$rs->{Adherent::PK});
        $this->type = $rs->type;
        $this->url = $rs->url;
    }

    /**
     * Store social in database
     */
    public function store(): bool
    {
        try {
            if (isset($this->id) && $this->id > 0) {
                $update = $this->zdb->update(self::TABLE);
                $update->set(['url' => $this->url])->where(
                    [self::PK => $this->id]
                );
                $this->zdb->execute($update);
            } else {
                $insert = $this->zdb->insert(self::TABLE);
                $id_adh = $this->{Adherent::PK} > 0 ? $this->{Adherent::PK} : new Expression('NULL');
                $insert->values([
                    'type'          => $this->type,
                    'url'           => $this->url,
                    Adherent::PK    => $id_adh
                ]);
                $add = $this->zdb->execute($insert);
                if (!$add->count() > 0) {
                    Analog::log('Not stored!', Analog::ERROR);
                    return false;
                }

                $this->id = $this->zdb->getLastGeneratedValue($this);
                if (!in_array($this->type, $this->getSystemTypes(translated: false))) {
                    $this->addTranslation($this->type);
                }
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred storing social');
            throw $e;
        }
    }

    /**
     * Remove current social
     *
     * @param array<int>|null $ids IDs to remove, default to current id
     */
    public function remove(?array $ids = null): bool
    {
        if ($ids == null) {
            $ids[] = $this->id;
        }

        try {
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([self::PK => $ids]);
            $this->zdb->execute($delete);
            Analog::log(
                'Social #' . implode(', #', $ids) . ' deleted successfully.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to delete social #' . implode(', #', $ids));
            throw $e;
        }
    }

    /**
     * Getter
     *
     * @param string $name Property name
     */
    public function __get(string $name): mixed
    {
        if ($name === 'member') {
            return $this->getMember();
        }
        return $this->$name;
    }

    /**
     * Get linked member, loaded on first access
     *
     * A social is loaded along with its member: building the member there
     * would load it again, recursively.
     */
    private function getMember(): ?Adherent
    {
        if ($this->member === null && $this->{Adherent::PK} > 0) {
            $this->member = $this->getFactory()->make(Adherent::class, ['args' => $this->{Adherent::PK}]);
        }
        return $this->member;
    }

    /**
     * Isset
     * Required for twig to access properties via __get
     *
     * @param string $name Property name
     */
    public function __isset(string $name): bool
    {
        return property_exists($this, $name);
    }

    /**
     * Display URL the best way
     */
    public function displayUrl(): string
    {
        $url = htmlspecialchars($this->url, ENT_QUOTES);

        if (isValidWebUrl($this->url)) {
            return sprintf('<a href="%1$s">%1$s</a>', $url);
        }

        if (GaletteMail::isValidEmail($this->url)) {
            return sprintf('<a href="mailto:%1$s">%1$s</a>', $url);
        }

        return $url;
    }

    /**
     * Set type
     *
     * @param string $type Type
     */
    public function setType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    /**
     * Set linked member
     *
     * @param int|null $id Member id
     */
    public function setLinkedMember(?int $id = null): self
    {
        $this->{Adherent::PK} = $id;
        $this->member = null;
        return $this;
    }

    /**
     * Set URL
     *
     * @param string $url Value to set
     */
    public function setUrl(string $url): self
    {
        $this->url = $url;
        return $this;
    }

    /**
     * Get system social types
     *
     * @param bool $translated Return translated types (default) or not
     *
     * @return array<string,string>
     */
    public function getSystemTypes(bool $translated = true): array
    {
        if ($translated) {
            $systypes = [
                self::MASTODON => _T('Mastodon'),
                self::TWITTER => _T('Twitter'),
                self::FACEBOOK => _T('Facebook'),
                self::LINKEDIN => _T('LinkedIn'),
                self::VIADEO => _T('Viadeo'),
                self::JABBER => _T('Jabber'),
                self::ICQ => _T('ICQ'),
                self::WEBSITE => _T('Website'),
                self::BLOG => _T('Blog'),
                self::DISCORD => _T('Discord')
            ];
        } else {
            $systypes = [
                self::MASTODON => 'mastodon',
                self::TWITTER => 'twitter',
                self::FACEBOOK => 'facebook',
                self::LINKEDIN => 'linkedin',
                self::VIADEO => 'viadeo',
                self::JABBER => 'jabber',
                self::ICQ => 'icq',
                self::WEBSITE => 'website',
                self::BLOG => 'blog',
                self::DISCORD => 'discord'
            ];
        }
        return $systypes;
    }

    /**
     * Get system social types
     *
     * @param string $type       Social type
     * @param bool   $translated Return translated types (default) or not
     */
    public function getSystemType(string $type, bool $translated = true): string
    {
        return $this->getSystemTypes($translated)[$type] ?? _T($type);
    }

    /**
     * Get objects factory
     */
    private function getFactory(): ObjectFactory
    {
        //transitional, until this class is built from the container
        global $container;

        /** @var ObjectFactory $factory */
        $factory = $container->get(ObjectFactory::class);
        return $factory;
    }
}
