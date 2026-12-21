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

use Espo\Classes\FieldValidators\User\DefaultTeam\IsUserTeam;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\Validator\Data as ValidationData;
use Espo\Core\HookManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\Converter\Params as ConverterParams;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\ForeignAccessControlProvider;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverterFactory;
use Espo\Core\Select\Where\ItemGeneralConverter;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Client\ActionRenderer\Params as ActionRendererParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\EntryPoints\EventConfirmation;
use Espo\Modules\Crm\Tools\Activities\ComposeEmailService;
use Espo\Modules\Crm\Tools\Case\Service as CaseService;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as OpportunityReportUtil;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader as OrmDataLoader;
use Espo\ORM\DataLoader\RDBLoader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\User\Api\PutTeamUserPosition;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Wave #228b TDD tests closing all findings from Post-228 Audit `96dfd500` (#1-#5),
 * QA Wave #227d red-team (`W227D-01..06`), and QA Wave #228 red-team (`W228-01..05`).
 */
class Wave228bAuditAndQaClosureTest extends TestCase
{
    private function setMockEntityType(BaseEntity $entity, string $entityType): void
    {
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($entity, $entityType);
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer, Defs, EntityManager}
     */
    private function createSelectOrm(?string $pdoDriver = null): array
    {
        $rawMetadata = [
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'contactTags' => ['type' => AttributeType::FOREIGN, 'relation' => 'contacts', 'foreign' => 'tags'],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'contactTags' => ['type' => AttributeType::FOREIGN, 'relation' => 'contacts', 'foreign' => 'tags'],
                ],
                'relations' => [
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'relationName' => 'accountContact',
                        'midKeys' => ['accountId', 'contactId'],
                    ],
                    'tasks' => [
                        'type' => RelationType::HAS_MANY,
                        'entity' => 'Task',
                        'key' => 'id',
                        'foreignKey' => 'accountId',
                    ],
                ],
            ],
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountTags' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'tags'],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountTags' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'tags'],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [
                    'account' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'Task' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'tags' => ['type' => AttributeType::JSON_ARRAY, 'storeArrayValues' => true],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'ArrayValue' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'attribute' => ['type' => AttributeType::VARCHAR],
                    'value' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'attribute' => ['type' => AttributeType::VARCHAR],
                    'value' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Document' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'fileId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'fileId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [
                    'file' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => Attachment::ENTITY_TYPE,
                        'key' => 'fileId',
                        'foreignKey' => 'id',
                    ],
                    'extraFiles' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Attachment::ENTITY_TYPE,
                        'relationName' => 'documentAttachment',
                        'midKeys' => ['documentId', 'attachmentId'],
                    ],
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'amount' => ['type' => AttributeType::FLOAT],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'amount' => ['type' => AttributeType::FLOAT],
                ],
                'relations' => [],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMetadata);
        $ormMeta = new OrmMetadata($provider);
        $ormDefs = new Defs(new DefsData($ormMeta));

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "\\'", $v) . "'"
        );
        if ($pdoDriver !== null) {
            $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($pdoDriver);
        }

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getMetadata')->willReturn($ormMeta);
        if ($pdoDriver !== null) {
            $em->method('getPDO')->willReturn($pdo);
        }

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $rawMetadata[$type] ?? ['attributes' => [], 'fields' => [], 'relations' => []], $em)
        );
        $em->method('getNewEntity')->willReturnCallback(static fn (string $t): Entity => $entityFactory->create($t));

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMeta),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMeta),
            $ormDefs,
            $em,
        ];
    }

    private function createMockUser(
        string $id,
        bool $isAdmin = false,
        bool $isPortal = false,
        bool $isSuperAdmin = false,
        bool $isActive = true,
        bool $isFetched = true,
        bool $hasType = true,
    ): User {
        $user = $this->createMock(User::class);
        $this->setMockEntityType($user, User::ENTITY_TYPE);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isFetched')->willReturn($isFetched);
        $user->method('isActive')->willReturn($isActive);
        $user->method('has')->willReturnCallback(static fn (string $a): bool => $a === User::FIELD_TYPE && $hasType);
        $user->method('isSystem')->willReturn(false);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);

        return $user;
    }

    public function testAudit1AndW22801To04InvitationsUniqueIdPortalIcsLogAndEventConfirmationAcl(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $this->setMockEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('meet-secret-id');
        $meeting->method('getUid')->willReturn('secret-ical-uid-999');
        $meeting->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'name' => 'Secret Board Deal',
            'description' => 'INTERNAL_ONLY_MEMO',
            'dateStart' => '2030-08-01 09:00:00',
            'dateEnd' => '2030-08-01 10:00:00',
            'status' => Meeting::STATUS_PLANNED,
            default => null,
        });

        /** @var list<UniqueId> $savedUids */
        $savedUids = [];
        /** @var list<array<string, mixed>> $capturedTemplateData */
        $capturedTemplateData = [];
        /** @var list<string> $capturedIcs */
        $capturedIcs = [];

        $makeInvitations = function (?Acl $acl, bool $attachFactory = true, ?Log $log = null) use (
            &$savedUids,
            &$capturedTemplateData,
            &$capturedIcs
        ): Invitations {
            $savedUids = [];
            $capturedTemplateData = [];
            $capturedIcs = [];

            $uidRepo = $this->createMock(RDBRepository::class);
            $uidRepo->method('getNew')->willReturnCallback(function (): UniqueId {
                $storedData = new stdClass();
                $uidName = '';
                $uidMock = $this->createMock(UniqueId::class);
                $uidMock->method('setData')->willReturnCallback(static function (mixed $d) use (&$storedData, $uidMock): UniqueId {
                    $storedData = is_array($d) ? (object) $d : $d;

                    return $uidMock;
                });
                $uidMock->method('getData')->willReturnCallback(static function () use (&$storedData): mixed {
                    return $storedData;
                });
                $uidMock->method('setTarget')->willReturnSelf();
                $uidMock->method('setTerminateAt')->willReturnSelf();
                $uidMock->method('set')->willReturnCallback(static function (mixed $k, mixed $v = null) use (&$uidName, $uidMock): UniqueId {
                    if ($k === 'name' && is_string($v)) {
                        $uidName = $v;
                    }

                    return $uidMock;
                });
                $uidMock->method('getIdValue')->willReturnCallback(static function () use (&$uidName): string {
                    return $uidName;
                });

                return $uidMock;
            });
            $emailRepo = $this->createMock(RDBRepository::class);
            $emailRepo->method('getNew')->willReturnCallback(function (): Email {
                $emailMock = $this->createMock(Email::class);
                $emailMock->method('addToAddress')->willReturnSelf();
                $emailMock->method('setSubject')->willReturnSelf();
                $emailMock->method('setBody')->willReturnSelf();
                $emailMock->method('setIsHtml')->willReturnSelf();
                $emailMock->method('setParent')->willReturnSelf();

                return $emailMock;
            });
            $attRepo = $this->createMock(RDBRepository::class);
            $attRepo->method('getNew')->willReturnCallback(static fn (): Attachment => new Attachment(Attachment::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'contents' => ['type' => AttributeType::TEXT],
                ],
            ]));
            $prefRepo = $this->createMock(RDBRepository::class);
            $prefRepo->method('getById')->willReturn(null);

            $emptyRel = $this->createMock(RDBRelation::class);
            $emptyRel->method('findOne')->willReturn(null);
            $emptyRel->method('find')->willReturn(new EntityCollection([]));

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getRDBRepositoryByClass')->willReturnCallback(
                static fn (string $c): RDBRepository => match ($c) {
                    UniqueId::class => $uidRepo,
                    Email::class => $emailRepo,
                    Attachment::class => $attRepo,
                    default => $emailRepo,
                }
            );
            $em->method('getRepositoryByClass')->with(Preferences::class)->willReturn($prefRepo);
            $em->method('getRelation')->willReturn($emptyRel);
            $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedUids): void {
                if ($e instanceof UniqueId) {
                    $e->set('name', 'generated-uid-' . (count($savedUids) + 1));
                    $savedUids[] = $e;
                }
            });

            $mailSender = $this->createMock(MailSender::class);
            $mailSender->method('withoutInlineAttachments')->willReturnSelf();
            $mailSender->method('withAttachments')->willReturnCallback(
                static function (array $containers) use (&$capturedIcs, $mailSender): MailSender {
                    foreach ($containers as $c) {
                        if ($c instanceof AttachmentContainer) {
                            $capturedIcs[] = (string) $c->attachment->get('contents');
                        }
                    }

                    return $mailSender;
                }
            );
            $emailSender = $this->createMock(EmailSender::class);
            $emailSender->method('create')->willReturn($mailSender);

            $language = $this->createMock(Language::class);
            $language->method('translateLabel')->willReturnArgument(0);

            $tplMgr = $this->createMock(TemplateFileManager::class);
            $tplMgr->method('getTemplate')->willReturn('tpl');

            $htmlizer = $this->createMock(Htmlizer::class);
            $htmlizer->method('render')->willReturnCallback(
                static function (?Entity $e, string $tpl, ?array $data) use (&$capturedTemplateData): string {
                    if ($data !== null) {
                        $capturedTemplateData[] = $data;
                    }

                    return 'rendered';
                }
            );
            $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
            $htmlizerFactory->method('createForUser')->willReturn($htmlizer);
            $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);

            $appConfig = $this->createMock(ApplicationConfig::class);
            $appConfig->method('getSiteUrl')->willReturn('https://crm.example');
            $appConfig->method('getTimeZone')->willReturn('UTC');
            $appConfig->method('getLanguage')->willReturn('en_US');
            $appConfig->method('getTimeFormat')->willReturn('HH:mm');

            $dtUtil = $this->createMock(DateTimeUtil::class);
            $dtUtil->method('convertSystemDateTime')->willReturn('09:00, Aug 1, 2030');

            $invitations = new Invitations($em, null, $emailSender, $language, $tplMgr, $htmlizerFactory, $appConfig, $dtUtil);

            if ($attachFactory && $acl !== null) {
                $aclManager = $acl instanceof PortalAcl
                    ? $this->createMock(PortalAclManager::class)
                    : $this->createMock(AclManager::class);
                $aclManager->method('createUserAcl')->willReturn($acl);

                $uamp = $this->createMock(UserAclManagerProvider::class);
                $uamp->method('get')->willReturn($aclManager);

                $factory = $this->createMock(InjectableFactory::class);
                $factory->method('create')->with(UserAclManagerProvider::class)->willReturn($uamp);
                $invitations->setInjectableFactory($factory);
            }

            if ($log !== null && method_exists($invitations, 'setLog')) {
                $invitations->setLog($log);
            }

            return $invitations;
        };

        // 1a. Audit #1 / W228-01: User invitee WITHOUT Meeting READ access MUST NOT create UniqueId,
        //     MUST NOT inject RSVP links, and MUST NOT leak real Meeting UID/ID in .ics!
        $noReadAcl = $this->createMock(Acl::class);
        $noReadAcl->method('checkEntityRead')->willReturn(false);

        $deniedUser = $this->createMockUser('u-denied');
        $deniedUser->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'emailAddress' ? 'denied@example.com' : 'Denied User');

        $makeInvitations($noReadAcl)->sendInvitation($meeting, $deniedUser, Meeting::LINK_USERS);
        $this->assertCount(0, $savedUids, 'Audit #1 / W228-01: Must NOT create UniqueId for User who cannot read Meeting.');
        $this->assertArrayNotHasKey('acceptLink', $capturedTemplateData[0] ?? [], 'Audit #1 / W228-01: Must NOT inject acceptLink for unreadable Meeting.');
        $this->assertStringNotContainsString('secret-ical-uid-999', $capturedIcs[0] ?? '', 'Audit #1: Must NOT leak real Meeting UID in .ics when unreadable.');
        $this->assertStringNotContainsString('meet-secret-id', $capturedIcs[0] ?? '', 'Audit #1: Must NOT leak real Meeting ID in .ics when unreadable.');

        // 1b. W228-01: Invitee WITHOUT emailAddress MUST NOT save an orphan UniqueId!
        $noEmailUser = $this->createMockUser('u-no-email');
        $noEmailUser->method('get')->willReturn(null);
        $fullAcl = $this->createMock(Acl::class);
        $fullAcl->method('checkEntityRead')->willReturn(true);
        $fullAcl->method('checkField')->willReturn(true);
        $fullAcl->method('checkLink')->willReturn(false);
        $fullAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $fullAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $fullAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $makeInvitations($fullAcl)->sendInvitation($meeting, $noEmailUser, Meeting::LINK_USERS);
        $this->assertCount(0, $savedUids, 'W228-01: Missing emailAddress must return BEFORE creating UniqueId.');

        // 1c. W228-01: User WITH Meeting READ but dateStart read=no MUST NOT persist dateStart in UniqueId payload!
        $noDateStartAcl = $this->createMock(Acl::class);
        $noDateStartAcl->method('checkEntityRead')->willReturn(true);
        $noDateStartAcl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Meeting::ENTITY_TYPE && $f === 'dateStart')
        );
        $noDateStartAcl->method('checkLink')->willReturn(false);
        $noDateStartAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $noDateStartAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $noDateStartAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $makeInvitations($noDateStartAcl)->sendInvitation($meeting, $deniedUser, Meeting::LINK_USERS);
        $this->assertCount(1, $savedUids);
        $this->assertNull($savedUids[0]->getData()->dateStart ?? null, 'W228-01: UniqueId must omit dateStart when Meeting.dateStart read=no.');

        // 1d. W228-03: Portal User with Meeting read=all MUST NOT receive internal DESCRIPTION in .ics!
        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkEntityRead')->willReturn(true);
        $portalAcl->method('checkField')->willReturn(true);
        $portalAcl->method('checkLink')->willReturn(false);
        $portalAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $portalAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $portalAcl->method('getScopeForbiddenLinkList')->willReturn([]);

        $portalUser = $this->createMockUser('u-portal', isPortal: true);
        $portalUser->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'emailAddress' ? 'portal@example.com' : 'Portal User');
        $makeInvitations($portalAcl)->sendInvitation($meeting, $portalUser, Meeting::LINK_USERS);
        $this->assertStringNotContainsString('INTERNAL_ONLY_MEMO', $capturedIcs[0] ?? '', 'W228-03: Portal User .ics must redact internal description (matching body.tpl).');

        // 1e. W228-04: 8-arg Invitations without setInjectableFactory logs a warning when failing closed on User invitee!
        $warnings = [];
        $log = $this->createMock(Log::class);
        $log->method('warning')->willReturnCallback(static function (string $msg) use (&$warnings): void {
            $warnings[] = $msg;
        });
        $makeInvitations(null, attachFactory: false, log: $log)->sendInvitation($meeting, $deniedUser, Meeting::LINK_USERS);
        $this->assertNotEmpty($warnings, 'W228-04: Invitations without InjectableFactory must log a warning when failing closed on User ACL.');

        // 1f. R1 #1: Deactivated (internal & portal) and unfetched Users MUST fail closed in Invitations
        //     (no UniqueId created, opaque .ics UID, redacted content, no 500)!
        foreach (
            [
                'deactivated internal' => $this->createMockUser('u-inactive', isActive: false),
                'deactivated portal' => $this->createMockUser('u-portal-inactive', isPortal: true, isActive: false),
                'unfetched user' => $this->createMockUser('u-unfetched', isFetched: false),
                'missing type user' => $this->createMockUser('u-notype', hasType: false),
            ] as $label => $blockedUser
        ) {
            $blockedUser->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'emailAddress' ? 'blocked@example.com' : 'Blocked User');
            $makeInvitations($blockedUser->isPortal() ? $portalAcl : $fullAcl)->sendInvitation($meeting, $blockedUser, Meeting::LINK_USERS);
            $this->assertCount(0, $savedUids, "R1 #1: Invitations must NOT create UniqueId for {$label}.");
            $this->assertStringNotContainsString('Secret Board Deal', $capturedIcs[0] ?? '', "R1 #1: Invitations must redact .ics for {$label}.");
            $this->assertStringNotContainsString('secret-ical-uid-999', $capturedIcs[0] ?? '', "R1 #1: Invitations must not leak UID for {$label}.");
        }

        // 2. Audit #1 / W228-01: EventConfirmation enforces live User ACL (record read -> 404; name/dateStart read=no -> redacted)!
        $runConfirmation = function (User $invitee, Acl $inviteeAcl, string $eventStatus = Meeting::STATUS_PLANNED): array {
            $event = $this->createMock(Meeting::class);
            $this->setMockEntityType($event, Meeting::ENTITY_TYPE);
            $event->method('getId')->willReturn('meet-1');
            $event->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
                Field::NAME => 'Top Secret Merger',
                'dateStart' => '2030-08-01 09:00:00',
                'status' => $eventStatus,
                default => null,
            });

            $uidEntity = $this->createMock(UniqueId::class);
            $uidEntity->method('getData')->willReturn((object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 'meet-1',
                'inviteeType' => User::ENTITY_TYPE,
                'inviteeId' => $invitee->getId(),
                'link' => Meeting::LINK_USERS,
                'dateStart' => '2030-08-01 08:00:00',
            ]);

            $uidSb = $this->createMock(RDBSelectBuilder::class);
            $uidSb->method('findOne')->willReturn($uidEntity);
            $uidRepo = $this->createMock(RDBRepository::class);
            $uidRepo->method('where')->willReturn($uidSb);

            $updated = false;
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('isRelated')->willReturn(true);
            $rel->method('getColumn')->willReturn(Meeting::ATTENDEE_STATUS_NONE);
            $rel->method('updateColumns')->willReturnCallback(static function () use (&$updated): void {
                $updated = true;
            });

            $eventRepo = $this->createMock(RDBRepository::class);
            $eventRepo->method('getRelation')->willReturn($rel);

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(UniqueId::class)->willReturn($uidRepo);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->with(Meeting::ENTITY_TYPE)->willReturn($eventRepo);
            $em->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($eventRepo);
            $em->method('getEntityById')->willReturnCallback(
                static fn (string $t, string $id): ?Entity => $t === Meeting::ENTITY_TYPE ? $event : $invitee
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(static fn (array|string $k): mixed => match ($k) {
                ['scopes', Meeting::ENTITY_TYPE, 'activity'],
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'status'] => ['type' => 'enum'],
                ['entityDefs', Meeting::ENTITY_TYPE, 'links', Meeting::LINK_USERS] => [
                    'type' => 'hasMany',
                    'entity' => User::ENTITY_TYPE,
                    'additionalColumns' => ['status' => ['type' => 'varchar']],
                ],
                default => null,
            });

            $lang = $this->createMock(Language::class);
            $lang->method('translateLabel')->willReturnArgument(0);
            $lang->method('translateOption')->willReturnArgument(0);
            $lang->method('get')->willReturn(['Accepted' => 'Accepted']);

            $captured = null;
            $renderer = $this->createMock(ActionRenderer::class);
            $renderer->method('write')->willReturnCallback(
                static function (Response $r, ActionRendererParams $p) use (&$captured): void {
                    $captured = $p;
                }
            );

            $entryPoint = new EventConfirmation($em, $this->createMock(HookManager::class), $renderer, $metadata, $lang);
            if (method_exists($entryPoint, 'setInjectableFactory')) {
                $aclMgr = $inviteeAcl instanceof PortalAcl
                    ? $this->createMock(PortalAclManager::class)
                    : $this->createMock(AclManager::class);
                $aclMgr->method('createUserAcl')->willReturn($inviteeAcl);
                $uamp = $this->createMock(UserAclManagerProvider::class);
                $uamp->method('get')->willReturn($aclMgr);
                $factory = $this->createMock(InjectableFactory::class);
                $factory->method('create')->with(UserAclManagerProvider::class)->willReturn($uamp);
                $entryPoint->setInjectableFactory($factory);
            }

            $req = $this->createMock(Request::class);
            $req->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
                'uid' => 'tok-1',
                'action' => 'accept',
                default => null,
            });
            $entryPoint->run($req, new ResponseWrapper(new Psr7Response()));

            return [$captured, $updated];
        };

        // 2a. Revoked User READ access -> MUST render error404 without updating status or leaking eventName!
        [$paramsDenied, $updatedDenied] = $runConfirmation($deniedUser, $noReadAcl);
        $this->assertSame('error404', $paramsDenied->getAction(), 'Audit #1 / W228-01: EventConfirmation must return 404 when User cannot read Meeting.');
        $this->assertFalse($updatedDenied, 'Audit #1 / W228-01: EventConfirmation must NOT mutate RSVP status for unreadable Meeting.');

        // 2b. Readable User with Meeting.name read=no & dateStart read=no -> updates status but redacts eventName/dateStart/sentDateStart!
        $fieldRestrictedAcl = $this->createMock(Acl::class);
        $fieldRestrictedAcl->method('checkEntityRead')->willReturn(true);
        $fieldRestrictedAcl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Meeting::ENTITY_TYPE && in_array($f, [Field::NAME, 'dateStart'], true))
        );
        $fieldRestrictedAcl->method('getScopeForbiddenFieldList')->willReturn([]);
        $fieldRestrictedAcl->method('getScopeForbiddenAttributeList')->willReturn([]);

        [$paramsRedacted, $updatedRedacted] = $runConfirmation($deniedUser, $fieldRestrictedAcl);
        $this->assertTrue($updatedRedacted);
        $this->assertSame('confirmEvent', $paramsRedacted->getAction());
        $dataRedacted = $paramsRedacted->getData();
        $this->assertIsArray($dataRedacted);
        $this->assertArrayHasKey('eventName', $dataRedacted);
        $this->assertNull($dataRedacted['eventName'], 'Audit #1 / W228-01: EventConfirmation must redact eventName when Meeting.name read=no.');
        $this->assertArrayHasKey('dateStart', $dataRedacted);
        $this->assertNull($dataRedacted['dateStart'], 'Audit #1 / W228-01: EventConfirmation must redact dateStart when Meeting.dateStart read=no.');
        $this->assertArrayHasKey('sentDateStart', $dataRedacted);
        $this->assertNull($dataRedacted['sentDateStart'], 'Audit #1 / W228-01: EventConfirmation must redact sentDateStart when Meeting.dateStart read=no.');

        // 2c. Held event with Meeting.name read=no -> redacts eventName!
        [$paramsHeld] = $runConfirmation($deniedUser, $fieldRestrictedAcl, Meeting::STATUS_HELD);
        $dataHeld = $paramsHeld->getData();
        $this->assertIsArray($dataHeld);
        $this->assertArrayHasKey('eventName', $dataHeld);
        $this->assertNull($dataHeld['eventName'], 'W228-01: Held EventConfirmation must redact eventName when Meeting.name read=no.');

        // 2d. R1 #1: Deactivated (internal & portal) and unfetched / missing-type Users MUST get 404 in EventConfirmation
        //     without mutating RSVP status or leaking event metadata!
        foreach (
            [
                'deactivated internal' => [$this->createMockUser('u-offboarded', isActive: false), $fullAcl],
                'deactivated portal' => [$this->createMockUser('u-portal-offboarded', isPortal: true, isActive: false), $portalAcl],
                'unfetched user' => [$this->createMockUser('u-unfetched-ec', isFetched: false), $fullAcl],
                'missing type user' => [$this->createMockUser('u-notype-ec', hasType: false), $fullAcl],
            ] as $label => [$blockedConfirmUser, $aclForUser]
        ) {
            [$paramsBlocked, $updatedBlocked] = $runConfirmation($blockedConfirmUser, $aclForUser);
            $this->assertSame('error404', $paramsBlocked->getAction(), "R1 #1: EventConfirmation must return 404 for {$label}.");
            $this->assertFalse($updatedBlocked, "R1 #1: EventConfirmation must NOT mutate RSVP status for {$label}.");
        }
    }

    public function testAudit2IsUserTeamPreservesPendingTeamsColumnsWithoutMutatingExistingUser(): void
    {
        $vData = new ValidationData(new stdClass());

        $existingTeam = $this->createMock(Team::class);
        $existingTeam->method('getId')->willReturn('team-1');

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('find')->willReturn(new EntityCollection([$existingTeam]));
        $rel = $this->createMock(RDBRelation::class);
        $rel->method('select')->with(['id'])->willReturn($relSb);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturn($rel);
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $validator = new IsUserTeam($em);

        // 1. Existing user with append-only teamsColumns adding team-2 + setting defaultTeamId=team-2 (NO teamsIds):
        //    MUST pass and MUST NEVER call getTeamIdList() (which would call loadLinkMultipleField and wipe teamsColumns)!
        $userAppendNewDefault = $this->createMock(User::class);
        $userAppendNewDefault->method('isNew')->willReturn(false);
        $userAppendNewDefault->method('hasId')->willReturn(true);
        $userAppendNewDefault->method('getDefaultTeam')->willReturn(Link::create('team-2'));
        $userAppendNewDefault->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'teamsColumns');
        $userAppendNewDefault->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'teamsColumns' ? (object) ['team-2' => (object) ['role' => 'Manager']] : null
        );
        $userAppendNewDefault->expects($this->never())->method('getTeamIdList');

        $this->assertNull(
            $validator->validate($userAppendNewDefault, 'defaultTeam', $vData),
            'Audit #2: Existing user with append-only teamsColumns adding defaultTeamId must validate without calling getTeamIdList().'
        );

        // 2. Existing user with defaultTeamId=team-1 (existing in DB) + append-only teamsColumns for team-2 (NO teamsIds):
        //    MUST query DB read-only via EntityManager (NEVER call getTeamIdList()!) and pass!
        $userKeepOldDefault = $this->createMock(User::class);
        $userKeepOldDefault->method('isNew')->willReturn(false);
        $userKeepOldDefault->method('hasId')->willReturn(true);
        $userKeepOldDefault->method('getDefaultTeam')->willReturn(Link::create('team-1'));
        $userKeepOldDefault->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'teamsColumns');
        $userKeepOldDefault->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'teamsColumns' ? (object) ['team-2' => (object) ['role' => 'InjectedCEO']] : null
        );
        $userKeepOldDefault->expects($this->never())->method('getTeamIdList');

        $this->assertNull(
            $validator->validate($userKeepOldDefault, 'defaultTeam', $vData),
            'Audit #2: Existing user keeping DB defaultTeamId with append-only teamsColumns must NOT mutate entity via getTeamIdList().'
        );

        // 3. Explicit teamsIds omitting defaultTeamId MUST STILL FAIL even when teamsColumns contains it!
        $userExplicitDrop = $this->createMock(User::class);
        $userExplicitDrop->method('isNew')->willReturn(false);
        $userExplicitDrop->method('hasId')->willReturn(true);
        $userExplicitDrop->method('getDefaultTeam')->willReturn(Link::create('team-2'));
        $userExplicitDrop->method('has')->willReturnCallback(static fn (string $a): bool => in_array($a, ['teamsIds', 'teamsColumns'], true));
        $userExplicitDrop->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'teamsIds' => ['team-1'],
            'teamsColumns' => (object) ['team-2' => (object) ['role' => 'Manager']],
            default => null,
        });
        $userExplicitDrop->expects($this->never())->method('getTeamIdList');

        $this->assertNotNull(
            $validator->validate($userExplicitDrop, 'defaultTeam', $vData),
            'Audit #2: Explicit teamsIds excluding defaultTeamId must still fail.'
        );
    }

    public function testAudit3AndW227d0102AttachmentSuperAdminParityAndManyManyForbiddenAttachmentMultiple(): void
    {
        [$mysql, , $ormDefs] = $this->createSelectOrm();

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'scopes.Attachment.acl' => false,
            'entityDefs.Document.fields' => [
                'file' => ['type' => 'file'],
                'secretFiles' => ['type' => 'attachmentMultiple'],
            ],
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getMapData')->willReturn((object) ['table' => (object) [Attachment::ENTITY_TYPE => (object) ['read' => 'all']]]);
        $acl->method('getScopeForbiddenFieldList')->willReturn(['secretFiles']);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($aclMgr);

        $provider = new ForeignAccessControlProvider($this->createMock(InjectableFactory::class), $uamp, $metadata, $ormDefs);

        // 1. Audit #3 / W227D-02: Full SuperAdmin (isSuperAdmin && isEffectiveAdmin && !isPortal) returns null
        //    (matching Attachment\AccessChecker:80-82), whereas scoped-OAuth stripped SuperAdmin stays restricted!
        $fullSuperAdmin = $this->createMockUser('u-sa', isAdmin: true, isPortal: false, isSuperAdmin: true);
        $this->assertNull(
            $provider->getJoinConditions('Document', 'file', $fullSuperAdmin),
            'Audit #3 / W227D-02: Full SuperAdmin must bypass Attachment join filter matching Attachment\\AccessChecker.'
        );

        $strippedSuperAdmin = $this->createMockUser('u-sa-scoped', isAdmin: false, isPortal: false, isSuperAdmin: true);
        $this->assertNotNull(
            $provider->getJoinConditions('Document', 'file', $strippedSuperAdmin),
            'Audit #3: Scoped-OAuth stripped SuperAdmin (isEffectiveAdmin=false) must remain restricted.'
        );

        // 2. W227D-01: MANY_MANY Attachment join with forbidden attachmentMultiple field must reject
        //    bound attachments with field IS NULL / field = '' while preserving unbound self-created orphans!
        $regularUser = $this->createMockUser('u-reg');
        $manyCond = $provider->getJoinConditions('Document', 'extraFiles', $regularUser);
        $this->assertNotNull($manyCond);
        $qbMany = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('extraFiles', null, $manyCond);
        $sqlMany = $mysql->composeSelect($qbMany->build());

        $this->assertStringContainsString("(attachment.field IS NOT NULL) AND (attachment.field <> '')", $sqlMany, 'W227D-01: Bound MANY_MANY branches must reject field IS NULL / empty when attachmentMultiple is forbidden.');
        $this->assertStringContainsString("attachment.created_by_id = 'u-reg'", $sqlMany, 'W227D-01: Unbound self-created orphan must still be permitted.');
    }

    public function testAudit4ForeignArraySubQueryIsolationAndOneToManyNegationSemantics(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createSelectOrm();

        $allowedAccountSq = SelectBuilder::create()->from('Account')->select(['id'])->where(['name' => 'OwnAcc'])->build();
        $allowedContactSq = SelectBuilder::create()->from('Contact')->select(['id'])->where(['assignedUserId' => 'u-1'])->build();
        $allowedTaskSq = SelectBuilder::create()->from('Task')->select(['id'])->where(['assignedUserId' => 'u-1'])->build();

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getJoinConditions')->willReturnCallback(
            static fn (string $e, string $link): ?array => match ([$e, $link]) {
                ['Contact', 'account'] => ['id=s' => $allowedAccountSq],
                ['Account', 'contacts'] => ['contactId=s' => $allowedContactSq],
                ['Account', 'tasks'] => ['id=s' => $allowedTaskSq],
                default => null,
            }
        );

        $user = $this->createMockUser('u-1');
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('Rnd');

        $contactItemGen = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            $scanner,
            $this->createMock(ItemConverterFactory::class),
            $randomGen,
            $ormDefs,
            $config,
            $this->createMock(Metadata::class),
            $appConfig,
            $provider,
        );
        $contactConverter = new Converter($contactItemGen, $scanner, $user, $provider);

        $accountItemGen = new ItemGeneralConverter(
            'Account',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            $scanner,
            $this->createMock(ItemConverterFactory::class),
            $randomGen,
            $ormDefs,
            $config,
            $this->createMock(Metadata::class),
            $appConfig,
            $provider,
        );
        $accountConverter = new Converter($accountItemGen, $scanner, $user, $provider);
        $params = new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true);

        // 1. Audit #4: Scanner must detect foreign array relations (dotted & AttributeType::FOREIGN)
        //    and Converter must isolate ACL-constrained foreign array* into an `id IN (...)` subquery
        //    with ZERO leaked joins on the outer SelectBuilder!
        $this->assertSame(['account'], $scanner->getJoinedRelationList('Contact', Item::fromRaw([
            'type' => Type::ARRAY_ANY_OF,
            'attribute' => 'account.tags',
            'value' => ['vip'],
        ])));
        $this->assertSame(['account'], $scanner->getJoinedRelationList('Contact', Item::fromRaw([
            'type' => Type::ARRAY_ANY_OF,
            'attribute' => 'accountTags',
            'value' => ['vip'],
        ])));
        $this->assertTrue($scanner->hasRelatedMany('Account', Item::fromRaw([
            'type' => Type::ARRAY_ANY_OF,
            'attribute' => 'contactTags',
            'value' => ['vip'],
        ])), 'Audit #4: hasRelatedMany() must resolve AttributeType::FOREIGN pointing to a 1:N relation.');

        $qbOuter = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbOuter->where($contactConverter->convert($qbOuter, Item::fromRaw([
            'type' => Type::ARRAY_ANY_OF,
            'attribute' => 'account.tags',
            'value' => ['vip'],
        ]), $params));
        $outerRaw = $qbOuter->build()->getRaw();
        $this->assertEmpty($outerRaw['joins'] ?? [], 'Audit #4: ACL-constrained foreign arrayAnyOf must NOT leak a JOIN onto the outer SelectBuilder.');
        $this->assertEmpty($outerRaw['leftJoins'] ?? [], 'Audit #4: ACL-constrained foreign arrayAnyOf must NOT leak a LEFT JOIN onto the outer SelectBuilder.');
        $outerSql = $mysql->composeSelect($qbOuter->build());
        $this->assertStringContainsString('contact.id IN (SELECT contact.id AS `id` FROM `contact` LEFT JOIN `account` AS `accountArrayFilterRnd`', $outerSql);
        $this->assertStringNotContainsString('LEFT JOIN `account` AS `account`', $outerSql);

        // 2. Audit #4: 1:N (MANY_MANY contacts & HAS_MANY tasks) ARRAY_NONE_OF / ARRAY_IS_EMPTY must emit
        //    set-level negation `account.id NOT IN (SELECT account.id FROM account INNER JOIN ... WHERE alias.id IN (SELECT array_value.entity_id ...))`
        //    with foreign ACL on MariaDB and PostgreSQL!
        foreach (
            [
                ['contacts.tags', Type::ARRAY_NONE_OF, ['vip'], 'contactsArrayFilterRndMiddle.contact_id IN'],
                ['contacts.tags', Type::ARRAY_IS_EMPTY, null, 'contactsArrayFilterRndMiddle.contact_id IN'],
                ['tasks.tags', Type::ARRAY_NONE_OF, ['urgent'], 'tasksArrayFilterRnd.id IN'],
                ['tasks.tags', Type::ARRAY_IS_EMPTY, null, 'tasksArrayFilterRnd.id IN'],
            ] as [$attr, $op, $val, $expectedAclFragment]
        ) {
            $qb = SelectBuilder::create()->from('Account')->select(['id']);
            $rawItem = ['type' => $op, 'attribute' => $attr];
            if ($val !== null) {
                $rawItem['value'] = $val;
            }
            $qb->where($accountConverter->convert($qb, Item::fromRaw($rawItem), $params));
            $sqlMysql = $mysql->composeSelect($qb->build());
            $sqlPgsql = $pgsql->composeSelect($qb->build());

            $this->assertStringContainsString('account.id NOT IN (SELECT account.id AS `id` FROM `account` JOIN', $sqlMysql, "Audit #4: 1:N {$attr} {$op} must use set-level NOT IN subquery on MariaDB.");
            $this->assertStringContainsString($expectedAclFragment, $sqlMysql, "Audit #4: 1:N {$attr} {$op} must enforce foreign ACL inside NOT IN subquery.");
            $this->assertStringContainsString('"account"."id" NOT IN (SELECT "account"."id" AS "id" FROM "account" JOIN', $sqlPgsql, "Audit #4: 1:N {$attr} {$op} must compose valid PostgreSQL SQL.");
        }
    }

    public function testAudit5AndW227d03To06OpportunityReportUtilDialectCommentsAndQuotes(): void
    {
        // 1. W227D-03 & W227D-04 (PostgreSQL driver): comments between "alias" and `.` + nested /* /* */ */ comments!
        [, , , $emPg] = $this->createSelectOrm('pgsql');
        $utilPg = new OpportunityReportUtil($this->createMock(Metadata::class), $emPg);

        foreach (
            [
                '"joinB" /* alias */ . "col" = 1',
                "\"joinB\" -- comment\n . \"col\" = 1",
                '"joinB" . /* col note */ "col" = 1',
            ] as $expr
        ) {
            $qb = SelectBuilder::create()
                ->from('Opportunity')
                ->distinct()
                ->select(['id'])
                ->leftJoin('Account', 'joinB')
                ->join('teams')
                ->having([$expr . ':' => null]);
            $utilPg->handleDistinctReportQueryBuilder($qb, ['teams.id' => 't1']);
            $aliases = array_map(
                static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
                $qb->build()->getRaw()['joins'] ?? []
            );
            $this->assertContains('joinB', $aliases, "W227D-03: PG expression `{$expr}` must retain joinB.");
            $this->assertNotContains('teams', $aliases);
        }

        $qbNestedComment = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(['/* outer /* inner */ teams.id = 1 */ joinB.col = 1:' => null]);
        $utilPg->handleDistinctReportQueryBuilder($qbNestedComment, ['teams.id' => 't1']);
        $nestedAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbNestedComment->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $nestedAliases, 'W227D-04: PG nested block comment must retain joinB.');
        $this->assertNotContains('teams', $nestedAliases, 'W227D-04: PG nested block comment must keep teams.id commented out.');

        // 2. W227D-05 (MySQL/MariaDB driver): `opportunity.amount--joinB.delta > 0` is subtraction of unary minus, NOT a comment!
        [, , , $emMysql] = $this->createSelectOrm('mysql');
        $utilMysql = new OpportunityReportUtil($this->createMock(Metadata::class), $emMysql);

        $qbDoubleMinus = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(['opportunity.amount--joinB.delta > 0:' => null]);
        $utilMysql->handleDistinctReportQueryBuilder($qbDoubleMinus, ['teams.id' => 't1']);
        $minusAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbDoubleMinus->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $minusAliases, 'W227D-05: MySQL/MariaDB `a--joinB.b` without whitespace after `--` must NOT be parsed as a comment.');

        // 3. W227D-06 (Unknown driver): `E'` inside a comment must NOT falsely switch MySQL escaped-quote
        //    literals into PG mode and swallow `joinB`!
        [, , , $emUnknown] = $this->createSelectOrm(null);
        $utilUnknown = new OpportunityReportUtil($this->createMock(Metadata::class), $emUnknown);

        foreach (
            [
                "/* E'fake */ path = 'C:\\\\' AND joinB.col = 1 AND other = 'teams.id'",
                "/* E'fake */ name = 'O\\'Brien' AND joinB.col = 1 AND other = 'teams.id'",
            ] as $expr
        ) {
            $qbFakeE = SelectBuilder::create()
                ->from('Opportunity')
                ->distinct()
                ->select(['id'])
                ->leftJoin('Account', 'joinB')
                ->join('teams')
                ->having([$expr . ':' => null]);
            $utilUnknown->handleDistinctReportQueryBuilder($qbFakeE, ['teams.id' => 't1']);
            $fakeEAliases = array_map(
                static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
                $qbFakeE->build()->getRaw()['joins'] ?? []
            );
            $this->assertContains('joinB', $fakeEAliases, "W227D-06: `E'` inside a comment must NOT flip scanner to PG mode for `{$expr}`.");
            $this->assertNotContains('teams', $fakeEAliases);
        }
    }

    public function testW22802LeadFallbackNameAclAndW22805PutTeamUserPositionNonMember(): void
    {
        // 1. W228-02: Lead with blank firstName/lastName falling back to accountName when Lead.accountName read=no
        //    must redact name across ComposeEmailService, Case\Service, and Invitations .ics!
        $leadFallback = $this->createMock(Lead::class);
        $this->setMockEntityType($leadFallback, Lead::ENTITY_TYPE);
        $leadFallback->method('getId')->willReturn('lead-fb');
        $leadFallback->method('getEmailAddress')->willReturn('leadfb@example.com');
        $leadFallback->method('getName')->willReturn('Secret Company Name');
        $leadFallback->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName', 'middleName', 'lastName' => null,
            'accountName' => 'Secret Company Name',
            'emailAddress' => 'leadfb@example.com',
            'name' => 'Secret Company Name',
            default => null,
        });

        $leadNamed = $this->createMock(Lead::class);
        $this->setMockEntityType($leadNamed, Lead::ENTITY_TYPE);
        $leadNamed->method('getId')->willReturn('lead-named');
        $leadNamed->method('getEmailAddress')->willReturn('named@example.com');
        $leadNamed->method('getName')->willReturn('Jane Doe');
        $leadNamed->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName' => 'Jane',
            'lastName' => 'Doe',
            'accountName' => 'Secret Company Name',
            'emailAddress' => 'named@example.com',
            'name' => 'Jane Doe',
            default => null,
        });

        $aclNoAccName = $this->createMock(Acl::class);
        $aclNoAccName->method('checkScope')->willReturn(true);
        $aclNoAccName->method('checkEntityRead')->willReturn(true);
        $aclNoAccName->method('checkLink')->willReturn(true);
        $aclNoAccName->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Lead::ENTITY_TYPE && $f === 'accountName')
        );
        $aclNoAccName->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoAccName->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoAccName->method('getScopeForbiddenLinkList')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $p): mixed => match ($p) {
            ['entityDefs', 'Lead', 'fields', 'name', 'type'] => 'personName',
            'scopes.Lead.type' => 'Person',
            default => null,
        });

        // 1a. ComposeEmailService
        $rawMeta = [
            'Case' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'leadId' => ['type' => AttributeType::FOREIGN_ID]],
                'fields' => ['id' => ['type' => AttributeType::ID], 'leadId' => ['type' => AttributeType::FOREIGN_ID]],
                'relations' => ['lead' => ['type' => RelationType::BELONGS_TO, 'entity' => Lead::ENTITY_TYPE, 'key' => 'leadId', 'foreignKey' => 'id']],
            ],
            'Lead' => [
                'attributes' => ['id' => ['type' => AttributeType::ID]],
                'fields' => ['id' => ['type' => AttributeType::ID]],
                'relations' => [],
            ],
        ];
        $ormProvider = $this->createMock(MetadataDataProvider::class);
        $ormProvider->method('get')->willReturn($rawMeta);
        $ormDefs = new Defs(new DefsData(new OrmMetadata($ormProvider)));

        $currentLead = $leadFallback;
        $caseRel = $this->createMock(RDBRelation::class);
        $caseRel->method('findOne')->willReturnCallback(static function () use (&$currentLead): Lead {
            return $currentLead;
        });
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('getRelation')->willReturn($caseRel);
        $emCompose = $this->createMock(EntityManager::class);
        $emCompose->method('getDefs')->willReturn($ormDefs);
        $emCompose->method('getRDBRepository')->willReturn($caseRepo);

        $case = $this->createMock(CaseObj::class);
        $this->setMockEntityType($case, CaseObj::ENTITY_TYPE);
        $case->method('getId')->willReturn('case-1');
        $case->method('getLead')->willReturnCallback(static function () use (&$currentLead): Lead {
            return $currentLead;
        });
        $case->method('getAccount')->willReturn(null);
        $case->method('getContacts')->willReturn(\Espo\Core\Field\LinkMultiple::create());

        $composeSvc = new ComposeEmailService($emCompose, $metadata, $aclNoAccName);
        $fbRes = $composeSvc->getEmailAddressList($case);
        $this->assertCount(1, $fbRes);
        $this->assertNull($fbRes[0]->getValueMap()->name, 'W228-02: ComposeEmailService must redact Lead accountName fallback when read=no.');

        $currentLead = $leadNamed;
        $namedRes = $composeSvc->getEmailAddressList($case);
        $this->assertCount(1, $namedRes);
        $this->assertSame('Jane Doe', $namedRes[0]->getValueMap()->name, 'W228-02 BC: Lead with own personName must NOT be redacted by accountName read=no.');

        // 1b. Case\Service
        $currentLead = $leadFallback;
        $recordSvc = $this->createMock(RecordService::class);
        $recordSvc->method('getEntity')->willReturn($case);
        $recordContainer = $this->createMock(ServiceContainer::class);
        $recordContainer->method('get')->willReturn($recordSvc);
        $caseSvc = new CaseService($recordContainer, $aclNoAccName, $emCompose, $this->createMock(SelectBuilderFactory::class), $metadata);
        $caseFbRes = $caseSvc->getEmailAddressList('case-1');
        $this->assertCount(1, $caseFbRes);
        $this->assertNull($caseFbRes[0]->getValueMap()->name, 'W228-02: Case\\Service must redact Lead accountName fallback when read=no.');

        // 1c. Invitations .ics ATTENDEE CN
        $meeting = $this->createMock(Meeting::class);
        $this->setMockEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('m-lead');
        $meeting->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'name' => 'Lead Sync',
            'dateStart' => '2030-08-01 10:00:00',
            'dateEnd' => '2030-08-01 11:00:00',
            default => null,
        });
        $inviteeUser = $this->createMockUser('u-viewer');
        $inviteeUser->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'emailAddress' ? 'viewer@example.com' : 'Viewer');

        $emInv = $this->createMock(CoreEntityManager::class);
        $emInv->method('getRelation')->willReturnCallback(function (Entity $e, string $link) use ($leadFallback, $leadNamed): RDBRelation {
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('findOne')->willReturn(null);
            $rel->method('find')->willReturn(new EntityCollection($link === Meeting::LINK_LEADS ? [$leadFallback, $leadNamed] : []));

            return $rel;
        });

        $invitations = new Invitations(
            $emInv,
            null,
            $this->createMock(EmailSender::class),
            $this->createMock(Language::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(ApplicationConfig::class),
            $this->createMock(DateTimeUtil::class),
        );
        $invitations->setMetadata($metadata);
        $ics = (new \ReflectionMethod(Invitations::class, 'buildIcsContents'))
            ->invoke($invitations, $meeting, 'invitation', $inviteeUser, $aclNoAccName, true);
        $this->assertIsString($ics);
        $this->assertStringNotContainsString('Secret Company Name', $ics, 'W228-02: Invitations .ics must redact Lead accountName fallback when read=no.');
        $this->assertStringContainsString('Jane Doe', $ics, 'W228-02 BC: Invitations .ics must keep named Lead personName.');

        // 1d. R1 #2: middleName-only Lead (under default firstLast) AND PHP falsy '0' firstName Lead
        //     MUST trigger accountName fallback ACL across ComposeEmailService, Case\Service, and Invitations .ics!
        $leadMiddleOnly = $this->createMock(Lead::class);
        $this->setMockEntityType($leadMiddleOnly, Lead::ENTITY_TYPE);
        $leadMiddleOnly->method('getId')->willReturn('lead-mid');
        $leadMiddleOnly->method('getEmailAddress')->willReturn('mid@example.com');
        $leadMiddleOnly->method('getName')->willReturn('Secret Middle Corp');
        $leadMiddleOnly->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName', 'lastName' => null,
            'middleName' => 'M',
            'accountName' => 'Secret Middle Corp',
            'emailAddress' => 'mid@example.com',
            'name' => 'Secret Middle Corp',
            default => null,
        });

        $leadZeroFirst = $this->createMock(Lead::class);
        $this->setMockEntityType($leadZeroFirst, Lead::ENTITY_TYPE);
        $leadZeroFirst->method('getId')->willReturn('lead-zero');
        $leadZeroFirst->method('getEmailAddress')->willReturn('zero@example.com');
        $leadZeroFirst->method('getName')->willReturn('Secret Zero Corp');
        $leadZeroFirst->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName' => '0',
            'middleName', 'lastName' => null,
            'accountName' => 'Secret Zero Corp',
            'emailAddress' => 'zero@example.com',
            'name' => 'Secret Zero Corp',
            default => null,
        });

        foreach (['middleName-only' => $leadMiddleOnly, 'zero-firstName' => $leadZeroFirst] as $caseLabel => $edgeLead) {
            $currentLead = $edgeLead;
            $cRes = $composeSvc->getEmailAddressList($case);
            $this->assertCount(1, $cRes);
            $this->assertNull($cRes[0]->getValueMap()->name, "R1 #2: ComposeEmailService must redact accountName fallback for {$caseLabel} Lead.");

            $caseEdgeRes = $caseSvc->getEmailAddressList('case-1');
            $this->assertCount(1, $caseEdgeRes);
            $this->assertNull($caseEdgeRes[0]->getValueMap()->name, "R1 #2: Case\\Service must redact accountName fallback for {$caseLabel} Lead.");
        }

        // R1 #2: Also check Invitations .ics for middleName-only Lead, '0' Lead, and '0' User (userName read=no)!
        $userZeroFirst = $this->createMockUser('u-zero');
        $userZeroFirst->method('getEmailAddress')->willReturn('uzero@example.com');
        $userZeroFirst->method('getName')->willReturn('secret_zero_username');
        $userZeroFirst->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName' => '0',
            'middleName', 'lastName' => null,
            'userName' => 'secret_zero_username',
            'emailAddress' => 'uzero@example.com',
            'name' => 'secret_zero_username',
            default => null,
        });

        $aclNoAccOrUserName = $this->createMock(Acl::class);
        $aclNoAccOrUserName->method('checkScope')->willReturn(true);
        $aclNoAccOrUserName->method('checkEntityRead')->willReturn(true);
        $aclNoAccOrUserName->method('checkLink')->willReturn(true);
        $aclNoAccOrUserName->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !(
                ($s === Lead::ENTITY_TYPE && $f === 'accountName') ||
                ($s === User::ENTITY_TYPE && $f === 'userName')
            )
        );
        $aclNoAccOrUserName->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoAccOrUserName->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoAccOrUserName->method('getScopeForbiddenLinkList')->willReturn([]);

        $emInvEdge = $this->createMock(CoreEntityManager::class);
        $emInvEdge->method('getRelation')->willReturnCallback(function (Entity $e, string $link) use ($leadMiddleOnly, $leadZeroFirst, $userZeroFirst): RDBRelation {
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('findOne')->willReturn(null);
            $rel->method('find')->willReturn(new EntityCollection(match ($link) {
                Meeting::LINK_LEADS => [$leadMiddleOnly, $leadZeroFirst],
                Meeting::LINK_USERS => [$userZeroFirst],
                default => [],
            }));

            return $rel;
        });
        $invEdge = new Invitations(
            $emInvEdge,
            null,
            $this->createMock(EmailSender::class),
            $this->createMock(Language::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(ApplicationConfig::class),
            $this->createMock(DateTimeUtil::class),
        );
        $invEdge->setMetadata($metadata);
        $icsEdge = (new \ReflectionMethod(Invitations::class, 'buildIcsContents'))
            ->invoke($invEdge, $meeting, 'invitation', $inviteeUser, $aclNoAccOrUserName, true);
        $this->assertIsString($icsEdge);
        $this->assertStringNotContainsString('Secret Middle Corp', $icsEdge, 'R1 #2: .ics must redact middleName-only Lead accountName fallback.');
        $this->assertStringNotContainsString('Secret Zero Corp', $icsEdge, 'R1 #2: .ics must redact zero-firstName Lead accountName fallback.');
        $this->assertStringNotContainsString('secret_zero_username', $icsEdge, 'R1 #2: .ics must redact zero-firstName User userName fallback.');

        // 2. W228-05: PutTeamUserPosition must reject non-member users with BadRequest without calling updateColumns()!
        $admin = $this->createMockUser('u-admin', isAdmin: true);
        $targetUser = $this->createMockUser('u-nonmember');
        $team = $this->createMock(Team::class);
        $team->method('getPositionList')->willReturn(['Manager']);

        $provider = $this->createMock(EntityProvider::class);
        $provider->method('getByClass')->willReturnMap([
            [User::class, 'u-nonmember', $targetUser],
            [Team::class, 'team-1', $team],
        ]);
        $aclEdit = $this->createMock(Acl::class);
        $aclEdit->method('checkEntityEdit')->willReturn(true);

        $relNonMember = $this->createMock(RDBRelation::class);
        $relNonMember->expects($this->once())->method('isRelated')->with($targetUser)->willReturn(false);
        $relNonMember->expects($this->never())->method('updateColumns');
        $emPut = $this->createMock(EntityManager::class);
        $emPut->method('getRelation')->with($team, 'users')->willReturn($relNonMember);

        $putAction = new PutTeamUserPosition($aclEdit, $admin, $provider, $emPut);
        $req = $this->createMock(Request::class);
        $req->method('getRouteParam')->with('id')->willReturn('team-1');
        $req->method('getParsedBody')->willReturn((object) ['id' => 'u-nonmember', 'position' => 'Manager']);

        $threwNonMember = false;
        try {
            $putAction->process($req);
        } catch (BadRequest) {
            $threwNonMember = true;
        }
        $this->assertTrue($threwNonMember, 'W228-05: PutTeamUserPosition must reject non-member user with BadRequest.');

        // 3. Person::__construct() must forward ?Loader $loader to BaseEntity::__construct()
        //    so partially-loaded Person subclasses (Lead/Contact/User from deferredLoad relations
        //    such as Case.lead) lazy-load attributes instead of silently using EmptyLoader!
        //    AND R2 #1: Calling getName() / has('name') as the VERY FIRST call on a partially-loaded
        //    Lead or User must hydrate first (returning person name, NOT accountName/userName fallback),
        //    and clear('name') must NOT be resurrected when RDBLoader sets firstName/lastName!
        $loaderCalled = false;
        $loader = $this->createMock(OrmDataLoader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e) use (&$loaderCalled): void {
            $loaderCalled = true;
            $e->set('firstName', 'Jane');
            $e->set('lastName', 'Doe');
            $e->set('name', 'Jane Doe');
            $e->set('accountName', 'Top Secret Holdings');
            $e->set('emailAddress', 'lazy@example.com');
        });
        $ormHelper = new OrmHelper($this->createMock(Config::class));
        $leadDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'middleName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountName' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
            ],
        ];
        $lazyLead = new Lead(
            Lead::ENTITY_TYPE,
            $leadDefs,
            $this->createMock(EntityManager::class),
            $ormHelper,
            null,
            null,
            $loader,
        );
        $lazyLead->set('id', 'lead-lazy-1');
        $lazyLead->setAsFetched();
        $lazyLead->setAsPartiallyLoaded();
        // First access is getName() directly (before emailAddress!) — MUST return 'Jane Doe', NOT 'Top Secret Holdings'!
        $this->assertSame('Jane Doe', $lazyLead->getName(), 'R2 #1: First getName() on partially-loaded Lead must hydrate before fallback and return personName, not accountName.');
        $this->assertSame('lazy@example.com', $lazyLead->getEmailAddress(), 'Person::__construct() must forward Loader so deferred-loaded Lead/Contact/User lazy-loads attributes.');
        $this->assertTrue($loaderCalled);

        // R2 #1: Same for partially-loaded User — first getName() must return 'Alice Smith', NOT 'secret_admin'!
        $userLoader = $this->createMock(OrmDataLoader::class);
        $userLoader->method('load')->willReturnCallback(static function (Entity $e): void {
            $e->set('firstName', 'Alice');
            $e->set('lastName', 'Smith');
            $e->set('name', 'Alice Smith');
            $e->set('userName', 'secret_admin');
        });
        $lazyUser = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'middleName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'userName' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $ormHelper,
            null,
            null,
            $userLoader,
        );
        $lazyUser->set('id', 'user-lazy-1');
        $lazyUser->setAsFetched();
        $lazyUser->setAsPartiallyLoaded();
        $this->assertSame('Alice Smith', $lazyUser->getName(), 'R2 #1: First getName() on partially-loaded User must hydrate before fallback and return personName, not userName.');

        // R2 #1: clear('name') on partially-loaded Lead must NOT be resurrected by RDBLoader setting firstName/lastName!
        $clearedLead = new Lead(
            Lead::ENTITY_TYPE,
            $leadDefs,
            $this->createMock(EntityManager::class),
            $ormHelper,
            null,
            null,
            $loader,
        );
        $clearedLead->set('id', 'lead-cleared-1');
        $clearedLead->setAsFetched();
        $clearedLead->setAsPartiallyLoaded();
        $clearedLead->clear('name');
        $this->assertSame('lazy@example.com', $clearedLead->getEmailAddress());
        $this->assertFalse($clearedLead->has('name'), 'R2 #1: clear(name) on partially-loaded Lead must stay cleared after partial load.');
        $this->assertNull($clearedLead->getName(), 'R2 #1: clear(name) on partially-loaded Lead must return null (no accountName fallback or resurrection).');

        // R2 #2: Helper::formatPersonName() under FORMAT_FIRST_MIDDLE_LAST must NOT erase '0'/'0' to null,
        //        AND isPersonNameUsingFallback() must still detect fallback when firstName='0', lastName='0' resolves to accountName!
        $cfgFml = $this->createMock(Config::class);
        $cfgFml->method('get')->with('personNameFormat')->willReturn('firstMiddleLast');
        $fmlHelper = new OrmHelper($cfgFml);
        $zeroZeroLeadReal = new Lead(Lead::ENTITY_TYPE, $leadDefs, $this->createMock(EntityManager::class), $fmlHelper);
        $zeroZeroLeadReal->set(['firstName' => '0', 'middleName' => null, 'lastName' => '0', 'accountName' => 'Secret ZeroZero Corp']);
        $this->assertSame('0 0', $fmlHelper->formatPersonName($zeroZeroLeadReal, 'name'), 'R2 #2: formatPersonName(firstMiddleLast) must not erase 0/0 to null.');

        $leadZeroZeroFallback = $this->createMock(Lead::class);
        $this->setMockEntityType($leadZeroZeroFallback, Lead::ENTITY_TYPE);
        $leadZeroZeroFallback->method('getId')->willReturn('lead-zz');
        $leadZeroZeroFallback->method('getEmailAddress')->willReturn('zz@example.com');
        $leadZeroZeroFallback->method('getName')->willReturn('Secret ZeroZero Corp');
        $leadZeroZeroFallback->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'firstName' => '0',
            'middleName' => null,
            'lastName' => '0',
            'accountName' => 'Secret ZeroZero Corp',
            'emailAddress' => 'zz@example.com',
            'name' => 'Secret ZeroZero Corp',
            default => null,
        });
        $currentLead = $leadZeroZeroFallback;
        $zzCompose = $composeSvc->getEmailAddressList($case);
        $this->assertCount(1, $zzCompose);
        $this->assertNull($zzCompose[0]->getValueMap()->name, 'R2 #2: ComposeEmailService must redact accountName when firstName=0,lastName=0 resolves to accountName.');
        $zzCase = $caseSvc->getEmailAddressList('case-1');
        $this->assertCount(1, $zzCase);
        $this->assertNull($zzCase[0]->getValueMap()->name, 'R2 #2: Case\\Service must redact accountName when firstName=0,lastName=0 resolves to accountName.');

        // 4. R3 #1 & #2: Real RDBLoader::load() MUST NOT clobber unsaved Email subject/name edits via virtual
        //    `subject` attribute, AND MUST NOT copy computed fallback Lead.accountName / User.userName into
        //    valuesContainer['name'] or fetchedValuesContainer['name'] when accountName/userName is cleared!
        $emailDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'subject' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'body' => ['type' => AttributeType::TEXT],
            ],
        ];
        $dbEmail = new Email(Email::ENTITY_TYPE, $emailDefs);
        $dbEmail->set(['id' => 'em-r3-1', 'name' => 'Old DB Subject', 'body' => 'DB Body']);
        $dbEmail->setAsFetched();

        $emEmailLoader = $this->createMock(EntityManager::class);
        $emEmailLoader->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-r3-1')->willReturn($dbEmail);
        $realEmailLoader = new RDBLoader($emEmailLoader);

        $partialEmail = new Email(Email::ENTITY_TYPE, $emailDefs, null, null, null, $realEmailLoader);
        $partialEmail->set(['id' => 'em-r3-1', 'name' => 'Old DB Subject']);
        $partialEmail->setAsFetched();
        $partialEmail->setAsPartiallyLoaded();
        $partialEmail->set('subject', 'Edited Subject');
        $this->assertSame('DB Body', $partialEmail->get('body'));
        $this->assertSame('Edited Subject', $partialEmail->get('name'), 'R3 #1: RDBLoader must NOT clobber unsaved Email name/subject edit via virtual subject attribute.');
        $this->assertSame('Edited Subject', $partialEmail->get('subject'));

        $dbBlankLead = new Lead(Lead::ENTITY_TYPE, $leadDefs, $this->createMock(EntityManager::class), $ormHelper);
        $dbBlankLead->set([
            'id' => 'lead-r3-blank',
            'name' => null,
            'firstName' => null,
            'middleName' => null,
            'lastName' => null,
            'accountName' => 'Secret R3 Holdings',
            'emailAddress' => 'r3lead@example.com',
        ]);
        $dbBlankLead->setAsFetched();

        $emLeadLoader = $this->createMock(EntityManager::class);
        $emLeadLoader->method('getEntityById')->with(Lead::ENTITY_TYPE, 'lead-r3-blank')->willReturn($dbBlankLead);
        $realLeadLoader = new RDBLoader($emLeadLoader);

        $partialBlankLead = new Lead(Lead::ENTITY_TYPE, $leadDefs, $this->createMock(EntityManager::class), $ormHelper, null, null, $realLeadLoader);
        $partialBlankLead->set(['id' => 'lead-r3-blank', 'emailAddress' => 'r3lead@example.com']);
        $partialBlankLead->setAsFetched();
        $partialBlankLead->setAsPartiallyLoaded();
        $partialBlankLead->clear('accountName');
        $partialBlankLead->clear('lastName');
        $this->assertSame('r3lead@example.com', $partialBlankLead->getName(), 'R3 #2: RDBLoader must NOT copy computed accountName fallback into Lead valuesContainer[name] when accountName is cleared.');
        $this->assertNull($partialBlankLead->getFetched('name'), 'R3 #2: RDBLoader must NOT poison Lead fetchedValuesContainer[name] with computed accountName fallback.');
    }
}
