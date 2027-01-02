<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Fixtures;

use Galette\Access\Roles;
use Galette\DynamicFields\DynamicField;
use Galette\Entity\Adherent;
use Galette\Entity\PaymentType;
use Galette\Entity\Social;
use Galette\Entity\Title;
use Override;
use Safe\DateTime;

/**
 * Plausible data, for demonstrations, screenshots and videos
 *
 * A leisure association in Avignon: choir, theater, hiking, baking, shared
 * garden, petanque. Everybody is made up. Addresses use example.org, and phone numbers
 * the ranges kept for fiction in France. All dates are relative to the current
 * day, and no test relies on this dataset: it can be changed freely.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DemoDataset extends Dataset
{
    /** Marks members of this dataset */
    public const string FINGERPRINT = 'DEMO_FIXTURE';

    /** Name of the association; no word of it can be in the password of members, they would be refused */
    private const string NAME = 'Les Cigales du Dimanche';

    private const int ANNUAL_FEE = 1;
    private const int REDUCED_FEE = 2;
    private const int COMPANY_FEE = 3;
    private const int DONATION_IN_KIND = 4;
    private const int DONATION_IN_MONEY = 5;

    /** Amount of each fee */
    private const array AMOUNTS = [
        self::ANNUAL_FEE => 30,
        self::REDUCED_FEE => 15,
        self::COMPANY_FEE => 120,
    ];

    /** Towns: zip code, latitude and longitude */
    private const array TOWNS = [
        'Avignon' => ['84000', 43.949300, 4.805500],
        'Villeneuve-lès-Avignon' => ['30400', 43.966700, 4.795800],
        'Le Pontet' => ['84130', 43.961100, 4.860000],
        'Vedène' => ['84270', 43.977500, 4.903400],
        'Les Angles' => ['30133', 43.958300, 4.763900],
        'L\'Isle-sur-la-Sorgue' => ['84800', 43.919700, 5.051400],
        'Sorgues' => ['84700', 44.010000, 4.872500],
        'Châteaurenard' => ['13160', 43.881700, 4.854700],
        'Morières-lès-Avignon' => ['84310', 43.943300, 4.905000],
    ];

    /**
     * Adults: last name, first name, gender, birth date, town, address, status,
     * job, months since they joined, fee, months left (negative when late)
     */
    private const array ADULTS = [
        ['Moreau', 'Claire', Adherent::WOMAN, '1971-04-12', 'Avignon', '8 rue des Tilleuls', 1, 'Bibliothécaire', 74, self::ANNUAL_FEE, 8],
        ['Fabre', 'Julien', Adherent::MAN, '1979-09-03', 'Villeneuve-lès-Avignon', '21 allée du Verger', 10, 'Menuisier', 52, self::ANNUAL_FEE, 7],
        ['Benali', 'Samia', Adherent::WOMAN, '1984-01-27', 'Avignon', '3 rue des Mariniers', 2, 'Comptable', 45, self::ANNUAL_FEE, 9],
        ['Dubreuil', 'Thomas', Adherent::MAN, '1990-06-18', 'Le Pontet', '14 rue du Moulin', 3, 'Professeur des écoles', 33, self::ANNUAL_FEE, 8],
        ['Fontaine', 'Jeanne', Adherent::WOMAN, '1948-11-08', 'Avignon', '2 passage des Glycines', 6, 'Retraitée', 118, self::REDUCED_FEE, 10],
        ['Marchand', 'Paul', Adherent::MAN, '1951-02-22', 'Les Angles', '37 chemin des Vignes', 6, 'Retraité', 118, self::REDUCED_FEE, 6],
        ['Aubert', 'Sophie', Adherent::WOMAN, '1982-07-15', 'Villeneuve-lès-Avignon', '5 rue de la Fontaine', 4, 'Infirmière', 40, self::ANNUAL_FEE, 5],
        ['Barbier', 'Nicolas', Adherent::MAN, '1976-12-30', 'Vedène', '18 avenue des Chênes', 4, 'Chauffeur de bus', 28, self::ANNUAL_FEE, 9],
        ['Roux', 'Maëlle', Adherent::WOMAN, '1995-05-09', 'Avignon', '11 rue du Four', 4, 'Graphiste', 16, self::ANNUAL_FEE, 8],
        ['Chevalier', 'Antoine', Adherent::MAN, '1968-03-04', 'L\'Isle-sur-la-Sorgue', '6 impasse des Merles', 4, 'Jardinier', 61, self::ANNUAL_FEE, 11],
        ['Da Silva', 'Inês', Adherent::WOMAN, '1987-10-21', 'Le Pontet', '42 rue des Peupliers', 4, 'Cheffe de projet', 22, self::ANNUAL_FEE, 2],
        ['Delaunay', 'Marc', Adherent::MAN, '1963-08-17', 'Sorgues', '9 chemin des Canaux', 5, 'Artisan', 84, self::ANNUAL_FEE, 7],
        ['Diallo', 'Aminata', Adherent::WOMAN, '1992-02-11', 'Avignon', '27 rue de la Rivière', 4, 'Sage-femme', 19, self::ANNUAL_FEE, 5],
        ['Évrard', 'Lucie', Adherent::WOMAN, '2001-06-25', 'Avignon', '15 rue des Écoles', 4, 'Étudiante', 8, self::REDUCED_FEE, 4],
        ['Garnier', 'Hélène', Adherent::WOMAN, '1974-09-19', 'Les Angles', '4 rue des Lavandes', 4, 'Pharmacienne', 37, self::ANNUAL_FEE, 11],
        ['Guérin', 'Olivier', Adherent::MAN, '1981-01-06', 'Châteaurenard', '30 rue des Acacias', 4, 'Mécanicien', 26, self::ANNUAL_FEE, -2],
        ['Reynaud', 'Mathieu', Adherent::MAN, '1988-04-28', 'Villeneuve-lès-Avignon', '12 rue du Lavoir', 4, 'Cuisinier', 14, self::ANNUAL_FEE, 10],
        ['Jacquet', 'Martine', Adherent::WOMAN, '1955-07-02', 'Vedène', '23 allée des Roses', 4, 'Retraitée', 66, self::REDUCED_FEE, 8],
        ['Arnaud', 'Vincent', Adherent::MAN, '1970-10-13', 'Avignon', '7 rue des Cordiers', 4, 'Luthier', 48, self::ANNUAL_FEE, 1],
        ['Lambert', 'Camille', Adherent::WOMAN, '1998-12-05', 'Avignon', '19 place du Marché', 4, 'Libraire', 11, self::ANNUAL_FEE, 1],
        ['Laurent', 'Hugo', Adherent::MAN, '2003-03-29', 'Le Pontet', '1 rue des Érables', 4, 'Étudiant', 5, self::REDUCED_FEE, 7],
        ['Lefèvre', 'Isabelle', Adherent::WOMAN, '1966-05-31', 'L\'Isle-sur-la-Sorgue', '16 rue du Lac', 4, 'Architecte', 55, self::ANNUAL_FEE, 6],
        ['Martinez', 'Diego', Adherent::MAN, '1985-08-08', 'Avignon', '33 rue des Orfèvres', 4, 'Développeur', 20, self::ANNUAL_FEE, 9],
        ['Mercier', 'Élodie', Adherent::WOMAN, '1989-11-23', 'Sorgues', '10 rue des Cigales', 4, 'Fleuriste', 31, self::ANNUAL_FEE, 5],
        ['Nguyen', 'Linh', Adherent::WOMAN, '1993-09-14', 'Avignon', '25 rue de la Lune', 4, 'Ingénieure', 9, self::ANNUAL_FEE, 3],
        ['Noël', 'François', Adherent::MAN, '1959-12-24', 'Les Angles', '8 rue des Oliviers', 7, 'Retraité', 96, self::REDUCED_FEE, -7],
        ['Perrot', 'Julie', Adherent::WOMAN, '1986-02-16', 'Villeneuve-lès-Avignon', '20 rue des Jardins', 4, 'Vétérinaire', 24, self::ANNUAL_FEE, 11],
        ['Petit', 'Romain', Adherent::MAN, '1983-06-07', 'Villeneuve-lès-Avignon', '20 rue des Jardins', 4, 'Journaliste', 24, self::ANNUAL_FEE, 11],
        ['Blanc', 'Annick', Adherent::WOMAN, '1961-01-19', 'Châteaurenard', '5 rue des Genêts', 5, 'Opticienne', 70, self::ANNUAL_FEE, 9],
        ['Renaud', 'Karim', Adherent::MAN, '1977-07-26', 'Avignon', '13 rue des Ponts', 4, 'Éducateur', 42, self::ANNUAL_FEE, 6],
        ['Rousseau', 'Émilie', Adherent::WOMAN, '1991-10-02', 'Vedène', '29 rue du Soleil', 4, 'Kinésithérapeute', 13, self::ANNUAL_FEE, 10],
        ['Tessier', 'Bruno', Adherent::MAN, '1972-04-20', 'Le Pontet', '17 rue des Sources', 4, 'Électricien', 35, self::ANNUAL_FEE, 2],
        ['Vasseur', 'Nadia', Adherent::WOMAN, '1980-03-11', 'Avignon', '6 rue des Hirondelles', 4, 'Traductrice', 29, self::ANNUAL_FEE, 8],
        ['Yilmaz', 'Deniz', Adherent::MAN, '1996-08-30', 'Avignon', '40 rue de l’Horloge', 4, 'Boulanger', 7, self::ANNUAL_FEE, 5],
        ['Allard', 'Simon', Adherent::MAN, '1994-03-17', 'Avignon', '22 rue des Teinturiers', 4, 'Infographiste', 3, self::ANNUAL_FEE, 9],
        ['André', 'Bernadette', Adherent::WOMAN, '1950-08-25', 'Les Angles', '14 rue des Micocouliers', 6, 'Retraitée', 118, self::REDUCED_FEE, 7],
        ['Audibert', 'Marius', Adherent::MAN, '1946-10-10', 'Avignon', '3 rue du Puits', 4, 'Retraité', 92, self::REDUCED_FEE, 5],
        ['Ayache', 'Myriam', Adherent::WOMAN, '1978-05-04', 'Le Pontet', '18 rue des Amandiers', 4, 'Avocate', 17, self::ANNUAL_FEE, 7],
        ['Bertrand', 'Gilles', Adherent::MAN, '1965-01-30', 'Morières-lès-Avignon', '7 chemin des Garrigues', 5, 'Viticulteur', 58, self::ANNUAL_FEE, 10],
        ['Bonnet', 'Charlotte', Adherent::WOMAN, '1999-07-21', 'Avignon', '31 rue des Lices', 4, 'Comédienne', 6, self::REDUCED_FEE, 6],
        ['Carrère', 'Philippe', Adherent::MAN, '1957-04-06', 'Vedène', '11 rue des Santons', 4, 'Retraité', 44, self::REDUCED_FEE, 3],
        ['Chauvin', 'Léa', Adherent::WOMAN, '2004-09-12', 'Avignon', '9 rue des Écoliers', 4, 'Étudiante', 2, self::REDUCED_FEE, 10],
        ['Costa', 'Ricardo', Adherent::MAN, '1975-11-16', 'Châteaurenard', '26 avenue des Platanes', 4, 'Maçon', 21, self::ANNUAL_FEE, 3],
        ['Dumas', 'Véronique', Adherent::WOMAN, '1969-02-08', 'Sorgues', '2 impasse du Moulin', 4, 'Secrétaire médicale', 36, self::ANNUAL_FEE, 12],
        ['Faure', 'Christian', Adherent::MAN, '1953-06-27', 'Avignon', '44 rue des Remparts', 4, 'Retraité', 80, self::REDUCED_FEE, 8],
        ['Gauthier', 'Anaïs', Adherent::WOMAN, '1990-12-19', 'Villeneuve-lès-Avignon', '6 montée des Cyprès', 4, 'Orthophoniste', 15, self::ANNUAL_FEE, 9],
        ['Giraud', 'Stéphane', Adherent::MAN, '1973-08-02', 'L\'Isle-sur-la-Sorgue', '13 quai des Roues', 4, 'Brocanteur', 27, self::ANNUAL_FEE, 9],
        ['Haddad', 'Yasmine', Adherent::WOMAN, '1985-03-23', 'Avignon', '17 rue des Jasmins', 4, 'Dentiste', 10, self::ANNUAL_FEE, 2],
        ['Imbert', 'Colette', Adherent::WOMAN, '1944-05-13', 'Villeneuve-lès-Avignon', '1 rue du Belvédère', 4, 'Retraitée', 104, self::REDUCED_FEE, 8],
        ['Jourdan', 'Mathilde', Adherent::WOMAN, '1997-10-07', 'Avignon', '28 rue de la Citadelle', 4, 'Journaliste', 4, self::ANNUAL_FEE, 8],
        ['Khelifi', 'Sofiane', Adherent::MAN, '1988-06-15', 'Le Pontet', '5 allée des Lauriers', 4, 'Ambulancier', 12, self::ANNUAL_FEE, 12],
        ['Lacroix', 'Patrick', Adherent::MAN, '1962-09-28', 'Vedène', '35 chemin du Canal', 4, 'Conducteur de train', 47, self::ANNUAL_FEE, -1],
        ['Meyer', 'Sandrine', Adherent::WOMAN, '1976-04-11', 'Morières-lès-Avignon', '20 rue des Figuiers', 4, 'Assistante sociale', 32, self::ANNUAL_FEE, 4],
        ['Michel', 'Denis', Adherent::MAN, '1960-12-02', 'Sorgues', '8 rue des Papetiers', 4, 'Retraité', 50, self::REDUCED_FEE, 10],
        ['Olivier', 'Sylvie', Adherent::WOMAN, '1967-07-09', 'Les Angles', '12 chemin des Romarins', 4, 'Professeure de musique', 63, self::ANNUAL_FEE, 9],
        ['Pascal', 'Théo', Adherent::MAN, '2002-02-20', 'Avignon', '10 rue des Étudiants', 4, 'Étudiant', 3, self::REDUCED_FEE, 9],
        ['Pons', 'Marie-Laure', Adherent::WOMAN, '1983-09-05', 'Châteaurenard', '4 rue des Maraîchers', 4, 'Maraîchère', 18, self::ANNUAL_FEE, 6],
        ['Ravel', 'Jérôme', Adherent::MAN, '1980-05-18', 'Avignon', '39 rue de la République', 4, 'Photographe', 23, self::ANNUAL_FEE, 1],
        ['Richard', 'Nathalie', Adherent::WOMAN, '1971-11-26', 'L\'Isle-sur-la-Sorgue', '15 rue des Antiquaires', 4, 'Agente immobilière', 25, self::ANNUAL_FEE, 11],
        ['Sanchez', 'Elena', Adherent::WOMAN, '1994-08-14', 'Le Pontet', '21 rue des Mûriers', 4, 'Aide-soignante', 7, self::ANNUAL_FEE, 5],
        ['Sauvage', 'Benoît', Adherent::MAN, '1987-01-22', 'Avignon', '16 rue du Théâtre', 4, 'Régisseur', 30, self::ANNUAL_FEE, 6],
        ['Traoré', 'Fatou', Adherent::WOMAN, '1982-04-03', 'Avignon', '50 avenue des Sources', 4, 'Ingénieure', 14, self::ANNUAL_FEE, 10],
    ];

    /**
     * Children: last name, first name, gender, age, logins of parents, logins of those who can only see them
     */
    private const array CHILDREN = [
        ['Fabre', 'Manon', Adherent::WOMAN, 11, ['julien.fabre', 'sophie.aubert'], []],
        ['Fabre', 'Léo', Adherent::MAN, 8, ['julien.fabre', 'sophie.aubert'], []],
        ['Petit', 'Zoé', Adherent::WOMAN, 9, ['julie.perrot', 'romain.petit'], []],
        ['Petit', 'Gabin', Adherent::MAN, 13, ['julie.perrot', 'romain.petit'], []],
        ['Renaud', 'Inès', Adherent::WOMAN, 10, ['karim.renaud', 'nadia.vasseur'], ['karim.renaud']],
        ['Diallo', 'Issa', Adherent::MAN, 7, ['aminata.diallo'], []],
        ['Diallo', 'Awa', Adherent::WOMAN, 12, ['aminata.diallo'], []],
        ['Gauthier', 'Louise', Adherent::WOMAN, 6, ['anais.gauthier', 'simon.allard'], []],
        ['Khelifi', 'Adam', Adherent::MAN, 9, ['sofiane.khelifi'], []],
        ['Meyer', 'Clara', Adherent::WOMAN, 14, ['sandrine.meyer'], []],
        ['Meyer', 'Hugo', Adherent::MAN, 11, ['sandrine.meyer'], []],
        ['Pons', 'Jules', Adherent::MAN, 8, ['marie-laure.pons'], []],
        ['Pons', 'Rose', Adherent::WOMAN, 10, ['marie-laure.pons'], []],
        ['Ravel', 'Alice', Adherent::WOMAN, 13, ['jerome.ravel', 'yasmine.haddad'], []],
        ['Traoré', 'Moussa', Adherent::MAN, 9, ['fatou.traore'], []],
        ['Costa', 'Lina', Adherent::WOMAN, 12, ['ricardo.costa'], []],
    ];

    /**
     * Companies: company name, login, contact last name, first name, gender, address, phone, months since
     * they joined, months left
     */
    private const array COMPANIES = [
        ['Boulangerie du Marché', 'boulangerie', 'Yilmaz', 'Elif', Adherent::WOMAN, '1 place du Marché', '04 65 71 12 34', 18, 6],
        ['Librairie des Remparts', 'librairie', 'Vidal', 'Marcel', Adherent::MAN, '5 rue des Remparts', '04 65 71 45 67', 30, 9],
    ];

    /**
     * Get fingerprint marking members of this dataset
     */
    #[Override]
    public function getFingerprint(): string
    {
        return self::FINGERPRINT;
    }

    /**
     * Get preferences, with the identity and the contact details of the association
     *
     * @return array<string, string>
     */
    #[Override]
    public function getPreferences(): array
    {
        return [
            'pref_nom' => self::NAME,
            'pref_slogan' => 'Chanter, jouer, marcher, jardiner : à chacun son dimanche',
            'pref_adresse' => '12 place des Platanes',
            'pref_adresse2' => 'Maison de quartier',
            'pref_cp' => self::TOWNS['Avignon'][0],
            'pref_ville' => 'Avignon',
            'pref_region' => 'Provence-Alpes-Côte d\'Azur',
            'pref_pays' => 'France',
            'pref_org_phone_number' => '04 65 71 20 27',
            'pref_org_email' => 'contact@cigales.example.org',
            'pref_website' => 'https://cigales.example.org',
            'pref_email_nom' => self::NAME,
            'pref_email' => 'contact@cigales.example.org',
            'pref_email_newadh' => 'adhesions@cigales.example.org',
            'pref_card_abrev' => 'CIGALES',
            'pref_card_strip' => self::NAME,
        ];
    }

    /**
     * Get social networks of the association: type, then URL
     *
     * @return array<string, string>
     */
    #[Override]
    public function getSocials(): array
    {
        return [
            Social::FACEBOOK => 'https://facebook.example.org/les-cigales-du-dimanche',
            Social::MASTODON => 'https://mastodon.example.org/@cigales',
            Social::BLOG => 'https://blog.cigales.example.org',
        ];
    }

    /**
     * Get labels replacing those of the titles Galette installs, in English from the command line
     *
     * @return array<int, array{from: string, to: string}>
     */
    #[Override]
    public function getTitleLabels(): array
    {
        return [
            Title::MR => ['from' => 'Mr.', 'to' => 'M.'],
            Title::MRS => ['from' => 'Mrs.', 'to' => 'Mme'],
        ];
    }

    /**
     * Get title definitions for fixture data
     *
     * @return array<int, array{id: int, short: string, long: string}>
     */
    #[Override]
    public function getTitleDefinitions(): array
    {
        return [];
    }

    /**
     * Get dynamic field definitions for members
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getAdhDynamicFieldDefinitions(): array
    {
        return [
            [
                'name' => 'Personne à prévenir',
                'form' => 'adh',
                'type' => DynamicField::LINE,
                'width_in_forms' => 6,
            ],
            [
                'name' => 'Taille de t-shirt',
                'form' => 'adh',
                'type' => DynamicField::CHOICE,
                'width_in_forms' => 3,
                'fixed_values' => ['XS', 'S', 'M', 'L', 'XL', 'XXL'],
            ],
            [
                'name' => 'Droit à l\'image',
                'form' => 'adh',
                'type' => DynamicField::BOOLEAN,
                'width_in_forms' => 3,
            ],
            [
                'name' => 'Coups de main possibles',
                'form' => 'adh',
                'type' => DynamicField::TEXT,
                'width_in_forms' => 6,
            ],
        ];
    }

    /**
     * Get dynamic field definitions for contributions
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getContribDynamicFieldDefinitions(): array
    {
        return [
            [
                'name' => 'Numéro de chèque',
                'form' => 'contrib',
                'type' => DynamicField::LINE,
                'width_in_forms' => 6,
            ],
        ];
    }

    /**
     * Get parent member data
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getParentMemberData(): array
    {
        $members = [];
        foreach (self::ADULTS as $position => $adult) {
            [$name, $surname, $gender, $birth, $town, $address, $status, $job, $joined] = $adult;
            $login = $this->getLogin($surname, $name);
            $members[] = array_merge($this->getCommonData($town, $address), [
                'nom_adh' => $name,
                'prenom_adh' => $surname,
                'login_adh' => $login,
                'email_adh' => $login . '@example.org',
                'sexe_adh' => $gender,
                'titre_adh' => $gender === Adherent::WOMAN ? Title::MRS : Title::MR,
                'id_statut' => $status,
                'date_crea_adh' => $this->getDate(-$joined),
                'ddn_adh' => $birth,
                'prof_adh' => $job,
                'gsm_adh' => sprintf('06 39 98 %02d %02d', 10 + $position, (37 * $position) % 100),
                //the president has all rights
                'bool_admin_adh' => $status === 1,
            ]);
        }

        foreach (self::COMPANIES as [$company, $login, $name, $surname, $gender, $address, $phone, $joined]) {
            $members[] = array_merge($this->getCommonData('Avignon', $address), [
                'nom_adh' => $name,
                'prenom_adh' => $surname,
                'is_company' => 1,
                'societe_adh' => $company,
                'login_adh' => $login,
                'email_adh' => $login . '@example.org',
                'sexe_adh' => $gender,
                'titre_adh' => $gender === Adherent::WOMAN ? Title::MRS : Title::MR,
                'id_statut' => 8,
                'date_crea_adh' => $this->getDate(-$joined),
                'tel_adh' => $phone,
            ]);
        }

        return $members;
    }

    /**
     * Get child member data
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getChildMemberData(): array
    {
        $homes = [];
        foreach (self::ADULTS as [$name, $surname, , , $town, $address]) {
            $homes[$this->getLogin($surname, $name)] = [$town, $address];
        }

        $members = [];
        foreach (self::CHILDREN as $position => [$name, $surname, $gender, $age, $parents, $readonly]) {
            $members[] = array_merge($this->getCommonData(...$homes[$parents[0]]), [
                'nom_adh' => $name,
                'prenom_adh' => $surname,
                'login_adh' => $this->getLogin($surname, $name),
                'sexe_adh' => $gender,
                'id_statut' => 4,
                'date_crea_adh' => $this->getDate(-10),
                'ddn_adh' => $this->getDate(-12 * $age - $position - 1),
                //children are not listed on public pages
                'bool_display_info' => false,
                'parent_login' => $parents,
                'readonly_parent_login' => $readonly,
            ]);
        }

        return $members;
    }

    /**
     * Get group definitions
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getGroupDefinitions(): array
    {
        return [
            [
                'name' => 'Bureau',
                'managers' => ['claire.moreau'],
                'members' => ['claire.moreau', 'julien.fabre', 'samia.benali', 'thomas.dubreuil'],
            ],
            [
                'name' => 'Chorale',
                'managers' => ['vincent.arnaud'],
                'members' => [
                    'claire.moreau', 'jeanne.fontaine', 'maelle.roux', 'helene.garnier', 'martine.jacquet',
                    'camille.lambert', 'isabelle.lefevre', 'linh.nguyen', 'annick.blanc', 'bruno.tessier',
                    'nadia.vasseur', 'diego.martinez', 'sylvie.olivier', 'bernadette.andre', 'veronique.dumas',
                    'christian.faure', 'fatou.traore', 'mathilde.jourdan', 'denis.michel', 'colette.imbert',
                ],
            ],
            [
                'name' => 'Théâtre',
                'managers' => ['sophie.aubert'],
                'members' => [],
            ],
            [
                'name' => 'Théâtre enfants',
                'parent' => 'Théâtre',
                'managers' => ['thomas.dubreuil'],
                'members' => [
                    'manon.fabre', 'leo.fabre', 'zoe.petit', 'gabin.petit', 'ines.renaud', 'issa.diallo',
                    'awa.diallo', 'clara.meyer', 'rose.pons', 'alice.ravel', 'moussa.traore', 'lina.costa',
                ],
            ],
            [
                'name' => 'Théâtre adultes',
                'parent' => 'Théâtre',
                'managers' => ['sophie.aubert'],
                'members' => [
                    'lucie.evrard', 'hugo.laurent', 'karim.renaud', 'emilie.rousseau', 'romain.petit', 'ines.da-silva',
                    'charlotte.bonnet', 'theo.pascal', 'benoit.sauvage', 'myriam.ayache', 'simon.allard',
                ],
            ],
            [
                'name' => 'Randonnée',
                'managers' => ['paul.marchand', 'julie.perrot'],
                'members' => [
                    'nicolas.barbier', 'antoine.chevalier', 'marc.delaunay', 'aminata.diallo', 'olivier.guerin',
                    'julie.perrot', 'romain.petit', 'francois.noel', 'bruno.tessier', 'emilie.rousseau',
                    'gilles.bertrand', 'anais.gauthier', 'sofiane.khelifi', 'patrick.lacroix', 'nathalie.richard',
                    'jerome.ravel', 'sandrine.meyer', 'philippe.carrere',
                ],
            ],
            [
                'name' => 'Atelier pâtisserie',
                'managers' => ['mathieu.reynaud'],
                'members' => [
                    'deniz.yilmaz', 'samia.benali', 'elodie.mercier', 'camille.lambert', 'martine.jacquet', 'lucie.evrard',
                    'yasmine.haddad', 'elena.sanchez', 'lea.chauvin',
                ],
            ],
            [
                'name' => 'Jardin partagé',
                'managers' => ['antoine.chevalier'],
                'members' => [
                    'elodie.mercier', 'jeanne.fontaine', 'paul.marchand', 'ines.da-silva', 'julien.fabre',
                    'marie-laure.pons', 'jules.pons', 'sylvie.olivier', 'linh.nguyen',
                ],
            ],
            [
                'name' => 'Pétanque',
                'managers' => ['marius.audibert'],
                'members' => [
                    'marius.audibert', 'stephane.giraud', 'ricardo.costa', 'christian.faure', 'gilles.bertrand',
                    'marc.delaunay', 'bernadette.andre', 'philippe.carrere', 'vincent.arnaud', 'denis.michel',
                ],
            ],
        ];
    }

    /**
     * Get role definitions; members are given the role for a group, or globally when group is null
     *
     * @return array<array{name: string, parent: string, permissions: array<string>, members: array<string, ?string>}>
     */
    #[Override]
    public function getRoleDefinitions(): array
    {
        return [
            [
                'name' => 'Trésorerie',
                'parent' => Roles::MEMBER,
                'permissions' => [
                    'contribution:create',
                    'contribution:edit',
                    'contribution:export',
                    'contribution:import',
                    'contribution:read',
                    'contribution:remind',
                    'member:read',
                    'transaction:attach',
                    'transaction:create',
                    'transaction:edit',
                    'transaction:read',
                ],
                'members' => ['nadia.vasseur' => null],
            ],
            [
                'name' => 'Animation',
                'parent' => Roles::MEMBER,
                'permissions' => [
                    'group:read',
                    'mailing:send',
                    'member:read',
                ],
                'members' => ['lucie.evrard' => 'Atelier pâtisserie', 'emilie.rousseau' => 'Randonnée'],
            ],
        ];
    }

    /**
     * Get transaction data
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getTransactionData(): array
    {
        return [
            [
                'member_login' => 'julien.fabre',
                'trans_amount' => 60.00,
                'trans_desc' => 'Adhésions de la famille Fabre',
                'trans_date' => $this->getDate(-5),
                'type_paiement_trans' => PaymentType::CHECK,
            ],
            [
                'member_login' => 'julie.perrot',
                'trans_amount' => 90.00,
                'trans_desc' => 'Adhésions de la famille Perrot-Petit',
                'trans_date' => $this->getDate(-1),
                'type_paiement_trans' => PaymentType::TRANSFER,
            ],
        ];
    }

    /**
     * Get contribution data
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getContributionData(): array
    {
        $families = [
            'julien.fabre' => 'Adhésions de la famille Fabre',
            'manon.fabre' => 'Adhésions de la famille Fabre',
            'leo.fabre' => 'Adhésions de la famille Fabre',
            'julie.perrot' => 'Adhésions de la famille Perrot-Petit',
            'romain.petit' => 'Adhésions de la famille Perrot-Petit',
            'zoe.petit' => 'Adhésions de la famille Perrot-Petit',
            'gabin.petit' => 'Adhésions de la famille Perrot-Petit',
        ];
        $payments = [PaymentType::TRANSFER, PaymentType::CHECK, PaymentType::CREDITCARD, PaymentType::CASH];

        $fees = [];
        foreach (self::ADULTS as [$name, $surname, , , , , , , $joined, $fee, $left]) {
            $fees[$this->getLogin($surname, $name)] = [$fee, $left, $joined];
        }
        foreach (self::CHILDREN as [$name, $surname, , , $parents]) {
            //same period as the parent
            $fees[$this->getLogin($surname, $name)] = [self::REDUCED_FEE, $fees[$parents[0]][1], 0];
        }
        foreach (self::COMPANIES as [, $login, , , , , , $joined, $left]) {
            $fees[$login] = [self::COMPANY_FEE, $left, $joined];
        }

        $contributions = [];
        $position = 0;
        foreach ($fees as $login => [$fee, $left, $joined]) {
            //up to three years of history, none before the member joined
            $start = $left - 12;
            $years = max(1, min(3, intdiv($joined + $start, 12) + 1));
            for ($year = $years - 1; $year >= 0; --$year) {
                $begin = $start - 12 * $year;
                $contribution = [
                    'member_login' => $login,
                    'id_type_cotis' => $fee,
                    'montant_cotis' => self::AMOUNTS[$fee],
                    'type_paiement_cotis' => $payments[$position % count($payments)],
                    'date_debut_cotis' => $this->getDate($begin),
                    'date_fin_cotis' => $this->getDate($begin + 12, -1),
                    'date_enreg' => $this->getDate($begin),
                ];
                if ($year === 0 && isset($families[$login])) {
                    $contribution['trans_desc'] = $families[$login];
                }
                $contributions[] = $contribution;
            }
            ++$position;
        }

        $donations = [
            ['annick.blanc', self::DONATION_IN_MONEY, 150, 3],
            ['marc.delaunay', self::DONATION_IN_MONEY, 80, 4],
            ['jeanne.fontaine', self::DONATION_IN_MONEY, 50, 1],
            ['boulangerie', self::DONATION_IN_KIND, 60, 2],
            ['claire.moreau', self::DONATION_IN_MONEY, 40, 9],
            ['isabelle.lefevre', self::DONATION_IN_MONEY, 100, 14],
            ['librairie', self::DONATION_IN_KIND, 90, 5],
            ['gilles.bertrand', self::DONATION_IN_MONEY, 200, 7],
        ];
        foreach ($donations as [$login, $type, $amount, $ago]) {
            $contributions[] = [
                'member_login' => $login,
                'id_type_cotis' => $type,
                'montant_cotis' => $amount,
                'type_paiement_cotis' => $type === self::DONATION_IN_KIND ? PaymentType::OTHER : PaymentType::TRANSFER,
                'date_debut_cotis' => $this->getDate(-$ago),
                'date_enreg' => $this->getDate(-$ago),
            ];
        }

        return $contributions;
    }

    /**
     * Get mailings data
     *
     * @return array<array<string,mixed>>
     */
    #[Override]
    public function getMailingData(): array
    {
        $everyone = [];
        foreach (self::ADULTS as [$name, $surname]) {
            $everyone[] = $this->getLogin($surname, $name);
        }

        return [
            [
                'sender_login' => 'claire.moreau',
                'subject' => 'Convocation à l\'assemblée générale',
                'body' => '<p>Bonjour,</p><p>Notre assemblée générale aura lieu le premier samedi du mois prochain, à 14 h, à la maison de quartier.</p><p>Au programme : bilan de l\'année, comptes, élection du bureau, puis goûter préparé par l\'atelier pâtisserie.</p>',
                'date' => $this->getDate(-9) . ' 18:30:00',
                'sent' => true,
                'recipients' => $everyone,
            ],
            [
                'sender_login' => 'claire.moreau',
                'subject' => 'Compte rendu de l\'assemblée générale',
                'body' => '<p>Bonjour,</p><p>Merci d\'être venus si nombreux ! Les comptes ont été approuvés et le bureau a été reconduit. Le montant des cotisations ne change pas.</p>',
                'date' => $this->getDate(-8) . ' 19:10:00',
                'sent' => true,
                'public' => true,
                'recipients' => $everyone,
            ],
            [
                'sender_login' => 'thomas.dubreuil',
                'subject' => 'La lettre de la rentrée',
                'body' => '<h3>Les activités reprennent</h3><ul><li>Chorale : le mardi à 20 h</li><li>Théâtre enfants : le mercredi à 14 h</li><li>Théâtre adultes : le jeudi à 20 h</li><li>Randonnée : un dimanche sur deux</li><li>Atelier pâtisserie : le premier samedi du mois</li><li>Pétanque : le vendredi à 18 h</li></ul>',
                'date' => $this->getDate(-4) . ' 09:00:00',
                'sent' => true,
                'public' => true,
                'recipients' => $everyone,
            ],
            [
                'sender_login' => 'paul.marchand',
                'subject' => 'Randonnée de dimanche : l\'île de la Barthelasse',
                'body' => '<p>Rendez-vous à 9 h devant la maison de quartier. Dix kilomètres sans difficulté ; prévoyez le pique-nique.</p>',
                'date' => $this->getDate(-1) . ' 11:45:00',
                'sent' => true,
                'recipients' => ['nicolas.barbier', 'antoine.chevalier', 'marc.delaunay', 'aminata.diallo', 'julie.perrot', 'bruno.tessier'],
            ],
            [
                'sender_login' => 'claire.moreau',
                'subject' => 'Fête de l\'association : on a besoin de vous !',
                'body' => '<p>Montage des stands, buvette, accueil : dites-nous où vous pouvez donner un coup de main.</p>',
                'date' => $this->getDate(0, -2) . ' 17:20:00',
                'sent' => false,
                'recipients' => $everyone,
            ],
        ];
    }

    /**
     * Get dynamic field values for members
     *
     * @return array<string, array<string, string|int>>
     */
    #[Override]
    public function getMemberDynamicValues(): array
    {
        $help = [
            'Monter et démonter les stands',
            'Tenir la buvette',
            'Covoiturage',
            'Prêter une camionnette',
            'Relire les courriers',
        ];
        $values = [];
        foreach (self::ADULTS as $position => [$name, $surname]) {
            $values[$this->getLogin($surname, $name)] = [
                'Taille de t-shirt' => 1 + $position % 4,
                'Droit à l\'image' => $position % 5 === 0 ? 0 : 1,
                'Coups de main possibles' => $help[$position % count($help)],
            ];
        }
        foreach (self::CHILDREN as [$name, $surname, , , $parents]) {
            $values[$this->getLogin($surname, $name)] = [
                'Personne à prévenir' => ucwords(strtr($parents[0], ['.' => ' ', '-' => ' '])),
                'Taille de t-shirt' => 0,
                'Droit à l\'image' => 1,
            ];
        }
        return $values;
    }

    /**
     * Get towns positions, latitude then longitude
     *
     * @return array<string, array{float, float}>
     */
    #[Override]
    public function getTowns(): array
    {
        return array_map(static fn(array $town): array => [$town[1], $town[2]], self::TOWNS);
    }

    /**
     * Get data all members share
     *
     * @param string $town    Town
     * @param string $address Address
     *
     * @return array<string, mixed>
     */
    private function getCommonData(string $town, string $address): array
    {
        return [
            'mdp_adh' => self::PASSWORD,
            'mdp_adh2' => self::PASSWORD,
            'fingerprint' => self::FINGERPRINT,
            'activite_adh' => true,
            'bool_display_info' => true,
            'pref_lang' => 'fr_FR',
            'adresse_adh' => $address,
            'cp_adh' => self::TOWNS[$town][0],
            'ville_adh' => $town,
            'pays_adh' => 'France',
        ];
    }

    /**
     * Get a login from a name: "Inês", "Da Silva" gives "ines.da-silva"
     *
     * @param string $surname First name
     * @param string $name    Last name
     */
    private function getLogin(string $surname, string $name): string
    {
        $login = strtr(
            mb_strtolower($surname . '.' . $name),
            ['à' => 'a', 'â' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ï' => 'i', 'î' => 'i', 'ô' => 'o', 'û' => 'u']
        );
        return str_replace(' ', '-', $login);
    }

    /**
     * Get a date relative to the current day
     *
     * @param int $months Months to add, negative for the past
     * @param int $days   Days to add, once months are
     */
    private function getDate(int $months, int $days = 0): string
    {
        //from the first day, for months to keep their number whatever the current day is
        $today = new DateTime('today');
        $date = (clone $today)->modify('first day of this month')->modify(sprintf('%+d months', $months));
        $day = min((int)$today->format('j'), (int)$date->format('t'));
        return $date->modify(sprintf('%+d days', $day - 1 + $days))->format('Y-m-d');
    }
}
