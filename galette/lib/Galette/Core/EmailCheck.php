<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Entity\Adherent;
use Laminas\Db\Sql\Expression;

use function Safe\preg_replace;

/**
 * Codes sent to email addresses, to check members own them
 *
 * One check per member: asking for another code drops the previous one.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmailCheck
{
    public const string TABLE = 'email_checks';
    public const string PK = Adherent::PK;

    /** How long a code can be used, in seconds */
    public const int VALIDITY = 1800;
    /** Tries per code: six digits can be guessed by whoever has no limit */
    public const int MAX_ATTEMPTS = 5;

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private readonly Db $zdb)
    {
    }

    /**
     * Generate a code
     */
    public static function generateCode(): string
    {
        return sprintf('%06d', random_int(0, 999999));
    }

    /**
     * Start checking an address
     *
     * @param int    $id_adh Member identifier
     * @param string $email  Address to check
     *
     * @return string Code to send there, it is not readable afterwards
     */
    public function start(int $id_adh, string $email): string
    {
        $this->cleanExpired();
        $this->cancel($id_adh);

        $code = self::generateCode();

        $insert = $this->zdb->insert(self::TABLE);
        $insert->values([
            self::PK        => $id_adh,
            'email'         => $email,
            //a fast hash of six digits would be reversed at once
            'code'          => \Galette\Util\Password::hash($code),
            'attempts'      => 0,
            'creation_date' => date('Y-m-d H:i:s')
        ]);
        $this->zdb->execute($insert);

        return $code;
    }

    /**
     * Address being checked for a member
     *
     * @param int $id_adh Member identifier
     *
     * @return ?string null when there is none, or when it has expired
     */
    public function getEmail(int $id_adh): ?string
    {
        $row = $this->getRow($id_adh);
        return $row === null ? null : (string)$row['email'];
    }

    /**
     * Check the code a member enters
     *
     * An accepted code cannot be used again.
     *
     * @param int    $id_adh Member identifier
     * @param string $code   Entered code
     *
     * @return ?string Checked address, null when the code is refused
     */
    public function confirm(int $id_adh, string $code): ?string
    {
        $row = $this->getRow($id_adh);
        if ($row === null) {
            return null;
        }

        //counted before the code is looked at, in one query: simultaneous tries all count
        $update = $this->zdb->update(self::TABLE);
        $update->set(['attempts' => new Expression('attempts + 1')]);
        $update->where([self::PK => $id_adh, 'code' => $row['code']]);
        $update->where->lessThan('attempts', self::MAX_ATTEMPTS);
        if ($this->zdb->execute($update)->count() === 0) {
            return null;
        }

        //codes are often pasted with spaces
        if (!password_verify(preg_replace('/\s+/', '', $code), (string)$row['code'])) {
            return null;
        }

        $delete = $this->zdb->delete(self::TABLE);
        $delete->where([self::PK => $id_adh, 'code' => $row['code']]);
        return $this->zdb->execute($delete)->count() === 0 ? null : (string)$row['email'];
    }

    /**
     * Has the code been tried too many times?
     *
     * @param int $id_adh Member identifier
     */
    public function isExhausted(int $id_adh): bool
    {
        $row = $this->getRow($id_adh);
        return $row !== null && (int)$row['attempts'] >= self::MAX_ATTEMPTS;
    }

    /**
     * Forget the address being checked
     *
     * @param int $id_adh Member identifier
     */
    public function cancel(int $id_adh): void
    {
        $delete = $this->zdb->delete(self::TABLE);
        $delete->where([self::PK => $id_adh]);
        $this->zdb->execute($delete);
    }

    /**
     * Drop expired checks
     */
    private function cleanExpired(): void
    {
        $delete = $this->zdb->delete(self::TABLE);
        $delete->where->lessThan('creation_date', $this->oldestDate());
        $this->zdb->execute($delete);
    }

    /**
     * Get the current check of a member
     *
     * @param int $id_adh Member identifier
     *
     * @return ?\ArrayObject<string, int|string>
     */
    private function getRow(int $id_adh): ?\ArrayObject
    {
        $select = $this->zdb->select(self::TABLE);
        $select->where([self::PK => $id_adh]);
        $select->where->greaterThanOrEqualTo('creation_date', $this->oldestDate());
        return $this->zdb->execute($select)->current();
    }

    /**
     * Creation date of the oldest check still valid
     */
    private function oldestDate(): string
    {
        return date('Y-m-d H:i:s', time() - self::VALIDITY);
    }
}
