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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FileStorage\Attachment as StorageAttachment;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Hooks\Attachment\RemoveFile;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Repositories\Email as EmailRepository;
use Espo\Services\Note as NoteService;
use Espo\Tools\Email\ImportEmlService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamRecordHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Core\Select\Where\Scanner as WhereScanner;
use GuzzleHttp\Psr7\Utils;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #226d: TDD regression tests for all 5 non-Reminder findings from the strict 6-class audit:
 * 1. [HIGH] DefaultRestorer::hasValidCustomOrder() — reject INNER joins, unvalidated join ON
 *    conditions / missing ON on direct entity joins, unsafe join options, malformed
 *    additionalSelect, and aggregate/non-scalar functions in ORDER BY while keeping valid
 *    built-in custom orders intact.
 * 2. [HIGH] Repositories\Email::fillAccount() — enforce link-level (`checkLink`,
 *    `getScopeForbiddenLinkList`) and attribute-level (`getScopeForbiddenAttributeList`) ACL
 *    on both parent.account and Email.account.
 * 3. [HIGH] Services\Note::findWithPerEntityAcl() — preserve contractual partial-select
 *    attributes (Select\Select\Applier: aclAttributeList, orderBy/default orderBy `number`,
 *    selectAttributesDependencyMap) while still stripping purely ACL-injected attributes.
 * 4. [HIGH] Tools\Notification\RecordService::buildStreamableEntityIdSubQuery() — fail closed
 *    (return null -> Rest PHP fallback) on Portal null aclManager, custom filter resolvers,
 *    and filter exceptions; omit hardcoded `deleted = false` for noDeletedAttribute entities.
 * 5. [MEDIUM] Tools\Email\ImportEmlService::hydrateAttachmentForAcl() — reload partial
 *    Attachments missing `storage`, `storageFilePath`, `sourceId`, or `field`.
 */
