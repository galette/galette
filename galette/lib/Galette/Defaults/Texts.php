<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Defaults;

/**
 * Default email texts
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Texts
{
    /**
     * Get definitions
     *
     * Texts are translated in current language at call time, but every row
     * is tagged en_US; use Entity\Texts::getDefaultTexts() for rows of a given language.
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string}>
     */
    public static function get(): array
    {
        return [
            [
                'tref'      => 'sub',
                'tsubject'  => _T('[{ASSO_NAME}] Your identifiers'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "You've just been registered on the members management system of {ASSO_NAME}.\n\n"
                    . "It is now possible to follow in real time the state of your membership and to update your preferences from the web interface.\n\n"
                    . "Please login at this address to set your new password :\n"
                    . "{CHG_PWD_URI}\n\n"
                    . "Username: {LOGIN}\n"
                    . "The above link will be valid until {LINK_VALIDITY}.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('New user registration')
            ],

            [
                'tref'      => 'pwd',
                'tsubject'  => _T('[{ASSO_NAME}] Your identifiers'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Someone (probably you) asked to recover your password.\n\n"
                    . "Please login at this address to set your new password :\n"
                    . "{CHG_PWD_URI}\n\n"
                    . "Username: {LOGIN}\n"
                    . "The above link will be valid until {LINK_VALIDITY}.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Lost password email')
            ],

            [
                'tref'      => 'contrib',
                'tsubject'  => _T('[{ASSO_NAME}] Your contribution'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Your contribution has successfully been taken into account by {ASSO_NAME}.\n\n"
                    . "It is valid until {DEADLINE}.\n\n"
                    . "You can now login and browse or modify your personal data using your galette identifiers at this address:\n"
                    . "{LOGIN_URI}.\n\n"
                    . "{CONTRIB_INFO}\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Receipt send for new contribution')
            ],

            [
                'tref'      => 'newadh',
                'tsubject'  => _T('[{ASSO_NAME}] New registration from {NAME_ADH}'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello dear Administrator,\n\n"
                    . "A new member has been registered with the following information:\n"
                    . "* Name: {NAME_ADH}\n"
                    . "* Login: {LOGIN}\n"
                    . "* E-mail: {MAIL_ADH}\n\n"
                    . "Yours sincerely,\n"
                    . "Galette"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('New user registration (sent to admin)')
            ],

            [
                'tref'      => 'newcont',
                'tsubject'  => _T('[{ASSO_NAME}] New contribution for {NAME_ADH}'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello dear Administrator,\n\n"
                    . "A contribution from {NAME_ADH} has been registered (new deadline: {DEADLINE})\n"
                    . "{CONTRIB_INFO}\n\n"
                    . "Yours sincerely,\n"
                    . "Galette"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('New contribution (sent to admin)')
            ],

            [
                'tref'      => 'newselfadh',
                'tsubject'  => _T('[{ASSO_NAME}] New self registration from {NAME_ADH}'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello dear Administrator,\n\n"
                    . "A new member has self registered on line with the following information:\n"
                    . "* Name: {NAME_ADH}\n"
                    . "* Login: {LOGIN}\n"
                    . "* E-mail: {MAIL_ADH}\n\n"
                    . "Yours sincerely,\n"
                    . "Galette"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('New self registration (sent to admin)')
            ],

            [
                'tref'      => 'accountedited',
                'tsubject'  => _T('[{ASSO_NAME}] Your account has been modified'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello!\n\n"
                    . "Your account on {ASSO_NAME} (with the login '{LOGIN}') has been modified by an administrator or a staff member.\n\n"
                    . "You can log into {LOGIN_URI} to review modifications and/or change it.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Informs user that his account has been modified')
            ],

            [
                'tref'      => 'impendingduedate',
                'tsubject'  => _T('[{ASSO_NAME}] Your membership is about to expire'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Your {ASSO_NAME} membership is about to expire in {DAYS_REMAINING} days.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Impending due date')
            ],

            [
                'tref'      => 'lateduedate',
                'tsubject'  => _T('[{ASSO_NAME}] Your membership has expired'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Your {ASSO_NAME} membership has expired for {DAYS_EXPIRED} days.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Late due date')
            ],

            [
                'tref'      => 'donation',
                'tsubject'  => _T('[{ASSO_NAME}] Your donation'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Your donation to {ASSO_NAME} has successfully been stored.\n\n"
                    . "{CONTRIB_INFO}\n\n"
                    . "Thank you!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Receipt send for new donations')
            ],

            [
                'tref'      => 'newdonation',
                'tsubject'  => _T('[{ASSO_NAME}] New donation for {NAME_ADH}'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello dear Administrator,\n\n"
                    . "A donation from {NAME_ADH} has been registered\n"
                    . "{CONTRIB_INFO}\n\n"
                    . "Yours sincerely,\n"
                    . "Galette"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('New donation (sent to admin)')
            ],

            [
                'tref'      => 'admaccountedited',
                'tsubject'  => _T('[{ASSO_NAME}] Account {NAME_ADH} has been modified'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello!\n\n"
                    . "{NAME_ADH} has modified his/her account.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Informs admin a member edit his information')
            ],

            [
                'tref'      => 'pwddisabled',
                'tsubject'  => _T('[{ASSO_NAME}] Account {NAME_ADH} is inactive'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello!\n\n"
                    . "A password recovery request has been made on your account on {ASSO_NAME}, but it is currently inactive and therefore cannot be processed.\n\n"
                    . "Please contact an administrator or a staff member if you think this is a mistake.\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Lost password email (disabled)')
            ],

            [
                'tref'      => 'emailcheck',
                'tsubject'  => _T('[{ASSO_NAME}] Confirm your email address'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Enter this code in {ASSO_NAME} to confirm this email address for the account {NAME_ADH}:\n\n"
                    . "{EMAIL_CODE}\n\n"
                    . "It will be valid until {CODE_VALIDITY}.\n\n"
                    . "If you did not ask for it, ignore this email and do not give this code to anyone.\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Code to confirm an email address')
            ],

            [
                'tref'      => 'parentinvite',
                'tsubject'  => _T('[{ASSO_NAME}] {INVITER_NAME} invites you to follow a member card'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "{INVITER_NAME} invites you to become a parent of {CHILD_NAME} on {ASSO_NAME}.\n\n"
                    . "Log in, then open \"My family\" to accept or refuse this invitation:\n"
                    . "{LOGIN_URI}\n\n"
                    . "Without an answer, it will expire on {INVITATION_VALIDITY}.\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Invitation to become a parent of a member')
            ],

            [
                'tref'      => 'emailsubscribe',
                'tsubject'  => _T('[{ASSO_NAME}] Confirm your email address'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Enter this code to confirm this email address and go on with your registration on {ASSO_NAME}:\n\n"
                    . "{EMAIL_CODE}\n\n"
                    . "It will be valid until {CODE_VALIDITY}.\n\n"
                    . "If you did not ask for it, ignore this email and do not give this code to anyone.\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Code to confirm the email address of a visitor who registers')
            ],

            [
                'tref'      => 'emailknown',
                'tsubject'  => _T('[{ASSO_NAME}] You already have an account'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "Someone asked to register on {ASSO_NAME} with this email address, but it already has an account. Its username is {LOGIN}.\n\n"
                    . "You can log in at this address, or ask for a new password there if you have lost yours:\n"
                    . "{LOGIN_URI}\n\n"
                    . "If you did not ask for it, ignore this email: nothing has changed.\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Registration with the email address of a member')
            ],

            [
                'tref'      => 'emailchanged',
                'tsubject'  => _T('[{ASSO_NAME}] Your email address has been changed'),
                //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                'tbody'     => _T(
                    "Hello,\n\n"
                    . "The email address of the account {NAME_ADH} on {ASSO_NAME} has been changed, or removed. This address is no longer used.\n\n"
                    . "If you did not expect this change, please contact {ASSO_NAME} quickly.\n\n"
                    . "(this email was sent automatically)"
                ),
                'tlang'     => 'en_US',
                'tcomment'  => _T('Tells the former address it has been replaced')
            ],
        ];
    }
}
