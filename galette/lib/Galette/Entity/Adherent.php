<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Slim\Routing\RouteParser;
use League\Event\EventDispatcher;
use Galette\Core\ObjectFactory;
use Galette\Access\AccessControl;
use Galette\Access\MembersScope;
use Galette\Access\Ownership;
use Galette\Util\Text;
use DI\Attribute\Inject;
use DateInterval;
use Safe\DateTime;
use Galette\Core\I18n;
use Galette\Events\GaletteEvent;
use Galette\Features\AccessControlled;
use Galette\Features\HasEvent;
use Galette\Features\Socials;
use Galette\Interfaces\AccessManagementInterface;
use Galette\Interfaces\DynamicsInterface;
use Galette\OAuth\Consents;
use Galette\Util\QrCode;
use Psr\Http\Message\UploadedFileInterface;
use Sabre\VObject\Component\VCard;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Core\Db;
use Galette\Core\EmailCheck;
use Galette\Core\Picture;
use Galette\Core\Galette;
use Galette\Core\GaletteMail;
use Galette\Core\Password;
use Galette\Core\Preferences;
use Galette\Core\History;
use Galette\Repository\Groups;
use Galette\Core\Login;
use Galette\Repository\Members;
use Galette\Features\Dynamics;

use function Safe\preg_match;
use function Safe\preg_split;

/**
 * Member class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property      ?int              $id
 * @property      int|Title|null    $title              Either a title id or an instance of Title
 * @property      ?string           $stitle             Title label
 * @property      string            $company_name
 * @property      string            $name
 * @property      ?string           $surname
 * @property      string            $nickname
 * @property      ?string           $birthdate          Localized birthdate
 * @property      ?string           $rbirthdate         Raw birthdate
 * @property      string            $birth_place
 * @property      int               $gender
 * @property      string            $sgender            Gender label
 * @property      ?string           $job
 * @property      string            $language
 * @property      int               $status
 * @property      string            $sstatus            Status label
 * @property      ?string           $address
 * @property      ?string           $zipcode
 * @property      ?string           $town
 * @property      ?string           $country
 * @property      ?string           $phone
 * @property      ?string           $gsm
 * @property      ?string           $email
 * @property      string            $gnupgid
 * @property      string            $fingerprint
 * @property      ?string           $login
 * @property      ?string           $password           Encrypted password
 * @property      string            $creation_date      Localized creation date
 * @property      string            $modification_date  Localized modification date
 * @property      ?string           $due_date           Localized due date
 * @property      ?string           $rdue_date          Due date
 * @property      ?string           $others_infos
 * @property      ?string           $others_infos_admin
 * @property      ?Picture          $picture
 * @property      Group[]           $groups
 * @property      Group[]           $managed_groups
 * @property-read ?Adherent         $parent             First parent, deprecated: use getParents()
 * @property      Adherent[]        $children
 * @property      bool              $admin              better to rely on isAdmin()
 * @property      bool              $staff              better to rely on isStaff()
 * @property      bool              $due_free           better to rely on isDueFree()
 * @property      bool              $appears_in_list    better to rely on appearsInMembersList()
 * @property      bool              $active             better to rely on isActive()
 * @property      bool              $duplicate          better to rely on isDuplicate()
 * @property      string            $sadmin             yes/no
 * @property      string            $sstaff             yes/no
 * @property      string            $sdue_free          yes/no
 * @property      string            $sappears_in_list   yes/no
 * @property      string            $sactive            yes/no
 * @property      string            $sfullname
 * @property      string            $sname
 * @property      string            $saddress
 * @property      string            $contribstatus      State of member contributions
 * @property      int               $days_remaining
 * @property-read int               $parent_id          First parent identifier, deprecated: use getParentIds()
 * @property      Social            $social             Social networks/Contact
 * @property      string            $number             Member number
 * @property-read bool              $self_adh
 * @property      ?string           $region
 * @property      array<int,Social> $socials
 */
class Adherent implements AccessManagementInterface, DynamicsInterface
{
    use AccessControlled;
    use Dynamics;
    use Socials;
    use HasEvent;

    public const string TABLE = 'adherents';
    public const string PK = 'id_adh';
    /** Links between members and their parents */
    public const string PARENTS_TABLE = 'members_parents';
    /** Column of the key members with the same name share, see Text::nameKey() */
    public const string NAME_KEY = 'dedup_key';

    /** @var list<string> Fields stored as integers */
    private const array INT_FIELDS = [
        self::PK,
        'titre_adh',
    ];
    /** @var list<string> Fields stored as booleans */
    private const array BOOL_FIELDS = [
        'bool_admin_adh',
        'bool_exempt_adh',
        'bool_display_info',
        'activite_adh'
    ];

    public const int NC = 0;
    public const int MAN = 1;
    public const int WOMAN = 2;

    public const int AFTER_ADD_DEFAULT = 0;
    public const int AFTER_ADD_TRANS = 1;
    public const int AFTER_ADD_NEW = 2;
    public const int AFTER_ADD_SHOW = 3;
    public const int AFTER_ADD_LIST = 4;
    public const int AFTER_ADD_HOME = 5;

    /** @var array<string> Fields that give access to the account */
    private const array CREDENTIALS_FIELDS = ['login_adh', 'mdp_adh', 'email_adh'];

    private ?int $id = null;
    //Identity
    private Title|string|null $title = null;
    private ?string $company_name = null;
    private ?string $name = null;
    private ?string $surname = null;
    private ?string $nickname = null;
    private ?string $birthdate = null;
    private ?string $birth_place = null;
    private int $gender;
    private ?string $job = null;
    private string $language;
    private bool $active;
    private int $status;
    //Contact information
    private ?string $address = null;
    private ?string $zipcode = null;
    private ?string $town = null;
    private ?string $country = null;
    private ?string $phone = null;
    private ?string $gsm = null;
    private ?string $email = null;
    /** Address as stored, to know when it changes */
    private string $stored_email = '';
    /** Login as stored, the one a demonstration account is known by */
    private string $stored_login = '';
    /** Address the last store has replaced */
    private string $former_email = '';
    /** Has the password been changed since the member has been loaded? */
    private bool $password_changed = false;
    /** Address the member has proved to own: verified as long as it is the current one */
    private ?string $email_verified = null;
    private ?string $date_email_verified = null;
    private ?string $gnupgid = null;
    private ?string $fingerprint = null;
    //Galette relative information
    private bool $appears_in_list;
    private bool $admin;
    private bool $staff = false;
    private bool $due_free;
    private ?string $login = null;
    private ?string $password = null;
    private string $creation_date;
    private string $modification_date;
    private ?string $due_date = null;
    private ?string $others_infos = null;
    private ?string $others_infos_admin = null;
    private ?Picture $picture = null;
    private int $oldness;
    private ?int $days_remaining = null;
    /** @var array<int, Group> */
    private array $groups = [];
    /** @var array<int, Group> */
    private array $managed_groups = [];
    //known from the list the member belongs to
    private ?bool $is_sponsor = null;
    private ?bool $manages_groups = null;
    /** @var ?array<int, bool> Whether each parent can edit the member, by parent identifier, oldest link first; null until read */
    private ?array $parents = null;
    /** @var array<int, Adherent> Parents that have been loaded, by identifier */
    private array $parents_members = [];
    /** @var array<int, Adherent>|null */
    private ?array $children = null;
    /** @var ?list<int> Identifiers of children, the one attached first comes first; null until read */
    private ?array $children_ids = null;
    /** Whether parents have been set, and not only read: stored links are left as they are otherwise */
    private bool $parents_set = false;
    /** Whether children have been set, and not only read */
    private bool $children_set = false;
    /** Parent messages are being written to: the member takes missing contact details from that one only */
    private ?int $contact_parent = null;
    private bool $duplicate = false;
    /** @var array<int,Social> */
    private array $socials;
    private ?string $number = null;
    private ?string $region = null;

    private string $row_classes;

    private bool $self_adh = false;
    private int $due_status = Contribution::STATUS_UNKNOWN;

    /** @var array<string> */
    private array $parent_fields = [
        'adresse_adh',
        'cp_adh',
        'ville_adh',
        'region_adh',
        'pays_adh',
        'email_adh'
    ];

    /** @var array<string> */
    private array $errors = [];

    private bool $sendmail = false;

    /**
     * Default constructor
     *
     * Build it from the container, giving only $args and $deps, and $current_login when
     * the member is checked against another login than the current one.
     *
     * @param Db                                              $zdb           Database instance
     * @param Login                                           $current_login Login members are checked against
     * @param Preferences                                     $preferences   Preferences instance
     * @param History                                         $history       History instance
     * @param EventDispatcher                                 $emitter       Event dispatcher
     * @param AccessControl                                   $accessControl Access control
     * @param ObjectFactory                                   $factory       Objects factory
     * @param I18n                                            $i18n          I18n instance
     * @param FieldsConfig                                    $fields_config Fields configuration
     * @param RouteParser                                     $routeparser   Route parser
     * @param array<string, array<string, mixed>>             $fields        Members fields configuration
     * @param ArrayObject<string, int|string>|string|int|null $args          Either a ResultSet row, its id or its
     *                                                                       login or its email for to load s specific
     *                                                                       member, or null to just instantiate
     *                                                                       object
     * @param false|array<string,bool>|null                   $deps          Dependencies configuration,
     *                                                                       see Adherent::$_deps
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $current_login,
        private readonly Preferences $preferences,
        private readonly History $history,
        private readonly EventDispatcher $emitter,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        private readonly I18n $i18n,
        private readonly FieldsConfig $fields_config,
        private readonly RouteParser $routeparser,
        #[Inject('members_fields')]
        private readonly array $fields,
        ArrayObject|int|string|null $args = null,
        array|false|null $deps = null
    ) {
        if ($deps === false) {
            $this->disableAllDeps();
        }

        if (is_array($deps)) {
            $this->setDeps($deps);
        }

        $this
            ->withAddEvent()
            ->withEditEvent()
            ->withoutDeleteEvent()
            ->activateEvents();

        if ($args == null || is_int($args)) {
            if (is_int($args) && $args > 0) {
                $this->load($args);
            } else {
                $this->applyDefaultValues();

                if ($this->deps['dynamics'] === true) {
                    $this->loadDynamicFields();
                }
            }
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        } elseif (is_string($args)) {
            $this->loadFromLoginOrMail($args);
        }
    }

    /**
     * Returns default values for a new member
     *
     * The password is deliberately absent: an account created without one gets
     * its unusable hash from check(), or from store() when it was never
     * checked. Generating it here would cost a bcrypt round on every single
     * instantiation, for a value discarded as soon as a password is provided.
     *
     * @return array<string, mixed>
     */
    public function getDefaultValues(): array
    {
        $gp = new Password($this->zdb);

        //Default values for both creation and update
        $defaults = [
            'gender' => self::NC,
            'login' => $gp->makeRandomLogin(),
            //fields that cannot be null in database
            'surname'  => '',
            'nickname' => '',
            'address'  => '',
            'zipcode'  => '',
            'town'     => '',
            'region'   => '',

        ];

        //default values for creation only
        if (!($this->id ?? null)) {
            $defaults += [
                'active' => true,
                'language' => $this->i18n->getID(),
                'creation_date' => date("Y-m-d"),
                'status' => $this->getDefaultStatus(),
                'title' => null,
                'picture' => new Picture(),
                'admin' => false,
                'staff' => false,
                'due_free' => false,
                'appears_in_list' => false,
            ];
        }

        return $defaults;
    }

    /**
     * Apply default values
     */
    public function applyDefaultValues(): void
    {
        foreach ($this->getDefaultValues() as $key => $value) {
            if (!isset($this->$key) || $this->$key === '') {
                $this->$key = $value;
            }
        }
    }

    /**
     * Loads a member from its id
     *
     * @param int $id the identifier for the member to load
     *
     * @return bool true if members has been found, false otherwise
     */
    public function load(int $id): bool
    {
        $select = $this->zdb->select(self::TABLE, 'a');

        $select->join(
            ['b' => PREFIX_DB . Status::TABLE],
            'a.' . Status::PK . '=b.' . Status::PK,
            ['priorite_statut']
        )->where([self::PK => $id]);

        $results = $this->zdb->execute($select);

        if ($results->count() === 0) {
            Analog::log(
                'No member #' . $id,
                Analog::ERROR
            );
            return false;
        }

        /** @var ArrayObject<string, int|string> $result */
        $result = $results->current();
        $this->loadFromRS($result);
        return true;
    }