class Wave226dSixClassAuditClosureTest extends TestCase
{
    public function testDefaultRestorerRejectsInnerJoinsInvalidJoinConditionsOptionsAndAggregateOrderFunctions(): void
    {
        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'amount' => ['type' => AttributeType::FLOAT],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
                'probability' => ['type' => AttributeType::INT],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
                'emailAddresses' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'relationName' => 'entityEmailAddress',
                    'midKeys' => ['entityId', 'emailAddressId'],
                    'additionalColumns' => [
                        'entityType' => ['type' => AttributeType::VARCHAR],
                        'primary' => ['type' => AttributeType::BOOL],
                    ],
                ],
                'portalUser' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'User',
                    'key' => 'id',
                    'foreignKey' => 'contactId',
                ],
            ],
        ], 'Contact');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ], 'Account');

        $accountContactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'contactId' => ['type' => AttributeType::FOREIGN_ID],
                'role' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ], 'AccountContact');

        $emailAddressDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'lower' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ], 'EmailAddress');

        $userDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'contactId' => ['type' => AttributeType::FOREIGN_ID],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ], 'User');

        $currencyDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'rate' => ['type' => AttributeType::FLOAT],
            ],
        ], 'Currency');

        $entityMap = [
            'Contact' => $contactDefs,
            'Account' => $accountDefs,
            'AccountContact' => $accountContactDefs,
            'EmailAddress' => $emailAddressDefs,
            'User' => $userDefs,
            'Currency' => $currencyDefs,
        ];

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $name): ?EntityDefs => $entityMap[$name] ?? null
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $restorer = new DefaultRestorer(
            $em,
            $metadata,
            $this->createMock(RestorerFactory::class),
        );

        $hasValid = new ReflectionMethod(DefaultRestorer::class, 'hasValidCustomOrder');

        // 1a. INNER joins MUST be rejected (would silently drop soft-deleted children with NULL/deleted join targets).
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['account.name', '{direction}']],
                'joins' => ['account'],
            ], $contactDefs),
            'Finding #1: hasValidCustomOrder() must reject string INNER joins.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['acc.name', '{direction}']],
                'joins' => [['Account', 'acc', ['contact.accountId:' => 'acc.id']]],
            ], $contactDefs),
            'Finding #1: hasValidCustomOrder() must reject array INNER joins.'
        );

        // 1b. Direct entity leftJoin missing ON condition MUST be rejected (SQL syntax error).
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac']],
            ], $contactDefs),
            'Finding #1: direct entity leftJoin without ON condition must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac', []]],
            ], $contactDefs),
            'Finding #1: direct entity leftJoin with empty ON condition must be rejected.'
        );

        // 1c. Unvalidated / malformed join[2] ON conditions MUST be rejected.
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac', 'not-an-array']],
            ], $contactDefs),
            'Finding #1: non-array join[2] must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac', ['ac.contactId=s' => ['from' => 'User']]]],
            ], $contactDefs),
            'Finding #1: subquery operator =s inside join[2] must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac', ['EXISTS' => ['from' => 'User']]]],
            ], $contactDefs),
            'Finding #1: EXISTS inside join[2] must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ac.role', '{direction}']],
                'leftJoins' => [['AccountContact', 'ac', ['ac.nonExistentCol' => 'x']]],
            ], $contactDefs),
            'Finding #1: unknown column inside join[2] must be rejected.'
        );

        // 1d. Unsafe / invalid join[3] options MUST be rejected.
        foreach ([
            'isLateral' => ['isLateral' => true],
            'invalidType' => ['type' => 'not_a_join_type'],
            'innerType' => ['type' => 'inner'],
            'useIndex' => ['useIndex' => 'IDX_FOO'],
            'noLeftAlias' => ['noLeftAlias' => true],
            'nonArray' => 'invalid-options',
        ] as $case => $badOptions) {
            $this->assertFalse(
                $hasValid->invoke($restorer, [
                    'order' => [['ac.role', '{direction}']],
                    'leftJoins' => [
                        ['AccountContact', 'ac', ['contact.id:' => 'ac.contactId'], $badOptions],
                    ],
                ], $contactDefs),
                "Finding #1: unsafe join[3] option '$case' must be rejected."
            );
        }

        // 1e. Aggregate, row-constructor, and fulltext functions MUST be rejected in ORDER BY.
        foreach ([
            'COUNT:(id)',
            'SUM:(amount)',
            'AVG:(amount)',
            'MAX:(id)',
            'MIN:(id)',
            'ANY_VALUE:(id)',
            'ROW:(id, firstName)',
            "MATCH_BOOLEAN:(firstName, 'test')",
            "MATCH_NATURAL_LANGUAGE:(firstName, 'test')",
            'COALESCE:(COUNT:(id), 0)',
        ] as $badExpr) {
            $this->assertFalse(
                $hasValid->invoke($restorer, [
                    'order' => [[$badExpr, '{direction}']],
                ], $contactDefs),
                "Finding #1: non-scalar/aggregate expression '$badExpr' must be rejected in ORDER BY."
            );
        }

        // 1f. Malformed additionalSelect MUST be rejected.
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['firstName', '{direction}']],
                'additionalSelect' => ['COUNT:(id)'],
            ], $contactDefs),
            'Finding #1: aggregate expression in additionalSelect must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['firstName', '{direction}']],
                'additionalSelect' => [['not-a-string']],
            ], $contactDefs),
            'Finding #1: non-string item in additionalSelect must be rejected.'
        );

        // 1g. Positive controls: real built-in EspoCRM custom order definitions MUST STILL PASS!
        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['accountContactPrimary.role', '{direction}']],
                'leftJoins' => [[
                    'AccountContact',
                    'accountContactPrimary',
                    [
                        'contact.id:' => 'accountContactPrimary.contactId',
                        'contact.accountId:' => 'accountContactPrimary.accountId',
                        'accountContactPrimary.deleted' => false,
                    ],
                ]],
            ], $contactDefs),
            'Positive control: built-in Contact.title custom order must remain valid.'
        );

        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['emailAddresses.lower', '{direction}']],
                'leftJoins' => [['emailAddresses', 'emailAddresses', ['primary' => true]]],
                'additionalSelect' => ['emailAddresses.lower'],
            ], $contactDefs),
            'Positive control: built-in Contact.emailAddress custom order must remain valid.'
        );

        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['portalUser.id', '{direction}']],
                'leftJoins' => [['portalUser', 'portalUser']],
                'additionalSelect' => ['portalUser.id'],
            ], $contactDefs),
            'Positive control: built-in Contact.hasPortalUser custom order must remain valid.'
        );

        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['DIV:(MUL:(amount, probability, amountCurrencyRate.rate), 100)', '{direction}']],
                'leftJoins' => [['Currency', 'amountCurrencyRate', ['amountCurrencyRate.id:' => 'amountCurrency']]],
            ], $contactDefs),
            'Positive control: built-in Opportunity.amountWeightedConverted pattern must remain valid.'
        );
    }

    public function testEmailRepositoryFillAccountEnforcesLinkAndAttributeAclOnParentAndEmail(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');

        $account = $this->createMock(Account::class);
        $account->method('hasId')->willReturn(true);
        $account->method('getId')->willReturn('acc-secret-1');
        $etProp->setValue($account, Account::ENTITY_TYPE);

        $contact = $this->createMock(Contact::class);
        $contact->method('getId')->willReturn('contact-1');
        $contact->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'accountId' ? 'acc-secret-1' : null
        );
        $contact->method('getRelationParam')->willReturn(Account::ENTITY_TYPE);
        $etProp->setValue($contact, Contact::ENTITY_TYPE);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('getById')->with('acc-secret-1')->willReturn($account);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Account::class)->willReturn($accRepo);

        $refEmailRepo = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $repo */
        $repo = $refEmailRepo->newInstanceWithoutConstructor();
        $refEmailRepo->getProperty('entityManager')->setValue($repo, $em);

        // 2a. Contact.links.account denied via checkLink() (checkField still returns true!) -> MUST NOT setAccount.
        $aclContactCheckLinkDenied = $this->createMock(Acl::class);
        $aclContactCheckLinkDenied->method('checkScope')->willReturn(true);
        $aclContactCheckLinkDenied->method('checkEntityRead')->willReturn(true);
        $aclContactCheckLinkDenied->method('checkField')->willReturn(true);
        $aclContactCheckLinkDenied->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action): bool =>
                !($scope === Contact::ENTITY_TYPE && $link === 'account' && $action === Table::ACTION_READ)
        );
        $aclContactCheckLinkDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclContactCheckLinkDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclContactCheckLinkDenied->method('getScopeForbiddenAttributeList')->willReturn([]);

        $email2a = $this->createMock(Email::class);
        $email2a->method('isNew')->willReturn(true);
        $email2a->method('getParent')->willReturn($contact);
        $email2a->expects($this->never())->method('setAccount');
        $repo->fillAccount($email2a, true, $aclContactCheckLinkDenied);

        // 2b. Contact.links.account denied via getScopeForbiddenLinkList() -> MUST NOT setAccount.
        $aclContactLinkListDenied = $this->createMock(Acl::class);
        $aclContactLinkListDenied->method('checkScope')->willReturn(true);
        $aclContactLinkListDenied->method('checkEntityRead')->willReturn(true);
        $aclContactLinkListDenied->method('checkField')->willReturn(true);
        $aclContactLinkListDenied->method('checkLink')->willReturn(true);
        $aclContactLinkListDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclContactLinkListDenied->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope, string $action): array =>
                $scope === Contact::ENTITY_TYPE && $action === Table::ACTION_READ ? ['account'] : []
        );
        $aclContactLinkListDenied->method('getScopeForbiddenAttributeList')->willReturn([]);

        $email2b = $this->createMock(Email::class);
        $email2b->method('isNew')->willReturn(true);
        $email2b->method('getParent')->willReturn($contact);
        $email2b->expects($this->never())->method('setAccount');
        $repo->fillAccount($email2b, true, $aclContactLinkListDenied);

        // 2c. Contact attribute `accountId` denied via getScopeForbiddenAttributeList() -> MUST NOT setAccount.
        $aclContactAttrDenied = $this->createMock(Acl::class);
        $aclContactAttrDenied->method('checkScope')->willReturn(true);
        $aclContactAttrDenied->method('checkEntityRead')->willReturn(true);
        $aclContactAttrDenied->method('checkField')->willReturn(true);
        $aclContactAttrDenied->method('checkLink')->willReturn(true);
        $aclContactAttrDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclContactAttrDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclContactAttrDenied->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action): array =>
                $scope === Contact::ENTITY_TYPE && $action === Table::ACTION_READ ? ['accountId'] : []
        );

        $email2c = $this->createMock(Email::class);
        $email2c->method('isNew')->willReturn(true);
        $email2c->method('getParent')->willReturn($contact);
        $email2c->expects($this->never())->method('setAccount');
        $repo->fillAccount($email2c, true, $aclContactAttrDenied);

        // 2d. Email.links.account denied via checkLink() when parent is Account -> MUST NOT setAccount.
        $aclEmailLinkDenied = $this->createMock(Acl::class);
        $aclEmailLinkDenied->method('checkScope')->willReturn(true);
        $aclEmailLinkDenied->method('checkEntityRead')->willReturn(true);
        $aclEmailLinkDenied->method('checkField')->willReturn(true);
        $aclEmailLinkDenied->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action): bool =>
                !($scope === Email::ENTITY_TYPE && $link === 'account' && $action === Table::ACTION_READ)
        );
        $aclEmailLinkDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclEmailLinkDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclEmailLinkDenied->method('getScopeForbiddenAttributeList')->willReturn([]);

        $email2d = $this->createMock(Email::class);
        $email2d->method('isNew')->willReturn(true);
        $email2d->method('getParent')->willReturn($account);
        $email2d->expects($this->never())->method('setAccount');
        $repo->fillAccount($email2d, true, $aclEmailLinkDenied);

        // 2e. Email attribute `accountName` denied via getScopeForbiddenAttributeList() -> MUST NOT setAccount.
        $aclEmailAttrDenied = $this->createMock(Acl::class);
        $aclEmailAttrDenied->method('checkScope')->willReturn(true);
        $aclEmailAttrDenied->method('checkEntityRead')->willReturn(true);
        $aclEmailAttrDenied->method('checkField')->willReturn(true);
        $aclEmailAttrDenied->method('checkLink')->willReturn(true);
        $aclEmailAttrDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclEmailAttrDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclEmailAttrDenied->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action): array =>
                $scope === Email::ENTITY_TYPE && $action === Table::ACTION_READ ? ['accountName'] : []
        );

        $email2e = $this->createMock(Email::class);
        $email2e->method('isNew')->willReturn(true);
        $email2e->method('getParent')->willReturn($account);
        $email2e->expects($this->never())->method('setAccount');
        $repo->fillAccount($email2e, true, $aclEmailAttrDenied);

        // 2f. Positive control: all field/link/attribute/entity checks pass -> MUST setAccount($account).
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkScope')->willReturn(true);
        $aclAllow->method('checkEntityRead')->with($account)->willReturn(true);
        $aclAllow->method('checkField')->willReturn(true);
        $aclAllow->method('checkLink')->willReturn(true);
        $aclAllow->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllow->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAllow->method('getScopeForbiddenAttributeList')->willReturn([]);

        $email2f = $this->createMock(Email::class);
        $email2f->method('isNew')->willReturn(true);
        $email2f->method('getParent')->willReturn($contact);
        $email2f->expects($this->once())->method('setAccount')->with($account);
        $repo->fillAccount($email2f, true, $aclAllow);
    }

    public function testServicesNotePartialSelectPreservesContractualDependencyOrderByAndAclAttributes(): void
    {
        $noteDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'number' => ['type' => AttributeType::INT],
                'type' => ['type' => AttributeType::VARCHAR],
                'post' => ['type' => AttributeType::TEXT],
                'data' => ['type' => AttributeType::JSON_OBJECT],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::VARCHAR],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                'relatedType' => ['type' => AttributeType::VARCHAR],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'createdByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'createdByGender' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                'modifiedByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'createdAt' => ['type' => AttributeType::DATETIME],
                'isInternal' => ['type' => AttributeType::BOOL],
                'targetType' => ['type' => AttributeType::VARCHAR],
                'isGlobal' => ['type' => AttributeType::BOOL],
            ],
        ];
        $noteOrmEntityDefs = EntityDefs::fromRaw($noteDefs, Note::ENTITY_TYPE);

        $makeNote = static function () use ($noteDefs): Note {
            $n = new Note(Note::ENTITY_TYPE, $noteDefs);
            $n->set([
                'id' => 'note-1',
                'number' => 42,
                'type' => Note::TYPE_POST,
                'post' => 'Hello world',
                'data' => (object) ['foo' => 'bar'],
                'parentId' => 'acc-1',
                'parentType' => 'Account',
                'relatedId' => 'case-1',
                'relatedType' => 'Case',
                'createdById' => 'u-1',
                'createdByName' => 'Alice',
                'createdByGender' => 'Female',
                'modifiedById' => 'u-2',
                'modifiedByName' => 'Bob',
                'createdAt' => '2026-12-20 12:00:00',
                'isInternal' => false,
                'targetType' => 'all',
                'isGlobal' => false,
            ]);
            $n->setAsFetched();

            return $n;
        };

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclManager = $this->createMock(AclManager::class);
        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with(Note::ENTITY_TYPE)->willReturn($noteOrmEntityDefs);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1); // skip outer tx wrapper in unit test

        $runQuery = function (SearchParams $params) use (
            $makeNote,
            $user,
            $acl,
            $userAclManagerProvider,
            $defs,
            $txManager,
        ): Note {
            $noteEntity = $makeNote();

            $cloneSelectBuilder = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
            $cloneSelectBuilder->method('find')->willReturn(
                new EntityCollection([$noteEntity], Note::ENTITY_TYPE)
            );

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturn($cloneSelectBuilder);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($repo);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getTransactionManager')->willReturn($txManager);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static function (array|string $key, mixed $default = null): mixed {
                    $path = is_array($key) ? implode('.', $key) : $key;

                    return match ($path) {
                        'entityDefs.Note.collection.orderBy' => 'number',
                        'entityDefs.Note.collection.countDisabled' => false,
                        'selectDefs.Note.selectAttributesDependencyMap' => [
                            'data' => [
                                'type',
                                'parentType',
                                'relatedType',
                                'relatedId',
                                'createdById',
                                'createdByName',
                                'createdByGender',
                                'modifiedById',
                                'modifiedByName',
                            ],
                        ],
                        default => $default,
                    };
                }
            );

            $fieldUtil = $this->createMock(FieldUtil::class);
            $fieldUtil->method('getAttributeList')->willReturnCallback(
                static fn (string $entityType, string $field): array => [$field]
            );

            $queryBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
            $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
            $coreSelectBuilder->method('from')->willReturnSelf();
            $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
            $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
            $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
            $coreSelectBuilder->method('buildQueryBuilder')->willReturn($queryBuilder);

            $sbFactory = $this->createMock(SelectBuilderFactory::class);
            $sbFactory->method('create')->willReturn($coreSelectBuilder);

            $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
            $applierProvider->method('get')->willReturn([]);

            $queryHelper = $this->createMock(QueryHelper::class);
            $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
            $outputFilterProvider = $this->createMock(OutputFilterProvider::class);
            $outputFilterProvider->method('get')->willReturn([]);

            $injectableFactory = $this->createMock(InjectableFactory::class);
            $injectableFactory->method('create')->willReturnCallback(
                static fn (string $className): object => match ($className) {
                    UserAclManagerProvider::class => $userAclManagerProvider,
                    ApplierClassNameListProvider::class => $applierProvider,
                    default => throw new RuntimeException("Unexpected create($className)"),
                }
            );
            $injectableFactory->method('createWithBinding')->willReturnCallback(
                static fn (string $className, BindingContainer $binding): object => match ($className) {
                    SelectBuilderFactory::class => $sbFactory,
                    QueryHelper::class => $queryHelper,
                    ListLoadProcessor::class => $listLoadProcessor,
                    OutputFilterProvider::class => $outputFilterProvider,
                    default => throw new RuntimeException("Unexpected createWithBinding($className)"),
                }
            );

            $service = new NoteService($sbFactory, Note::ENTITY_TYPE);
            $service->setEntityManager($em);
            $service->setMetadata($metadata);
            $service->setUser($user);
            $service->setAcl($acl);
            $service->setInjectableFactory($injectableFactory);
            $service->setFieldUtil($fieldUtil);
            $service->setConfig($this->createMock(Config::class));

            $collection = $service->find($params);
            $items = iterator_to_array($collection->getCollection());
            $this->assertCount(1, $items);

            return $items[0];
        };

        // 3a. GET /Note?select=post,data (default orderBy = number):
        //     Select\Select\Applier contract preserves id, post, data, number, createdById,
        //     AND selectAttributesDependencyMap['data'] (type, parentType, relatedType, relatedId).
        //     Purely ACL-injected attrs (parentId, isInternal, targetType, isGlobal) MUST still be cleared!
        $note3a = $runQuery(SearchParams::create()->withSelect(['post', 'data']));

        foreach ([
            'id',
            'post',
            'data',
            'number',
            'createdById',
            'type',
            'parentType',
            'relatedType',
            'relatedId',
            'createdByName',
            'createdByGender',
            'modifiedById',
            'modifiedByName',
        ] as $kept) {
            $this->assertTrue(
                $note3a->has($kept),
                "Finding #3: partial select ['post', 'data'] MUST preserve contractual attribute '$kept'."
            );
        }

        foreach (['parentId', 'isInternal', 'targetType', 'isGlobal'] as $stripped) {
            $this->assertFalse(
                $note3a->has($stripped),
                "Finding #3: purely ACL-injected attribute '$stripped' MUST still be cleared."
            );
        }

        // 3b. GET /Note?select=post&orderBy=createdAt:
        //     Must preserve id, post, createdById (aclAttributeList), createdAt (orderBy),
        //     and strip number, data, type, parentId, parentType, relatedId, relatedType, isInternal,
        //     targetType, isGlobal, AND transitive data dependencies (createdByName/Gender/modifiedById/Name)!
        $note3b = $runQuery(SearchParams::create()->withSelect(['post'])->withOrderBy('createdAt'));

        foreach (['id', 'post', 'createdById', 'createdAt'] as $kept) {
            $this->assertTrue(
                $note3b->has($kept),
                "Finding #3: partial select ['post'] with orderBy='createdAt' MUST preserve '$kept'."
            );
        }

        foreach ([
            'number',
            'data',
            'type',
            'parentId',
            'parentType',
            'relatedId',
            'relatedType',
            'isInternal',
            'targetType',
            'isGlobal',
            'createdByName',
            'createdByGender',
            'modifiedById',
            'modifiedByName',
        ] as $stripped) {
            $this->assertFalse(
                $note3b->has($stripped),
                "Finding #3: unselected non-contractual/transitive attribute '$stripped' MUST be cleared."
            );
        }

        // 3c. R2b Finding #2: select=['*', 'post'] is NOT wildcard ['*'] in Select\Select\Applier,
        //     so Note::findWithPerEntityAcl() MUST still inject REQUIRED_ACL_ATTRIBUTES and strip non-contractual ones!
        $note3c = $runQuery(SearchParams::create()->withSelect(['*', 'post'])->withOrderBy('createdAt'));

        foreach (['id', 'post', 'createdById', 'createdAt'] as $kept) {
            $this->assertTrue(
                $note3c->has($kept),
                "R2b Finding #2: partial select ['*', 'post'] MUST preserve contractual '$kept'."
            );
        }

        foreach (['parentId', 'parentType', 'isInternal', 'targetType', 'isGlobal', 'data', 'number'] as $stripped) {
            $this->assertFalse(
                $note3c->has($stripped),
                "R2b Finding #2: partial select ['*', 'post'] MUST treat query as partial (inject & strip '$stripped')."
            );
        }
    }

    public function testNotificationBuildStreamableEntityIdSubQueryEnforcesPortalManagerCustomResolverNoDeletedAndThrowableFallback(): void
    {
        $buildMethod = new ReflectionMethod(NotificationRecordService::class, 'buildStreamableEntityIdSubQuery');

        $makeService = function (
            Acl $acl,
            ?AclManager $aclManager,
            Metadata $metadata,
            ?InjectableFactory $injectableFactory,
        ): NotificationRecordService {
            $ref = new ReflectionClass(NotificationRecordService::class);
            /** @var NotificationRecordService $svc */
            $svc = $ref->newInstanceWithoutConstructor();
            $ref->getProperty('acl')->setValue($svc, $acl);
            $ref->getProperty('metadata')->setValue($svc, $metadata);
            $ref->getProperty('aclManager')->setValue($svc, $aclManager);
            $ref->getProperty('injectableFactory')->setValue($svc, $injectableFactory);

            return $svc;
        };

        // 4a. Portal user with PortalAcl but aclManager === null MUST return null (never fall through to internal AclManager).
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalAcl = $this->createMock(PortalAcl::class);

        $metaEmpty = $this->createMock(Metadata::class);
        $metaEmpty->method('get')->willReturn(null);

        $ifNeverCalled = $this->createMock(InjectableFactory::class);
        $ifNeverCalled->expects($this->never())->method('createWithBinding');

        $svcPortalNullMgr = $makeService($portalAcl, null, $metaEmpty, $ifNeverCalled);
        $this->assertNull(
            $buildMethod->invoke($svcPortalNullMgr, 'Case', $portalUser, PortalTable::LEVEL_ACCOUNT),
            'Finding #4a: Portal user with null aclManager must return null (route to Rest PHP fallback).'
        );

        // 4b. Custom accessControlFilterResolverClassName (internal & portal) MUST return null.
        $internalUser = $this->createMock(User::class);
        $internalUser->method('isPortal')->willReturn(false);
        $internalAcl = $this->createMock(Acl::class);
        $internalAclMgr = $this->createMock(AclManager::class);

        $metaCustomInternalResolver = $this->createMock(Metadata::class);
        $metaCustomInternalResolver->method('get')->willReturnCallback(
            static fn (array|string $k): mixed =>
                $k === ['selectDefs', 'CustomEntity', 'accessControlFilterResolverClassName']
                    ? 'Espo\\Custom\\Classes\\Select\\CustomEntity\\AccessControlFilterResolver'
                    : null
        );
        $ifNeverCalled2 = $this->createMock(InjectableFactory::class);
        $ifNeverCalled2->expects($this->never())->method('createWithBinding');

        $svcCustomInternal = $makeService($internalAcl, $internalAclMgr, $metaCustomInternalResolver, $ifNeverCalled2);
        $this->assertNull(
            $buildMethod->invoke($svcCustomInternal, 'CustomEntity', $internalUser, Table::LEVEL_OWN),
            'Finding #4b: internal entity with custom accessControlFilterResolverClassName must return null.'
        );

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $metaCustomPortalResolver = $this->createMock(Metadata::class);
        $metaCustomPortalResolver->method('get')->willReturnCallback(
            static fn (array|string $k): mixed =>
                $k === ['selectDefs', 'CustomEntity', 'portalAccessControlFilterResolverClassName']
                    ? 'Espo\\Custom\\Classes\\Select\\CustomEntity\\PortalAccessControlFilterResolver'
                    : null
        );
        $ifNeverCalled3 = $this->createMock(InjectableFactory::class);
        $ifNeverCalled3->expects($this->never())->method('createWithBinding');

        $svcCustomPortal = $makeService($portalAcl, $portalAclMgr, $metaCustomPortalResolver, $ifNeverCalled3);
        $this->assertNull(
            $buildMethod->invoke($svcCustomPortal, 'CustomEntity', $portalUser, PortalTable::LEVEL_CONTACT),
            'Finding #4b: portal entity with custom portalAccessControlFilterResolverClassName must return null.'
        );

        // 4c. Returned Select query MUST NOT hardcode `deleted = false` (breaks noDeletedAttribute entities).
        $noopFilter = $this->createMock(AccessControlFilter::class);
        $noopFilter->method('apply')->willReturnCallback(
            static function (SelectBuilder $qb): void {
                $qb->where(['assignedUserId' => 'u-1']);
            }
        );

        $filterFactory = $this->createMock(AccessControlFilterFactory::class);
        $filterFactory->method('has')->willReturnCallback(
            static fn (string $et, string $name): bool => $name === 'onlyOwn'
        );
        $filterFactory->method('create')->willReturn($noopFilter);

        $ifValid = $this->createMock(InjectableFactory::class);
        $ifValid->method('createWithBinding')->willReturn($filterFactory);

        $svcNoDeleted = $makeService($internalAcl, $internalAclMgr, $metaEmpty, $ifValid);
        $subQuery = $buildMethod->invoke($svcNoDeleted, 'NoDeletedStreamEntity', $internalUser, Table::LEVEL_OWN);
        $this->assertInstanceOf(Select::class, $subQuery);

        $whereRaw = $subQuery->getWhere()?->getRaw() ?? [];
        $whereJson = (string) json_encode($whereRaw);
        $this->assertStringNotContainsString(
            '"deleted"',
            $whereJson,
            'Finding #4c: buildStreamableEntityIdSubQuery() must not hardcode `deleted = false` (ORM adds it automatically when entity has deleted).'
        );

        // 4d. Filter creation/application throwing Throwable MUST be caught and return null (not 500).
        $throwingFactory = $this->createMock(AccessControlFilterFactory::class);
        $throwingFactory->method('has')->willReturn(true);
        $throwingFactory->method('create')->willThrowException(new RuntimeException('Filter DI failure'));

        $ifThrows = $this->createMock(InjectableFactory::class);
        $ifThrows->method('createWithBinding')->willReturn($throwingFactory);

        $svcThrows = $makeService($internalAcl, $internalAclMgr, $metaEmpty, $ifThrows);
        $this->assertNull(
            $buildMethod->invoke($svcThrows, 'BrokenFilterEntity', $internalUser, Table::LEVEL_OWN),
            'Finding #4d: buildStreamableEntityIdSubQuery() must catch Throwable and return null.'
        );
    }

    public function testImportEmlServiceHydratesPartialAttachmentMissingStorageSourceIdOrField(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isActive')->willReturn(true);
        $user->method('has')->willReturn(true);

        $baseAclLoadedAttrs = [
            'isBeingUploaded',
            'role',
            'parentType',
            'parentId',
            'relatedType',
            'relatedId',
            'createdById',
        ];

        $allRequiredAttrs = array_merge($baseAclLoadedAttrs, [
            'storage',
            'storageFilePath',
            'sourceId',
            'field',
            'type',
        ]);

        foreach (['storage', 'storageFilePath', 'sourceId', 'field', 'type'] as $missingAttr) {
            $presentAttrs = array_values(array_diff($allRequiredAttrs, [$missingAttr]));

            $partialAtt = $this->createMock(Attachment::class);
            $partialAtt->method('hasId')->willReturn(true);
            $partialAtt->method('getId')->willReturn('att-partial-' . $missingAttr);
            $partialAtt->method('isPartiallyLoaded')->willReturn(true);
            $partialAtt->method('hasLoadedAttribute')->willReturnCallback(
                static fn (string $a): bool => in_array($a, $presentAttrs, true)
            );
            $partialAtt->method('hasLoadedFetchedAttribute')->willReturnCallback(
                static fn (string $a): bool => in_array($a, $presentAttrs, true)
            );
            $partialAtt->method('isBeingUploaded')->willReturn(false);
            $partialAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
            $partialAtt->method('getRelatedType')->willReturn('ImportEml');
            $partialAtt->method('getParentType')->willReturn(null);
            $partialAtt->method('getParentId')->willReturn(null);
            $partialAtt->method('getRelatedId')->willReturn(null);
            $partialAtt->method('getStorage')->willReturn(null);

            $fullDbAtt = $this->createMock(Attachment::class);
            $fullDbAtt->method('hasId')->willReturn(true);
            $fullDbAtt->method('getId')->willReturn('att-partial-' . $missingAttr);
            $fullDbAtt->method('isPartiallyLoaded')->willReturn(false);
            $fullDbAtt->method('isBeingUploaded')->willReturn(false);
            $fullDbAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
            $fullDbAtt->method('getRelatedType')->willReturn('ImportEml');
            $fullDbAtt->method('getParentType')->willReturn(null);
            $fullDbAtt->method('getParentId')->willReturn(null);
            $fullDbAtt->method('getRelatedId')->willReturn(null);
            $fullDbAtt->method('getStorage')->willReturn('AwsS3');
            $fullDbAtt->method('getSourceId')->willReturn('src-real-1');

            $importedEmail = $this->createMock(Email::class);
            $importedEmail->method('getId')->willReturn('email-imported-1');
            $importedEmail->method('get')->willReturn('u-1');
            $importedEmail->method('getUsers')->willReturn(\Espo\Core\Field\LinkMultiple::create()->withAddedId('u-1'));

            $txManager = $this->createMock(TransactionManager::class);
            $txManager->method('isStarted')->willReturn(false);

            $emailRepo = $this->createMock(RDBRepository::class);
            $emailRepo->method('getNew')->willReturn($this->createMock(Email::class));

            $reloadedFromDb = false;
            $removedAttachment = null;
            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
            $em->method('getEntityById')->willReturnCallback(
                static function (string $entityType, string $id) use (
                    $user,
                    $fullDbAtt,
                    $missingAttr,
                    &$reloadedFromDb,
                ): ?Entity {
                    if ($entityType === User::ENTITY_TYPE && $id === 'u-1') {
                        return $user;
                    }

                    if ($entityType === Attachment::ENTITY_TYPE && $id === 'att-partial-' . $missingAttr) {
                        $reloadedFromDb = true;

                        return $fullDbAtt;
                    }

                    return null;
                }
            );
            $em->method('removeEntity')->willReturnCallback(
                static function (Entity $e) use (&$removedAttachment): void {
                    $removedAttachment = $e;
                }
            );

            $userAcl = $this->createMock(Acl::class);
            $userAcl->method('checkScope')->willReturn(true);
            $userAcl->method('checkEntityRead')->willReturn(true);
            $userAcl->method('checkEntityDelete')->willReturn(true);

            $aclManager = $this->createMock(AclManager::class);
            $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

            $readAttachment = null;
            $fs = $this->createMock(FileStorageManager::class);
            $fs->method('getContents')->willReturnCallback(
                static function (Attachment $att) use (&$readAttachment, $missingAttr): string {
                    $readAttachment = $att;

                    return "Message-ID: <ok-$missingAttr@example.com>\r\nSubject: OK\r\n\r\nBody";
                }
            );

            $parser = $this->createMock(MailMimeParser::class);
            $parser->method('getMessageId')->willReturn('<ok@example.com>');

            $dupFinder = $this->createMock(DuplicateFinder::class);
            $dupFinder->method('find')->willReturn(null);

            $importer = $this->createMock(Importer::class);
            $importer->method('import')->willReturn($importedEmail);

            $service = new ImportEmlService($importer, $dupFinder, $em, $fs, $parser);
            $service->setAclManager($aclManager);

            $service->import($partialAtt, 'u-1');

            $this->assertTrue(
                $reloadedFromDb,
                "Finding #6: partial Attachment missing '$missingAttr' MUST be reloaded via EntityManager::getEntityById()."
            );
            $this->assertSame(
                $fullDbAtt,
                $readAttachment,
                "Finding #6: FileStorageManager::getContents() MUST receive the reloaded full Attachment when '$missingAttr' was missing."
            );
            $this->assertSame(
                $fullDbAtt,
                $removedAttachment,
                "Finding #6: removeSourceAttachmentBestEffort() MUST remove the reloaded full Attachment when '$missingAttr' was missing."
            );
        }
    }

    public function testDefaultRestorerR1AndQa0010SnakeCaseAliasCollisionsManyManySelectSqlPlatformArgCountAndAdditionalAttrs(): void
    {
        $salesOrderItemDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'rawSelectAttr' => ['type' => AttributeType::VARCHAR, 'select' => ['sql' => '1']],
                'rawSelectForeignAttr' => ['type' => AttributeType::VARCHAR, 'selectForeign' => ['sql' => '1']],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'deleted' => ['type' => AttributeType::BOOL],
                'customFieldExtra' => ['type' => AttributeType::VARCHAR],
                'fullNameCustomExtra' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [
                'emailAddresses' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'relationName' => 'entityEmailAddress',
                    'midKeys' => ['entityId', 'emailAddressId'],
                    'additionalColumns' => ['primary' => ['type' => AttributeType::BOOL]],
                ],
            ],
        ], 'SalesOrderItem');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'Account');

        $userDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'userName' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'User');

        $emailAddressDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'lower' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'EmailAddress');

        $entityMap = [
            'SalesOrderItem' => $salesOrderItemDefs,
            'Account' => $accountDefs,
            'User' => $userDefs,
            'EmailAddress' => $emailAddressDefs,
        ];

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $n): ?EntityDefs => $entityMap[$n] ?? null
        );

        $pdoMysql = $this->createMock(PDO::class);
        $pdoMysql->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getPDO')->willReturn($pdoMysql);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path): mixed {
                $k = is_array($path) ? implode('.', $path) : $path;

                return match ($k) {
                    'app.orm.platforms' => [
                        'Mysql' => ['functionConverterClassNameMap' => ['MYSQL_CUSTOM_FN' => 'Foo', 'count' => 'Evil']],
                        'Postgresql' => ['functionConverterClassNameMap' => ['PG_ONLY_FN' => 'Bar']],
                    ],
                    'app.orm.platforms.Mysql.functionConverterClassNameMap' => [
                        'MYSQL_CUSTOM_FN' => 'Foo',
                        'count' => 'Evil',
                    ],
                    'app.orm.platforms.Postgresql.functionConverterClassNameMap' => [
                        'PG_ONLY_FN' => 'Bar',
                    ],
                    'entityDefs.SalesOrderItem.fields' => [
                        'customField' => [
                            'type' => 'varchar',
                            'orderDisabled' => true,
                            'additionalAttributeList' => ['extra'],
                            'fullNameAdditionalAttributeList' => ['fullNameCustomExtra'],
                        ],
                    ],
                    'entityDefs.SalesOrderItem.fields.customField.orderDisabled' => true,
                    'fields.varchar' => ['naming' => 'suffix'],
                    default => null,
                };
            }
        );

        $restorer = new DefaultRestorer($em, $metadata, $this->createMock(RestorerFactory::class));
        $hasValid = new ReflectionMethod(DefaultRestorer::class, 'hasValidCustomOrder');
        $isOrderDisabled = new ReflectionMethod(DefaultRestorer::class, 'isAttributeOrderDisabled');

        // R1 #1a: Multi-word FROM alias MUST be snake_case (`sales_order_item`), NOT camelCase (`salesOrderItem`)!
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['acc.name', '{direction}']],
                'leftJoins' => [['Account', 'acc', ['salesOrderItem.accountId:' => 'acc.id']]],
            ], $salesOrderItemDefs),
            'R1 #1a: camelCase FROM alias `salesOrderItem` must be rejected (SQL uses snake_case `sales_order_item`).'
        );
        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['acc.name', '{direction}']],
                'leftJoins' => [['Account', 'acc', ['sales_order_item.accountId:' => 'acc.id']]],
            ], $salesOrderItemDefs),
            'R1 #1a: snake_case FROM alias `sales_order_item` must be accepted.'
        );

        // R1 #1b: Join alias colliding with FROM table or another leftJoin MUST be rejected!
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['sales_order_item.name', '{direction}']],
                'leftJoins' => [['Account', 'sales_order_item', ['sales_order_item.id:' => 'accountId']]],
            ], $salesOrderItemDefs),
            'R1 #1b: join alias colliding with FROM table name must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['x.userName', '{direction}']],
                'leftJoins' => [
                    ['Account', 'x', ['x.id:' => 'accountId']],
                    ['User', 'x', ['x.id:' => 'createdById']],
                ],
            ], $salesOrderItemDefs),
            'R1 #1b: duplicate leftJoins alias `x` must be rejected.'
        );

        // R1 #2: MANY_MANY join[2] runs on middle join BEFORE distant alias exists -> MUST reject distant alias!
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['emailAddresses.lower', '{direction}']],
                'leftJoins' => [['emailAddresses', 'emailAddresses', ['emailAddresses.lower' => 'a@b.com']]],
            ], $salesOrderItemDefs),
            'R1 #2: MANY_MANY join[2] referencing distant alias before distant join must be rejected.'
        );

        // R1 #4 + QA HIGH-1: case-insensitive disallowed functions, unknown keys, select/selectForeign, min arg counts, current platform only!
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['count:(id)', '{direction}']]], $salesOrderItemDefs),
            'R1 #4: lowercase aggregate `count` must be rejected even if present in functionConverterClassNameMap.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['name', '{direction}']], 'customJoin' => 'JOIN user u ON 1=1'], $salesOrderItemDefs),
            'QA HIGH-1: unknown keys outside whitelist in $orderParam must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['LOWER:(rawSelectAttr)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: attribute with custom `select` SQL must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['LOWER:(rawSelectForeignAttr)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: attribute with custom `selectForeign` SQL must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['EQUAL:(name)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: binary function EQUAL with 1 arg must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['TZ:(dateStart)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: TZ with 1 arg must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['IF:(EQUAL:(name, \'a\'), 1)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: IF with 2 args must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['PG_ONLY_FN:(name)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: Postgresql-only custom function must be rejected on Mysql platform.'
        );
        $this->assertTrue(
            $hasValid->invoke($restorer, ['order' => [['MYSQL_CUSTOM_FN:(name)', '{direction}']]], $salesOrderItemDefs),
            'QA HIGH-1: Active Mysql platform custom function must be accepted.'
        );

        // QA MEDIUM-2: additionalAttributeList & fullNameAdditionalAttributeList under orderDisabled=true!
        $this->assertTrue(
            $isOrderDisabled->invoke($restorer, 'SalesOrderItem', 'customFieldExtra', $salesOrderItemDefs->getAttribute('customFieldExtra')),
            'QA MEDIUM-2: attribute from additionalAttributeList of orderDisabled field must be disabled.'
        );
        $this->assertTrue(
            $isOrderDisabled->invoke($restorer, 'SalesOrderItem', 'fullNameCustomExtra', $salesOrderItemDefs->getAttribute('fullNameCustomExtra')),
            'QA MEDIUM-2: attribute from fullNameAdditionalAttributeList of orderDisabled field must be disabled.'
        );

        // R2b Finding #3: CURRENCY_RATE non-literal arg, fixed-arity extra args, and case-insensitive alias collisions!
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['CURRENCY_RATE:(name)', '{direction}']]], $salesOrderItemDefs),
            'R2b #3: CURRENCY_RATE with non-string-literal argument must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['IF:(EQUAL:(name, \'a\'), 1, 2, 3)', '{direction}']]], $salesOrderItemDefs),
            'R2b #3: IF with 4 arguments must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['TIMESTAMPDIFF_DAY:(dateStart, dateStart, dateStart)', '{direction}']]], $salesOrderItemDefs),
            'R2b #3: TIMESTAMPDIFF_DAY with 3 arguments must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, ['order' => [['ABS:(name, name)', '{direction}']]], $salesOrderItemDefs),
            'R2b #3: ABS with 2 arguments must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['ACC.userName', '{direction}']],
                'leftJoins' => [
                    ['Account', 'acc', ['acc.id:' => 'accountId']],
                    ['User', 'ACC', ['ACC.id:' => 'createdById']],
                ],
            ], $salesOrderItemDefs),
            'R2b #3: case-insensitive join alias collision (`acc` vs `ACC`) must be rejected.'
        );

        // R2b Finding #1: restoreRelatedLink() MUST explicitly pass snake_case fromAlias (`sales_order_item`)
        // to SelectBuilder so BaseMapper::selectRelatedInternal() does not default to camelCase `salesOrderItem`!
        $parentOrderDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
            ],
            'relations' => [
                'items' => [
                    'type' => Entity::HAS_MANY,
                    'entity' => 'SalesOrderItem',
                    'foreign' => 'parent',
                    'cascadeRemoval' => true,
                ],
            ],
        ], 'SalesOrder');
        $childItemDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'SalesOrder'],
            ],
        ], 'SalesOrderItem');

        $restoreDefs = $this->createMock(Defs::class);
        $restoreDefs->method('getEntity')->with('SalesOrder')->willReturn($parentOrderDefs);
        $restoreDefs->method('tryGetEntity')->with('SalesOrderItem')->willReturn($childItemDefs);

        $capturedSelect = null;
        $relSb = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
        $relSb->method('sth')->willReturnSelf();
        $relSb->method('where')->willReturnSelf();
        $relSb->method('find')->willReturn(new EntityCollection([]));
        $rel = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $rel->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedSelect, $relSb): \Espo\ORM\Repository\RDBRelationSelectBuilder {
                $capturedSelect = $q;

                return $relSb;
            }
        );

        $restoreTx = $this->createMock(TransactionManager::class);
        $restoreTx->method('run')->willReturnCallback(static fn (\Closure $fn): mixed => $fn());

        $restoreEm = $this->createMock(EntityManager::class);
        $restoreEm->method('getTransactionManager')->willReturn($restoreTx);
        $restoreEm->method('getDefs')->willReturn($restoreDefs);
        $restoreEm->method('getRDBRepository')->with('SalesOrder')->willReturn($this->createMock(RDBRepository::class));
        $restoreEm->method('getRelation')->with($this->anything(), 'items')->willReturn($rel);

        $parentEntity = new \Espo\Core\ORM\Entity('SalesOrder', [
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
            ],
        ]);
        $parentEntity->set([
            Attribute::ID => 'so-1',
            Attribute::DELETED => true,
            'modifiedAt' => '2026-12-20 10:00:00',
        ]);

        $restoreInstance = new DefaultRestorer($restoreEm, $metadata, $this->createMock(RestorerFactory::class));
        $restoreInstance->restore($parentEntity);

        $this->assertInstanceOf(Select::class, $capturedSelect);
        $this->assertSame(
            'sales_order_item',
            $capturedSelect->getFromAlias(),
            'R2b Finding #1: restoreRelatedLink() must explicitly set snake_case fromAlias matching toDbName().'
        );
    }

    public function testQa0010AttachmentBasenameSourceIdConflictDanglingSymlinkAndQueryHelperSubclass(): void
    {
        // 1. QA MEDIUM-1: EspoUploadDir must reject sourceId containing path separators or '.' / '..'.
        $uploadDir = new EspoUploadDir(new FileManager());

        foreach (['x/victim123', 'x\\victim123', '..', '.'] as $badSourceId) {
            $badAtt = $this->createMock(StorageAttachment::class);
            $badAtt->method('getSourceId')->willReturn($badSourceId);

            $caughtBadSource = false;
            try {
                $uploadDir->getLocalFilePath($badAtt);
            } catch (FileError) {
                $caughtBadSource = true;
            }
            $this->assertTrue(
                $caughtBadSource,
                "QA MEDIUM-1: EspoUploadDir must reject unsafe sourceId '$badSourceId' with FileError."
            );
        }

        // 2. QA MEDIUM-1: Repositories\Attachment conflict check & cleanupOrphanStoredFile() AND RemoveFile
        //    must include basename($sourceId) in DB OR clause and reject path-separator sourceId for EspoUploadDir.
        $attDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'sourceId' => ['type' => AttributeType::VARCHAR],
                'storage' => ['type' => AttributeType::VARCHAR],
                'storageFilePath' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
                'contents' => ['type' => AttributeType::TEXT, 'notStorable' => true],
            ],
        ];
        $attWithSlash = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attWithSlash->set([
            'id' => 'att-new-1',
            'sourceId' => 'evil/victim123',
            'storage' => EspoUploadDir::NAME,
        ]);

        $capturedSelects = [];
        $txMgr = $this->createMock(TransactionManager::class);
        $txMgr->method('isStarted')->willReturn(false);

        $attSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $attSelectBuilder->method('limit')->willReturnSelf();
        $attSelectBuilder->method('forShare')->willReturnSelf();
        $attSelectBuilder->method('findOne')->willReturn(null);
        $attSelectBuilder->method('count')->willReturn(1);

        $attRepoMock = $this->createMock(RDBRepository::class);
        $attRepoMock->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedSelects, $attSelectBuilder): RDBSelectBuilder {
                $capturedSelects[] = $q->getRaw();

                return $attSelectBuilder;
            }
        );
        $attRepoMock->method('where')->willReturnCallback(
            static function (array $w) use (&$capturedSelects, $attSelectBuilder): RDBSelectBuilder {
                $capturedSelects[] = ['whereClause' => $w];

                return $attSelectBuilder;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txMgr);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepoMock);

        $fs = $this->createMock(FileStorageManager::class);
        $fs->method('exists')->willReturn(false);
        $fs->expects($this->never())->method('unlink');

        $refAttRepo = new ReflectionClass(AttachmentRepository::class);
        /** @var AttachmentRepository $repoInst */
        $repoInst = $refAttRepo->newInstanceWithoutConstructor();
        $refAttRepo->getProperty('entityManager')->setValue($repoInst, $em);
        $refAttRepo->getProperty('fileStorageManager')->setValue($repoInst, $fs);

        $mAssert = new ReflectionMethod(AttachmentRepository::class, 'assertNoExistingStoredFileConflict');
        $caughtSlashConflict = false;
        try {
            $mAssert->invoke($repoInst, $attWithSlash);
        } catch (Conflict) {
            $caughtSlashConflict = true;
        }
        $this->assertTrue(
            $caughtSlashConflict,
            'QA MEDIUM-1: assertNoExistingStoredFileConflict() must reject path-separator sourceId on EspoUploadDir with Conflict.'
        );

        // Orphan cleanup & RemoveFile on legacy slash sourceId MUST include basename 'victim123' in DB OR refCount!
        $mCleanup = new ReflectionMethod(AttachmentRepository::class, 'cleanupOrphanStoredFile');
        $mCleanup->invoke($repoInst, $attWithSlash);
        $this->assertNotEmpty($capturedSelects);
        $cleanupJson = (string) json_encode(end($capturedSelects));
        $this->assertStringContainsString(
            'victim123',
            $cleanupJson,
            'QA MEDIUM-1: cleanupOrphanStoredFile() DB refCount query must include basename($sourceId).'
        );

        $capturedSelects = [];
        $removeHook = new RemoveFile(
            $this->createMock(Metadata::class),
            $em,
            new FileManager(),
            $fs,
        );
        $removeHook->afterRemove($attWithSlash, RemoveOptions::fromAssoc([]));
        $this->assertNotEmpty($capturedSelects);
        $removeJson = (string) json_encode(end($capturedSelects));
        $this->assertStringContainsString(
            'victim123',
            $removeJson,
            'QA MEDIUM-1: RemoveFile::removeFileIfUnreferenced() DB refCount query must include basename($sourceId).'
        );

        // 3. QA LOW-1 + LOW-2: publishExclusive() fopen('xb') fallback path AND dangling symlink -> Conflict (409), not FileError (500).
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'w226d-xb-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $targetFile = $tmpDir . DIRECTORY_SEPARATOR . 'att-xb-1';
        $danglingLink = $tmpDir . DIRECTORY_SEPARATOR . 'att-dangling';

        try {
            $xbStorage = new class (new FileManager(), $targetFile) extends EspoUploadDir {
                public int $hardLinkCalls = 0;

                public function __construct(FileManager $fm, private string $path)
                {
                    parent::__construct($fm);
                }

                protected function getFilePath(StorageAttachment $attachment): string
                {
                    return $this->path;
                }

                protected function createHardLink(string $tmpPath, string $filePath): bool
                {
                    $this->hardLinkCalls++;

                    return false; // force fopen('xb') fallback branch!
                }
            };

            $storageAtt = $this->createMock(StorageAttachment::class);
            $storageAtt->method('getSourceId')->willReturn('att-xb-1');

            $xbStorage->putStreamExclusive($storageAtt, Utils::streamFor('xb-fallback-content'));
            $this->assertSame(1, $xbStorage->hardLinkCalls);
            $this->assertSame('xb-fallback-content', file_get_contents($targetFile));

            $caughtXbConflict = false;
            try {
                $xbStorage->putStreamExclusive($storageAtt, Utils::streamFor('xb-overwrite'));
            } catch (Conflict) {
                $caughtXbConflict = true;
            }
            $this->assertTrue($caughtXbConflict, 'QA LOW-2: fopen(xb) fallback must throw Conflict when destination already exists.');
            $this->assertSame('xb-fallback-content', file_get_contents($targetFile));

            // Dangling symlink (skip cleanly only if OS/privilege refuses symlink creation).
            if (@symlink($tmpDir . DIRECTORY_SEPARATOR . 'non-existent-target', $danglingLink)) {
                $danglingStorage = new class (new FileManager(), $danglingLink) extends EspoUploadDir {
                    public function __construct(FileManager $fm, private string $path)
                    {
                        parent::__construct($fm);
                    }

                    protected function getFilePath(StorageAttachment $attachment): string
                    {
                        return $this->path;
                    }
                };
                $caughtDanglingConflict = false;
                try {
                    $danglingStorage->putStreamExclusive($storageAtt, Utils::streamFor('into-dangling'));
                } catch (Conflict) {
                    $caughtDanglingConflict = true;
                }
                $this->assertTrue(
                    $caughtDanglingConflict,
                    'QA LOW-1: publishExclusive() must throw Conflict (not FileError) on dangling symlink.'
                );
            }
        } finally {
            @unlink($targetFile);
            @unlink($danglingLink);
            @rmdir($tmpDir);
        }

        // 4. QA MEDIUM-3: QueryHelper::hasCreatedByBoolFilter() must detect subclasses of SkipOwn / OnlyMy!
        $customSkipOwn = new class () extends \Espo\Classes\Select\Note\BoolFilters\SkipOwn {
            public function __construct() {}
        };
        $customOnlyMy = new class () extends \Espo\Core\Select\Bool\Filters\OnlyMy {
            public function __construct() {}
        };

        $qhMetadata = $this->createMock(Metadata::class);
        $qhMetadata->method('get')->willReturnCallback(
            static function (array|string $path) use ($customSkipOwn, $customOnlyMy): mixed {
                $k = is_array($path) ? implode('.', $path) : $path;

                return match ($k) {
                    'selectDefs.Note.boolFilterClassNameMap.customSkipSub' => $customSkipOwn::class,
                    'app.select.boolFilterClassNameMap.customOnlyMySub' => $customOnlyMy::class,
                    default => null,
                };
            }
        );

        $aclNoCreatedBy = $this->createMock(Acl::class);
        $aclNoCreatedBy->method('checkField')->willReturn(false);
        $aclNoCreatedBy->method('getScopeForbiddenFieldList')->willReturn(['createdBy']);
        $aclNoCreatedBy->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoCreatedBy->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn(['createdBy']);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $qh = new QueryHelper(
            $this->createMock(EntityManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclMgr,
            $this->createMock(StreamRecordHelper::class),
            $this->createMock(WhereScanner::class),
        );
        $qh->setAcl($aclNoCreatedBy);
        $qh->setUser($user);
        $qh->setMetadata($qhMetadata);

        foreach (['customSkipSub', 'customOnlyMySub'] as $subFilter) {
            $caughtSub = false;
            try {
                $qh->applyNoteListSecurityGuards(
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withBoolFilterList([$subFilter])
                );
            } catch (Forbidden) {
                $caughtSub = true;
            }
            $this->assertTrue(
                $caughtSub,
                "QA MEDIUM-3: QueryHelper must detect boolFilter '$subFilter' mapped to SkipOwn/OnlyMy subclass."
            );
        }
    }
}
