<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Defaults;

use Galette\Entity\FieldsConfig;
use Galette\Entity\FieldsCategories;

/**
 * Default members fields definitions
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class MembersFields
{
    /**
     * Get definitions
     *
     * Translatable values are translated in current language at call time.
     *
     * @return array<string,array<string,string|bool|int>>
     */
    public static function get(): array
    {
        return [
            'id_adh' => [
                'label'    => _T("Member id:"),
                'propname' => 'id',
                'required' => false,
                'visible'  => FieldsConfig::NOBODY,
                'position' => 1,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY,
                'list_visible'  => true,
                'list_position' => 0
            ],
            'id_statut' => [
                'label'    => _T("Status:"),
                'propname' => 'status',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 28,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE,
                'list_visible'  => true,
                'list_position' => 3
            ],
            'nom_adh' => [
                'label'    => _T("Name:"),
                'propname' => 'name',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 4,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'prenom_adh' => [
                'label'    => _T("First name:"),
                'propname' => 'surname',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 5,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'societe_adh' => [
                'label'    => _T("Company:"),
                'propname' => 'company_name',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 6,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'pseudo_adh' => [
                'label'    => _T("Nickname:"),
                'propname' => 'nickname',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 7,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY,
                'list_visible'  => true,
                'list_position' => 2
            ],
            'titre_adh' => [
                'label'    => _T("Title:"),
                'propname' => 'title',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 2,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'ddn_adh' => [
                'label'    => _T("Birth date:"),
                'propname' => 'birthdate',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 8,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'sexe_adh' => [
                'label'    => _T("Gender:"),
                'propname' => 'gender',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 3,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'adresse_adh' => [
                'label'    => _T("Address:"),
                'propname' => 'address',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 12,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'cp_adh' => [
                'label'    => _T("Zip Code:"),
                'propname' => 'zipcode',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 14,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'ville_adh' => [
                'label'    => _T("City:"),
                'propname' => 'town',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 15,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'region_adh' => [
                'label'    => _T("Region:"),
                'propname' => 'region',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 16,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'pays_adh' => [
                'label'    => _T("Country:"),
                'propname' => 'country',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 17,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'tel_adh' => [
                'label'    => _T("Phone:"),
                'propname' => 'phone',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 18,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'gsm_adh' => [
                'label'    => _T("Mobile phone:"),
                'propname' => 'gsm',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 19,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'email_adh' => [
                'label'    => _T("E-Mail:"),
                'propname' => 'email',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 20,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'info_adh' => [
                'label'    => _T("Other information (admin):"),
                'propname' => 'others_infos_admin',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 34,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'info_public_adh' => [
                'label'    => _T("Other information:"),
                'propname' => 'others_infos',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 35,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'prof_adh' => [
                'label'    => _T("Profession:"),
                'propname' => 'job',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 10,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'login_adh' => [
                'label'    => _T("Username:"),
                'propname' => 'login',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 31,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'mdp_adh' => [
                'label'    => _T("Password:"),
                'propname' => 'password',
                'required' => true,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 32,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'date_crea_adh' => [
                'label'    => _T("Creation date:"),
                'propname' => 'creation_date',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 33,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'date_modif_adh' => [
                'label'    => _T("Modification date:"),
                'propname' => 'modification_date',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 36,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE,
                'list_visible'  => true,
                'list_position' => 5
            ],
            'activite_adh' => [
                'label'    => _T("Account:"),
                'propname' => 'active',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 27,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'bool_admin_adh' => [
                'label'    => _T("Galette Admin:"),
                'propname' => 'admin',
                'required' => false,
                'visible'  => FieldsConfig::ADMIN,
                'position' => 29,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'bool_exempt_adh' => [
                'label'    => _T("Freed of dues:"),
                'propname' => 'due_free',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 30,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'bool_display_info' => [
                'label'    => _T("Be visible on public pages:"),
                'propname' => 'appears_in_list',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 26,
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE
            ],
            'date_echeance' => [
                'label'    => _T("Due date:"),
                'propname' => 'due_date',
                'required' => false,
                'visible'  => FieldsConfig::STAFF,
                'position' => 37,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'pref_lang' => [
                'label'    => _T("Language:"),
                'propname' => 'language',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 11,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'lieu_naissance' => [
                'label'    => _T("Birthplace:"),
                'propname' => 'birth_place',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 9,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'gpgid' => [
                'label'    => _T("Id GNUpg (GPG):"),
                'propname' => 'gnupgid',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 24,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'fingerprint' => [
                'label'    => _T("fingerprint:"),
                'propname' => 'fingerprint',
                'required' => false,
                'visible'  => FieldsConfig::NOBODY,
                'position' => 25,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT
            ],
            'parent_id'     => [
                'label'    => _T("Parents:"),
                'propname' => 'parent',
                'required' => false,
                'visible'  => FieldsConfig::NOBODY,
                'position' => 26,
                'category' => FieldsCategories::ADH_CATEGORY_CONTACT,
                'db_column' => false //a member may have several parents, stored apart
            ],
            'num_adh'       => [
                'label'    => _T("Member number:"),
                'propname' => 'number',
                'required' => false,
                'visible'  => FieldsConfig::MANAGER,
                'position' => 27,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY
            ],
            'photo'         => [
                'label'    => _T("Picture:"),
                'propname' => 'picture',
                'required' => false,
                'visible'  => FieldsConfig::USER_WRITE,
                'position' => 0,
                'category' => FieldsCategories::ADH_CATEGORY_IDENTITY,
                'width_in_forms' => 2,
                'db_column' => false //stored apart
            ],
            'list_adh_name' => [
                'label'    => _T("Name"),
                'propname' => 'sname',
                'required' => false,
                'visible'  => FieldsConfig::NOBODY,
                'position' => -1, //not a db field
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE,
                'list_visible'  => true,
                'list_position' => 1
            ],
            'list_adh_contribstatus' => [
                'label'    => _T("State of dues"),
                'propname' => 'contribstatus',
                'required' => false,
                'visible'  => FieldsConfig::NOBODY,
                'position' => -1, //not a db field
                'category' => FieldsCategories::ADH_CATEGORY_GALETTE,
                'list_visible'  => true,
                'list_position' => 4
            ]
        ];
    }
}