    /**
     * Loads a member from its login
     *
     * @param string $login login for the member to load
     */
    public function loadFromLoginOrMail(string $login): bool
    {
        $select = $this->zdb->select(self::TABLE);
        if (GaletteMail::isValidEmail($login)) {
            //we got a valid email address, use it
            $select->where(['email_adh' => $login]);
        } else {
            ///we did not get an email address, consider using login
            $select->where(['login_adh' => $login]);
        }

        $results = $this->zdb->execute($select);
        if ($results->count() === 0) {
            Analog::log('Load member from login or email `' . $login . '`: no member found', Analog::INFO);
            return false;
        }

        /** @var ArrayObject<string, int|string> $result */
        $result = $results->current();
        $this->loadFromRS($result);
        return true;
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string, int|string> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->self_adh = false;
        //list data belongs to the member loaded before
        $this->is_sponsor = null;
        $this->manages_groups = null;
        $this->id = (int)$r->id_adh;
        //Identity
        if ($r->titre_adh !== null) {
            $this->title = new Title($this->zdb, (int)$r->titre_adh);
        }
        $this->company_name = $r->societe_adh;
        $this->name = $r->nom_adh;
        $this->surname = $r->prenom_adh;
        $this->nickname = $r->pseudo_adh;
        if ($r->ddn_adh != Db::UNSET_DATE) {
            $this->birthdate = $r->ddn_adh;
        }
        $this->birth_place = $r->lieu_naissance;
        $this->gender = (int)$r->sexe_adh;
        $this->job = $r->prof_adh;
        $this->language = $r->pref_lang;
        $this->active = $r->activite_adh == 1;
        $this->status = (int)$r->id_statut;
        //Contact information
        $this->address = $r->adresse_adh;
        $this->zipcode = $r->cp_adh;
        $this->town = $r->ville_adh;
        $this->region = $r->region_adh;
        $this->country = $r->pays_adh;
        $this->phone = $r->tel_adh;
        $this->gsm = $r->gsm_adh;
        $this->email = $r->email_adh;
        $this->stored_email = $this->email ?? '';
        $this->former_email = '';
        $this->email_verified = $r->email_verified ?? null;
        $this->date_email_verified = $r->date_email_verified ?? null;
        $this->gnupgid = $r->gpgid;
        $this->fingerprint = $r->fingerprint;
        //Galette relative information
        $this->appears_in_list = $r->bool_display_info == 1;
        $this->admin = $r->bool_admin_adh == 1;
        if (
            isset($r->priorite_statut)
            && $r->priorite_statut < Members::NON_STAFF_MEMBERS
        ) {
            $this->staff = true;
        }
        $this->due_free = $r->bool_exempt_adh == 1;
        $this->login = $r->login_adh;
        $this->stored_login = (string)$r->login_adh;
        $this->password = $r->mdp_adh;
        $this->password_changed = false;
        $this->creation_date = $r->date_crea_adh;
        $this->modification_date = $r->date_modif_adh != Db::UNSET_DATE ? $r->date_modif_adh : $this->creation_date;
        $this->due_date = $r->date_echeance;
        $this->others_infos = $r->info_public_adh;
        $this->others_infos_admin = $r->info_adh;
        $this->number = $r->num_adh;

        //links are read when asked for, see getParentIds()
        $this->parents = null;
        $this->parents_members = [];
        $this->children_ids = null;
        $this->parents_set = false;
        $this->children_set = false;
        if ($this->deps['parent'] === true) {
            $this->getParents();
        }

        if ($this->deps['children'] === true) {
            $this->loadChildren();
        }

        if ($this->deps['picture'] === true) {
            $this->picture = new Picture($this->id);
        }

        if ($this->deps['groups'] === true) {
            $this->loadGroups();
        }

        if ($this->deps['dues'] === true) {
            $this->checkDues();
        }

        if ($this->deps['dynamics'] === true) {
            $this->loadDynamicFields();
        }

        if ($this->deps['socials'] === true) {
            $this->loadSocials();
        }
    }

    /**
     * Get links to parents: whether each one can edit the member, by parent identifier, oldest link first
     *
     * @return array<int, bool>
     */
    private function getParentsLinks(): array
    {
        $this->parents ??= $this->getStoredParentsLinks();
        return $this->parents;
    }

    /**
     * Get links to parents as they are stored
     *
     * @return array<int, bool>
     */
    private function getStoredParentsLinks(): array
    {
        $links = [];
        if (empty($this->id)) {
            return $links;
        }
        $select = $this->zdb->select(self::PARENTS_TABLE);
        $select->columns(['id_parent', 'can_edit'])
            ->where([self::PK => $this->id])
            ->order(['creation_date ASC', 'id_parent ASC']);
        foreach ($this->zdb->execute($select) as $row) {
            $links[(int)$row->id_parent] = $row->can_edit == 1;
        }
        return $links;
    }

    /**
     * Get identifiers of the parents of the member, the one attached first comes first
     *
     * @return list<int>
     */
    public function getParentIds(): array
    {
        return array_keys($this->getParentsLinks());
    }

    /**
     * Get what each parent can do: whether they can change the member, by parent identifier
     *
     * @return array<int, bool>
     */
    public function getParentsRights(): array
    {
        return $this->getParentsLinks();
    }

    /**
     * Get what each parent can do as it is stored, whatever has been set since
     *
     * @return array<int, bool>
     */
    public function getStoredParentsRights(): array
    {
        return $this->getStoredParentsLinks();
    }

    /**
     * Get identifiers of the parents of the member as they are stored, whatever has been set since
     *
     * @return list<int>
     */
    public function getStoredParentIds(): array
    {
        return array_keys($this->getStoredParentsLinks());
    }

    /**
     * Get identifiers of the children of the member, the one attached first comes first
     *
     * @return list<int>
     */
    public function getChildrenIds(): array
    {
        $this->children_ids ??= $this->getStoredChildrenIds();
        return $this->children_ids;
    }

