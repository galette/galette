<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Fixtures;

/**
 * Fictional data `dev:seed-fixtures` creates
 *
 * A dataset only describes data, references are made with logins and names; the
 * command stores and removes it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class Dataset
{
    /** Password of all members of all datasets */
    public const string PASSWORD = 'Biscuit-E2E-42!';

    /**
     * Get fingerprint marking members of this dataset, different for each one
     */
    abstract public function getFingerprint(): string;

    /**
     * Get preferences of the association, only stored over default values
     *
     * @return array<string, string>
     */
    public function getPreferences(): array
    {
        return [];
    }

    /**
     * Get social networks of the association: type, then URL
     *
     * @return array<string, string>
     */
    public function getSocials(): array
    {
        return [];
    }

    /**
     * Get labels replacing those of the titles Galette installs, by title identifier
     *
     * @return array<int, array{from: string, to: string}>
     */
    public function getTitleLabels(): array
    {
        return [];
    }

    /**
     * Get title definitions for fixture data
     *
     * @return array<int, array{id: int, short: string, long: string}>
     */
    abstract public function getTitleDefinitions(): array;

    /**
     * Get dynamic field definitions for members
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getAdhDynamicFieldDefinitions(): array;

    /**
     * Get dynamic field definitions for contributions
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getContribDynamicFieldDefinitions(): array;

    /**
     * Get parent member data
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getParentMemberData(): array;

    /**
     * Get child member data (need parent IDs)
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getChildMemberData(): array;

    /**
     * Get group definitions
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getGroupDefinitions(): array;

    /**
     * Get role definitions; members are given the role for a group, or globally when group is null
     *
     * @return array<array{name: string, parent: string, permissions: array<string>, members: array<string, ?string>}>
     */
    abstract public function getRoleDefinitions(): array;

    /**
     * Get transaction data
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getTransactionData(): array;

    /**
     * Get contribution data
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getContributionData(): array;

    /**
     * Get mailings data
     *
     * @return array<array<string,mixed>>
     */
    abstract public function getMailingData(): array;

    /**
     * Get dynamic field values for members
     *
     * @return array<string, array<string, string|int>>
     */
    abstract public function getMemberDynamicValues(): array;

    /**
     * Get towns positions, latitude then longitude
     *
     * Members living in a town used as key are located there, others are
     * spread over all towns.
     *
     * @return array<array{float, float}>
     */
    abstract public function getTowns(): array;
}
