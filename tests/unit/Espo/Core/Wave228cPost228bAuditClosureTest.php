<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace tests\unit\Espo\Core;

use Espo\Classes\FieldValidators\User\Teams\PositionsValid;
use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Entities\Person;
use Espo\Core\Field\LinkParent;
use Espo\Core\FieldValidation\Validator\Data as ValidationData;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Team;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

class Wave228cPost228bAuditClosureTest extends TestCase
{
    public function testBaseEntityGetValueMapDoesNotExpandPartiallyLoadedLeadOrUserAndHelperSkipsMiddleName(): void
    {
        $em = $this->createMock(EntityManager::class);
        $config = $this->createMock(Config::class);
        $config->method('get')->with('personNameFormat')->willReturn('firstLast');
        $helper = new OrmHelper($config);

        // 1. Partially-loaded nameless User (e.g., select(['id', 'name'])): getValueMap() must NOT trigger Loader
        //    and must NEVER leak password, apiKey, secretKey, token, etc.
        $userLoaderCalls = 0;
        $userLoader = $this->createMock(Loader::class);
        $userLoader->method('load')->willReturnCallback(
            static function (BaseEntity $e) use (&$userLoaderCalls): void {
                $userLoaderCalls++;
                $e->setMultiple([
                    'userName' => 'api_svc',
                    'password' => '$2y$10$secrethash',
                    'apiKey' => 'secret-api-key',
                    'secretKey' => 'secret-hmac-key',
                    'token' => 'secret-token',
                ]);
                $e->setAsFetched();
            }
        );

        $userDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'middleName' => ['type' => Entity::VARCHAR],
                'userName' => ['type' => Entity::VARCHAR],
                'password' => ['type' => Entity::VARCHAR],
                'apiKey' => ['type' => Entity::VARCHAR],
                'secretKey' => ['type' => Entity::VARCHAR],
                'token' => ['type' => Entity::VARCHAR],
            ],
        ];
        $user = new User(User::ENTITY_TYPE, $userDefs, $em, $helper, null, null, $userLoader);
        $user->setMultiple(['id' => 'u-partial-1', 'firstName' => null, 'lastName' => null]);
        $user->setAsFetched();
        $user->setAsPartiallyLoaded();

        $userMap = $user->getValueMap();

        $this->assertSame(0, $userLoaderCalls, 'Audit #1: BaseEntity::getValueMap() must not trigger RDBLoader on partially-loaded nameless User.');
        $this->assertTrue($user->isPartiallyLoaded(), 'Audit #1: BaseEntity::getValueMap() must keep isPartiallyLoaded=true.');
        $this->assertFalse(property_exists($userMap, 'password'), 'Audit #1: password must not leak in partial User getValueMap().');
        $this->assertFalse(property_exists($userMap, 'apiKey'), 'Audit #1: apiKey must not leak in partial User getValueMap().');
        $this->assertFalse(property_exists($userMap, 'secretKey'), 'Audit #1: secretKey must not leak in partial User getValueMap().');
        $this->assertFalse(property_exists($userMap, 'token'), 'Audit #1: token must not leak in partial User getValueMap().');

        // 2. Partially-loaded company-only Lead (select=firstName,lastName): getValueMap() must NOT expand to description/etc.
        $leadLoaderCalls = 0;
        $leadLoader = $this->createMock(Loader::class);
        $leadLoader->method('load')->willReturnCallback(
            static function (BaseEntity $e) use (&$leadLoaderCalls): void {
                $leadLoaderCalls++;
                $e->setMultiple([
                    'accountName' => 'Acme Corp',
                    'description' => 'Private internal notes',
                ]);
                $e->setAsFetched();
            }
        );

        $leadDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'middleName' => ['type' => Entity::VARCHAR],
                'accountName' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'description' => ['type' => Entity::TEXT],
            ],
        ];
        $lead = new Lead(Lead::ENTITY_TYPE, $leadDefs, $em, $helper, null, null, $leadLoader);
        $lead->setMultiple(['id' => 'lead-partial-1', 'firstName' => null, 'lastName' => null]);
        $lead->setAsFetched();
        $lead->setAsPartiallyLoaded();

        $leadMap = $lead->getValueMap();

        $this->assertSame(0, $leadLoaderCalls, 'Audit #1: BaseEntity::getValueMap() must not trigger RDBLoader on partially-loaded nameless Lead.');
        $this->assertTrue($lead->isPartiallyLoaded());
        $this->assertFalse(property_exists($leadMap, 'description'), 'Audit #1: Unselected Lead.description must not leak in getValueMap().');

        // Positive control: when accountName IS loaded (e.g., ?select=name), fallback name still works without RDBLoader!
        $leadWithAccount = new Lead(Lead::ENTITY_TYPE, $leadDefs, $em, $helper, null, null, $leadLoader);
        $leadWithAccount->setMultiple([
            'id' => 'lead-partial-2',
            'firstName' => null,
            'lastName' => null,
            'accountName' => 'Acme Corp',
        ]);
        $leadWithAccount->setAsFetched();
        $leadWithAccount->setAsPartiallyLoaded();

        $leadWithAccountMap = $leadWithAccount->getValueMap();
        $this->assertSame(0, $leadLoaderCalls);
        $this->assertSame('Acme Corp', $leadWithAccountMap->name ?? null);
        $this->assertFalse(property_exists($leadWithAccountMap, 'description'));

        // 3. Helper::formatPersonName() under firstLast must NOT read middleName and trigger RDBLoader!
        $personLoaderCalls = 0;
        $personLoader = $this->createMock(Loader::class);
        $personLoader->method('load')->willReturnCallback(
            static function () use (&$personLoaderCalls): void {
                $personLoaderCalls++;
            }
        );
        $person = new Person('Contact', $leadDefs, $em, $helper, null, null, $personLoader);
        $person->setMultiple(['id' => 'c-partial-1', 'firstName' => 'Alice', 'lastName' => 'Smith']);
        $person->setAsFetched();
        $person->setAsPartiallyLoaded();

        $person->set('firstName', 'Alicia');

        $this->assertSame(0, $personLoaderCalls, 'Audit #1: formatPersonName() under firstLast must not read middleName and trigger RDBLoader.');
        $this->assertTrue($person->isPartiallyLoaded());
        $this->assertSame('Alicia Smith', $person->get('name'));
    }

    public function testInvitationsOmitsEmailParentWhenInviteeCannotReadEvent(): void
    {
        $em = $this->createMock(EntityManager::class);
        $emailSender = $this->createMock(EmailSender::class);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(ApplicationConfig::class);
        $dateTime = $this->createMock(DateTimeUtil::class);
        $language = $this->createMock(Language::class);
        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);

        $appConfig->method('getSiteUrl')->willReturn('https://crm.example.test');
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $templateFileManager->method('getTemplate')->willReturn('Template');
        $language->method('translateLabel')->willReturn('Meeting');

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('Rendered');
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $capturedEmails = [];
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->method('withAttachments')->willReturnSelf();
        $mailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$capturedEmails): void {
                $capturedEmails[] = $email;
            }
        );
        $emailSender->method('create')->willReturn($mailSender);

        /** @var array<int, ?LinkParent> $capturedParents */
        $capturedParents = [];
        $makeEmailMock = function () use (&$capturedParents): Email {
            $idx = count($capturedParents);
            $capturedParents[$idx] = null;
            $email = $this->createMock(Email::class);
            $email->method('addToAddress')->willReturnSelf();
            $email->method('setSubject')->willReturnSelf();
            $email->method('setBody')->willReturnSelf();
            $email->method('setIsHtml')->willReturnSelf();
            $email->method('setParent')->willReturnCallback(
                static function (?LinkParent $parent) use ($email, &$capturedParents, $idx): Email {
                    $capturedParents[$idx] = $parent;

                    return $email;
                }
            );

            return $email;
        };

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback($makeEmailMock);

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getNew')->willReturnCallback(function (): Attachment {
            $att = $this->createMock(Attachment::class);
            $att->method('setName')->willReturnSelf();
            $att->method('setType')->willReturnSelf();
            $att->method('setContents')->willReturnSelf();

            return $att;
        });

        $uidRepo = $this->createMock(RDBRepository::class);
        $uidRepo->method('getNew')->willReturnCallback(function (): UniqueId {
            $uid = $this->createMock(UniqueId::class);
            $uid->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'name' ? 'uid-1' : null);

            return $uid;
        });

        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): RDBRepository => match ($class) {
                Email::class => $emailRepo,
                Attachment::class => $attRepo,
                UniqueId::class => $uidRepo,
                default => $emailRepo,
            }
        );
        $em->method('getEntityById')->willReturn(null);

        $meeting = new Meeting(
            Meeting::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'dateStart' => ['type' => Entity::DATETIME],
                    'dateEnd' => ['type' => Entity::DATETIME],
                    'uid' => ['type' => Entity::VARCHAR],
                ],
            ],
            $em,
        );
        $meeting->setMultiple([
            'id' => 'secret-meeting-id-999',
            'name' => 'Secret Acquisition',
            'dateStart' => '2026-12-22 10:00:00',
            'dateEnd' => '2026-12-22 11:00:00',
            'uid' => 'secret-ics-uid',
        ]);
        $meeting->setAsFetched();

        $helper = new OrmHelper($config);
        $makeUser = function (string $id, string $email) use ($em, $helper): User {
            $u = new User(
                User::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'isActive' => ['type' => Entity::BOOL],
                        'emailAddress' => ['type' => Entity::VARCHAR],
                    ],
                ],
                $em,
                $helper,
            );
            $u->setMultiple([
                'id' => $id,
                'type' => User::TYPE_REGULAR,
                'isActive' => true,
                'emailAddress' => $email,
            ]);
            $u->setAsFetched();

            return $u;
        };

        $unreadableUser = $makeUser('u-no-read', 'noread@example.test');
        $readableUser = $makeUser('u-can-read', 'canread@example.test');

        $aclDeny = $this->createMock(Acl::class);
        $aclDeny->method('checkEntityRead')->willReturn(false);

        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkEntityRead')->willReturn(true);
        $aclAllow->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllow->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->willReturnCallback(
            static fn (User $u): Acl => $u->getId() === 'u-can-read' ? $aclAllow : $aclDeny
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclManager);

        $factory = $this->createMock(InjectableFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (string $class): object => $class === UserAclManagerProvider::class ? $aclProvider : new stdClass()
        );

        $invitations = new Invitations(
            $em,
            null,
            $emailSender,
            $language,
            $templateFileManager,
            $htmlizerFactory,
            $appConfig,
            $dateTime,
        );
        $invitations->setInjectableFactory($factory);

        // 1. Unreadable User invitee -> outbound Email MUST NOT set parent (prevents Message-ID leaking secret-meeting-id-999).
        $invitations->sendInvitation($meeting, $unreadableUser, 'users');
        $this->assertCount(1, $capturedEmails);
        $this->assertNull(
            $capturedParents[0],
            'Audit #2: Invitations must not set Email.parent when invitee cannot read the event (leaks ID in Message-ID).'
        );

        // 2. Positive control: readable User invitee STILL sets Email.parent to the Meeting.
        $invitations->sendInvitation($meeting, $readableUser, 'users');
        $this->assertCount(2, $capturedEmails);
        $this->assertNotNull($capturedParents[1]);
        $this->assertSame('secret-meeting-id-999', $capturedParents[1]->getId());
    }

    public function testPositionsValidPreservesUnchangedLegacyRoleWithoutPreloadedTeams(): void
    {
        $teamA = $this->createMock(Team::class);
        $teamA->method('getId')->willReturn('team-a');
        $teamA->method('getPositionList')->willReturn(['Sales']);
        $teamA->method('get')->willReturnCallback(
            static fn (string $k): mixed => $k === 'userRole' ? 'LegacyDirector' : null
        );

        $teamB = $this->createMock(Team::class);
        $teamB->method('getId')->willReturn('team-b');
        $teamB->method('getPositionList')->willReturn(['Manager']);

        $teamSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamSelectBuilder->method('find')->willReturn(new EntityCollection([$teamA, $teamB], Team::ENTITY_TYPE));
        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('where')->willReturn($teamSelectBuilder);

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('find')->willReturn(new EntityCollection([$teamA], Team::ENTITY_TYPE));
        $userRelation = $this->createMock(RDBRelation::class);
        $userRelation->method('select')->willReturn($relSelectBuilder);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturn($userRelation);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): RDBRepository => $class === User::class ? $userRepo : $teamRepo
        );

        $makeFreshUser = function (stdClass $teamsColumns): User {
            $u = $this->createMock(User::class);
            $u->method('isNew')->willReturn(false);
            $u->method('hasId')->willReturn(true);
            $u->method('getId')->willReturn('u-existing-1');
            $u->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'teamsColumns');
            $u->method('get')->willReturnCallback(
                static fn (string $a): mixed => $a === 'teamsColumns' ? $teamsColumns : null
            );
            // teamsIds / teamsColumns were NOT preloaded into fetchedValuesContainer!
            $u->method('hasFetched')->willReturn(false);
            $u->method('getFetched')->willReturn(null);
            // Must never mutate the entity!
            $u->expects($this->never())->method('set');
            $u->expects($this->never())->method('setFetched');

            return $u;
        };

        $validator = new PositionsValid($em);
        $vData = new ValidationData(new stdClass());

        // 1. Existing user preserving unchanged legacy role on team-a while adding valid role on team-b -> MUST PASS (null).
        $resOk = $validator->validate(
            $makeFreshUser((object) [
                'team-a' => (object) ['role' => 'LegacyDirector'],
                'team-b' => (object) ['role' => 'Manager'],
            ]),
            'teams',
            $vData
        );
        $this->assertNull(
            $resOk,
            'Audit #3: PositionsValid must preserve unchanged legacy role from DB when teamsIds/teamsColumns were not preloaded.'
        );

        // 2. Changing team-a role to a different unlisted value -> MUST FAIL.
        $resBadChange = $validator->validate(
            $makeFreshUser((object) [
                'team-a' => (object) ['role' => 'InjectedCEO'],
            ]),
            'teams',
            $vData
        );
        $this->assertNotNull($resBadChange, 'Audit #3: Changing role to a different unlisted value must still fail.');

        // 3. Using LegacyDirector on non-member team-b -> MUST FAIL.
        $resBadTeam = $validator->validate(
            $makeFreshUser((object) [
                'team-b' => (object) ['role' => 'LegacyDirector'],
            ]),
            'teams',
            $vData
        );
        $this->assertNotNull($resBadTeam, 'Audit #3: Unlisted role on a team the user does not belong to must still fail.');
    }

    public function testInvitationsGetIcsContentsPreservesTwoArgProtectedLspSignature(): void
    {
        $rm = new ReflectionMethod(Invitations::class, 'getIcsContents');

        $this->assertTrue($rm->isProtected(), 'Audit #4: Invitations::getIcsContents() must remain protected.');
        $this->assertSame(
            2,
            $rm->getNumberOfParameters(),
            'Audit #4: Invitations::getIcsContents() must preserve its 10.1.4 2-parameter protected signature for PHP 8.4 LSP.'
        );

        // Verify a subclass overriding the exact 10.1.4 2-arg signature compiles cleanly under PHP 8.4.
        $subclassCode = 'return new class extends \\Espo\\Modules\\Crm\\Business\\Event\\Invitations { ' .
            'public function __construct() {} ' .
            'protected function getIcsContents(\\Espo\\ORM\\Entity $entity, string $type): string { return ""; } ' .
            '};';
        $instance = eval($subclassCode);
        $this->assertInstanceOf(Invitations::class, $instance);
    }
}