    /**
     * Get identifiers of the children of the member as they are stored, whatever has been set since
     *
     * @return list<int>
     */
    public function getStoredChildrenIds(): array
    {
        $ids = [];
        if (empty($this->id)) {
            return $ids;
        }
        $select = $this->zdb->select(self::PARENTS_TABLE);
        $select->columns([self::PK])
            ->where(['id_parent' => $this->id])
            ->order(['creation_date ASC', self::PK . ' ASC']);
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->{self::PK};
        }
        return $ids;
    }

    /**
     * Get the parents of the member, the one attached first comes first
     *
     * @return array<int, Adherent> Parents by identifier
     */
    public function getParents(): array
    {
        $parents = [];
        foreach ($this->getParentIds() as $id) {
            if (!isset($this->parents_members[$id])) {
                $deps = array_fill_keys(array_keys($this->deps), value: false);
                $this->parents_members[$id] = $this->newMember($id, $deps);
            }
            $parents[$id] = $this->parents_members[$id];
        }
        return $parents;
    }

    /**
     * Set the parent a message about the member is written to
     *
     * Contact details the member does not have are then taken from that parent only:
     * a parent is never given the email or postal address of another one.
     *
     * @param ?int $parent_id Parent identifier, null to forget it
     */
    public function setContactParent(?int $parent_id): self
    {
        $this->contact_parent = $parent_id;
        return $this;
    }

    /**
     * Get the parents the member can take contact details from when it has none, the first one to ask comes first
     *
     * A parent only gets its own contact details through its child, unless it manages the member.
     *
     * @return array<int, Adherent> Parents by identifier
     */
    private function getContactParents(): array
    {
        $parents = $this->getParents();
        if ($this->contact_parent !== null) {
            return array_intersect_key($parents, [$this->contact_parent => true]);
        }

        $login_id = $this->current_login->isLogged() ? (int)$this->current_login->id : 0;
        if (!isset($parents[$login_id])) {
            return $parents;
        }

        $own = [$login_id => $parents[$login_id]];
        return $this->isGranted('member:manage', $this->current_login) ? $own + $parents : $own;
    }

    /**
     * Get the first parent that has a value the member can take when it has none
     *
     * @param string $property Property name
     */
    private function getParentWith(string $property): ?Adherent
    {
        foreach ($this->getContactParents() as $parent) {
            if (!empty($parent->$property)) {
                return $parent;
            }
        }
        return null;
    }

    /**
     * Get email addresses messages for the member are sent to: its own, or the ones of its parents when it has none
     *
     * @param bool $editors Only parents that can change the member: for messages that give access to its account
     *
     * @return array<string, ?int> Parent identifier by email address, null for the address of the member
     */
    public function getEmailRecipients(bool $editors = false): array
    {
        if (!empty($this->email)) {
            return [$this->email => null];
        }

        $recipients = [];
        $known = [];
        $rights = $this->getParentsRights();
        foreach ($this->getParents() as $id => $parent) {
            $email = trim((string)$parent->email);
            $key = mb_strtolower($email);
            if ($email === '' || isset($known[$key]) || $editors && !$rights[$id]) {
                continue;
            }
            $known[$key] = true;
            $recipients[$email] = $id;
        }
        return $recipients;
    }

    /**
     * Get email addresses messages for the member are sent to: its own, or the ones of its parents when it has none
     *
     * @param bool $editors Only parents that can change the member
     *
     * @return list<string>
     */
    public function getEmails(bool $editors = false): array
    {
        return array_map(strval(...), array_keys($this->getEmailRecipients($editors)));
    }

    /**
     * Get how to name a recipient of {@see getEmailRecipients()} to the logged in user
     *
     * The address itself, unless it is the one of a parent the user cannot see the
     * contact details of: this parent is then named.
     *
     * @param string $email     Email address
     * @param ?int   $parent_id Parent the address is the one of, null for the address of the member
     */
    public function getRecipientLabel(string $email, ?int $parent_id): string
    {
        $parents = $this->getParents();
        if ($parent_id === null || !isset($parents[$parent_id])) {
            return $email;
        }

        $contact = $this->contact_parent;
        $this->contact_parent = null;
        $visible = $this->getContactParents();
        $this->contact_parent = $contact;

        foreach ($visible as $parent) {
            if (mb_strtolower(trim((string)$parent->email)) === mb_strtolower(trim($email))) {
                return $email;
            }
        }
        return $parents[$parent_id]->sname;
    }

    /**
     * Get postal addresses mail for the member is sent to: its own, or the ones of its parents when it has none
     *
     * @return list<array{address: string, zipcode: string, town: string, region: string, country: string}>
     */
    public function getPostalAddresses(): array
    {
        $owners = empty($this->address) ? $this->getContactParents() : [$this];
        $addresses = [];
        foreach ($owners as $owner) {
            if (empty($owner->address)) {
                continue;
            }
            $address = [
                'address' => (string)$owner->address,
                'zipcode' => (string)$owner->zipcode,
                'town'    => (string)$owner->town,
                'region'  => (string)$owner->region,
                'country' => (string)$owner->country
            ];
            $key = mb_strtolower(implode('|', array_map(
                static fn(string $part): string => implode(' ', preg_split('/\s+/', trim($part))),
                $address
            )));
            $addresses[$key] ??= $address;
        }
        return array_values($addresses);
    }

    /**
     * Count links between members and their parents matching conditions
     *
     * @param array<string, int> $where Conditions
     */
    private function countLinks(array $where): int
    {
        $select = $this->zdb->select(self::PARENTS_TABLE);
        $select->columns([self::PK])->where($where);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Load member children
     */
    private function loadChildren(): void
    {
        $this->children = [];
        $deps = $this->deps;
        $deps['children'] = false;
        $deps['parent'] = false;
        foreach ($this->getStoredChildrenIds() as $id) {
            $this->children[] = $this->newMember($id, $deps);
        }
    }

    /**
     * Load member groups
     */
    public function loadGroups(): void
    {
        $id = $this->id ?? throw new \LogicException('Cannot load groups of a member that is not stored');
        $groups = $this->factory->make(Groups::class, ['login' => $this->current_login]);
        $this->groups = $groups->loadGroups($id);
        $this->managed_groups = $groups->loadManagedGroups($id);
    }

    /**
     * Load member social network/contact information
     */
    public function loadSocials(): void
    {
        $this->socials = Social::getListForMember($this->zdb, $this->id);
    }

    /**
     * Retrieve status from preferences
     */
    private function getDefaultStatus(): int
    {
        return $this->preferences->pref_statut;
    }

    /**
     * Number of days of an interval computed by DateTime::diff()
     */
    private static function getDays(DateInterval $interval): int
    {
        return $interval->days !== false
            ? $interval->days
            : throw new \LogicException('Date interval has not been computed from two dates');
    }

    /**
     * Check for dues status
     */
    private function checkDues(): void
    {
        //how many days since our beloved member has been created
        $now = new DateTime();
        $this->oldness = self::getDays($now->diff(new DateTime($this->creation_date)));

        $this->row_classes = '';
        if ($this->isDueFree()) {
            //no fee required, we don't care about dates
            $this->row_classes .= ' cotis-exempt';
            $this->due_status = Contribution::STATUS_DUEFREE;
        } elseif (($this->due_date ?? '') == '') {
            //ok, fee is required. Let's check the dates
            $this->row_classes .= ' cotis-never';
            $this->due_status = Contribution::STATUS_NEVER;
        } else {
            $this->checkDueDate($now, $this->due_date);
        }

        if (!$this->isActive()) {
            //anyway, if a member is no longer active, its due status is old.
            $this->due_status = Contribution::STATUS_OLD;
        }

        if ($this->due_status === Contribution::STATUS_UNKNOWN) {
            throw new \RuntimeException(
                'Unable to determine due status for member #' . $this->id
            );
        }
    }

    /**
     * Check dues status from due date
     *
     * @param DateTime $now      Current date
     * @param string   $due_date Due date
     */
    private function checkDueDate(DateTime $now, string $due_date): void
    {
        // To count the days remaining, the next begin date is required.
        $next_begin_date = new DateTime($due_date);
        $next_begin_date->add(new DateInterval('P1D'));
        $date_diff = $now->diff($next_begin_date);
        $this->days_remaining = self::getDays($date_diff);
        if ($date_diff->invert == 0 && $date_diff->days >= 0) {
            // Active
            $this->setActiveDueStatus($date_diff);
        } elseif ($date_diff->invert == 1 && $date_diff->days >= 0) {
            // Expired
            $this->setExpiredDueStatus();
        }
    }

    /**
     * Set dues status of a member whose membership is running
     *
     * @param DateInterval $date_diff Interval to next begin date
     */
    private function setActiveDueStatus(DateInterval $date_diff): void
    {
        if ($this->days_remaining > 30) {
            $this->row_classes .= ' cotis-ok';
            $this->due_status = Contribution::STATUS_UPTODATE;
            return;
        }

        if ($date_diff->days == 0) {
            $this->row_classes .= ' cotis-lastday';
        }
        $this->row_classes .= ' cotis-soon';
        $this->due_status = Contribution::STATUS_IMPENDING;
    }

    /**
     * Set dues status of a member whose membership has expired
     */
    private function setExpiredDueStatus(): void
    {
        //check if member is still active
        if ($this->isActive()) {
            $this->row_classes .= ' cotis-late';
            $this->due_status = Contribution::STATUS_LATE;
        } else {
            $this->row_classes .= ' cotis-old';
            $this->due_status = Contribution::STATUS_OLD;
        }
    }

    /**
     * Is member admin?
     */
    public function isAdmin(): bool
    {
        return $this->admin;
    }

    /**
     * Is user member of staff?
     */
    public function isStaff(): bool
    {
        return $this->staff;
    }

    /**
     * Is member freed of dues?
     */
    public function isDueFree(): bool
    {
        return $this->due_free;
    }

    /**
     * Is member in specified group?
     *
     * @param string $group_name Group name
     */
    public function isGroupMember(string $group_name): bool
    {
        if (!$this->isDepEnabled('groups')) {
            $this->loadGroups();
        }

        foreach ($this->groups as $g) {
            if ($g->getName() == $group_name) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is member manager of specified group?
     *
     * @param ?string $group_name Group name
     */
    public function isGroupManager(?string $group_name): bool
    {
        if (!$this->isDepEnabled('groups')) {
            $this->loadGroups();
        }

        if ($group_name !== null) {
            foreach ($this->managed_groups as $mg) {
                if ($mg->getName() == $group_name) {
                    return true;
                }
            }
            return false;
        } elseif ($this->isAdmin() || $this->isStaff()) {
            return true;
        } else {
            return count($this->managed_groups) > 0;
        }
    }

    /**
     * Does current member represents a company?
     */
    public function isCompany(): bool
    {
        return trim($this->company_name ?? '') != '';
    }

    /**
     * Is current member a man?
     */
    public function isMan(): bool
    {
        return $this->gender === self::MAN;
    }

    /**
     * Is current member a woman?
     */
    public function isWoman(): bool
    {
        return $this->gender === self::WOMAN;
    }


    /**
     * Can member appear in public members list?
     */
    public function appearsInMembersList(): bool
    {
        return $this->appears_in_list;
    }

    /**
     * Is member active?
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Does member have uploaded a picture?
     */
    public function hasPicture(): bool
    {
        return $this->getPicture()->hasPicture();
    }

    /**
     * Get member picture, loaded on first use when the picture dependency is disabled
     */
    public function getPicture(): Picture
    {
        return $this->picture ??= new Picture($this->id);
    }

    /**
     * Does member have a parent?
     */
    public function hasParent(): bool
    {
        return $this->getParentsLinks() !== [];
    }

    /**
     * Is member owned by a user: is it their own card, or the one of one of their children?
     *
     * @param Login $login Login instance
     * @param bool  $write Whether it is about changing something: a parent who can only
     *                     see the member does not own it then
     */
    public function isOwnedBy(Login $login, bool $write = false): bool
    {
        return (new Ownership($this->zdb))->ownsMember($login, $this, $write);
    }

    /**
     * Does member have children?
     */
    public function hasChildren(): bool
    {
        if (!isset($this->children)) {
            if ($this->id ?? false) {
                Analog::log(
                    'Children has not been loaded!',
                    Analog::WARNING
                );
            }
            return false;
        } else {
            return count($this->children) > 0;
        }
    }

    /**
     * Get row class related to current fee status
     *
     * @param bool $public we want the class for public pages
     *
     * @return string the class to apply
     */
    public function getRowClass(bool $public = false): string
    {
        $strclass = ($this->isActive()) ? 'active-account' : 'inactive-account';
        if ($public === false) {
            $strclass .= $this->row_classes ?? '';
        }
        return $strclass;
    }

    /**
     * Get current member due status
     *
     * @return string i18n string representing state of due
     */
    public function getDues(): string
    {
        $ret = '';
        $never_contributed = false;
        $now = new DateTime();
        // To count the days remaining, the next begin date is required.
        if (!isset($this->due_date)) {
            $never_contributed = true;
        }
        //a member who never contributed has no due date: count from today, without setting one
        $due_date = new DateTime($this->due_date ?? $now->format('Y-m-d'));
        $next_begin_date = clone $due_date;
        $next_begin_date->add(new DateInterval('P1D'));
        $date_diff = $now->diff($next_begin_date);
        if ($this->isDueFree()) {
            $ret = _T("Freed of dues");
        } elseif ($never_contributed === true) {
            $ret = $this->getNeverContributedDues();
        } elseif ($this->days_remaining === 0) {
            // Last active or first expired day
            $ret = $date_diff->invert == 0 ? _T("Last day!") : _T("Late since today!");
        } elseif ($date_diff->invert == 0 && $this->days_remaining > 0) {
            // Active
            $ret = sprintf(
                //TRANS: first parameter is number of remaining days, second is end membership date
                _T('%1$s days remaining (ending on %2$s)'),
                $this->days_remaining,
                $due_date->format(__("Y-m-d"))
            );
        } elseif ($date_diff->invert == 1 && $this->days_remaining > 0) {
            // Expired
            $ret = $this->getExpiredDues($due_date);
        }

        return $ret;
    }

    /**
     * Get due status of a member who never contributed
     *
     * @return string i18n string representing state of due
     */
    private function getNeverContributedDues(): string
    {
        if (!$this->active) {
            return _T("Never contributed");
        }

        $cdate = new DateTime($this->creation_date);
        if (!isset($this->oldness)) {
            $this->checkDues();
        }

        return sprintf(
            //TRANS: first parameter is number of late days, second is registration date
            _T('Never contributed: Registered %1$s days ago (since %2$s)'),
            $this->oldness,
            $cdate->format(__('Y-m-d'))
        );
    }

    /**
     * Get due status of a member whose membership has expired
     *
     * @param DateTime $due_date Due date
     *
     * @return string i18n string representing state of due
     */
    private function getExpiredDues(DateTime $due_date): string
    {
        if (!$this->active) {
            return _T("No longer member");
        }

        return sprintf(
            //TRANS: first parameter is number of late days, second is end membership date
            _T('Late of %1$s days (since %2$s)'),
            // We need the number of days expired, not the number of days remaining.
            $this->days_remaining + 1,
            $due_date->format(__("Y-m-d"))
        );
    }

    /**
     * Is member a sponsor for current period?
     */
    public function isSponsor(): bool
    {
        return $this->is_sponsor ?? ($this->id !== null && in_array($this->id, self::getSponsors($this->zdb, $this->preferences, [$this->id]), strict: true));
    }

    /**
     * Get sponsors for current period among some members
     *
     * @param Db         $zdb Database instance
     * @param array<int> $ids Members identifiers
     *
     * @return array<int> Sponsors identifiers
     */
    public static function getSponsors(Db $zdb, Preferences $preferences, array $ids): array
    {
        if (count($ids) === 0) {
            return [];
        }

        $date_now = new DateTime();

        //calculate begin date of period
        if ($preferences->pref_beg_membership != '') { //classical membership date + 1 year
            [$j, $m] = explode('/', (string)$preferences->pref_beg_membership);
            $sdate = new DateTime($date_now->format('Y') . '-' . $m . '-' . $j);
        } elseif ($preferences->pref_membership_ext != '') { //classical membership date + N months
            $dext = new DateInterval('P' . $preferences->pref_membership_ext . 'M');
            $sdate = $date_now->sub($dext);
        } else {
            throw new \RuntimeException(
                'Unable to define sponsoring start date; none of pref_beg_membership nor pref_membership_ext are defined!'
            );
        }

        //date_debut_cotis because member can ask for his donation ot be recorded for next year
        $select = $zdb->select(Contribution::TABLE, 'c');
        $select
            ->columns(
                [
                    Adherent::PK
                ]
            )
            ->join(
                [
                    'ct' => PREFIX_DB . ContributionsTypes::TABLE],
                'c.' . ContributionsTypes::PK . '=ct.' . ContributionsTypes::PK,
                []
            )
            ->where(
                [
                    'id_adh' => $ids,
                    'cotis_extension' => 0 //donations only
                ]
            )
            ->where->greaterThanOrEqualTo(
                'date_debut_cotis',
                $sdate->format('Y-m-d')
            );

        $select->group(Adherent::PK);

        $sponsors = [];
        foreach ($zdb->execute($select) as $row) {
            $sponsors[] = (int)$row->{Adherent::PK};
        }
        return $sponsors;
    }

    /**
     * Retrieve Full name and surname for the specified member id
     *
     * @param Db   $zdb   Database instance
     * @param int  $id    Member id
     * @param bool $wid   Add member id
     * @param bool $wnick Add member nickname
     *
     * @return string formatted Name and Surname
     */
    public static function getSName(Db $zdb, int $id, bool $wid = false, bool $wnick = false): string
    {
        $select = $zdb->select(self::TABLE);
        $select->where([self::PK => $id]);

        $row = $zdb->executeRow($select);
        return self::getNameWithCase(
            name: $row->nom_adh,
            surname: $row->prenom_adh,
            title: false,
            id: $wid === true ? (int)$row->id_adh : false,
            nick: $wnick === true ? $row->pseudo_adh : false
        );
    }

    /**
     * Retrieve names of several members at once, formatted as getSName() does
     *
     * @param Db         $zdb Database instance
     * @param array<int> $ids Members identifiers
     *
     * @return array<int, string> Names, by member identifier; unknown members are missing
     */
    public static function getSNames(Db $zdb, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) === 0) {
            return [];
        }

        $select = $zdb->select(self::TABLE);
        $select->columns([self::PK, 'nom_adh', 'prenom_adh'])->where([self::PK => $ids]);
        $names = [];
        foreach ($zdb->execute($select) as $row) {
            $names[(int)$row->{self::PK}] = self::getNameWithCase(
                name: $row->nom_adh,
                surname: $row->prenom_adh
            );
        }
        return $names;
    }

    /**
     * Get member name with correct case
     *
     * @param ?string      $name    Member name
     * @param ?string      $surname Member surname
     * @param false|Title  $title   Member title to show or false
     * @param false|int    $id      Member id to display or false
     * @param false|string $nick    Member nickname to display or false
     */
    public static function getNameWithCase(
        ?string $name,
        ?string $surname,
        Title|bool $title = false,
        int|bool $id = false,
        string|bool $nick = false
    ): string {
        $str = '';

        if ($title instanceof Title) {
            $str .= $title->tshort . ' ';
        }

        $str .= mb_strtoupper($name ?? '', 'UTF-8') . ' '
            . ucwords(mb_strtolower($surname ?? '', 'UTF-8'), " \t\r\n\f\v-_|");

        if ($id !== false || !empty($nick)) {
            $str .= ' (';
        }
        if (!empty($nick)) {
            $str .= $nick;
        }
        if ($id !== false) {
            if (!empty($nick)) {
                $str .= ', ';
            }
            $str .= $id;
        }
        if ($id !== false || !empty($nick)) {
            $str .= ')';
        }
        return strip_tags($str);
    }

    /**
     * Must username and password be kept as they are?
     *
     * Those of the accounts offered on a demonstration are public: a visitor
     * changing them would lock the next ones out.
     */
    public function hasLockedCredentials(): bool
    {
        return !empty($this->id) && Galette::isDemoAccount($this->stored_login);
    }

    /**
     * Is this member an account offered on a demonstration?
     *
     * @param Db  $zdb    Database instance
     * @param int $id_adh Member identifier
     */
    private static function isDemoMember(Db $zdb, int $id_adh): bool
    {
        if (Galette::getDemoAccounts() === []) {
            return false;
        }

        $select = $zdb->select(self::TABLE);
        $select->columns(['login_adh'])->where([self::PK => $id_adh]);
        $row = $zdb->execute($select)->current();
        return $row !== null && Galette::isDemoAccount((string)$row->login_adh);
    }

    /**
     * Change password for a given user
     *
     * @param Db     $zdb    Database instance
     * @param int    $id_adh Member identifier
     * @param string $pass   New password
     *
     * @return bool false when the password of this account cannot be changed
     */
    public static function updatePassword(Db $zdb, int $id_adh, string $pass): bool
    {
        if (self::isDemoMember($zdb, $id_adh)) {
            Analog::log(
                'Password of demonstration account `' . $id_adh . '` cannot be changed.',
                Analog::WARNING
            );
            return false;
        }

        $cpass = \Galette\Util\Password::hash($pass);

        $update = $zdb->update(self::TABLE);
        $update->set(
            ['mdp_adh' => $cpass]
        )->where([self::PK => $id_adh]);
        //all or nothing: applications must not outlive the former password
        $zdb->beginTransaction();
        try {
            $zdb->execute($update);
            (new Consents($zdb))->endAccesses($id_adh);
            $zdb->commit();
        } catch (Throwable $e) {
            $zdb->rollback();
            throw $e;
        }
        Analog::log(
            'Password for `' . $id_adh . '` has been updated.',
            Analog::DEBUG
        );
        return true;
    }

    /**
     * Get field label
     *
     * @param string $field Field name
     */
    private function getFieldLabel(string $field): string
    {
        $label = $this->fields[$field]['label'] ?? '';
        //replace "&nbsp;"
        $label = str_replace('&nbsp;', ' ', $label);
        //remove trailing ':' and then trim
        $label = trim(trim($label, ':'));
        return $label;
    }

    /**
     * Retrieve fields from database
     *
     * @return array<string>
     */
    public function getDbFields(): array
    {
        $columns = $this->zdb->getColumns(self::TABLE);
        $fields = [];
        foreach ($columns as $col) {
            $fields[] = $col->getName();
        }
        return $fields;
    }

    /**
     * Retrieve fields
     *
     * @param bool $selfs True if we're called from self subscription
     *
     * @return array<string>
     */
    private function getFields(bool $selfs = false): array
    {
        return $this->fields_config->getAllowedFields($this->current_login, $selfs);
    }

    /**
     * Mark as self membership
     */
    public function setSelfMembership(): void
    {
        $this->self_adh = true;
    }

    /**
     * Is member up to date?
     */
    public function isUp2Date(): bool
    {
        if (!$this->isDepEnabled('dues')) {
            $this->checkDues();
        }

        if ($this->isDueFree()) {
            //member is due free, he's up-to-date.
            return true;
        } elseif (!isset($this->due_date)) {
            //let's check from due date, if present
            return false;
        } else {
            $due_date = new DateTime($this->due_date);
            $now = new DateTime();
            $now->setTime(0, 0, 0);
            return $due_date >= $now;
        }
    }

    /**
     * Check posted values validity
     *
     * @param array<string,mixed>                  $values   All values to check, basically the $_POST array
     *                                                       after sending the form
     * @param array<string,bool>                   $required Array of required fields
     * @param array<string>                        $disabled Array of disabled fields
     * @param ?array<string,UploadedFileInterface> $files    Uploaded files, to check required files
     * @param bool                                 $quiet    Log errors as information, for values checked again
     *
     * @return true|array<string>
     */
    public function check(
        array $values,
        array $required,
        array $disabled,
        ?array $files = null,
        bool $quiet = false
    ): bool|array {

        $this->errors = [];

        $values = $this->sanitizeCheckedValues($values);
        $fields = $this->getFields($this->self_adh);
        $values = $this->normalizeCheckedValues($values);
        if ($this->hasLockedCredentials()) {
            //silently ignored, as locked preferences are: stored ones are kept
            unset($values['login_adh'], $values['mdp_adh'], $values['mdp_adh2']);
        }
        if (!$this->canEditCredentials($this->current_login)) {
            if ($this->hasCredentialsChange($values)) {
                $this->errors[] = _T("- You are not allowed to change the username, the password or the email address of this member.");
            }
            //stored ones are kept, and cannot be asked for
            foreach (self::CREDENTIALS_FIELDS as $credential) {
                unset($values[$credential]);
                $disabled[] = $credential;
            }
        }
        $values = $this->checkActivation($values);

        foreach ($fields as $key) {
            $this->checkField(key: strtolower($key), values: $values, required: $required, disabled: $disabled);
        }

        //password checks need data to be previously set
        if (isset($values['mdp_adh'])) {
            $this->validate('mdp_adh', $values['mdp_adh'], $values);
        }

        if (empty($this->id) && !isset($this->password)) {
            //no password provided; the account gets a hash nothing can match,
            //which also satisfies the mandatory password check below
            $this->password = (new Password($this->zdb))->makeUnusablePasswordHash();
        }

        // missing required fields?
        $this->checkRequiredFields($required, $disabled);
        $this->checkRequiredPicture(values: $values, required: $required, disabled: $disabled, files: $files);

        $this->checkFamily($values);

        $this->checkManagedGroup($values);

        $this->dynamicsCheck(post: $values, required: $required, disabled: $disabled, files: $files);
        $this->checkSocials($values);

        if (count($this->errors) === 0) {
            $this->checkDues();
        }

        return $this->getCheckResult(
            quiet: $quiet,
            errors_log: 'Some errors has been thew attempting to edit/store a member' . "\n",
            success_log: 'Member checked successfully.'
        );
    }

    /**
     * Drop parents and children current login cannot post, and strip tags from posted strings
     *
     * @param array<string,mixed> $values Posted values
     *
     * @return array<string,mixed>
     */
    private function sanitizeCheckedValues(array $values): array
    {
        //only those who manage members can attach a member to parents or children, or detach it; silently ignored
        if (!$this->isGranted('member:manage', $this->current_login)) {
            unset(
                $values['parents'],
                $values['parents_sent'],
                $values['parents_rights'],
                $values['children'],
                $values['children_sent']
            );
        }

        //Sanitize
        foreach ($values as &$rawvalue) {
            if (is_string($rawvalue)) {
                $rawvalue = strip_tags($rawvalue);
            }
        }

        return $values;
    }

    /**
     * Reset company name when its checkbox is unchecked, keep a trace of duplication
     *
     * @param array<string,mixed> $values Posted values
     *
     * @return array<string,mixed>
     */
    private function normalizeCheckedValues(array $values): array
    {
        //reset company name if needed
        if (!isset($values['is_company'])) {
            unset($values['is_company']);
            $values['societe_adh'] = '';
        }

        if (isset($values['duplicate'])) {
            //if we're duplicating, keep a trace (if an error occurs)
            $this->duplicate = true;
        }

        return $values;
    }

    /**
     * Check one field, if it is enabled
     *
     * @param string              $key      Field name
     * @param array<string,mixed> $values   All values to check
     * @param array<string,bool>  $required Array of required fields
     * @param array<string>       $disabled Array of disabled fields
     */
    private function checkField(string $key, array $values, array $required, array $disabled): void
    {
        $value = $this->getCheckedValue($key, $values);

        // if the field is enabled, check it
        if (in_array($key, $disabled)) {
            return;
        }

        // fill up the adherent structure
        if (is_string($value)) {
            $value = stripslashes($value);
        }

        // now, check validity
        if ($key === 'mdp_adh') {
            //mdp_adh is handled after all data has been set
            return;
        }

        if (empty($this->id) && empty($value) && $key == 'login_adh' && !isset($required[$key])) {
            $p = new Password($this->zdb);
            $value = $p->makeRandomLogin();
        }
        $this->validate($key, $value, $values);
    }

    /**
     * Value to check for a field: posted one, default one for a new member, or stored one
     *
     * @param string              $key    Field name
     * @param array<string,mixed> $values All values to check
     */
    private function getCheckedValue(string $key, array $values): mixed
    {
        $prop = $this->fields[$key]['propname'];

        if (isset($values[$key])) {
            return $this->getPostedValue($key, $values);
        }

        if (empty($this->id)) {
            return match ($key) {
                'bool_admin_adh', 'bool_exempt_adh', 'bool_display_info' => false,
                //values that are set at object instantiation
                'activite_adh' => true,
                //values that are set at object instantiation
                'date_crea_adh', 'sexe_adh', 'titre_adh', 'id_statut', 'pref_lang' => $this->$prop,
                self::PK => null,
                default => '',
            };
        }

        if ($prop != 'password' || isset($values['mdp_adh']) && isset($values['mdp_adh2'])) {
            //keep stored value on update
            return $this->$prop;
        }

        return null;
    }

    /**
     * Check required fields are not empty
     *
     * @param array<string,bool> $required Array of required fields
     * @param array<string>      $disabled Array of disabled fields
     */
    private function checkRequiredFields(array $required, array $disabled): void
    {
        foreach (array_keys($required) as $key) {
            if ($key === 'photo') {
                //stored apart, checked against files
                continue;
            }
            $prop = $this->fields[$key]['propname'];

            if (!in_array($key, $disabled) && (!isset($this->$prop) || $this->$prop == '' || $key === 'titre_adh' && $this->$prop == '-1')) {
                $this->errors[] = $this->mandatoryFieldError($this->getFieldLabel($key), $key);
            }
        }
    }

    /**
     * Check a required picture is sent, or kept
     *
     * @param array<string,mixed>                  $values   All values to check
     * @param array<string,bool>                   $required Array of required fields
     * @param array<string>                        $disabled Array of disabled fields
     * @param ?array<string,UploadedFileInterface> $files    Uploaded files
     */
    private function checkRequiredPicture(array $values, array $required, array $disabled, ?array $files): void
    {
        if (
            isset($required['photo'])
            && $files !== null
            && !in_array('photo', $disabled)
            && !$this->keepsPicture($values, $files)
        ) {
            $this->errors[] = $this->mandatoryFieldError($this->getFieldLabel('photo'), 'photo_new');
        }
    }

    /**
     * Group managers must attach the members they create or edit to a group they own;
     * their own card, and their children's, are not concerned.
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkManagedGroup(array $values): void
    {
        if (
            !$this->current_login->isGroupManager()
            || $this->current_login->isAdmin()
            || $this->current_login->isStaff()
            || $this->isOwnedBy($this->current_login, write: true)
        ) {
            return;
        }

        $owned_group = isset($values['groups_adh'])
            ? $this->ownsPostedGroup($values['groups_adh'])
            : $this->ownsCurrentGroup();
        if ($owned_group === false) {
            $this->errors[] = _T('You have to select a group you own!');
        }
    }

    /**
     * Whether current login manages one of the posted groups
     *
     * @param mixed $groups Posted groups
     */
    private function ownsPostedGroup(mixed $groups): bool
    {
        $owned_group = false;
        foreach (array_keys(Group::parsePosted($groups)) as $gid) {
            if ($this->current_login->isGroupManager($gid)) {
                $owned_group = true;
            }
        }
        return $owned_group;
    }

    /**
     * Whether current login manages one of the existing groups of the member
     */
    private function ownsCurrentGroup(): bool
    {
        //when editing an existing member, check in his existing groups
        if (!$this->id) {
            return false;
        }
        foreach ($this->groups as $group) {
            if ($this->current_login->isGroupManager((int)$group->getId())) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate data for given key
     * Set valid data in current object, also resets errors list
     *
     * @param string              $field  Field name
     * @param mixed               $value  Value we want to set
     * @param array<string,mixed> $values All values, for some references
     */
    public function validate(string $field, mixed $value, array $values): void
    {
        if ($field === 'parent_id') {
            //parents are a list, this field only names it in fields configuration
            $this->checkParents(is_array($value) ? $value : [$value], posted: true);
            return;
        }

        $prop = $this->fields[$field]['propname'];

        if ($value === null || (is_string($value) && trim($value) == '')) {
            //empty values are OK
            $this->$prop = $this->getEmptyValue($field, $value);
            return;
        }

        match ($field) {
            'date_crea_adh', 'date_modif_adh_', 'ddn_adh', 'date_echeance' => $this->validateDate($field, $prop, $value),
            'titre_adh' => $this->validateTitle($prop, $value),
            'email_adh' => $this->validateEmail($field, $prop, $value),
            'login_adh' => $this->validateLogin($prop, $value),
            'mdp_adh' => $this->validatePassword($prop, $value, $values),
            'id_statut' => $this->validateStatus($prop, $value),
            'sexe_adh' => $this->validateGender($prop, $value),
            'bool_admin_adh' => $this->validateAdminFlag($prop, $value),
            'info_adh' => $this->validateAdminInfo($prop, $value),
            default => $this->validateTyped($field, $prop, $value),
        };
    }

    /**
     * Value to set for an empty value
     *
     * @param string $field Field name
     * @param mixed  $value Empty value
     */
    private function getEmptyValue(string $field, mixed $value): mixed
    {
        if (in_array($field, self::BOOL_FIELDS) && $value !== null) {
            $value = false;
        }

        if (in_array($field, self::INT_FIELDS) && $value !== null) {
            $value = null;
        }

        return $value;
    }

    /**
     * Validate a date
     *
     * @param string $field Field name
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateDate(string $field, string $prop, mixed $value): void
    {
        try {
            $d = \DateTime::createFromFormat(__("Y-m-d"), $value);
            if ($d === false) {
                //try with non localized date
                $d = \DateTime::createFromFormat("Y-m-d", $value);
                if ($d === false) {
                    throw new \Exception('Incorrect format');
                }
            }
            $derrors = DateTime::getLastErrors();
            if (!empty($derrors['warning_count'])) {
                throw new \Exception(implode("\n", $derrors['warnings']));
            }

            if ($field === 'ddn_adh') {
                $this->checkBirthdate($d);
            }
            $this->$prop = $d->format('Y-m-d');
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Wrong date format. field: ' . $field
                . ', value: ' . $value . ', expected fmt: '
                . __("Y-m-d"),
                Analog::INFO
            );
            $this->errors[] = sprintf(
                //TRANS %1$s is the expected dat format, %2$s the field label
                _T('- Wrong date format (%1$s) for %2$s!'),
                __("Y-m-d"),
                $this->getFieldLabel($field)
            );
        }
    }

    /**
     * Check a birthdate is in the past, and not too far
     *
     * @param \DateTime $d Birthdate
     */
    private function checkBirthdate(\DateTime $d): void
    {
        $now = new DateTime();
        $now->setTime(0, 0, 0);
        $d->setTime(0, 0, 0);

        $diff = $now->diff($d);
        $days = (int)$diff->format('%R%a');
        if ($days >= 0) {
            $this->errors[] = _T('- Birthdate must be set in the past!');
        }

        $years = (int)$diff->format('%R%Y');
        if ($years <= -200) {
            $this->errors[] = sprintf(
                //TRANS: parameter is the computed age
                _T('- Members must be less than 200 years old (currently %1$s)!'),
                ($years * -1)
            );
        }
    }

    /**
     * Validate title
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateTitle(string $prop, mixed $value): void
    {
        if ($value !== '') {
            if ($value == '-1') {
                $this->$prop = null;
            } elseif (!$value instanceof Title) {
                $this->$prop = new Title($this->zdb, (int)$value);
            }
        } else {
            $this->$prop = null;
        }
    }

    /**
     * Validate email address
     *
     * @param string $field Field name
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateEmail(string $field, string $prop, mixed $value): void
    {
        $this->$prop = $value;
        if (!GaletteMail::isValidEmail($value)) {
            $this->errors[] = _T("- Non-valid E-Mail address!")
                . ' (' . $this->getFieldLabel($field) . ')';
        }

        try {
            $results = $this->zdb->execute($this->selectOthersWith('email_adh', $value));
            if ($results->count() !== 0) {
                $this->errors[] = _T("- This E-Mail address is already used by another member!");
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking member email uniqueness.');
            $this->errors[] = _T("An error has occurred while looking if login already exists.");
        }
    }

    /**
     * Validate login
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateLogin(string $prop, mixed $value): void
    {
        $this->$prop = $value;
        /** FIXME: add a preference for login length */
        if (strlen((string)$value) < 2) {
            $this->errors[] = sprintf(
                //TRANS: parameter is the minimum number of characters
                _T('- The username must be composed of at least %1$s characters!'),
                '2'
            );
            return;
        }

        if (str_contains((string)$value, '@')) {
            //check if login does not contain the @ character
            $this->errors[] = _T("- The username cannot contain the @ character");
            return;
        }

        //check if login is already taken
        try {
            $results = $this->zdb->execute($this->selectOthersWith('login_adh', $value));
            if (
                $results->count() !== 0
                || $value == $this->preferences->pref_admin_login
            ) {
                $this->errors[] = _T("- This username is already in use, please choose another one!");
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking member login uniqueness.');
            $this->errors[] = _T("An error has occurred while looking if login already exists.");
        }
    }

    /**
     * Select other members having the same value for a column
     *
     * @param string $column Column name
     * @param mixed  $value  Value to look for
     */
    private function selectOthersWith(string $column, mixed $value): \Laminas\Db\Sql\Select
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns(
            [self::PK]
        )->where([$column => $value]);
        if (!empty($this->id)) {
            $select->where->notEqualTo(
                self::PK,
                $this->id
            );
        }
        return $select;
    }

    /**
     * Validate password
     *
     * @param string              $prop   Property name
     * @param mixed               $value  Value we want to set
     * @param array<string,mixed> $values All values, for some references
     */
    private function validatePassword(string $prop, mixed $value, array $values): void
    {
        if (
            $this->self_adh !== true
            && (!isset($values['mdp_adh2'])
            || $values['mdp_adh2'] != $value)
        ) {
            $this->errors[] = _T("- The passwords don't match!");
            return;
        }

        if (
            $this->self_adh === true
            && !crypt((string)$value, (string)$values['mdp_crypt']) == $values['mdp_crypt']
        ) {
            $this->errors[] = _T("Password misrepeated: ");
            return;
        }

        $pinfos = password_get_info($value);
        //check if value is already a hash
        if ($pinfos['algo'] == 0) {
            $this->password_changed = true;
            $this->$prop = \Galette\Util\Password::hash((string)$value);

            $pwcheck = new \Galette\Util\Password($this->preferences);
            $pwcheck->setAdherent($this);
            if (!$pwcheck->isValid($value)) {
                $this->errors = array_merge(
                    $this->errors,
                    $pwcheck->getErrors()
                );
            }
        }
    }

    /**
     * Validate status
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateStatus(string $prop, mixed $value): void
    {
        try {
            $value = (int)$value;
            //check if status exists
            $select = $this->zdb->select(Status::TABLE);
            $select->where([Status::PK => $value]);

            $results = $this->zdb->execute($select);
            $result = $results->current();
            if (!$result) {
                $this->errors[] = sprintf(
                    //TRANS: parameter is the status identifier
                    _T('Status #%1$s does not exists in database.'),
                    $value
                );
                return;
            }

            if (
                $value !== $this->$prop
                && !$this->canChangeStatus($this->current_login, (int)$result->priorite_statut)
            ) {
                $this->denyChange('status');
            }
            $this->$prop = $value;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking status existence');
            throw $e;
        }
    }

    /**
     * Log and refuse a change current login is not allowed to make
     *
     * @param string $what What was attempted to change
     *
     * @throws \RuntimeException
     */
    private function denyChange(string $what): never
    {
        Analog::log(
            sprintf(
                'Non allowed user %1$s attempting to change member %2$s ' . $what,
                $this->current_login->id,
                $this->id
            ),
            Analog::CRITICAL
        );
        throw new \RuntimeException('No right to store member #' . $this->id);
    }

    /**
     * Validate gender
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateGender(string $prop, mixed $value): void
    {
        if (in_array($value, [self::NC, self::MAN, self::WOMAN])) {
            $this->$prop = (int)$value;
        } else {
            $this->errors[] = sprintf(
                //TRANS: parameter is the gender
                _T('Gender %1$s does not exists!'),
                $value
            );
        }
    }

    /**
     * Set parents and children from posted values
     *
     * @param array<string,mixed> $values Posted values
     */
    private function checkFamily(array $values): void
    {
        $children = isset($values['children_sent']) || isset($values['children'])
            ? $this->getGivenMemberIds($values['children'] ?? [], parents: false)
            : null;
        if ($children !== null) {
            //children that are kept tell whether the member can be attached to parents
            $this->children_ids = array_values(array_intersect($this->getStoredChildrenIds(), $children));
        }
        if (isset($values['parents_sent']) || isset($values['parents'])) {
            $this->checkParents($values['parents'] ?? [], posted: true);
        } elseif ($this->parents_set) {
            //parents set otherwise, as when adding a child, follow the same rules
            $this->checkParents(array_keys($this->parents ?? []), posted: false);
        }
        if (isset($values['parents_rights'])) {
            $this->checkParentsRights($values['parents_rights']);
        }
        if ($children !== null) {
            $this->checkChildren($children);
        }
    }

    /**
     * Set parents from a list of identifiers, keeping those that can be
     *
     * Rules apply to parents the member is not attached to yet: stored links are left as they are.
     *
     * @param mixed $values Parents identifiers
     * @param bool  $posted Whether current login has given them, and has to be allowed to
     */
    private function checkParents(mixed $values, bool $posted): void
    {
        $ids = $this->getGivenMemberIds($values, parents: true);
        $stored = $this->getStoredParentsLinks();
        $current = $this->getParentsLinks();
        //stored links keep their order, then come new ones
        $links = array_intersect_key($stored, $ids);
        foreach (array_diff_key($ids, $stored) as $id) {
            if ((!$posted || $this->isLinkAllowed($id, parent: true)) && $this->canLink($id, parent: true)) {
                $links[$id] = $current[$id] ?? true;
            }
        }
        $this->parents = $links;
        $this->parents_set = true;
    }

    /**
     * Set what parents can do: change the member, or only see it
     *
     * Parents that are not given keep what they can do; who is not a parent gets nothing.
     *
     * @param mixed $values Whether each parent can change the member, by parent identifier
     */
    private function checkParentsRights(mixed $values): void
    {
        if (!is_array($values)) {
            return;
        }

        $links = $this->getParentsLinks();
        $changed = false;
        foreach ($values as $id => $can_edit) {
            $can_edit = in_array($can_edit, [true, 1, '1'], strict: true);
            if (isset($links[$id]) && $links[$id] !== $can_edit) {
                $links[$id] = $can_edit;
                $changed = true;
            }
        }
        if ($changed) {
            $this->parents = $links;
            $this->parents_set = true;
        }
    }

    /**
     * Set children from identifiers, keeping those that can be: same rules as parents
     *
     * @param array<int, int> $ids Children identifiers
     */
    private function checkChildren(array $ids): void
    {
        $stored = $this->getStoredChildrenIds();
        //stored links keep their order, then come new ones
        $children = array_values(array_intersect($stored, $ids));
        foreach (array_diff($ids, $stored) as $id) {
            if ($this->isLinkAllowed($id, parent: false) && $this->canLink($id, parent: false)) {
                $children[] = $id;
            }
        }
        $this->children_ids = $children;
        $this->children_set = true;
    }

    /**
     * Can current login link the member to another one? Reports that it cannot.
     *
     * A link gives parents rights on their child: who attaches a child has to manage it,
     * and can only pick parents among members they can see.
     *
     * @param int  $id     Identifier of the other member
     * @param bool $parent Whether the other member is to be the parent, the child otherwise
     */
    private function isLinkAllowed(int $id, bool $parent): bool
    {
        $permission = $parent ? 'member:read' : 'member:manage';
        if ($this->getGroupScope($permission, $this->current_login) === null) {
            return true;
        }
        if ($this->memberExists($id)) {
            $other = $this->newMember($id, array_fill_keys(array_keys($this->deps), value: false));
            if ($this->accessControl->can($permission, $other, $this->current_login)) {
                return true;
            }
        }
        //whether the member exists is not told
        $this->errors[] = sprintf(
            $parent
                //TRANS: %1$s is a member identifier
                ? _T('You are not allowed to attach a member to member %1$s!')
                //TRANS: %1$s is a member identifier
                : _T('You are not allowed to attach member %1$s!'),
            (string)$id
        );
        return false;
    }

    /**
     * Get identifiers of members from what was given as parents or children; reports what is not one
     *
     * @param mixed $values  Members identifiers
     * @param bool  $parents Whether parents are given, children otherwise
     *
     * @return array<int, int> Identifiers, by identifier
     */
    private function getGivenMemberIds(mixed $values, bool $parents): array
    {
        $error = $parents
            //TRANS: %1$s is what was given as the identifier of a member
            ? _T('%1$s is not the identifier of a member, it cannot be a parent!')
            //TRANS: %1$s is what was given as the identifier of a member
            : _T('%1$s is not the identifier of a member, it cannot be attached!');
        $ids = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $id = is_int($value) || is_string($value) && preg_match('/^\d+\z/', $value) === 1 ? (int)$value : 0;
            if ($id > 0) {
                $ids[$id] = $id;
                continue;
            }
            $this->errors[] = sprintf($error, is_scalar($value) ? (string)$value : gettype($value));
        }
        return $ids;
    }

    /**
     * Can the member be linked to a new parent, or to a new child? Reports why if it cannot.
     *
     * Members are attached on a single level; chains that already exist are left as they are.
     *
     * @param int  $id     Identifier of the other member
     * @param bool $parent Whether the other member is to be the parent, the child otherwise
     */
    private function canLink(int $id, bool $parent): bool
    {
        if ($id === (int)($this->id ?? 0)) {
            $this->errors[] = _T("A member cannot be its own parent!");
            return false;
        }
        $child_has_children = $parent ? $this->getChildrenIds() !== [] : $this->countLinks(['id_parent' => $id]) > 0;
        if ($child_has_children) {
            $this->errors[] = _T("A member other members are attached to cannot be attached to another one!");
            return false;
        }
        $parent_has_parents = $parent ? $this->countLinks([self::PK => $id]) > 0 : $this->getParentsLinks() !== [];
        if ($parent_has_parents) {
            $this->errors[] = _T("A member cannot be attached to a member who is attached to another one!");
            return false;
        }
        if (!$this->memberExists($id)) {
            $this->errors[] = sprintf(
                $parent
                    //TRANS: %1$s is a member identifier
                    ? _T('Member %1$s does not exist, it cannot be a parent!')
                    //TRANS: %1$s is a member identifier
                    : _T('Member %1$s does not exist, it cannot be attached!'),
                (string)$id
            );
            return false;
        }
        return true;
    }

    /**
     * Is there a member with this identifier?
     *
     * @param int $id Member identifier
     */
    private function memberExists(int $id): bool
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns([self::PK])->where([self::PK => $id]);
        return $this->zdb->execute($select)->count() > 0;
    }

    /**
     * Validate admin flag
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateAdminFlag(string $prop, mixed $value): void
    {
        $value = (bool)$value;
        if ($value !== $this->$prop && !$this->isGranted('member:grant-admin', $this->current_login)) {
            $this->denyChange('admin flag');
        }
        $this->$prop = $value;
    }

    /**
     * Validate admin information
     *
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateAdminInfo(string $prop, mixed $value): void
    {
        if ($value !== $this->$prop && !$this->isGranted('member:manage', $this->current_login)) {
            $this->denyChange('admin information');
        }
        $this->$prop = $value;
    }

    /**
     * Validate any other field, cast to its type
     *
     * @param string $field Field name
     * @param string $prop  Property name
     * @param mixed  $value Value we want to set
     */
    private function validateTyped(string $field, string $prop, mixed $value): void
    {
        if (in_array($field, self::INT_FIELDS)) {
            $value = (int)$value;
        }
        if (in_array($field, self::BOOL_FIELDS)) {
            $value = (bool)$value;
        }

        $this->$prop = $value;
    }

    /**
     * Store the member
     */
    public function store(): bool
    {

        $this->applyDefaultValues();
        if ($this->id == '' && !$this->isGranted('member:create', $this->current_login) && $this->isGranted('member:create-child', $this->current_login)) {
            $this->parents = [(int)$this->current_login->id => true];
            $this->parents_set = true;
        }

        try {
            $values = $this->getStoredValues();

            if (empty($this->id)) {
                //we're inserting a new member
                $event = $this->insertMember($values);
            } else {
                //we're editing an existing member
                $event = $this->updateMember($values);
            }

            //dynamic fields
            $this->dynamicsStore();
            $this->storeSocials($this->id);

            //send event at the end of process, once all has been stored
            if ($this->areEventsEnabled() && $event !== null) {
                $this->emitter->dispatch(new GaletteEvent($event, $this));
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred storing member #' . ($this->id ?? 'new'));
            throw $e;
        }
    }

    /**
     * Values to store in database
     *
     * @return array<string,mixed>
     */
    private function getStoredValues(): array
    {
        $values = [];
        $fields = $this->getDbFields();

        foreach ($fields as $field) {
            if (!isset($this->fields[$field])) {
                //computed columns, written below
                continue;
            }
            if ($field === 'date_modif_adh' && !empty($this->id)) {
                continue;
            }
            $prop = $this->fields[$field]['propname'];
            if (isset($this->$prop)) {
                $values[$field] = $this->$prop;
            }
        }

        return $this->setStoredNulls($values);
    }

    /**
     * Store database NULL for empty values
     *
     * @param array<string,mixed> $values Values to store
     *
     * @return array<string,mixed>
     */
    private function setStoredNulls(array $values): array
    {
        //an empty value will cause date to be set to Db::UNSET_DATE, a null
        //will result in 0000-00-00. We want a database NULL value here.
        if (!($this->birthdate ?? null)) {
            $values['ddn_adh'] = new Expression('NULL');
        }
        if (empty($this->due_date)) {
            $values['date_echeance'] = new Expression('NULL');
        }

        if (($this->title ?? null) instanceof Title) {
            $values['titre_adh'] = $this->title->id;
        } else {
            $values['titre_adh'] = new Expression('NULL');
        }

        if (!($this->number ?? null)) {
            $values['num_adh'] = new Expression('NULL');
        }

        $name_key = $this->getNameKey();
        $values[self::NAME_KEY] = $name_key !== '' ? $name_key : new Expression('NULL');

        if (!$this->isEmailVerified()) {
            //do not keep an address the member no longer uses
            $values['email_verified'] = new Expression('NULL');
            $values['date_email_verified'] = new Expression('NULL');
        }

        return $values;
    }

    /**
     * Store links to parents: remove those that are gone, add new ones
     *
     * @return bool Whether links have changed
     */
    private function storeParents(): bool
    {
        if (!$this->parents_set || $this->parents === null) {
            //only read, if ever: links another request may have added since are not to be removed
            return false;
        }

        $stored = $this->getStoredParentsLinks();
        $removed = array_keys(array_diff_key($stored, $this->parents));
        $added = array_diff_key($this->parents, $stored);
        //kept links whose parent can no longer, or can now, change the member
        $changed = array_diff_assoc(array_intersect_key($this->parents, $stored), $stored);
        if ($removed !== []) {
            $delete = $this->zdb->delete(self::PARENTS_TABLE);
            $delete->where([self::PK => $this->id, 'id_parent' => $removed]);
            $this->zdb->execute($delete);
        }
        foreach ($changed as $id => $can_edit) {
            $update = $this->zdb->update(self::PARENTS_TABLE);
            $update->set(['can_edit' => $can_edit])->where([self::PK => $this->id, 'id_parent' => $id]);
            $this->zdb->execute($update);
        }
        foreach ($added as $id => $can_edit) {
            $insert = $this->zdb->insert(self::PARENTS_TABLE);
            $insert->values([
                self::PK        => $this->id,
                'id_parent'     => $id,
                'can_edit'      => $can_edit,
                'creation_date' => date('Y-m-d H:i:s')
            ]);
            $this->zdb->execute($insert);
        }
        //as they are read back: links stored in the same second are ordered by parent
        $this->parents = $this->getStoredParentsLinks();
        $this->parents_set = false;
        return $removed !== [] || $added !== [] || $changed !== [];
    }

    /**
     * Store links to children: remove those that are gone, add new ones
     *
     * @return bool Whether links have changed
     */
    private function storeChildren(): bool
    {
        if (!$this->children_set || $this->children_ids === null) {
            //only read, if ever: links another request may have added since are not to be removed
            return false;
        }

        $stored = $this->getStoredChildrenIds();
        $removed = array_values(array_diff($stored, $this->children_ids));
        $added = array_values(array_diff($this->children_ids, $stored));
        if ($removed !== []) {
            $delete = $this->zdb->delete(self::PARENTS_TABLE);
            $delete->where(['id_parent' => $this->id, self::PK => $removed]);
            $this->zdb->execute($delete);
        }
        foreach ($added as $id) {
            $insert = $this->zdb->insert(self::PARENTS_TABLE);
            $insert->values([
                self::PK        => $id,
                'id_parent'     => $this->id,
                'can_edit'      => true,
                'creation_date' => date('Y-m-d H:i:s')
            ]);
            $this->zdb->execute($insert);
        }
        //as they are read back: links stored in the same second are ordered by child
        $this->children_ids = $this->getStoredChildrenIds();
        $this->children_set = false;
        if ($this->children !== null) {
            $this->loadChildren();
        }
        return $removed !== [] || $added !== [];
    }

    /**
     * Insert a new member
     *
     * @param array<string,mixed> $values Values to store
     *
     * @return ?string Name of the event to send
     */
    private function insertMember(array $values): ?string
    {
        unset($values[self::PK]);
        //set modification date
        $this->modification_date = date('Y-m-d');
        $values['date_modif_adh'] = $this->modification_date;
        if ($this->isEmailVerified()) {
            $values['email_verified'] = $this->email_verified;
            $values['date_email_verified'] = $this->date_email_verified;
        }

        //required fields with no default in database (among others)
        $values = $this->addDefaultStoredValues($values);

        $values['mdp_adh'] ??= (new Password($this->zdb))->makeUnusablePasswordHash();

        $insert = $this->zdb->insert(self::TABLE);
        $insert->values($values);
        //all or nothing: a member must not be stored without its family
        $this->zdb->beginTransaction();
        try {
            $add = $this->zdb->execute($insert);
            if ($add->count() === 0) {
                $this->history->add(_T("Fail to add new member."));
                throw new \Exception(
                    'An error occurred inserting new member!'
                );
            }

            $this->id = $this->zdb->getLastGeneratedValue($this);
            $this->storeParents();
            $this->storeChildren();
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            $this->id = null;
            throw $e;
        }
        $this->picture = new Picture($this->id);
        // logging
        if ($this->self_adh) {
            $this->history->add(
                _T("Self registration as a member:")
                . static::getNameWithCase($this->name, $this->surname),
                $this->sname
            );
        } else {
            $this->history->add(
                _T("Member card added"),
                $this->sname
            );
        }

        return $this->getAddEventName();
    }

    /**
     * Add default values of columns that are not set
     *
     * @param array<string,mixed> $values Values to store
     *
     * @return array<string,mixed>
     */
    private function addDefaultStoredValues(array $values): array
    {
        foreach ($this->getDefaultValues() as $prop => $value) {
            foreach ($this->fields as $mkey => $mfield) {
                if ($mfield['propname'] == $prop) {
                    if (!isset($values[$mkey]) && $value !== null && FieldsConfig::isColumn($mfield)) {
                        $values[$mkey] = $value;
                    }
                    break;
                }
            }
        }
        return $values;
    }

    /**
     * Update an existing member
     *
     * @param array<string,mixed> $values Values to store
     *
     * @return ?string Name of the event to send
     */
    private function updateMember(array $values): ?string
    {
        if (!$this->isDueFree()) {
            // deadline
            $due_date = Contribution::getDueDate($this->zdb, $this->id);
            if ($due_date) {
                $values['date_echeance'] = $due_date;
            }
        }

        if (!$this->password) {
            unset($values['mdp_adh']);
        }
        if ($this->hasLockedCredentials()) {
            unset($values['login_adh'], $values['mdp_adh']);
        }

        $update = $this->zdb->update(self::TABLE);
        $update->set($values);
        $update->where([self::PK => $this->id]);

        //all or nothing: applications must not outlive the former password, nor the member its former family
        $this->zdb->beginTransaction();
        try {
            $edit = $this->zdb->execute($update);
            if ($this->password_changed || !$this->isActive()) {
                (new Consents($this->zdb))->endAccesses((int)$this->id);
            }
            $links_changed = $this->storeParents();
            $links_changed = $this->storeChildren() || $links_changed;
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }

        //edit == 0 does not mean there were an error, but that there
        //were nothing to change
        if ($edit->count() > 0 || $links_changed) {
            $this->updateModificationDate();
            $this->history->add(
                _T("Member card updated"),
                $this->sname
            );
        }
        $this->followEmail();
        return $this->getEditEventName();
    }

    /**
     * Keep the replaced address, once the member is stored
     */
    private function followEmail(): void
    {
        $email = $this->email ?? '';
        $this->former_email = '';
        if ($email !== $this->stored_email) {
            $this->former_email = $this->stored_email;
            $this->stored_email = $email;
            //a code sent before that change no longer applies
            (new EmailCheck($this->zdb))->cancel((int)$this->id);
        }
    }

    /**
     * Address the last store has replaced, empty when it has not changed
     */
    public function getFormerEmail(): string
    {
        return $this->former_email;
    }

    /**
     * Has the password been changed since the member has been loaded?
     */
    public function isPasswordChanged(): bool
    {
        return $this->password_changed;
    }

    /**
     * Has the address been changed, and not stored yet?
     */
    public function isEmailChanged(): bool
    {
        return ($this->email ?? '') !== $this->stored_email;
    }

    /**
     * Go back to the stored address, the new one has to be confirmed first
     *
     * @return string Address to confirm
     */
    public function holdEmail(): string
    {
        $email = $this->email ?? '';
        $this->email = $this->stored_email;
        return $email;
    }

    /**
     * Has the member proved the current address is theirs?
     */
    public function isEmailVerified(): bool
    {
        return ($this->email ?? '') !== '' && $this->email === $this->email_verified;
    }

    /**
     * When the current address has been verified
     */
    public function getEmailVerifiedDate(): ?string
    {
        return $this->isEmailVerified() ? $this->getFormattedDate('date_email_verified') : null;
    }

    /**
     * Set an address its owner has confirmed; it is not stored
     *
     * @param string $email Confirmed address
     */
    public function setVerifiedEmail(string $email): void
    {
        $this->email = $email;
        $this->email_verified = $email;
        $this->date_email_verified = date('Y-m-d H:i:s');
    }

    /**
     * Use an address the member has just proved to own
     *
     * Only the address is written: nothing else of the card has been submitted.
     *
     * @param string $email Confirmed address
     *
     * @return bool false if another member took the address in the meantime
     */
    public function storeVerifiedEmail(string $email): bool
    {
        if ($this->zdb->execute($this->selectOthersWith('email_adh', $email))->count() !== 0) {
            return false;
        }

        $this->setVerifiedEmail($email);

        $update = $this->zdb->update(self::TABLE);
        $update->set([
            'email_adh' => $email,
            'email_verified' => $email,
            'date_email_verified' => $this->date_email_verified
        ])->where([self::PK => $this->id]);
        $this->zdb->execute($update);

        $this->updateModificationDate();
        $this->history->add(_T("Email address confirmed"), $this->sname);
        $this->followEmail();

        $event = $this->getEditEventName();
        if ($this->areEventsEnabled() && $event !== null) {
            $this->emitter->dispatch(new GaletteEvent($event, $this));
        }
        return true;
    }

    /**
     * Key members with the same name share
     */
    public function getNameKey(): string
    {
        return Text::nameKey($this->name ?? '', $this->surname ?? '');
    }

    /**
     * Keys of members with the same name, first and last names swapped included
     *
     * @return list<string> Empty when the member has no name
     */
    public function getNameKeys(): array
    {
        return array_values(array_unique(array_filter([
            $this->getNameKey(),
            Text::nameKey($this->surname ?? '', $this->name ?? '')
        ])));
    }

    /**
     * Find other members with the same name, first and last names swapped included
     *
     * Only members current login can display are described, the others are just counted.
     *
     * @param bool $any_scope Describe every member, whoever is logged in: for notifications, never for display
     *
     * @return array{members: list<array{id: int, name: string, birthdate: string, same_birthdate: bool}>, hidden: int}
     */
    public function findHomonyms(bool $any_scope = false): array
    {
        $found = ['members' => [], 'hidden' => 0];
        $keys = $this->getNameKeys();
        if ($keys === []) {
            return $found;
        }

        $select = $this->zdb->select(self::TABLE);
        $select
            ->columns([self::PK, 'nom_adh', 'prenom_adh', 'ddn_adh'])
            ->where->in(self::NAME_KEY, $keys);
        if (!empty($this->id)) {
            $select->where->notEqualTo(self::PK, $this->id);
        }
        $select->order(self::PK);

        $scope = new MembersScope(
            $this->zdb,
            $this->current_login,
            $any_scope ? null : $this->getGroupScope('member:read', $this->current_login)
        );
        $birthdate = $this->birthdate ?? null;
        //even its sameness tells about a birth date
        $show_birthdate = $any_scope
            || $this->fields_config->isVisibleFor('ddn_adh', $this->current_login->getAccessLevel());
        foreach ($this->zdb->execute($select) as $row) {
            if (!$scope->allows((int)$row->id_adh)) {
                ++$found['hidden'];
                continue;
            }
            $row_birthdate = $show_birthdate && $row->ddn_adh && $row->ddn_adh !== Db::UNSET_DATE ? $row->ddn_adh : null;
            $found['members'][] = [
                'id' => (int)$row->id_adh,
                'name' => trim(static::getNameWithCase($row->nom_adh, $row->prenom_adh)),
                'birthdate' => $row_birthdate !== null ? (new DateTime($row_birthdate))->format(__('Y-m-d')) : '',
                'same_birthdate' => !empty($birthdate) && $row_birthdate === $birthdate
            ];
        }
        return $found;
    }

    /**
     * Update member modification date
     */
    private function updateModificationDate(): void
    {
        $modif_date = date('Y-m-d');
        $update = $this->zdb->update(self::TABLE);
        $update->set(
            ['date_modif_adh' => $modif_date]
        )->where([self::PK => $this->id]);

        $this->zdb->execute($update);
        $this->modification_date = $modif_date;
    }

    /**
     * Get deprecated properties (that should not be called directly)
     *
     * @return array<string, string>
     */
    public function getDeprecatedProperties(): array
    {
        return [
            'admin' => 'isAdmin',
            'staff' => 'isStaff',
            'due_free' => 'isDueFree',
            'appears_in_list' => 'appearsInMembersList',
            'active' => 'isActive',
            'duplicate' => 'isDuplicate',
            'groups' => 'getGroups',
            'managed_groups' => 'getManagedGroups',
        ];
    }

    /**
     * Get forbidden properties (that should not be called directly)
     *
     * @return string[]
     */
    public function getForbiddenProperties(): array
    {
        $forbidden = ['row_classes', 'oldness'];
        if (!defined('GALETTE_TESTS')) {
            $forbidden[] = 'password'; //keep that for tests only
        }
        return $forbidden;
    }

    /**
     * Get virtual properties
     *
     * @return string[]
     */
    public function getVirtualProperties(): array
    {
        return [
            'sadmin', 'sstaff', 'sdue_free', 'sappears_in_list', 'sactive',
            'stitle', 'sstatus', 'sfullname', 'sname', 'saddress',
            'rbirthdate', 'sgender', 'contribstatus', 'rdue_date'
        ];
    }

    /**
     * Get what a member with a single parent had: its first parent, or the identifier of that parent
     *
     * @param string $name Either parent or parent_id
     *
     * @return Adherent|int|null No parent is null, and 0 as an identifier
     */
    private function getDeprecatedParent(string $name): Adherent|int|null
    {
        Analog::log(
            'Property "' . $name . '" is deprecated: a member may have several parents, see getParents().',
            Analog::WARNING
        );
        $first = $this->getParentIds()[0] ?? null;
        if ($name === 'parent_id') {
            return (int)$first;
        }
        return $first !== null ? $this->getParents()[$first] : null;
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __get(string $name): mixed
    {
        if (in_array($name, $this->getForbiddenProperties())) {
            throw new \RuntimeException("Call to __get for '$name' is forbidden!");
        }

        $deprecateds = $this->getDeprecatedProperties();
        if (in_array($name, array_keys($deprecateds))) {
            Analog::log(
                'Calling property "' . $name . '" directly is discouraged.',
                Analog::WARNING
            );
            return $this->{$deprecateds[$name]}();
        }

        if (in_array($name, $this->getVirtualProperties())) {
            return $this->getVirtualProperty($name);
        }

        //for backward compatibility
        $socials = ['website', 'msn', 'jabber', 'icq'];
        if (in_array($name, $socials)) {
            Analog::log(
                'Calling property "' . $name . '" directly is deprecated.',
                Analog::WARNING
            );
            $values = Social::getListForMember($this->zdb, $this->id, $name);
            return $values[0] ?? null;
        }

        switch ($name) {
            case 'id':
            case 'id_statut':
                if (isset($this->$name) && $this->$name !== null) {
                    return (int)$this->$name;
                } else {
                    return null;
                }
                // no break - already returned
            case 'address':
                return $this->$name ?? '';
            case 'birthdate':
            case 'creation_date':
            case 'modification_date':
            case 'due_date':
                return $this->getFormattedDate($name);
            case 'parent':
            case 'parent_id':
                return $this->getDeprecatedParent($name);
            default:
                if (!property_exists($this, $name)) {
                    Analog::log(
                        "Unknown property '$name'",
                        Analog::WARNING
                    );
                    return null;
                } else {
                    return $this->$name ?? null;
                }
        }
    }

    /**
     * Get a virtual property
     *
     * @param string $name Property name, one of virtual properties
     */
    private function getVirtualProperty(string $name): mixed
    {
        return match ($name) {
            'sadmin' => self::getYesNo($this->isAdmin()),
            'sdue_free' => self::getYesNo($this->isDueFree()),
            'sappears_in_list' => self::getYesNo($this->appearsInMembersList()),
            'sstaff' => self::getYesNo($this->isStaff()),
            'sactive' => ($this->isActive()) ? _T("Active") : _T("Inactive"),
            'stitle' => (isset($this->title) && $this->title instanceof Title) ? $this->title->tshort : null,
            'sstatus' => (new Status($this->zdb))->getLabel($this->status),
            'sfullname' => static::getNameWithCase($this->name ?? '', $this->surname ?? '', ($this->title instanceof Title ? $this->title : false)),
            'saddress' => $this->address,
            'sname' => static::getNameWithCase($this->name ?? '', $this->surname ?? ''),
            'rbirthdate' => $this->birthdate ?? null,
            'rdue_date' => $this->due_date ?? null,
            'sgender' => self::getGenderLabel($this->gender),
            'contribstatus' => $this->getDues(),
            default => throw new \RuntimeException("Virtual property '$name' not handled!"),
        };
    }

    /**
     * Get a translated yes or no
     *
     * @param bool $value Value
     */
    private static function getYesNo(bool $value): string
    {
        return $value ? _T("Yes") : _T("No");
    }

    /**
     * Get gender label
     *
     * @param int  $gender     Gender
     * @param bool $translated Get the translated label, the original one otherwise
     */
    public static function getGenderLabel(int $gender, bool $translated = true): string
    {
        return match ($gender) {
            self::MAN => $translated ? _T('Man') : 'Man',
            self::WOMAN => $translated ? _T('Woman') : 'Woman',
            default => $translated ? _T('Unspecified') : 'Unspecified',
        };
    }

    /**
     * Get a date property, formatted
     *
     * @param string $name Property name
     */
    private function getFormattedDate(string $name): ?string
    {
        if (isset($this->$name) && $this->$name != '') {
            try {
                $d = new DateTime($this->$name);
                return $d->format(__("Y-m-d"));
            } catch (Throwable $e) {
                //oops, we've got a bad date :/
                Logs::exception(
                    $e,
                    'Bad date (' . $this->$name . ')',
                    Analog::INFO
                );
                return $this->$name;
            }
        }
        return null;
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        if (in_array($name, $this->getForbiddenProperties())) {
            return false;
        }

        if (in_array($name, array_keys($this->getDeprecatedProperties()))) {
            Analog::log(
                'Calling property "' . $name . '" directly is discouraged.',
                Analog::WARNING
            );
            return true;
        }

        if (in_array($name, $this->getVirtualProperties())) {
            return true;
        }

        //for backward compatibility
        $socials = ['website', 'msn', 'jabber', 'icq', 'parent', 'parent_id'];
        if (in_array($name, $socials)) {
            return true;
        }

        return property_exists($this, $name);
    }

    /**
     * Get member email
     * If member does not have an email address but is attached to
     * another member, we'll take information from its parent.
     */
    public function getEmail(): string
    {
        if (!empty($this->email)) {
            return $this->email;
        }
        return $this->getEmailParent()->email ?? '';
    }

    /**
     * Get the parent the email address is taken from, when the member has none of its own
     */
    public function getEmailParent(): ?Adherent
    {
        if (!empty($this->email) || !$this->hasParent()) {
            return null;
        }
        return $this->getParentWith('email');
    }

    /**
     * Get member address.
     * If member does not have an address but is attached to another member, we'll take information from its parent.
     */
    public function getAddress(): string
    {
        $address = $this->address;
        if (empty($address) && $this->hasParent()) {
            $address = $this->getParentWith('address')?->address;
        }

        return $address ?? '';
    }

    /**
     * Get member zipcode.
     * If member does not have an address but is attached to another member, we'll take information from its parent.
     */
    public function getZipcode(): string
    {
        $address = $this->address;
        $zip = $this->zipcode;
        if (empty($address) && $this->hasParent()) {
            $zip = $this->getParentWith('address')?->zipcode;
        }

        return $zip ?? '';
    }

    /**
     * Get member town.
     * If member does not have an address but is attached to another member, we'll take information from its parent.
     */
    public function getTown(): string
    {
        $address = $this->address;
        $town = $this->town;
        if (empty($address) && $this->hasParent()) {
            $town = $this->getParentWith('address')?->town;
        }

        return $town ?? '';
    }

    /**
     * Get member region.
     * If member does not have an address but is attached to another member, we'll take information from its parent.
     */
    public function getRegion(): string
    {
        $address = $this->address;
        $region = $this->region;
        if (empty($address) && $this->hasParent()) {
            $region = $this->getParentWith('address')?->region;
        }

        return $region ?? '';
    }

    /**
     * Get member country.
     * If member does not have an address but is attached to another member, we'll take information from its parent.
     */
    public function getCountry(): string
    {
        $address = $this->address;
        $country = $this->country;
        if (empty($address) && $this->hasParent()) {
            $country = $this->getParentWith('address')?->country;
        }

        return $country ?? '';
    }

    /**
     * Get member age
     */
    public function getAge(): string
    {
        if (empty($this->birthdate)) {
            return '';
        }

        $d = \DateTime::createFromFormat('Y-m-d', $this->birthdate);
        if ($d === false) {
            Analog::log(
                'Invalid birthdate: ' . $this->birthdate,
                Analog::ERROR
            );
            return '';
        }
        $derrors = DateTime::getLastErrors();
        if (!empty($derrors['warning_count'])) {
            Analog::log(
                'Invalid birthdate: ' . $this->birthdate . ' ' . implode(' ', $derrors['warnings']),
                Analog::ERROR
            );
            return '';
        }

        return sprintf(
            //TRANS: parameter is the age
            _T(' (%1$s years old)'),
            $d->diff(new DateTime())->y
        );
    }

    /**
     * Get parent inherited fields
     *
     * @return array<string>
     */
    public function getParentFields(): array
    {
        return $this->parent_fields;
    }

    /**
     * Handle files (photo and dynamics files)
     *
     * @param array<UploadedFileInterface> $files    Files sent
     * @param ?array<string,mixed>         $cropping Cropping properties
     *
     * @return array<string>|true
     */
    public function handleFiles(array $files, ?array $cropping = null): array|bool
    {
        $this->errors = [];

        $picture = $this->getPicture();
        if (
            !$picture->upload(
                request_files: $files,
                key: 'photo',
                preferences: $this->preferences,
                cropping: $cropping
            )
        ) {
            $this->errors = array_merge($this->errors, $picture->uploadErrors());
        }
        $this->dynamicsFiles($files);

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been thew attempting to edit/store a member files' . "\n"
                . print_r($this->errors, return: true),
                Analog::ERROR
            );
            return $this->errors;
        } else {
            return true;
        }
    }

    /**
     * Will member have a picture once posted values and files are handled?
     *
     * @param array<string,mixed>                 $values Posted values
     * @param array<string,UploadedFileInterface> $files  Uploaded files
     */
    private function keepsPicture(array $values, array $files): bool
    {
        if (isset($files['photo']) && $files['photo']->getError() === UPLOAD_ERR_OK) {
            return true;
        }
        return isset($this->picture) && $this->picture->hasPicture() && !isset($values['del_photo']);
    }

    /**
     * Set member as duplicate
     */
    public function setDuplicate(): void
    {
        //mark as duplicated
        $this->duplicate = true;
        //same parents, read while the member is known
        $this->getParentsLinks();
        $infos = $this->others_infos_admin;
        $this->others_infos_admin = sprintf(
            //TRANS: first parameter is member name, second his id
            _T('Duplicated from %1$s (%2$s)'),
            $this->sname,
            (string)$this->id
        );
        if (!empty($infos)) {
            $this->others_infos_admin .= "\n" . $infos;
        }
        //drop id_adh
        $this->id = null;
        //drop email, must be unique
        $this->email = null;
        $this->stored_email = '';
        $this->email_verified = null;
        $this->date_email_verified = null;
        //drop creation date
        $this->creation_date = date("Y-m-d");
        //drop login
        $this->login = null;
        $this->stored_login = '';
        //reset picture
        $this->picture = new Picture();
        //remove birthdate
        $this->birthdate = null;
        //remove surname
        $this->surname = null;
        //not admin
        $this->admin = false;
        //not due free
        $this->due_free = false;
    }

    /**
     * Get user groups
     *
     * @return array<int, Group>
     */
    public function getGroups(): array
    {
        if (!$this->isDepEnabled('groups')) {
            $this->loadGroups();
        }
        return $this->groups;
    }

    /**
     * Can login change member status to a status of specified priority?
     *
     * Staff statuses give rights on every member: setting or removing one
     * requires member:manage on every group, not only on the member's ones.
     *
     * @param Login $login    Login instance
     * @param int   $priority Priority of the new status
     */
    private function canChangeStatus(Login $login, int $priority): bool
    {
        $staff = $priority < Members::NON_STAFF_MEMBERS;
        if (!$staff && $this->id !== null && isset($this->status)) {
            $select = $this->zdb->select(Status::TABLE);
            $select->columns(['priorite_statut'])
                ->where([Status::PK => $this->status]);
            $current = $this->zdb->execute($select)->current();
            $staff = $current !== null && (int)$current->priorite_statut < Members::NON_STAFF_MEMBERS;
        }

        if ($staff) {
            return $this->getGroupScope('member:manage', $login) === null;
        }
        //non staff statuses are not checked
        return true;
    }

    /**
     * Does member manage any group?
     */
    public function managesGroups(): bool
    {
        return $this->manages_groups ?? count($this->getManagedGroups()) > 0;
    }

    /**
     * Set what a list already knows about the member
     *
     * @param ?bool             $is_sponsor     Whether member is a sponsor for current period, null when unknown
     * @param bool              $manages_groups Whether member manages any group
     * @param ?array<int, bool> $parents        Whether each parent can edit the member, by parent identifier,
     *                                          oldest link first; null when unknown
     */
    public function setListData(?bool $is_sponsor, bool $manages_groups, ?array $parents = null): self
    {
        $this->is_sponsor = $is_sponsor;
        $this->manages_groups = $manages_groups;
        if ($parents !== null) {
            $this->parents = $parents;
        }
        return $this;
    }

    /**
     * Get user managed groups
     *
     * @return array<int, Group>
     */
    public function getManagedGroups(): array
    {
        if (!$this->isDepEnabled('groups')) {
            $this->loadGroups();
        }
        return $this->managed_groups;
    }

    /**
     * Can current logged-in user create member
     *
     * @param Login $login Login instance
     */
    public function canCreate(Login $login): bool
    {
        return $this->isGranted('member:create', $login);
    }

    /**
     * Can current logged-in user display member
     *
     * @param Login $login Login instance
     */
    public function canShow(Login $login): bool
    {
        return $this->isGranted('member:read', $login);
    }

    /**
     * Can current logged-in user see the value of a field, out of the lists of fields
     * built from fields configuration?
     *
     * Administrators are not restricted; members always see their own values, and their children ones.
     *
     * @param string $field Field name
     * @param ?Login $login Login instance, current one if null
     */
    public function canShowField(string $field, ?Login $login = null): bool
    {
        $login ??= $this->current_login;
        if (
            !$login->isLogged()
            || $login->isCron()
            || $login->isAdmin()
            || $this->isOwnedBy($login)
        ) {
            return true;
        }

        return $this->fields_config->isVisibleFor($field, $login->getAccessLevel());
    }

    /**
     * Can current logged-in user see the photo of the member as it is stored?
     *
     * Galleries display smaller versions of it, under their own rules.
     *
     * @param Login $login Login instance
     */
    public function canShowPhoto(Login $login): bool
    {
        //parents who can only see their child see its picture as well
        return ($this->canEdit($login) || $this->isOwnedBy($login))
            && $this->fields_config->isVisibleFor('photo', $login->getAccessLevel());
    }

    /**
     * Can current logged-in user edit member
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        return $this->isGranted('member:edit', $login);
    }

    /**
     * Does member have more rights than given login?
     *
     * They do as an administrator, as a staff member, or when a role that has
     * been given to them, or a group they manage, grants something login is not
     * allowed to do.
     *
     * @param Login $login Login instance
     */
    public function outranks(Login $login): bool
    {
        if ($login->isAdmin()) {
            return false;
        }

        return $this->isAdmin()
            || $this->isStaff() && !$login->isStaff()
            || isset($this->id) && $this->accessControl->hasPermissionsBeyond($this->id, $login);
    }

    /**
     * Can current logged-in user change username, password and email address of the member?
     *
     * They give access to the account. Being allowed to edit the member is not enough:
     * nobody can change those of a member who has more rights than they do.
     *
     * @param Login $login Login instance
     */
    public function canEditCredentials(Login $login): bool
    {
        if (!isset($this->id) || $login->id == $this->id || $login->isAdmin()) {
            return true;
        }

        return !$this->outranks($login) && $this->canEdit($login);
    }

    /**
     * Check account is not activated nor deactivated by someone who has less rights than the member
     *
     * @param array<string,mixed> $values Values to check
     *
     * @return array<string,mixed> Values, without the one that cannot be changed
     */
    private function checkActivation(array $values): array
    {
        if (!isset($this->id, $values['activite_adh']) || !$this->outranks($this->current_login)) {
            return $values;
        }

        if ((bool)$values['activite_adh'] !== $this->isActive()) {
            $this->errors[] = sprintf(
                //TRANS: parameter is the member name
                _T('- You are not allowed to activate or deactivate the account of %1$s.'),
                $this->sfullname
            );
        }

        //stored one is kept
        unset($values['activite_adh']);
        return $values;
    }

    /**
     * Do values change username, password or email address of the member?
     *
     * @param array<string,mixed> $values Values to check
     */
    private function hasCredentialsChange(array $values): bool
    {
        foreach (self::CREDENTIALS_FIELDS as $field) {
            if (!isset($values[$field])) {
                continue;
            }
            $value = is_string($values[$field]) ? trim($values[$field]) : $values[$field];
            //stored password is never sent to the form: an empty one means no change
            $stored = $field === 'mdp_adh' ? '' : (string)$this->{$this->fields[$field]['propname']};
            if ($value !== $stored) {
                return true;
            }
        }

        return false;
    }

    /**
     * Can current logged-in user manage administrative information of member
     *
     * @param Login $login Login instance
     */
    public function isManagedBy(Login $login): bool
    {
        return $this->isGranted('member:manage', $login);
    }

    /**
     * Can current logged-in user delete member
     *
     * @param Login $login Login instance
     */
    public function canDelete(Login $login): bool
    {
        return !$this->outranks($login) && $this->isGranted('member:delete', $login);
    }

    /**
     * Are we currently duplicated a member?
     */
    public function isDuplicate(): bool
    {
        return $this->duplicate;
    }

    /**
     * Flag creation mail sending
     *
     * @param bool $send True (default) to send creation email
     */
    public function setSendmail(bool $send = true): self
    {
        $this->sendmail = $send;
        return $this;
    }

    /**
     * Should we send administrative emails to member?
     */
    public function sendEMail(): bool
    {
        return $this->sendmail;
    }

    /**
     * Set member parents, as they are: check() tells whether the member can be attached to them
     *
     * Parents can change the member, but those who already could not and those given as read only.
     *
     * @param array<int> $ids      Parents identifiers
     * @param array<int> $readonly Those who can only see the member
     *
     * @return $this
     */
    public function setParents(array $ids, array $readonly = []): self
    {
        $current = $this->getParentsLinks();
        $this->parents = [];
        foreach ($ids as $id) {
            $this->parents[(int)$id] = !in_array($id, $readonly, strict: false) && ($current[(int)$id] ?? true);
        }
        $this->parents_set = true;
        return $this;
    }

    /**
     * Set the only parent of the member
     *
     * @param int $id Parent identifier
     *
     * @return $this
     *
     * @deprecated 2.0.0 a member may have several parents, use setParents()
     */
    public function setParent(int $id): self
    {
        return $this->setParents([$id]);
    }

    /**
     * Can a member become one more parent of this one?
     *
     * Only tells whether members are attached on a single level: whoever asks
     * checks who is allowed to link them.
     *
     * @param int $id Identifier of the member who would be a parent
     */
    public function canHaveParent(int $id): bool
    {
        $errors = $this->errors;
        $allowed = $this->canLink($id, parent: true);
        $this->errors = $errors;
        return $allowed;
    }

    /**
     * Attach the member to one more parent, at once
     *
     * For a parent who accepted to be one: rights of the logged in member are
     * not checked, the caller answers for them. Not run in a transaction of its own.
     *
     * @param int  $id       Parent identifier
     * @param bool $can_edit Whether that parent can change the member
     *
     * @return bool false when the member cannot be attached to that parent
     */
    public function addParent(int $id, bool $can_edit): bool
    {
        if (empty($this->id)) {
            return false;
        }
        $this->parents = null;
        $this->parents_set = false;
        if (isset($this->getParentsLinks()[$id])) {
            return true;
        }
        if (!$this->canHaveParent($id)) {
            return false;
        }

        $insert = $this->zdb->insert(self::PARENTS_TABLE);
        $insert->values([
            self::PK        => $this->id,
            'id_parent'     => $id,
            'can_edit'      => $can_edit,
            'creation_date' => date('Y-m-d H:i:s')
        ]);
        $this->zdb->execute($insert);
        $this->parents = null;

        $this->updateModificationDate();
        $this->history->add(_T("Member card updated"), $this->sname);
        return true;
    }

    /**
     * Tell listeners the member has been changed out of store(), as when a parent has been added
     */
    public function notifyEdited(): void
    {
        if ($this->areEventsEnabled()) {
            $this->emitter->dispatch(new GaletteEvent($this->getEventsPrefix() . '.edit', $this));
        }
    }

    /**
     * Get current due status
     */
    public function getDueStatus(): int
    {
        return $this->due_status;
    }

    /**
     * Get prefix for events
     */
    protected function getEventsPrefix(): string
    {
        return 'member';
    }


    /**
     * Get QR codes associated to member
     *
     * @return array<string, QrCode>
     */
    public function getQrCodes(): array
    {

        $qrcodes = [];

        if (!$this->current_login->isAdmin() && !$this->current_login->isStaff() && !$this->current_login->isGroupManager()) {
            //only admin, staff and group managers can get QR codes
            return $qrcodes;
        }

        $qrcodes['vcard'] = new QrCode(
            data: $this->getVCard()->serialize(),
            label: $this->sname,
            url: $this->routeparser->urlFor('memberVCard', ['id' => (string)$this->id]),
            logo_path: GALETTE_ROOT . '/includes/qr-logos/address-card-o.svg'
        );

        if (!empty($this->getEmail()) && $this->canShowField('email_adh')) {
            $qrcodes['email'] = new QrCode(
                data: 'mailto:' . $this->getEmail(),
                label: $this->getEmail(),
                url: 'mailto:' . $this->getEmail(),
                logo_path: GALETTE_ROOT . '/includes/qr-logos/envelope-o.svg'
            );
        }

        if (!empty($this->phone) && $this->canShowField('tel_adh')) {
            $qrcodes['phone'] = new QrCode(
                data: 'tel:' . $this->phone,
                label: $this->phone,
                url: 'tel:' . $this->phone,
                logo_path: GALETTE_ROOT . '/includes/qr-logos/fax.svg'
            );
        }

        if (!empty($this->gsm) && $this->canShowField('gsm_adh')) {
            $qrcodes['gsm'] = new QrCode(
                data: 'tel:' . $this->gsm,
                label: $this->gsm,
                url: 'tel:' . $this->gsm,
                logo_path: GALETTE_ROOT . '/includes/qr-logos/mobile-phone.svg'
            );
        }

        return $qrcodes;
    }

    /**
     * Get member vCard, with the fields current user can see
     */
    public function getVCard(): VCard
    {
        $vcard = new VCard([
            'FN' => $this->sfullname
        ]);

        if (!empty($this->language) && $this->canShowField('pref_lang')) {
            $vcard->add('LANG', $this->language);
        }

        if (!empty($this->nickname) && $this->canShowField('pseudo_adh')) {
            $vcard->add('NICKNAME', $this->nickname);
        }

        if (!empty($this->getEmail()) && $this->canShowField('email_adh')) {
            $vcard->add('EMAIL', $this->getEmail());
        }

        if (!empty($this->phone) && $this->canShowField('tel_adh')) {
            $vcard->add('TEL', $this->phone);
        }

        if (!empty($this->gsm) && $this->canShowField('gsm_adh')) {
            $vcard->add('TEL', $this->gsm, ['TYPE' => 'cell']);
        }

        return $vcard;
    }

    /**
     * Build another member with the same services
     *
     * The container refuses to build a member while building another one,
     * as when loading a parent or children.
     *
     * @param int                $id   Member identifier
     * @param array<string,bool> $deps Dependencies configuration
     */
    private function newMember(int $id, array $deps): self
    {
        return new self(
            zdb: $this->zdb,
            current_login: $this->current_login,
            preferences: $this->preferences,
            history: $this->history,
            emitter: $this->emitter,
            accessControl: $this->accessControl,
            factory: $this->factory,
            i18n: $this->i18n,
            fields_config: $this->fields_config,
            routeparser: $this->routeparser,
            fields: $this->fields,
            args: $id,
            deps: $deps
        );
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Get login dynamic fields are checked against
     */
    private function getDynamicsLogin(): Login
    {
        return $this->current_login;
    }

    /**
     * Get preferences uploaded files are checked against
     */
    private function getDynamicsPreferences(): Preferences
    {
        return $this->preferences;
    }
}
