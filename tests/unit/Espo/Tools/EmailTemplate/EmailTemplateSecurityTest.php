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

namespace tests\unit\Espo\Tools\EmailTemplate;

use Espo\Binding;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\ApplicationState;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Binding\BindingData;
use Espo\Core\Container;
use Espo\Core\Currency\PrecisionProvider;
use Espo\Core\Entities\Person;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Helper;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Output\Filter as OutputFilter;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\ServiceFactory as CoreServiceFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\NumberUtil;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\EmailTemplate;
use Espo\Entities\Note;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\Api\GetInsertFieldData;
use Espo\Tools\EmailTemplate\Api\PostPrepare;
use Espo\Tools\EmailTemplate\Data;
use Espo\Tools\EmailTemplate\EntityMapProvider;
use Espo\Tools\EmailTemplate\Formatter;
use Espo\Tools\EmailTemplate\InsertField\Service as InsertFieldService;
use Espo\Tools\EmailTemplate\Params;
use Espo\Tools\EmailTemplate\Placeholder;
use Espo\Tools\EmailTemplate\PlaceholdersProvider;
use Espo\Tools\EmailTemplate\Processor;
use Espo\Tools\EmailTemplate\Result;
use Espo\Tools\EmailTemplate\Service;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use stdClass;

class EmailTemplateSecurityTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $values
     * @param array<string, array<string, mixed>> $relations
     */
    private function createTestEntity(
        string $entityType,
        array $values = [],
        array $relations = [],
    ): BaseEntity {
        $attributes = [];

        foreach ($values as $attr => $val) {
            $type = match (true) {
                is_bool($val) => Entity::BOOL,
                is_int($val) => Entity::INT,
                default => Entity::VARCHAR,
            };

            $attributes[$attr] = ['type' => $type];
        }

        if (!isset($attributes['id'])) {
            $attributes['id'] = ['type' => Entity::ID];
        }

        $defs = [
            'attributes' => $attributes,
            'relations' => $relations,
        ];

        $entity = new BaseEntity($entityType, $defs);
        $entity->set($values);

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTestUser(string $id, array $values = []): User
    {
        $attributes = [
            'id' => ['type' => Entity::ID],
            'name' => ['type' => Entity::VARCHAR],
            'userName' => ['type' => Entity::VARCHAR],
        ];

        foreach ($values as $attr => $val) {
            if (!isset($attributes[$attr])) {
                $attributes[$attr] = ['type' => Entity::VARCHAR];
            }
        }

        $user = new User(
            User::ENTITY_TYPE,
            ['attributes' => $attributes],
            $this->createMock(EntityManager::class),
            $this->createMock(Helper::class),
        );
        $user->set(array_merge(['id' => $id], $values));

        return $user;
    }

    private function createTestTemplate(string $subject, string $body, bool $isHtml = false): EmailTemplate
    {
        $template = new EmailTemplate(EmailTemplate::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'subject' => ['type' => Entity::VARCHAR],
                'body' => ['type' => Entity::TEXT],
                'isHtml' => ['type' => Entity::BOOL],
            ],
        ]);
        $template->set([
            'id' => 'tpl-1',
            'subject' => $subject,
            'body' => $body,
            'isHtml' => $isHtml,
        ]);

        return $template;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTestAttachment(array $values = []): Attachment
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'role' => ['type' => Entity::VARCHAR],
                'sourceId' => ['type' => Entity::FOREIGN_ID],
                'storage' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::VARCHAR],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedName' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'modifiedById' => ['type' => Entity::FOREIGN_ID],
                'modifiedByName' => ['type' => Entity::VARCHAR],
                'modifiedAt' => ['type' => Entity::DATETIME],
                'isBeingUploaded' => ['type' => Entity::BOOL],
                'field' => ['type' => Entity::VARCHAR],
                'global' => ['type' => Entity::BOOL],
            ],
        ];

        $attachment = new Attachment(Attachment::ENTITY_TYPE, $defs);
        $attachment->set($values);

        return $attachment;
    }

    /**
     * @return Formatter&MockObject
     */
    private function createSimpleFormatter(): Formatter
    {
        $formatter = $this->createMock(Formatter::class);
        $formatter->method('formatAttributeValue')
            ->willReturnCallback(static function (Entity $entity, string $attribute): ?string {
                $val = $entity->get($attribute);

                if ($val === null || !is_scalar($val)) {
                    return null;
                }

                return (string) $val;
            });

        return $formatter;
    }

    private function createUserAclManagerProvider(AclManager $aclManager): UserAclManagerProvider
    {
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        return $provider;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createProcessor(array $overrides = []): Processor
    {
        $formatter = $overrides['formatter'] ?? $this->createSimpleFormatter();

        $entityManager = $overrides['entityManager'] ?? $this->createMock(EntityManager::class);

        if (!isset($overrides['entityManager'])) {
            $defs = $this->createMock(Defs::class);
            $defs->method('tryGetEntity')->willReturn(null);
            $entityManager->method('getDefs')->willReturn($defs);
        }

        $aclManager = $overrides['aclManager'] ?? $this->createMock(AclManager::class);

        if (!isset($overrides['aclManager'])) {
            $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
            $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
            $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        }

        $recordServiceContainer = $overrides['recordServiceContainer'] ?? $this->createMock(ServiceContainer::class);
        $config = $overrides['config'] ?? $this->createMock(Config::class);
        $fileStorageManager = $overrides['fileStorageManager'] ?? $this->createMock(FileStorageManager::class);
        $containerUser = $overrides['user'] ?? $this->createTestUser('admin-1', ['name' => 'Admin']);
        $htmlizerFactory = $overrides['htmlizerFactory'] ?? $this->createMock(HtmlizerFactory::class);

        $placeholdersProvider = $overrides['placeholdersProvider'] ?? $this->createMock(PlaceholdersProvider::class);

        if (!isset($overrides['placeholdersProvider'])) {
            $placeholdersProvider->method('get')->willReturn([]);
        }

        $entityMapProvider = $overrides['entityMapProvider'] ?? $this->createMock(EntityMapProvider::class);

        if (!isset($overrides['entityMapProvider'])) {
            $entityMapProvider->method('get')->willReturn([]);
        }

        $userAclManagerProvider = array_key_exists('userAclManagerProvider', $overrides)
            ? $overrides['userAclManagerProvider']
            : $this->createUserAclManagerProvider($aclManager);
        $recordServiceFactory = array_key_exists('recordServiceFactory', $overrides)
            ? $overrides['recordServiceFactory']
            : null;
        $metadata = array_key_exists('metadata', $overrides)
            ? $overrides['metadata']
            : null;
        $injectableFactory = array_key_exists('injectableFactory', $overrides) ? $overrides['injectableFactory'] : null;

        $processor = new Processor(
            $formatter,
            $entityManager,
            $aclManager,
            $recordServiceContainer,
            $config,
            $fileStorageManager,
            $containerUser,
            $htmlizerFactory,
            $placeholdersProvider,
            $entityMapProvider,
            $userAclManagerProvider,
            $recordServiceFactory,
            $metadata,
        );

        if ($injectableFactory instanceof InjectableFactory) {
            $processor->setInjectableFactory($injectableFactory);
        }

        return $processor;
    }

    // -------------------------------------------------------------------------
    // 1. Processor::prepare() — Wrong-User ACL Bypass & Pre-Supplied Entities
    // -------------------------------------------------------------------------

    public function testProcessorPrepareEmailAddressUsesDataUserInsteadOfContainerUser(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);

        $contact = new Contact(
            Contact::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'name' => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(Helper::class),
        );
        $contact->set(['id' => 'c-1', 'firstName' => 'SecretFirst', 'name' => 'Secret Contact']);

        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->method('getEntityByAddress')
            ->with('secret@example.com', null, [
                Contact::ENTITY_TYPE,
                'Lead',
                Account::ENTITY_TYPE,
                User::ENTITY_TYPE,
            ])
            ->willReturn($contact);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($emailAddressRepo);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        // Container user (admin) would pass, targetUser must be denied!
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u): bool => $u === $adminUser);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static fn (User $u): bool => $u === $adminUser);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'user' => $adminUser,
        ]);

        $template = $this->createTestTemplate('Hi {Contact.name}', 'Hello {Person.firstName}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withEmailAddress('secret@example.com');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Hi {Contact.name}', $result->getSubject());
        $this->assertSame('Hello ', $result->getBody());
    }

    public function testProcessorPrepareParentByIdUsesDataUserAndChecksAclBeforeLoadAdditionalFields(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Secret Corp']);

        $entityDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($entityDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Account::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Account::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')->with(Account::ENTITY_TYPE)->willReturn($recordService);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u): bool => $u === $adminUser);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static function (User $u, string|Entity $subject): bool {
                if (is_string($subject)) {
                    return true;
                }

                return $u->getId() === 'admin-1';
            });

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'user' => $adminUser,
        ]);

        $template = $this->createTestTemplate('{Account.name}', '{Parent.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withParentType(Account::ENTITY_TYPE)
            ->withParentId('acc-1');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Account.name}', $result->getSubject());
        $this->assertSame('{Parent.name}', $result->getBody());
    }

    public function testProcessorPrepareRelatedByIdUsesDataUserInsteadOfContainerUser(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $opp = $this->createTestEntity(Opportunity::ENTITY_TYPE, ['id' => 'opp-1', 'name' => 'Secret Deal']);

        $entityDefs = EntityDefs::fromRaw([], Opportunity::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($entityDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Opportunity::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Opportunity::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->method('getEntityById')->with(Opportunity::ENTITY_TYPE, 'opp-1')->willReturn($opp);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u): bool => $u === $adminUser);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static function (User $u, string|Entity $subject) use ($adminUser): bool {
                if (is_string($subject)) {
                    return true;
                }

                return $u === $adminUser;
            });

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'user' => $adminUser,
        ]);

        $template = $this->createTestTemplate('{Opportunity.name}', 'Body {Opportunity.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withRelatedType(Opportunity::ENTITY_TYPE)
            ->withRelatedId('opp-1');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Opportunity.name}', $result->getSubject());
        $this->assertSame('Body {Opportunity.name}', $result->getBody());
    }

    public function testProcessorPreparePreSuppliedParentDeniedByAclIsDropped(): void
    {
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $secretAccount = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-9', 'name' => 'Top Secret']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('tryCheck')
            ->with($targetUser, $secretAccount, Table::ACTION_READ)
            ->willReturn(false);

        $entityMapProvider = $this->createMock(EntityMapProvider::class);
        $entityMapProvider->expects($this->never())->method('get');

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->expects($this->never())->method('createForUser');
        $htmlizerFactory->expects($this->never())->method('createNoAcl');

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'entityMapProvider' => $entityMapProvider,
            'htmlizerFactory' => $htmlizerFactory,
            'user' => $targetUser,
        ]);

        $template = $this->createTestTemplate('{{name}} {Account.name}', '{Parent.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withParent($secretAccount);

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{{name}} {Account.name}', $result->getSubject());
        $this->assertSame('{Parent.name}', $result->getBody());
    }

    public function testProcessorPreparePreSuppliedEntityHashDeniedByAclIsDropped(): void
    {
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $otherUser = $this->createTestUser('user-99', ['name' => 'Other Secret User']);
        $secretAccount = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-9', 'name' => 'Top Secret']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('tryCheck')
            ->willReturn(false);

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'user' => $targetUser,
        ]);

        $template = $this->createTestTemplate('{Account.name} {Parent.name}', '{User.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withEntityHash([
                Account::ENTITY_TYPE => $secretAccount,
                'Parent' => $secretAccount,
                User::ENTITY_TYPE => $otherUser,
            ]);

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Account.name} {Parent.name}', $result->getSubject());
        $this->assertSame('Regular User', $result->getBody());
    }

    public function testProcessorPreparePreSuppliedParentAllowedWhenApplyAclIsFalse(): void
    {
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Public Corp']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->expects($this->never())->method('tryCheck');

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'user' => $targetUser,
        ]);

        $template = $this->createTestTemplate('{Account.name}', '{Parent.name}');
        $params = Params::create()->withApplyAcl(false);
        $data = Data::create()
            ->withUser($targetUser)
            ->withParent($account);

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Public Corp', $result->getSubject());
        $this->assertSame('Public Corp', $result->getBody());
    }

    // -------------------------------------------------------------------------
    // 2. Processor::prepare() — Entity Type / ID Validation & Scope ACL
    // -------------------------------------------------------------------------

    public function testProcessorPrepareSkipsNonExistentParentAndRelatedEntityTypeWithoutCrashing(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $processor = $this->createProcessor(['entityManager' => $entityManager]);

        $template = $this->createTestTemplate('Hello', 'World');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withParentType('NonExistentScope')
            ->withParentId('id-1')
            ->withRelatedType('FakeScope')
            ->withRelatedId('id-2');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Hello', $result->getSubject());
        $this->assertSame('World', $result->getBody());
    }

    public function testProcessorPrepareSkipsSkipRebuildAndNonRdbEntityTypes(): void
    {
        $settingsDefs = EntityDefs::fromRaw(['skipRebuild' => true], 'Settings');
        $nonRdbDefs = EntityDefs::fromRaw([], 'NonRdbEntity');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                ['Settings', $settingsDefs],
                ['NonRdbEntity', $nonRdbDefs],
            ]);

        $nonRdbRepo = $this->createMock(Repository::class);
        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => in_array($t, ['Settings', 'NonRdbEntity'], true));
        $entityManager->method('getRepository')
            ->willReturnMap([
                ['Settings', $rdbRepo],
                ['NonRdbEntity', $nonRdbRepo],
            ]);
        $entityManager->expects($this->never())->method('getEntityById');

        $processor = $this->createProcessor(['entityManager' => $entityManager]);

        $template = $this->createTestTemplate('Subj', 'Body');
        $params = Params::create()->withApplyAcl(false);
        $data = Data::create()
            ->withParentType('Settings')
            ->withParentId('1')
            ->withRelatedType('NonRdbEntity')
            ->withRelatedId('2');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Subj', $result->getSubject());
    }

    public function testProcessorPrepareSkipsUntrimmedParentAndRelatedParams(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->expects($this->never())->method('getEntityById');

        $processor = $this->createProcessor(['entityManager' => $entityManager]);

        $template = $this->createTestTemplate('Subj', 'Body');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withParentType(' Account ')
            ->withParentId('id-1')
            ->withRelatedType('Contact')
            ->withRelatedId(' id-2 ');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Subj', $result->getSubject());
    }

    public function testProcessorPrepareChecksScopeAclBeforeFetchingParentAndRelatedById(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'No Access User']);

        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);
        $contactDefs = EntityDefs::fromRaw([], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [Contact::ENTITY_TYPE, $contactDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturn(false);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{Account.name}', '{Contact.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($user)
            ->withParentType(Account::ENTITY_TYPE)
            ->withParentId('acc-1')
            ->withRelatedType(Contact::ENTITY_TYPE)
            ->withRelatedId('cnt-1');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Account.name}', $result->getSubject());
        $this->assertSame('{Contact.name}', $result->getBody());
    }

    public function testProcessorPrepareHandlesNotImplementedViaTryCheck(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Secret']);

        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($accountDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willThrowException(new NotImplemented());
        $aclManager->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $subject): bool => is_string($subject));

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{Account.name}', 'Body');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($user)
            ->withRelatedType(Account::ENTITY_TYPE)
            ->withRelatedId('acc-1');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Account.name}', $result->getSubject());
    }

    // -------------------------------------------------------------------------
    // 3. Processor::copyAttachments() — Ownership, isBeingUploaded, Field Stripping
    // -------------------------------------------------------------------------

    public function testProcessorCopyAttachmentsSkipsBeingUploadedStripsMetadataAndSetsCreatedById(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $requestUser = $this->createTestUser('user-42', ['name' => 'Sender User']);

        $uploadingAttachment = $this->createTestAttachment([
            'id' => 'att-uploading',
            'name' => 'partial.tmp',
            'isBeingUploaded' => true,
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        $readyAttachment = $this->createTestAttachment([
            'id' => 'att-orig',
            'name' => 'brochure.pdf',
            'type' => 'application/pdf',
            'size' => 2048,
            'role' => Attachment::ROLE_ATTACHMENT,
            'sourceId' => 'src-orig',
            'storage' => 'EspoUploadDir',
            'parentType' => EmailTemplate::ENTITY_TYPE,
            'parentId' => 'tpl-1',
            'parentName' => 'Template 1',
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => 'acc-secret',
            'relatedName' => 'Secret Account',
            'createdById' => 'admin-1',
            'createdByName' => 'Admin',
            'createdAt' => '2025-01-01 00:00:00',
            'modifiedById' => 'admin-1',
            'modifiedByName' => 'Admin',
            'modifiedAt' => '2025-01-02 00:00:00',
            'isBeingUploaded' => false,
            'field' => 'attachments',
            'global' => true,
        ]);

        $clone = $this->createTestAttachment();

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->expects($this->once())
            ->method('getNew')
            ->willReturn($clone);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('find')
            ->willReturn(new EntityCollection([$uploadingAttachment, $readyAttachment], Attachment::ENTITY_TYPE));

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $savedOptions = null;

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRelation')
            ->with($this->isInstanceOf(EmailTemplate::class), 'attachments')
            ->willReturn($relation);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($attachmentRepo);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(static function (Entity $entity, array $options) use (&$savedOptions): void {
                $savedOptions = $options;
            });

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')
            ->willReturnCallback(static fn (Attachment $a): bool => $a->getId() === 'att-orig');

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'fileStorageManager' => $fileStorageManager,
            'user' => $adminUser,
        ]);

        $template = $this->createTestTemplate('Subj', 'Body');
        $params = Params::create()
            ->withApplyAcl(false)
            ->withCopyAttachments(true);
        $data = Data::create()->withUser($requestUser);

        $result = $processor->process($template, $params, $data);

        $copied = $result->getAttachmentList();
        $this->assertCount(1, $copied);
        $this->assertSame($clone, $copied[0]);

        // Preserved file properties
        $this->assertSame('brochure.pdf', $clone->getName());
        $this->assertSame('application/pdf', $clone->getType());
        $this->assertSame(2048, $clone->getSize());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $clone->getRole());
        $this->assertSame('src-orig', $clone->getSourceId());
        $this->assertSame('EspoUploadDir', $clone->getStorage());

        // Stripped ownership, link, upload, and global fields
        $this->assertFalse($clone->has('id'));
        $this->assertNull($clone->get('parentType'));
        $this->assertNull($clone->get('parentId'));
        $this->assertNull($clone->get('parentName'));
        $this->assertNull($clone->get('relatedType'));
        $this->assertNull($clone->get('relatedId'));
        $this->assertNull($clone->get('relatedName'));
        $this->assertNull($clone->get('createdById'));
        $this->assertNull($clone->get('createdByName'));
        $this->assertNull($clone->get('createdAt'));
        $this->assertNull($clone->get('modifiedById'));
        $this->assertNull($clone->get('modifiedByName'));
        $this->assertNull($clone->get('modifiedAt'));
        $this->assertNull($clone->get('field'));
        $this->assertFalse((bool) $clone->get('isBeingUploaded'));
        $this->assertFalse((bool) $clone->get('global'));

        // Saved with requesting user ownership
        $this->assertSame([SaveOption::CREATED_BY_ID => 'user-42'], $savedOptions);
    }

    // -------------------------------------------------------------------------
    // 4. Processor::processLinks() & EntityMapProvider — ACL & Safety
    // -------------------------------------------------------------------------

    public function testProcessorProcessLinksEnforcesForbiddenLinkListCheckFieldAndTryCheck(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);

        $account = $this->createTestEntity(
            Account::ENTITY_TYPE,
            ['id' => 'acc-1', 'name' => 'Main Account'],
            [
                'forbiddenLink' => ['type' => Entity::BELONGS_TO],
                'deniedByCheckField' => ['type' => Entity::BELONGS_TO],
                'unauthorizedTargetLink' => ['type' => Entity::BELONGS_TO],
            ]
        );

        $secretRelated = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-9', 'name' => 'Hidden Contact']);

        $accountDefs = EntityDefs::fromRaw([
            'relations' => [
                'forbiddenLink' => ['type' => Entity::BELONGS_TO],
                'deniedByCheckField' => ['type' => Entity::BELONGS_TO],
                'unauthorizedTargetLink' => ['type' => Entity::BELONGS_TO],
            ],
            'fields' => [
                'deniedByCheckField' => ['type' => 'link'],
            ],
        ], Account::ENTITY_TYPE);

        $userDefs = EntityDefs::fromRaw(['relations' => [], 'fields' => []], User::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [User::ENTITY_TYPE, $userDefs],
            ]);
        $defs->method('getEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [User::ENTITY_TYPE, $userDefs],
            ]);

        $relationUnauthorized = $this->createMock(RDBRelation::class);
        $relationUnauthorized->expects($this->exactly(2))->method('findOne')->willReturn($secretRelated);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Account::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Account::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->exactly(2))
            ->method('getRelation')
            ->willReturnCallback(function (Entity $entity, string $link) use ($relationUnauthorized): RDBRelation {
                if ($link === 'forbiddenLink' || $link === 'deniedByCheckField') {
                    $this->fail("Relation '$link' should have been blocked before DB fetch.");
                }

                return $relationUnauthorized;
            });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')
            ->willReturnCallback(static fn (User $u, string $scope): array =>
                $scope === Account::ENTITY_TYPE ? ['forbiddenLink'] : []);
        $aclManager->expects($this->never())->method('checkLink');
        $aclManager->method('checkField')
            ->willReturnCallback(static fn (User $u, string $scope, string $field): bool =>
                $field !== 'deniedByCheckField');
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u, Entity $subject): bool =>
                $subject === $account);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $subject): bool =>
                $subject === $account);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')->willReturn($recordService);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate(
            '{Account.name} {Account.forbiddenLink.name} {Account.deniedByCheckField.name}',
            '{Account.unauthorizedTargetLink.name}'
        );
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($user)
            ->withParent($account);

        $result = $processor->process($template, $params, $data);

        $this->assertSame(
            'Main Account {Account.forbiddenLink.name} {Account.deniedByCheckField.name}',
            $result->getSubject()
        );
        $this->assertSame('{Account.unauthorizedTargetLink.name}', $result->getBody());
    }

    public function testProcessorProcessLinksHandlesMissingEntityDefsSafely(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $custom = $this->createTestEntity('UnknownCustomType', ['id' => 'x-1', 'name' => 'CustomVal']);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);
        $defs->method('getEntity')->willThrowException(new RuntimeException("Entity type does not exist."));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{UnknownCustomType.name}', 'Body');
        $params = Params::create()->withApplyAcl(false);
        $data = Data::create()
            ->withUser($user)
            ->withParent($custom);

        $result = $processor->process($template, $params, $data);

        $this->assertSame('CustomVal', $result->getSubject());
    }

    public function testEntityMapProviderEnforcesGlobalRestrictionEvenWhenApplyAclIsFalse(): void
    {
        $user = $this->createTestUser('user-1');
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1']);

        $contactDefs = EntityDefs::fromRaw([
            'relations' => [
                'restrictedAccount' => ['type' => Entity::BELONGS_TO],
            ],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with(Contact::ENTITY_TYPE)->willReturn($contactDefs);
        $defs->method('getEntity')->with(Contact::ENTITY_TYPE)->willReturn($contactDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getRelation');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('getScopeRestrictedLinkList')
            ->with(Contact::ENTITY_TYPE, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ])
            ->willReturn(['restrictedAccount']);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [Account::ENTITY_TYPE => 'restrictedAccount'];
                }

                return is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[1] ?? null) === Contact::ENTITY_TYPE;
            });

        $serviceContainer = $this->createMock(ServiceContainer::class);

        $provider = new EntityMapProvider(
            $entityManager,
            $aclManager,
            $serviceContainer,
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );

        $result = $provider->get($contact, $user, false);

        $this->assertSame([], $result);
    }

    public function testEntityMapProviderSkipsEntityWithoutId(): void
    {
        $user = $this->createTestUser('user-1');
        $unsavedContact = $this->createTestEntity(Contact::ENTITY_TYPE, ['name' => 'Unsaved']);

        $contactDefs = EntityDefs::fromRaw([
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO],
            ],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($contactDefs);
        $defs->method('getEntity')->willReturn($contactDefs);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->expects($this->never())->method('getRelation');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('app.emailTemplate.entityLinkMapping.Contact')
            ->willReturn([Account::ENTITY_TYPE => 'account']);

        $serviceContainer = $this->createMock(ServiceContainer::class);

        $provider = new EntityMapProvider(
            $entityManager,
            $aclManager,
            $serviceContainer,
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );

        $this->assertSame([], $provider->get($unsavedContact, $user, false));
    }

    public function testEntityMapProviderHandlesMissingDefsOrMissingRelationSafely(): void
    {
        $user = $this->createTestUser('user-1');
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1']);

        // Missing entity defs
        $defsMissing = $this->createMock(Defs::class);
        $defsMissing->method('tryGetEntity')->willReturn(null);
        $defsMissing->method('getEntity')->willThrowException(new RuntimeException('Entity not found'));

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getDefs')->willReturn($defsMissing);
        $em1->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $em1->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $em1->expects($this->never())->method('getRelation');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [Account::ENTITY_TYPE => 'missingLink'];
                }

                return is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[1] ?? null) === Contact::ENTITY_TYPE;
            });

        $provider1 = new EntityMapProvider(
            $em1,
            $aclManager,
            $this->createMock(ServiceContainer::class),
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );
        $this->assertSame([], $provider1->get($contact, $user, false));

        // Existing entity defs, missing relation
        $defsNoRel = $this->createMock(Defs::class);
        $entityDefsNoRel = EntityDefs::fromRaw(['relations' => []], Contact::ENTITY_TYPE);
        $defsNoRel->method('tryGetEntity')->willReturn($entityDefsNoRel);
        $defsNoRel->method('getEntity')->willReturn($entityDefsNoRel);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getDefs')->willReturn($defsNoRel);
        $em2->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $em2->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $em2->expects($this->never())->method('getRelation');

        $provider2 = new EntityMapProvider(
            $em2,
            $aclManager,
            $this->createMock(ServiceContainer::class),
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );
        $this->assertSame([], $provider2->get($contact, $user, false));
    }

    public function testEntityMapProviderEnforcesCheckLinkAndTryCheckWhenApplyAclIsTrue(): void
    {
        $user = $this->createTestUser('user-1');
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1']);

        $contactDefs = EntityDefs::fromRaw([
            'relations' => [
                'blockedLink' => ['type' => Entity::BELONGS_TO],
                'account' => ['type' => Entity::BELONGS_TO],
            ],
            'fields' => [],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($contactDefs);
        $defs->method('getEntity')->willReturn($contactDefs);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('findOne')->willReturn($account);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->once())
            ->method('getRelation')
            ->willReturnCallback(function (Entity $entity, string $link) use ($relation): RDBRelation {
                if ($link === 'blockedLink') {
                    $this->fail("Link 'blockedLink' must be denied by checkLink before DB query.");
                }

                return $relation;
            });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('checkLink')
            ->willReturnCallback(static fn (User $u, string $scope, string $link): bool =>
                $link !== 'blockedLink');
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $account)
            ->willThrowException(new NotImplemented());

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [
                        'Blocked' => 'blockedLink',
                        Account::ENTITY_TYPE => 'account',
                    ];
                }

                return is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[1] ?? null) === Contact::ENTITY_TYPE;
            });

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->expects($this->never())->method('get');

        $recordServiceFactory = $this->createMock(ServiceFactory::class);
        $recordServiceFactory->expects($this->never())->method('createForUser');

        $provider = new EntityMapProvider(
            $entityManager,
            $aclManager,
            $serviceContainer,
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );

        $this->assertSame([], $provider->get($contact, $user, true));
    }

    // -------------------------------------------------------------------------
    // 5. Tools\EmailTemplate\Service::process() — Oracle & Input Validation
    // -------------------------------------------------------------------------

    public function testServiceProcessRejectsEmptyAndUntrimmedIdWithBadRequest(): void
    {
        $processor = $this->createMock(Processor::class);
        $user = $this->createTestUser('user-1');
        $acl = $this->createMock(Acl::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $service = new Service($processor, $user, $acl, $entityManager);

        foreach (['', '   ', ' tpl-1', 'tpl-1 '] as $badId) {
            try {
                $service->process($badId, Data::create());
                $this->fail("Expected BadRequest for ID: " . var_export($badId, true));
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testServiceProcessChecksScopeAclBeforeDbFetchPreventingExistenceOracle(): void
    {
        $processor = $this->createMock(Processor::class);
        $user = $this->createTestUser('user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->with(EmailTemplate::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $service = new Service($processor, $user, $acl, $entityManager);

        $this->expectException(ForbiddenSilent::class);

        $service->process('nonexistent-id-123', Data::create());
    }

    public function testServiceProcessUsesTryCheckForTemplateEntityAcl(): void
    {
        $processor = $this->createMock(Processor::class);
        $processor->expects($this->never())->method('process');

        $user = $this->createTestUser('user-1');
        $template = $this->createTestTemplate('Subj', 'Body');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willThrowException(new NotImplemented());
        $acl->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject, ?string $action): bool =>
                is_string($subject) && $action === Table::ACTION_READ);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(EmailTemplate::ENTITY_TYPE, 'tpl-1')
            ->willReturn($template);

        $service = new Service($processor, $user, $acl, $entityManager);

        $this->expectException(ForbiddenSilent::class);

        $service->process('tpl-1', Data::create());
    }

    // -------------------------------------------------------------------------
    // 6. PostPrepare::process() — Route & Body Validation
    // -------------------------------------------------------------------------

    public function testPostPrepareRejectsInvalidIdAndMalformedBodyParams(): void
    {
        $service = $this->createMock(Service::class);
        $service->expects($this->never())->method('process');

        $action = new PostPrepare($service);

        $badCases = [
            ['id' => '', 'body' => (object) []],
            ['id' => '  ', 'body' => (object) []],
            ['id' => ' tpl-1 ', 'body' => (object) []],
            ['id' => 'tpl-1', 'body' => (object) ['parentType' => ['Account']]],
            ['id' => 'tpl-1', 'body' => (object) ['parentId' => 123]],
            ['id' => 'tpl-1', 'body' => (object) ['relatedType' => (object) []]],
            ['id' => 'tpl-1', 'body' => (object) ['relatedId' => true]],
            ['id' => 'tpl-1', 'body' => (object) ['emailAddress' => 456]],
            ['id' => 'tpl-1', 'body' => (object) ['parentType' => '   ']],
            ['id' => 'tpl-1', 'body' => (object) ['parentType' => ' Account ']],
            ['id' => 'tpl-1', 'body' => (object) ['parentId' => ' id-1']],
            ['id' => 'tpl-1', 'body' => (object) ['relatedType' => "Contact\n"]],
            ['id' => 'tpl-1', 'body' => (object) ['relatedId' => 'id-2 ']],
        ];

        foreach ($badCases as $idx => $case) {
            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn($case['id']);
            $request->method('getParsedBody')->willReturn($case['body']);

            try {
                $action->process($request);
                $this->fail("Case #$idx did not throw BadRequest.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPostPrepareNormalizesEmptyOptionalStringsToNullAndAcceptsValidStrings(): void
    {
        $capturedData = null;

        $service = $this->createMock(Service::class);
        $service->expects($this->once())
            ->method('process')
            ->willReturnCallback(static function (string $id, Data $data) use (&$capturedData): Result {
                $capturedData = [$id, $data];

                return new Result('Subj', 'Body', false);
            });

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('tpl-1');
        $request->method('getParsedBody')->willReturn((object) [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => '',
            'relatedId' => null,
            'emailAddress' => 'user@example.com',
        ]);

        $action = new PostPrepare($service);
        $response = $action->process($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($capturedData);
        $this->assertSame('tpl-1', $capturedData[0]);
        /** @var Data $data */
        $data = $capturedData[1];
        $this->assertSame('Account', $data->getParentType());
        $this->assertSame('acc-1', $data->getParentId());
        $this->assertNull($data->getRelatedType());
        $this->assertNull($data->getRelatedId());
        $this->assertSame('user@example.com', $data->getEmailAddress());
    }

    // -------------------------------------------------------------------------
    // 7. InsertField\Service & GetInsertFieldData
    // -------------------------------------------------------------------------

    public function testInsertFieldServiceUsesTryCheckForEmailCreateScope(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willThrowException(new NotImplemented());
        $acl->method('tryCheck')
            ->with(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(false);

        $service = new InsertFieldService(
            $entityManager,
            $acl,
            $this->createMock(Formatter::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(ServiceContainer::class),
        );

        $this->expectException(Forbidden::class);

        $service->getData(Account::ENTITY_TYPE, 'acc-1', null);
    }

    public function testInsertFieldServiceGuardsInvalidSkipRebuildNonRdbAndUnauthorizedParentTypes(): void
    {
        $settingsDefs = EntityDefs::fromRaw(['skipRebuild' => true], 'Settings');
        $nonRdbDefs = EntityDefs::fromRaw([], 'NonRdb');
        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                ['Settings', $settingsDefs],
                ['NonRdb', $nonRdbDefs],
                [Account::ENTITY_TYPE, $accountDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $nonRdbRepo = $this->createMock(Repository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $type): bool => $type !== 'NonExistent');
        $entityManager->method('getRepository')
            ->willReturnMap([
                ['Settings', $rdbRepo],
                ['NonRdb', $nonRdbRepo],
                [Account::ENTITY_TYPE, $rdbRepo],
            ]);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(static fn (string $scope, ?string $action): bool =>
                $scope === Email::ENTITY_TYPE && $action === Table::ACTION_CREATE);
        $acl->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject, ?string $action): bool =>
                $subject === Email::ENTITY_TYPE && $action === Table::ACTION_CREATE);

        $service = new InsertFieldService(
            $entityManager,
            $acl,
            $this->createMock(Formatter::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(ServiceContainer::class),
        );

        $this->assertEquals((object) [], $service->getData('NonExistent', '1', null));
        $this->assertEquals((object) [], $service->getData('Settings', '1', null));
        $this->assertEquals((object) [], $service->getData('NonRdb', '1', null));
        $this->assertEquals((object) [], $service->getData(' Account ', '1', null));
        $this->assertEquals((object) [], $service->getData(Account::ENTITY_TYPE, ' 1 ', null));
        // Scope read denied on Account -> never calls getEntityById
        $this->assertEquals((object) [], $service->getData(Account::ENTITY_TYPE, 'acc-1', null));
    }

    public function testInsertFieldServiceUsesTryCheckAndFiltersForbiddenAttributesIncludingName(): void
    {
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, [
            'id' => 'c-1',
            'name' => 'Secret Full Name',
            'firstName' => 'Alice',
            'secretAttr' => 'TOP_SECRET_VALUE',
        ]);

        $deniedToContact = $this->createTestEntity(Contact::ENTITY_TYPE, [
            'id' => 'c-2',
            'name' => 'Denied Recipient',
        ]);

        $contactDefs = EntityDefs::fromRaw([], Contact::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with(Contact::ENTITY_TYPE)->willReturn($contactDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->method('getEntityByAddress')->willReturn($deniedToContact);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRepository')
            ->willReturnMap([
                [Contact::ENTITY_TYPE, $rdbRepo],
                [EmailAddress::ENTITY_TYPE, $emailAddressRepo],
            ]);
        $entityManager->method('getEntityById')->with(Contact::ENTITY_TYPE, 'c-1')->willReturn($contact);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(static fn (string $scope, ?string $action): bool =>
                $scope === Email::ENTITY_TYPE && $action === Table::ACTION_CREATE);
        $acl->method('check')->willThrowException(new NotImplemented());
        $acl->method('tryCheck')
            ->willReturnCallback(static function (string|Entity $subject, ?string $action) use ($contact): bool {
                if ($subject === Email::ENTITY_TYPE && $action === Table::ACTION_CREATE) {
                    return true;
                }

                if ($subject === Contact::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return true;
                }

                return $subject === $contact && $action === Table::ACTION_READ;
            });
        $acl->method('getScopeForbiddenAttributeList')
            ->with(Contact::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(['name', 'secretAttr']);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->willReturn([]);
        $fieldUtil->method('getEntityTypeAttributeList')
            ->with(Contact::ENTITY_TYPE)
            ->willReturn(['name', 'firstName', 'secretAttr']);

        // RecordService mock intentionally does NOT clear attributes on prepareEntityForOutput
        // to test defense-in-depth filtering in InsertField\Service itself.
        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')->with(Contact::ENTITY_TYPE)->willReturn($recordService);

        $service = new InsertFieldService(
            $entityManager,
            $acl,
            $this->createSimpleFormatter(),
            $fieldUtil,
            $recordServiceContainer,
        );

        $result = $service->getData(Contact::ENTITY_TYPE, 'c-1', 'denied@example.com');

        // Unauthorized 'to' entity must be omitted cleanly without uncaught NotImplemented
        $this->assertFalse(property_exists($result, 'to'));

        // Authorized 'parent' entity must strip forbidden attributes and NOT leak Field::NAME
        $this->assertTrue(property_exists($result, 'parent'));
        $this->assertSame('Alice', $result->parent->values->firstName ?? null);
        $this->assertFalse(property_exists($result->parent->values, 'secretAttr'));
        $this->assertFalse(property_exists($result->parent->values, 'name'));
        $this->assertNull($result->parent->name);
    }

    public function testGetInsertFieldDataUsesTryCheckAndValidatesQueryParams(): void
    {
        // Case 1: tryCheck returns false (checkScope throws NotImplemented)
        $service1 = $this->createMock(InsertFieldService::class);
        $service1->expects($this->never())->method('getData');

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('checkScope')->willThrowException(new NotImplemented());
        $acl1->method('tryCheck')
            ->with(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(false);

        $action1 = new GetInsertFieldData($service1, $acl1);
        $req1 = $this->createMock(Request::class);

        try {
            $action1->process($req1);
            $this->fail('Expected Forbidden when tryCheck returns false.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Malformed query parameters rejected with BadRequest
        $service2 = $this->createMock(InsertFieldService::class);
        $service2->expects($this->never())->method('getData');

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('tryCheck')
            ->with(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);

        $action2 = new GetInsertFieldData($service2, $acl2);

        $malformedCases = [
            ['parentType' => ' Account ', 'parentId' => '1', 'to' => null, 'has' => []],
            ['parentType' => 'Account', 'parentId' => ' 1 ', 'to' => null, 'has' => []],
            ['parentType' => '   ', 'parentId' => null, 'to' => null, 'has' => []],
            // Array query param (?parentType[]=Account): hasQueryParam true, getQueryParam null
            ['parentType' => null, 'parentId' => null, 'to' => null, 'has' => ['parentType' => true]],
            ['parentType' => null, 'parentId' => null, 'to' => null, 'has' => ['to' => true]],
        ];

        foreach ($malformedCases as $idx => $case) {
            $req = $this->createMock(Request::class);
            $req->method('getQueryParam')
                ->willReturnMap([
                    ['parentType', $case['parentType']],
                    ['parentId', $case['parentId']],
                    ['to', $case['to']],
                ]);
            $req->method('hasQueryParam')
                ->willReturnCallback(static fn (string $k): bool => $case['has'][$k] ?? false);

            try {
                $action2->process($req);
                $this->fail("Malformed query case #$idx did not throw BadRequest.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Case 3: Empty strings normalized to null and valid trimmed strings accepted
        $service3 = $this->createMock(InsertFieldService::class);
        $service3->expects($this->once())
            ->method('getData')
            ->with('Account', 'acc-1', null)
            ->willReturn((object) []);

        $action3 = new GetInsertFieldData($service3, $acl2);
        $req3 = $this->createMock(Request::class);
        $req3->method('getQueryParam')
            ->willReturnMap([
                ['parentType', 'Account'],
                ['parentId', 'acc-1'],
                ['to', ''],
            ]);
        $req3->method('hasQueryParam')->willReturn(true);

        $response = $action3->process($req3);
        $this->assertSame(200, $response->getStatusCode());
    }

    // -------------------------------------------------------------------------
    // 8. Positive / Regression Flows
    // -------------------------------------------------------------------------

    public function testProcessorPrepareAuthorizedParentLoadsAdditionalFieldsAfterAclAndInterpolates(): void
    {
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular User']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Allowed Corp']);

        $callOrder = [];

        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [User::ENTITY_TYPE, null],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Account::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Account::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturnCallback(static function () use (&$callOrder, $account): Entity {
                $callOrder[] = 'getEntityById';

                return $account;
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('loadAdditionalFields')
            ->with($account)
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'loadAdditionalFields';
            });

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')->with(Account::ENTITY_TYPE)->willReturn($recordService);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static function (User $u, string|Entity $subject, ?string $action = null) use (&$callOrder, $targetUser): bool {
                $label = is_string($subject) ? "scope:{$subject}" : "entity:{$subject->getEntityType()}";
                $callOrder[] = "{$label}:{$action}";

                return $u === $targetUser;
            });
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static function (User $u, Entity $subject) use (&$callOrder, $targetUser): bool {
                $callOrder[] = "entity:{$subject->getEntityType()}:read";

                return $u === $targetUser;
            });

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'user' => $targetUser,
        ]);

        $template = $this->createTestTemplate('{Account.name}', '{Parent.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withParentType(Account::ENTITY_TYPE)
            ->withParentId('acc-1');

        $result = $processor->process($template, $params, $data);

        $this->assertSame('Allowed Corp', $result->getSubject());
        $this->assertSame('Allowed Corp', $result->getBody());
        $this->assertSame(
            ['scope:Account:read', 'getEntityById', 'entity:Account:read', 'loadAdditionalFields'],
            $callOrder
        );
    }

    public function testEntityMapProviderReturnsAuthorizedRelatedEntityAndLoadsAdditionalFields(): void
    {
        $user = $this->createTestUser('user-1');
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Acme']);

        $contactDefs = EntityDefs::fromRaw([
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO],
            ],
            'fields' => [
                'account' => ['type' => 'link'],
            ],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with(Contact::ENTITY_TYPE)->willReturn($contactDefs);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('findOne')->willReturn($account);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getRelation')->with($contact, 'account')->willReturn($relation);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('checkField')->with($user, Contact::ENTITY_TYPE, 'account')->willReturn(true);
        $aclManager->method('checkLink')->with($user, Contact::ENTITY_TYPE, 'account')->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [Account::ENTITY_TYPE => 'account'];
                }

                return is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[2] ?? null) === 'entity';
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())->method('loadAdditionalFields')->with($account);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->expects($this->once())->method('get')->with(Account::ENTITY_TYPE)->willReturn($recordService);

        $recordServiceFactory = $this->createMock(ServiceFactory::class);
        $recordServiceFactory->expects($this->never())->method('createForUser');

        $provider = new EntityMapProvider(
            $entityManager,
            $aclManager,
            $serviceContainer,
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );

        $result = $provider->get($contact, $user, true);

        $this->assertSame([Account::ENTITY_TYPE => $account], $result);
    }

    public function testServiceProcessSucceedsWhenAuthorizedAndSkipsAclWhenApplyAclIsFalse(): void
    {
        $user = $this->createTestUser('user-1', ['name' => 'Alice']);
        $template = $this->createTestTemplate('Hi', 'Body');
        $expectedResult = new Result('Hi', 'Body', false);

        // Authorized with default params (applyAcl = true)
        $acl1 = $this->createMock(Acl::class);
        $acl1->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject, ?string $action): bool =>
                $action === Table::ACTION_READ && ($subject === EmailTemplate::ENTITY_TYPE || $subject === $template));

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getEntityById')->with(EmailTemplate::ENTITY_TYPE, 'tpl-1')->willReturn($template);

        $processor1 = $this->createMock(Processor::class);
        $processor1->expects($this->once())
            ->method('process')
            ->with(
                $template,
                $this->callback(static fn (Params $p): bool => $p->applyAcl() && $p->copyAttachments()),
                $this->callback(static fn (Data $d): bool => $d->getUser() === $user),
            )
            ->willReturn($expectedResult);

        $service1 = new Service($processor1, $user, $acl1, $em1);
        $this->assertSame($expectedResult, $service1->process('tpl-1', Data::create()));

        // applyAcl = false skips ACL checks completely
        $acl2 = $this->createMock(Acl::class);
        $acl2->expects($this->never())->method('tryCheck');

        $processor2 = $this->createMock(Processor::class);
        $processor2->expects($this->once())->method('process')->willReturn($expectedResult);

        $service2 = new Service($processor2, $user, $acl2, $em1);
        $this->assertSame(
            $expectedResult,
            $service2->process('tpl-1', Data::create(), Params::create()->withApplyAcl(false))
        );
    }

    // -------------------------------------------------------------------------
    // 9. Finding #1 — Subject Htmlizer Inline Attachment Oracle Prevention
    // -------------------------------------------------------------------------

    public function testProcessorHtmlizerSkipsInlineAttachmentHandlingForSubjectAndBody(): void
    {
        $user = $this->createTestUser('user-1', ['name' => 'Alice']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Acme']);

        $calls = [];

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->expects($this->exactly(2))
            ->method('render')
            ->willReturnCallback(
                static function (
                    ?Entity $entity,
                    string $template,
                    ?array $additionalData = null,
                    bool $skipLinks = false,
                    bool $skipInlineAttachmentHandling = false,
                ) use (&$calls): string {
                    $calls[] = [
                        'template' => $template,
                        'additionalData' => $additionalData,
                        'skipLinks' => $skipLinks,
                        'skipInlineAttachmentHandling' => $skipInlineAttachmentHandling,
                    ];

                    return str_replace('{{name}}', 'Acme', $template);
                }
            );

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'htmlizerFactory' => $htmlizerFactory,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate(
            'Subj {{name}} ?entryPoint=attachment&id=secret-att-1',
            'Body {{name}} ?entryPoint=attachment&id=secret-att-2',
        );
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($user)
            ->withParent($account);

        $result = $processor->process($template, $params, $data);

        $this->assertCount(2, $calls);
        $this->assertTrue($calls[0]['skipInlineAttachmentHandling'], 'Subject Htmlizer render must skip inline attachment handling.');
        $this->assertTrue($calls[1]['skipInlineAttachmentHandling'], 'Body Htmlizer render must skip inline attachment handling.');
        $this->assertSame('Subj Acme ?entryPoint=attachment&id=secret-att-1', $result->getSubject());
        $this->assertSame('Body Acme ?entryPoint=attachment&id=secret-att-2', $result->getBody());
    }

    // -------------------------------------------------------------------------
    // 10. Finding #2 — Output Filters, Clones, & User-Scoped ServiceFactory
    // -------------------------------------------------------------------------

    public function testProcessorPrepareUsesUserScopedServiceFactoryAndPreparesOutputWithoutMutatingCaller(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $targetUser = $this->createTestUser('user-2', ['name' => 'Restricted User']);

        $fetchedNote = $this->createTestEntity(Note::ENTITY_TYPE, [
            'id' => 'note-1',
            'post' => 'Secret stream note data',
            'type' => 'Update',
        ]);
        $preSuppliedUser = $this->createTestUser('api-1', [
            'name' => 'API Bot',
            'apiKey' => 'SECRET_API_KEY',
        ]);

        $noteDefs = EntityDefs::fromRaw([], Note::ENTITY_TYPE);
        $userDefs = EntityDefs::fromRaw([], User::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Note::ENTITY_TYPE, $noteDefs],
                [User::ENTITY_TYPE, $userDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => in_array($t, [Note::ENTITY_TYPE, User::ENTITY_TYPE], true));
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->with(Note::ENTITY_TYPE, 'note-1')
            ->willReturn($fetchedNote);

        $callOrder = [];

        $noteRecordService = $this->createMock(RecordService::class);
        $noteRecordService->expects($this->once())
            ->method('loadAdditionalFields')
            ->with($fetchedNote)
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'Note:loadAdditionalFields';
            });
        $noteRecordService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->willReturnCallback(static function (Entity $e) use (&$callOrder): void {
                $callOrder[] = 'Note:prepareEntityForOutput';
                $e->clear('post');
            });

        $userRecordService = $this->createMock(RecordService::class);
        $userRecordService->expects($this->atLeastOnce())
            ->method('prepareEntityForOutput')
            ->willReturnCallback(static function (Entity $e) use (&$callOrder): void {
                $callOrder[] = 'User:prepareEntityForOutput:' . $e->getId();
                $e->clear('apiKey');
            });

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->expects($this->never())->method('get');

        $recordServiceFactory = $this->createMock(ServiceFactory::class);
        $recordServiceFactory->method('createForUser')
            ->willReturnCallback(
                function (string $entityType, User $u) use ($targetUser, $noteRecordService, $userRecordService): RecordService {
                    $this->assertSame($targetUser, $u);

                    return match ($entityType) {
                        Note::ENTITY_TYPE => $noteRecordService,
                        User::ENTITY_TYPE => $userRecordService,
                        default => $this->createMock(RecordService::class),
                    };
                }
            );

        $entityMapProvider = $this->createMock(EntityMapProvider::class);
        $entityMapProvider->expects($this->once())
            ->method('get')
            ->with($fetchedNote, $targetUser, true)
            ->willReturnCallback(static function () use (&$callOrder): array {
                $callOrder[] = 'EntityMapProvider:get';

                return [];
            });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static fn (mixed $key): bool =>
                is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[2] ?? null) === 'entity');

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'recordServiceFactory' => $recordServiceFactory,
            'entityMapProvider' => $entityMapProvider,
            'metadata' => $metadata,
            'user' => $adminUser,
        ]);

        $template = $this->createTestTemplate('{Note.post}', '{ApiBot.apiKey} {ApiBot.name}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($targetUser)
            ->withParentType(Note::ENTITY_TYPE)
            ->withParentId('note-1')
            ->withEntityHash(['ApiBot' => $preSuppliedUser]);

        $result = $processor->process($template, $params, $data);

        // Redacted by Note & User output filters
        $this->assertSame('{Note.post}', $result->getSubject());
        $this->assertSame('{ApiBot.apiKey} API Bot', $result->getBody());

        // Caller's pre-supplied entity object MUST NOT be mutated!
        $this->assertSame('SECRET_API_KEY', $preSuppliedUser->get('apiKey'));

        // EntityMapProvider::get() MUST run BEFORE Note:prepareEntityForOutput
        $mapIdx = array_search('EntityMapProvider:get', $callOrder, true);
        $prepIdx = array_search('Note:prepareEntityForOutput', $callOrder, true);
        $this->assertIsInt($mapIdx);
        $this->assertIsInt($prepIdx);
        $this->assertLessThan($prepIdx, $mapIdx);
    }

    public function testProcessorPrepareClonesAndFiltersPreSuppliedParentNoteForCurlyAndHandlebars(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $preSuppliedNote = $this->createTestEntity(Note::ENTITY_TYPE, [
            'id' => 'note-9',
            'post' => 'Confidential Stream Note',
            'type' => 'Update',
        ]);

        $noteDefs = EntityDefs::fromRaw([], Note::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Note::ENTITY_TYPE, $noteDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Note::ENTITY_TYPE);
        $entityManager->method('getRepository')->willReturn($rdbRepo);

        $noteRecordService = $this->createMock(RecordService::class);
        $noteRecordService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $e) use ($preSuppliedNote): void {
                $this->assertNotSame($preSuppliedNote, $e, 'Pre-supplied parent must be cloned before prepareEntityForOutput.');
                $e->clear('post');
            });

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')
            ->with(Note::ENTITY_TYPE)
            ->willReturn($noteRecordService);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->expects($this->once())
            ->method('render')
            ->willReturnCallback(static function (?Entity $e, string $tpl): string {
                return str_replace('{{post}}', (string) ($e?->get('post') ?? ''), $tpl);
            });

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static fn (mixed $key): bool =>
                is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[1] ?? null) === Note::ENTITY_TYPE);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'htmlizerFactory' => $htmlizerFactory,
            'metadata' => $metadata,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{Note.post}', 'HBS:{{post}}');
        $params = Params::create()->withApplyAcl(true);
        $data = Data::create()
            ->withUser($user)
            ->withParent($preSuppliedNote);

        $result = $processor->process($template, $params, $data);

        $this->assertSame('{Note.post}', $result->getSubject());
        $this->assertSame('HBS:', $result->getBody());
        // Caller's object must remain untouched
        $this->assertSame('Confidential Stream Note', $preSuppliedNote->get('post'));
    }

    public function testProcessorProcessLinksPreparesRelatedEntityForOutput(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $apiUser = $this->createTestUser('api-1', [
            'name' => 'API User',
            'apiKey' => 'LEAKED_API_KEY',
        ]);
        $account = $this->createTestEntity(
            Account::ENTITY_TYPE,
            ['id' => 'acc-1', 'name' => 'Acme'],
            ['assignedUser' => ['type' => Entity::BELONGS_TO]]
        );

        $accountDefs = EntityDefs::fromRaw([
            'relations' => ['assignedUser' => ['type' => Entity::BELONGS_TO]],
            'fields' => ['assignedUser' => ['type' => 'link']],
        ], Account::ENTITY_TYPE);
        $userDefs = EntityDefs::fromRaw(['relations' => [], 'fields' => []], User::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [User::ENTITY_TYPE, $userDefs],
            ]);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('findOne')->willReturn($apiUser);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getRelation')->with($this->anything(), 'assignedUser')->willReturn($relation);

        $userRecordService = $this->createMock(RecordService::class);
        $userRecordService->method('prepareEntityForOutput')
            ->willReturnCallback(static function (Entity $e): void {
                $e->clear('apiKey');
            });

        $accountRecordService = $this->createMock(RecordService::class);

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountRecordService],
                [User::ENTITY_TYPE, $userRecordService],
            ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'metadata' => $metadata,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{Account.assignedUser.name}', '{Account.assignedUser.apiKey}');
        $result = $processor->process(
            $template,
            Params::create()->withApplyAcl(true),
            Data::create()->withUser($user)->withParent($account),
        );

        $this->assertSame('API User', $result->getSubject());
        $this->assertSame('{Account.assignedUser.apiKey}', $result->getBody());
    }

    public function testEntityMapProviderUsesRecordServiceFactoryForTargetUser(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $targetUser = $this->createTestUser('user-2', ['name' => 'Regular']);
        $contact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Acme']);

        $contactDefs = EntityDefs::fromRaw([
            'relations' => ['account' => ['type' => Entity::BELONGS_TO]],
            'fields' => ['account' => ['type' => 'link']],
        ], Contact::ENTITY_TYPE);
        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Contact::ENTITY_TYPE, $contactDefs],
                [Account::ENTITY_TYPE, $accountDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $relation = $this->createMock(RDBRelation::class);
        $relation->method('findOne')->willReturn($account);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getRelation')->with($contact, 'account')->willReturn($relation);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('checkEntityRead')->with($targetUser, $account)->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [Account::ENTITY_TYPE => 'account'];
                }

                if (is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[2] ?? null) === 'entity') {
                    return true;
                }

                return null;
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())->method('loadAdditionalFields')->with($account);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->expects($this->once())->method('get')->with(Account::ENTITY_TYPE)->willReturn($recordService);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($targetUser)
            ->willReturn($aclManager);

        $containerAclManager = $this->createMock(AclManager::class);
        $containerAclManager->expects($this->never())->method('checkEntityRead');

        $provider = new EntityMapProvider(
            $entityManager,
            $containerAclManager,
            $serviceContainer,
            $metadata,
            $userAclManagerProvider,
        );

        $result = $provider->get($contact, $targetUser, true);

        $this->assertSame([Account::ENTITY_TYPE => $account], $result);
    }

    public function testDiAutowiringInjectsUserAclManagerProviderAndMetadataIntoEmailTemplateClasses(): void
    {
        $bindingData = new BindingData();
        $binder = new Binder($bindingData);
        (new Binding())->process($binder);
        $bindingContainer = new BindingContainer($bindingData);

        $metadata = $this->createMock(Metadata::class);
        $services = [
            'applicationState' => $this->createMock(ApplicationState::class),
            'entityManager' => $this->createMock(EntityManager::class),
            'aclManager' => $this->createMock(AclManager::class),
            'acl' => $this->createMock(Acl::class),
            'recordServiceContainer' => $this->createMock(ServiceContainer::class),
            'serviceFactory' => $this->createMock(CoreServiceFactory::class),
            'config' => $this->createMock(Config::class),
            'fileStorageManager' => $this->createMock(FileStorageManager::class),
            'user' => $this->createTestUser('u-1'),
            'htmlizerFactory' => $this->createMock(HtmlizerFactory::class),
            'metadata' => $metadata,
            'dateTime' => $this->createMock(DateTimeUtil::class),
            'number' => $this->createMock(NumberUtil::class),
            'language' => $this->createMock(Language::class),
            'fieldUtil' => $this->createMock(FieldUtil::class),
        ];

        $container = $this->createMock(Container::class);
        $injectableFactory = new InjectableFactory($container, $bindingContainer);
        $services['injectableFactory'] = $injectableFactory;

        $container->method('has')
            ->willReturnCallback(static fn (string $name): bool => array_key_exists($name, $services));
        $container->method('get')
            ->willReturnCallback(static fn (string $name): object => $services[$name]);
        $container->method('getClass')
            ->willReturnCallback(static fn (string $name): ReflectionClass => new ReflectionClass($services[$name]));

        $processor = $injectableFactory->create(Processor::class);
        $entityMapProvider = $injectableFactory->create(EntityMapProvider::class);
        $insertFieldService = $injectableFactory->create(InsertFieldService::class);

        $procIfProp = new ReflectionProperty($processor, 'injectableFactory');
        $this->assertSame($injectableFactory, $procIfProp->getValue($processor));

        $empUampProp = new ReflectionProperty($entityMapProvider, 'userAclManagerProvider');
        $this->assertInstanceOf(UserAclManagerProvider::class, $empUampProp->getValue($entityMapProvider));

        $ifMetaProp = new ReflectionProperty($insertFieldService, 'metadata');
        $this->assertSame($metadata, $ifMetaProp->getValue($insertFieldService));
    }

    public function testProcessorPrepareRunsUserBoundOutputFiltersWhenDataUserDiffersFromContainerUser(): void
    {
        $adminUser = $this->createTestUser('admin-1', ['name' => 'Admin']);
        $restrictedUser = $this->createTestUser('user-2', ['name' => 'Restricted']);
        $note = $this->createTestEntity(Note::ENTITY_TYPE, [
            'id' => 'note-7',
            'post' => 'Stream Secret',
        ]);

        $noteDefs = EntityDefs::fromRaw([], Note::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => $t === Note::ENTITY_TYPE ? $noteDefs : null
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Note::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Note::ENTITY_TYPE)->willReturn($rdbRepo);

        // Hardening's Record\ServiceFactory::createForUser() binds User + Acl + OutputFilterProvider in a single pass.
        $noteRecordService = $this->createMock(RecordService::class);
        $noteRecordService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->willReturnCallback(static function (Entity $e): void {
                $e->clear('post');
            });

        $recordServiceFactory = $this->createMock(ServiceFactory::class);
        $recordServiceFactory->expects($this->once())
            ->method('createForUser')
            ->with(Note::ENTITY_TYPE, $restrictedUser)
            ->willReturn($noteRecordService);

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->expects($this->never())->method('get');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        // When recordServiceFactory is resolved lazily via InjectableFactory, createForUser() runs ONCE (no double filtering).
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('create')
            ->with(ServiceFactory::class)
            ->willReturn($recordServiceFactory);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $recordServiceContainer,
            'metadata' => $metadata,
            'injectableFactory' => $injectableFactory,
            'user' => $adminUser,
        ]);

        $result = $processor->process(
            $this->createTestTemplate('{Note.post}', '{Parent.post}'),
            Params::create()->withApplyAcl(true),
            Data::create()->withUser($restrictedUser)->withParent($note),
        );

        $this->assertSame('{Note.post}', $result->getSubject());
        $this->assertSame('{Parent.post}', $result->getBody());
        // Original caller Note must stay unmutated.
        $this->assertSame('Stream Secret', $note->get('post'));

        // Legacy 10-arg constructor (no ServiceFactory & no InjectableFactory):
        // Must NEVER call ambient container user's RecordService::prepareEntityForOutput(),
        // and must still strip $restrictedUser's forbidden attributes using resolved UserAclManagerProvider.
        $legacyRecordServiceContainer = $this->createMock(ServiceContainer::class);
        $legacyRecordServiceContainer->expects($this->never())->method('get');

        $legacyAclManager = $this->createMock(AclManager::class);
        $legacyAclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $legacyAclManager->method('getScopeForbiddenAttributeList')
            ->willReturnCallback(static fn (User $u, string $scope): array =>
                $u === $restrictedUser && $scope === Note::ENTITY_TYPE ? ['post'] : []);
        $legacyAclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $legacyAclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $legacyAclManager->method('checkEntityRead')->willReturn(true);
        $legacyAclManager->method('tryCheck')->willReturn(true);

        $legacyProcessor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $legacyAclManager,
            'recordServiceContainer' => $legacyRecordServiceContainer,
            'metadata' => $metadata,
            'user' => $adminUser,
        ]);

        $legacyResult = $legacyProcessor->process(
            $this->createTestTemplate('{Note.post}', '{Parent.post}'),
            Params::create()->withApplyAcl(true),
            Data::create()->withUser($restrictedUser)->withParent($note),
        );

        $this->assertSame('{Note.post}', $legacyResult->getSubject());
        $this->assertSame('{Parent.post}', $legacyResult->getBody());
        $this->assertSame('Stream Secret', $note->get('post'));
    }

    // -------------------------------------------------------------------------
    // 11. Finding #3 — Second-Order Placeholder Injection (Both Directions)
    // -------------------------------------------------------------------------

    public function testProcessorBlocksSecondOrderPlaceholderInjectionFromHandlebarsToCurlyPlaceholders(): void
    {
        $user = $this->createTestUser('user-1', [
            'name' => 'CEO',
            'emailAddress' => 'ceo@secret.internal',
        ]);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, [
            'id' => 'acc-1',
            'name' => 'Attacker Corp',
            'description' => '{User.emailAddress}',
        ]);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')
            ->willReturnCallback(static fn (?Entity $e, string $tpl): string =>
                str_replace('{{description}}', (string) ($e?->get('description') ?? ''), $tpl));

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);

        $processor = $this->createProcessor([
            'htmlizerFactory' => $htmlizerFactory,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('Subj: {{description}}', 'Body: {{description}}');
        $result = $processor->process(
            $template,
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($account),
        );

        $this->assertSame('Subj: {User.emailAddress}', $result->getSubject());
        $this->assertSame('Body: {User.emailAddress}', $result->getBody());
    }

    public function testProcessorBlocksSecondOrderPlaceholderInjectionFromCurlyToHandlebarsAndPreservesValidCombos(): void
    {
        $user = $this->createTestUser('user-1', ['name' => 'Alice']);
        $account = $this->createTestEntity(Account::ENTITY_TYPE, [
            'id' => 'acc-1',
            'name' => '{{secretField}}',
            'partA' => '{',
            'partB' => '{secretField}',
            'partC' => '}',
            'other' => 'SAFE_VAL',
            'active' => true,
        ]);

        $todayPlaceholder = $this->createMock(Placeholder::class);
        $todayPlaceholder->method('get')->willReturn('2030-01-02');

        $placeholdersProvider = $this->createMock(PlaceholdersProvider::class);
        $placeholdersProvider->method('get')->willReturn([['today', $todayPlaceholder]]);

        // Simulate Handlebars expanding {{secretField}}, {{other}}, {{today}}, and {{#if active}}...{{/if}}
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')
            ->willReturnCallback(static function (?Entity $e, string $tpl): string {
                $out = preg_replace('/\{\{#if active}}(.*?)\{\{\/if}}/s', '$1', $tpl) ?? $tpl;
                $out = str_replace('{{secretField}}', 'LEAKED_SECRET', $out);
                $out = str_replace('{{other}}', 'SAFE_VAL', $out);
                $out = str_replace('{{today}}', '2030-01-02', $out);

                return $out;
            });

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);

        $processor = $this->createProcessor([
            'htmlizerFactory' => $htmlizerFactory,
            'placeholdersProvider' => $placeholdersProvider,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate(
            'Direct:{Account.name} Split:{Account.partA}{Account.partB}{Account.partC} {{other}}',
            'Combo:{{#if active}}{Account.name}{{/if}} HbsToday:{{today}} CurlyToday:{today}',
        );
        $result = $processor->process(
            $template,
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($account),
        );

        $this->assertSame('Direct:{{secretField}} Split:{{secretField}} SAFE_VAL', $result->getSubject());
        $this->assertSame('Combo:{{secretField}} HbsToday:2030-01-02 CurlyToday:2030-01-02', $result->getBody());
    }

    public function testProcessorIsolatesSubstitutedValuesFromRealHtmlizerDomDecodingAndAttributeHelpers(): void
    {
        $user = $this->createTestUser('user-1', ['name' => 'Alice']);

        $em = $this->createMock(EntityManager::class);
        $accountDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretField' => ['type' => Entity::VARCHAR],
                'active' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'secretField' => ['type' => 'varchar'],
                'active' => ['type' => 'bool'],
            ],
            'relations' => [],
        ];

        $entityDefs = EntityDefs::fromRaw($accountDefs, Account::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnCallback(static fn (string $t): ?EntityDefs => $t === Account::ENTITY_TYPE ? $entityDefs : null);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));

        $realHtmlizer = new Htmlizer(
            dateTime: new DateTimeUtil('MM/DD/YYYY', 'hh:mm A', 'UTC'),
            number: new NumberUtil('.', ','),
            user: $user,
            entityManager: $em,
            metadata: $this->createMock(Metadata::class),
            language: $this->createMock(Language::class),
            config: $this->createMock(Config::class),
            log: $this->createMock(Log::class),
            injectableFactory: $this->createMock(InjectableFactory::class),
            precisionProvider: $this->createMock(PrecisionProvider::class),
            aclManager: $this->createMock(AclManager::class),
            acl: null,
        );

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($realHtmlizer);

        $processor = $this->createProcessor([
            'entityManager' => $em,
            'htmlizerFactory' => $htmlizerFactory,
            'user' => $user,
        ]);

        // 1. HTML entity-encoded braces + x-if in {Account.name} MUST NOT decode into Handlebars {{secretField}}.
        $payload = '<b x-if="&#123;&#123;id&#125;&#125;"></b>&#123;&#123;secretField&#125;&#125;';
        $account1 = new \Espo\Core\ORM\Entity(Account::ENTITY_TYPE, $accountDefs, $em);
        $account1->set([
            'id' => 'acc-1',
            'name' => $payload,
            'secretField' => 'SUPER_SECRET_VALUE',
            'active' => true,
        ]);

        $res1 = $processor->process(
            $this->createTestTemplate('Hi {Account.name} {{id}}', 'Hi {Account.name} {{id}}'),
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($account1),
        );

        $this->assertStringNotContainsString('SUPER_SECRET_VALUE', $res1->getBody(), 'HTML-entity brace payload must not trigger second-order Handlebars expansion.');
        $this->assertSame("Hi {$payload} acc-1", $res1->getBody());
        $this->assertSame("Hi {$payload} acc-1", $res1->getSubject());

        // 2. Malformed iterate/x-if attribute in entity value MUST NOT crash Handlebars::compile().
        $account2 = new \Espo\Core\ORM\Entity(Account::ENTITY_TYPE, $accountDefs, $em);
        $account2->set([
            'id' => 'acc-2',
            'name' => '<div iterate="1">x</div>',
            'secretField' => 'SECRET',
            'active' => true,
        ]);

        $res2 = $processor->process(
            $this->createTestTemplate('Subj {Account.name} {{id}}', 'Body {Account.name} {{id}}'),
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($account2),
        );

        $this->assertSame('Body <div iterate="1">x</div> acc-2', $res2->getBody());

        // 3. Entity value 'AT&T' inside legitimate x-if template MUST NOT be corrupted to 'AT&amp;T' by DOMDocument.
        $account3 = new \Espo\Core\ORM\Entity(Account::ENTITY_TYPE, $accountDefs, $em);
        $account3->set([
            'id' => 'acc-3',
            'name' => 'AT&T',
            'secretField' => 'SECRET',
            'active' => true,
        ]);

        $res3 = $processor->process(
            $this->createTestTemplate('{Account.name}', '<span x-if="{{active}}">{Account.name}</span>'),
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($account3),
        );

        $this->assertSame('<span>AT&T</span>', $res3->getBody(), 'Legitimate x-if template must preserve raw substituted entity value without DOM &amp; corruption.');
    }

    // -------------------------------------------------------------------------
    // 12. Finding #4 — ORM Join-Table Entities & BELONGS_TO_PARENT Safety
    // -------------------------------------------------------------------------

    public function testProcessorSkipsOrmJoinTableEntityWithoutScopeEntityMetadata(): void
    {
        $joinDefs = EntityDefs::fromRaw([], 'EntityTeam');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnCallback(static fn (string $t): ?EntityDefs => $t === 'EntityTeam' ? $joinDefs : null);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === 'EntityTeam');
        $entityManager->method('getRepository')->with('EntityTeam')->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getEntityById');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static fn (mixed $key): mixed =>
                is_array($key) && ($key[1] ?? null) === 'EntityTeam' ? null : false);

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->expects($this->never())->method('get');

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'recordServiceContainer' => $recordServiceContainer,
            'metadata' => $metadata,
        ]);

        $template = $this->createTestTemplate('Subj', 'Body');
        $result = $processor->process(
            $template,
            Params::create()->withApplyAcl(false),
            Data::create()
                ->withParentType('EntityTeam')
                ->withParentId('1')
                ->withRelatedType('EntityTeam')
                ->withRelatedId('2'),
        );

        $this->assertSame('Subj', $result->getSubject());
    }

    public function testInsertFieldServiceSkipsOrmJoinTableEntityWithoutScopeEntityMetadata(): void
    {
        $joinDefs = EntityDefs::fromRaw([], 'EntityTeam');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('EntityTeam')->willReturn($joinDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->with('EntityTeam')->willReturn(true);
        $entityManager->method('getRepository')->with('EntityTeam')->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', 'EntityTeam', 'entity'])
            ->willReturn(false);

        $service = new InsertFieldService(
            $entityManager,
            $acl,
            $this->createMock(Formatter::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(ServiceContainer::class),
            $metadata,
        );

        $this->assertEquals((object) [], $service->getData('EntityTeam', '1', null));
    }

    public function testProcessorProcessLinksGuardsNonRdbEntityAndBelongsToParentForeignType(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);

        // Case 1: Pre-supplied Preferences (non-RDB entity) with a BELONGS_TO relation
        $prefs = $this->createTestEntity(
            Preferences::ENTITY_TYPE,
            ['id' => 'user-2', 'timeZone' => 'UTC'],
            ['defaultTeam' => ['type' => Entity::BELONGS_TO]]
        );
        $prefsDefs = EntityDefs::fromRaw([
            'relations' => ['defaultTeam' => ['type' => Entity::BELONGS_TO]],
        ], Preferences::ENTITY_TYPE);

        $defs1 = $this->createMock(Defs::class);
        $defs1->method('tryGetEntity')->willReturn($prefsDefs);

        $nonRdbRepo = $this->createMock(Repository::class);
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getDefs')->willReturn($defs1);
        $em1->method('hasRepository')->willReturn(true);
        $em1->method('getRepository')->willReturn($nonRdbRepo);
        $em1->expects($this->never())->method('getRelation');

        $processor1 = $this->createProcessor([
            'entityManager' => $em1,
            'user' => $user,
        ]);

        $res1 = $processor1->process(
            $this->createTestTemplate('{Preferences.timeZone}', 'Body'),
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($prefs),
        );
        $this->assertSame('UTC', $res1->getSubject());

        // Case 2: BELONGS_TO_PARENT pointing to Settings (skipRebuild) and unauthorized Case
        $noteSettings = $this->createTestEntity(
            Note::ENTITY_TYPE,
            ['id' => 'n-1', 'post' => 'Hello', 'parentType' => 'Settings', 'parentId' => '1'],
            ['parent' => ['type' => Entity::BELONGS_TO_PARENT]]
        );
        $noteDenied = $this->createTestEntity(
            Note::ENTITY_TYPE,
            ['id' => 'n-2', 'post' => 'Hello2', 'parentType' => 'Case', 'parentId' => 'case-1'],
            ['parent' => ['type' => Entity::BELONGS_TO_PARENT]]
        );

        $noteDefs = EntityDefs::fromRaw([
            'relations' => ['parent' => ['type' => Entity::BELONGS_TO_PARENT]],
            'fields' => ['parent' => ['type' => 'linkParent']],
        ], Note::ENTITY_TYPE);
        $settingsDefs = EntityDefs::fromRaw(['skipRebuild' => true], 'Settings');
        $caseDefs = EntityDefs::fromRaw([], 'Case');

        $defs2 = $this->createMock(Defs::class);
        $defs2->method('tryGetEntity')
            ->willReturnMap([
                [Note::ENTITY_TYPE, $noteDefs],
                ['Settings', $settingsDefs],
                ['Case', $caseDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getDefs')->willReturn($defs2);
        $em2->method('hasRepository')->willReturn(true);
        $em2->method('getRepository')->willReturn($rdbRepo);
        $em2->expects($this->never())->method('getRelation');

        $acl2 = $this->createMock(AclManager::class);
        $acl2->method('getScopeRestrictedAttributeList')->willReturn([]);
        $acl2->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl2->method('getScopeRestrictedLinkList')->willReturn([]);
        $acl2->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl2->method('checkField')->willReturn(true);
        $acl2->method('checkEntityRead')->willReturn(true);
        $acl2->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $subject): bool =>
                $subject instanceof Entity || $subject === Note::ENTITY_TYPE);

        $metadata2 = $this->createMock(Metadata::class);
        $metadata2->method('get')
            ->willReturnCallback(static fn (mixed $key): bool =>
                is_array($key) && in_array($key[1] ?? null, [Note::ENTITY_TYPE, 'Case'], true));

        $recordService = $this->createMock(RecordService::class);
        $rsc2 = $this->createMock(ServiceContainer::class);
        $rsc2->method('get')->willReturn($recordService);

        $processor2 = $this->createProcessor([
            'entityManager' => $em2,
            'aclManager' => $acl2,
            'recordServiceContainer' => $rsc2,
            'metadata' => $metadata2,
            'user' => $user,
        ]);

        // Settings skipped even when applyAcl = false
        $processor2->process(
            $this->createTestTemplate('{Note.post}', '{Note.parent.name}'),
            Params::create()->withApplyAcl(false),
            Data::create()->withUser($user)->withParent($noteSettings),
        );

        // Unauthorized Case scope skipped BEFORE getRelation()->findOne() when applyAcl = true
        $processor2->process(
            $this->createTestTemplate('{Note.post}', '{Note.parent.name}'),
            Params::create()->withApplyAcl(true),
            Data::create()->withUser($user)->withParent($noteDenied),
        );
    }

    public function testEntityMapProviderGuardsNonRdbParentBelongsToParentAndNonEntityRelated(): void
    {
        $user = $this->createTestUser('user-1');

        // Case 1: Non-RDB parent entity (Preferences)
        $prefs = $this->createTestEntity(Preferences::ENTITY_TYPE, ['id' => 'user-1']);
        $prefsDefs = EntityDefs::fromRaw([
            'relations' => ['team' => ['type' => Entity::BELONGS_TO]],
        ], Preferences::ENTITY_TYPE);
        $defs1 = $this->createMock(Defs::class);
        $defs1->method('tryGetEntity')->willReturn($prefsDefs);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getDefs')->willReturn($defs1);
        $em1->method('hasRepository')->willReturn(true);
        $em1->method('getRepository')->willReturn($this->createMock(Repository::class));
        $em1->expects($this->never())->method('getRelation');

        $acl1 = $this->createMock(AclManager::class);
        $acl1->method('getScopeRestrictedLinkList')->willReturn([]);

        $meta1 = $this->createMock(Metadata::class);
        $meta1->method('get')
            ->willReturnCallback(static fn (mixed $k): mixed =>
                $k === 'app.emailTemplate.entityLinkMapping.Preferences' ? ['Team' => 'team'] : false);

        $provider1 = new EntityMapProvider(
            $em1,
            $acl1,
            $this->createMock(ServiceContainer::class),
            $meta1,
            $this->createUserAclManagerProvider($acl1),
        );
        $this->assertSame([], $provider1->get($prefs, $user, false));

        // Case 2: BELONGS_TO_PARENT pointing to Settings (skipRebuild) -> skipped before getRelation()
        $note = $this->createTestEntity(
            Note::ENTITY_TYPE,
            ['id' => 'n-1', 'parentType' => 'Settings', 'parentId' => '1'],
            ['parent' => ['type' => Entity::BELONGS_TO_PARENT]]
        );
        $noteDefs = EntityDefs::fromRaw([
            'relations' => ['parent' => ['type' => Entity::BELONGS_TO_PARENT]],
        ], Note::ENTITY_TYPE);
        $settingsDefs = EntityDefs::fromRaw(['skipRebuild' => true], 'Settings');

        $defs2 = $this->createMock(Defs::class);
        $defs2->method('tryGetEntity')
            ->willReturnMap([
                [Note::ENTITY_TYPE, $noteDefs],
                ['Settings', $settingsDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getDefs')->willReturn($defs2);
        $em2->method('hasRepository')->willReturn(true);
        $em2->method('getRepository')->willReturn($rdbRepo);
        $em2->expects($this->never())->method('getRelation');

        $meta2 = $this->createMock(Metadata::class);
        $meta2->method('get')
            ->willReturnCallback(static function (mixed $k): mixed {
                if ($k === 'app.emailTemplate.entityLinkMapping.Note') {
                    return ['Parent' => 'parent'];
                }

                return is_array($k) && ($k[1] ?? null) === Note::ENTITY_TYPE;
            });

        $provider2 = new EntityMapProvider(
            $em2,
            $acl1,
            $this->createMock(ServiceContainer::class),
            $meta2,
            $this->createUserAclManagerProvider($acl1),
        );
        $this->assertSame([], $provider2->get($note, $user, false));

        // Case 3: Related entity lacks scopes.{type}.entity -> does NOT call recordServiceFactory/serviceContainer
        $contact = $this->createTestEntity(
            Contact::ENTITY_TYPE,
            ['id' => 'c-1'],
            ['joinRec' => ['type' => Entity::BELONGS_TO]]
        );
        $joinEntity = $this->createTestEntity('EntityTeam', ['id' => 'et-1']);
        $contactDefs = EntityDefs::fromRaw([
            'relations' => ['joinRec' => ['type' => Entity::BELONGS_TO]],
        ], Contact::ENTITY_TYPE);

        $defs3 = $this->createMock(Defs::class);
        $defs3->method('tryGetEntity')->willReturn($contactDefs);

        $rel3 = $this->createMock(RDBRelation::class);
        $rel3->method('findOne')->willReturn($joinEntity);

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getDefs')->willReturn($defs3);
        $em3->method('hasRepository')->willReturn(true);
        $em3->method('getRepository')->willReturn($rdbRepo);
        $em3->method('getRelation')->with($contact, 'joinRec')->willReturn($rel3);

        $meta3 = $this->createMock(Metadata::class);
        $meta3->method('get')
            ->willReturnCallback(static function (mixed $k): mixed {
                if ($k === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return ['EntityTeam' => 'joinRec'];
                }

                return is_array($k) && ($k[1] ?? null) === Contact::ENTITY_TYPE;
            });

        $rsc3 = $this->createMock(ServiceContainer::class);
        $rsc3->expects($this->never())->method('get');

        $provider3 = new EntityMapProvider($em3, $acl1, $rsc3, $meta3, $this->createUserAclManagerProvider($acl1));
        $res3 = $provider3->get($contact, $user, false);

        $this->assertSame(['EntityTeam' => $joinEntity], $res3);
    }

    // -------------------------------------------------------------------------
    // 13. Finding #5 — Correctness, API Compat, & Coverage Gaps
    // -------------------------------------------------------------------------

    public function testProcessorPrepareAllowsSelfUserCopyWithSameIdInEntityHash(): void
    {
        $user = $this->createTestUser('user-7', ['name' => 'Self Original']);
        $userCopy = $this->createTestUser('user-7', ['name' => 'Self Copy']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturn(false);

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'user' => $user,
        ]);

        $template = $this->createTestTemplate('{User.name}', '{SelfAlias.name}');
        $result = $processor->process(
            $template,
            Params::create()->withApplyAcl(true),
            Data::create()
                ->withUser($user)
                ->withEntityHash([
                    User::ENTITY_TYPE => $userCopy,
                    'SelfAlias' => $userCopy,
                ]),
        );

        $this->assertSame('Self Copy', $result->getSubject());
        $this->assertSame('Self Copy', $result->getBody());
    }

    public function testProcessorCopyAttachmentsHandlesUserWithoutIdSafely(): void
    {
        $unsavedUser = new User(
            User::ENTITY_TYPE,
            ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]],
            $this->createMock(EntityManager::class),
            $this->createMock(Helper::class),
        );
        $unsavedUser->set('name', 'System Synthetic');

        $attachment = $this->createTestAttachment([
            'id' => 'att-1',
            'name' => 'doc.pdf',
            'type' => 'application/pdf',
            'size' => 100,
            'sourceId' => 'src-1',
            'storage' => 'EspoUploadDir',
            'isBeingUploaded' => false,
        ]);
        $clone = $this->createTestAttachment();

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getNew')->willReturn($clone);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('find')->willReturn(new EntityCollection([$attachment], Attachment::ENTITY_TYPE));

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $savedOptions = null;

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRelation')->willReturn($relation);
        $entityManager->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(static function (Entity $e, array $options) use (&$savedOptions): void {
                $savedOptions = $options;
            });

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->willReturn(true);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'fileStorageManager' => $fileStorageManager,
            'user' => $unsavedUser,
        ]);

        $result = $processor->process(
            $this->createTestTemplate('Subj', 'Body'),
            Params::create()->withApplyAcl(false)->withCopyAttachments(true),
            Data::create()->withUser($unsavedUser),
        );

        $this->assertCount(1, $result->getAttachmentList());
        $this->assertSame([], $savedOptions);
    }

    public function testProcessorPrepareUpdatesDataEntityHashBeforePlaceholdersRun(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $deniedAccount = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-9', 'name' => 'Secret']);
        $allowedContact = $this->createTestEntity(Contact::ENTITY_TYPE, ['id' => 'c-1', 'name' => 'Allowed']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u, Entity $s): bool => $s === $allowedContact);
        $aclManager->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $s): bool => $s === $allowedContact);

        $seenEntityHashKeys = null;
        $placeholder = $this->createMock(Placeholder::class);
        $placeholder->method('get')
            ->willReturnCallback(static function (Data $d) use (&$seenEntityHashKeys): string {
                $seenEntityHashKeys = array_keys($d->getEntityHash());

                return 'CUSTOM_VAL';
            });

        $placeholdersProvider = $this->createMock(PlaceholdersProvider::class);
        $placeholdersProvider->method('get')->willReturn([['custom', $placeholder]]);

        $processor = $this->createProcessor([
            'aclManager' => $aclManager,
            'placeholdersProvider' => $placeholdersProvider,
            'user' => $user,
        ]);

        $result = $processor->process(
            $this->createTestTemplate('{custom}', 'Body'),
            Params::create()->withApplyAcl(true),
            Data::create()
                ->withUser($user)
                ->withEntityHash([
                    Account::ENTITY_TYPE => $deniedAccount,
                    Contact::ENTITY_TYPE => $allowedContact,
                ]),
        );

        $this->assertSame('CUSTOM_VAL', $result->getSubject());
        $this->assertIsArray($seenEntityHashKeys);
        $this->assertNotContains(Account::ENTITY_TYPE, $seenEntityHashKeys);
        $this->assertContains(Contact::ENTITY_TYPE, $seenEntityHashKeys);
    }

    public function testPostPrepareTrimsEmailAddressAndNormalizesWhitespaceOnlyToNull(): void
    {
        $captured = [];

        $service = $this->createMock(Service::class);
        $service->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(static function (string $id, Data $data) use (&$captured): Result {
                $captured[] = $data->getEmailAddress();

                return new Result('Subj', 'Body', false);
            });

        $action = new PostPrepare($service);

        $req1 = $this->createMock(Request::class);
        $req1->method('getRouteParam')->with('id')->willReturn('tpl-1');
        $req1->method('getParsedBody')->willReturn((object) ['emailAddress' => '  user@example.com  ']);
        $this->assertSame(200, $action->process($req1)->getStatusCode());

        $req2 = $this->createMock(Request::class);
        $req2->method('getRouteParam')->with('id')->willReturn('tpl-1');
        $req2->method('getParsedBody')->willReturn((object) ['emailAddress' => "  \t  "]);
        $this->assertSame(200, $action->process($req2)->getStatusCode());

        $this->assertSame(['user@example.com', null], $captured);
    }

    public function testGetInsertFieldDataTrimsToAndNormalizesWhitespaceOnlyToNull(): void
    {
        $captured = [];

        $service = $this->createMock(InsertFieldService::class);
        $service->expects($this->exactly(2))
            ->method('getData')
            ->willReturnCallback(static function (?string $pt, ?string $pid, ?string $to) use (&$captured): stdClass {
                $captured[] = $to;

                return (object) [];
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->with(Email::ENTITY_TYPE, Table::ACTION_CREATE)->willReturn(true);

        $action = new GetInsertFieldData($service, $acl);

        $req1 = $this->createMock(Request::class);
        $req1->method('getQueryParam')
            ->willReturnMap([
                ['parentType', null],
                ['parentId', null],
                ['to', '  user@example.com  '],
            ]);
        $req1->method('hasQueryParam')->willReturnCallback(static fn (string $k): bool => $k === 'to');
        $this->assertSame(200, $action->process($req1)->getStatusCode());

        $req2 = $this->createMock(Request::class);
        $req2->method('getQueryParam')
            ->willReturnMap([
                ['parentType', null],
                ['parentId', null],
                ['to', "   \t "],
            ]);
        $req2->method('hasQueryParam')->willReturnCallback(static fn (string $k): bool => $k === 'to');
        $this->assertSame(200, $action->process($req2)->getStatusCode());

        $this->assertSame(['user@example.com', null], $captured);
    }

    public function testProcessorProcessLinksDeniesRelationWhenCheckFieldReturnsFalse(): void
    {
        $user = $this->createTestUser('user-2', ['name' => 'Regular']);
        $contact = $this->createTestEntity(
            Contact::ENTITY_TYPE,
            ['id' => 'c-1', 'name' => 'Alice'],
            ['account' => ['type' => Entity::BELONGS_TO]]
        );

        $contactDefs = EntityDefs::fromRaw([
            'relations' => ['account' => ['type' => Entity::BELONGS_TO]],
            'fields' => ['account' => ['type' => 'link']],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($contactDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Contact::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getRelation');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->expects($this->exactly(2))
            ->method('checkField')
            ->with($user, Contact::ENTITY_TYPE, 'account')
            ->willReturn(false);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $recordService = $this->createMock(RecordService::class);
        $rsc = $this->createMock(ServiceContainer::class);
        $rsc->method('get')->willReturn($recordService);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'aclManager' => $aclManager,
            'recordServiceContainer' => $rsc,
            'user' => $user,
        ]);

        $result = $processor->process(
            $this->createTestTemplate('{Contact.name}', '{Contact.account.name}'),
            Params::create()->withApplyAcl(true),
            Data::create()->withUser($user)->withParent($contact),
        );

        $this->assertSame('Alice', $result->getSubject());
        $this->assertSame('{Contact.account.name}', $result->getBody());
    }

    public function testEntityMapProviderDeniesLinkWhenCheckFieldReturnsFalse(): void
    {
        $user = $this->createTestUser('user-1');
        $contact = $this->createTestEntity(
            Contact::ENTITY_TYPE,
            ['id' => 'c-1'],
            ['account' => ['type' => Entity::BELONGS_TO]]
        );

        $contactDefs = EntityDefs::fromRaw([
            'relations' => ['account' => ['type' => Entity::BELONGS_TO]],
            'fields' => ['account' => ['type' => 'link']],
        ], Contact::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with(Contact::ENTITY_TYPE)->willReturn($contactDefs);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $t): bool => $t === Contact::ENTITY_TYPE);
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->never())->method('getRelation');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, Contact::ENTITY_TYPE, 'account')
            ->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $k): mixed {
                if ($k === 'app.emailTemplate.entityLinkMapping.Contact') {
                    return [Account::ENTITY_TYPE => 'account'];
                }

                return is_array($k) && ($k[1] ?? null) === Contact::ENTITY_TYPE;
            });

        $provider = new EntityMapProvider(
            $entityManager,
            $aclManager,
            $this->createMock(ServiceContainer::class),
            $metadata,
            $this->createUserAclManagerProvider($aclManager),
        );

        $this->assertSame([], $provider->get($contact, $user, true));
    }

    public function testProcessorCopyAttachmentsSkipsNonUploadingAttachmentMissingInStorage(): void
    {
        $user = $this->createTestUser('user-1');
        $missingAttachment = $this->createTestAttachment([
            'id' => 'att-missing',
            'name' => 'gone.pdf',
            'isBeingUploaded' => false,
        ]);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('find')
            ->willReturn(new EntityCollection([$missingAttachment], Attachment::ENTITY_TYPE));

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRelation')->willReturn($relation);
        $entityManager->expects($this->never())->method('saveEntity');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('exists')
            ->with($missingAttachment)
            ->willReturn(false);

        $processor = $this->createProcessor([
            'entityManager' => $entityManager,
            'fileStorageManager' => $fileStorageManager,
            'user' => $user,
        ]);

        $result = $processor->process(
            $this->createTestTemplate('Subj', 'Body'),
            Params::create()->withApplyAcl(false)->withCopyAttachments(true),
            Data::create()->withUser($user),
        );

        $this->assertSame([], $result->getAttachmentList());
    }

    public function testInsertFieldServiceEntityAclDenialAuthorizedToAndUserToExclusion(): void
    {
        $deniedAccount = $this->createTestEntity(Account::ENTITY_TYPE, ['id' => 'acc-1', 'name' => 'Hidden Corp']);
        $allowedContact = $this->createTestEntity(Contact::ENTITY_TYPE, [
            'id' => 'c-1',
            'name' => 'Bob Smith',
            'firstName' => 'Bob',
            'secretNote' => 'TOP_SECRET',
        ]);
        $userEntity = $this->createTestUser('u-9', ['name' => 'Internal User']);

        $accountDefs = EntityDefs::fromRaw([], Account::ENTITY_TYPE);
        $contactDefs = EntityDefs::fromRaw([], Contact::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $accountDefs],
                [Contact::ENTITY_TYPE, $contactDefs],
            ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->method('getEntityByAddress')
            ->willReturnCallback(static fn (string $addr): ?Entity => match ($addr) {
                'bob@example.com' => $allowedContact,
                'internal@example.com' => $userEntity,
                default => null,
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->willReturnMap([
                [Account::ENTITY_TYPE, $rdbRepo],
                [Contact::ENTITY_TYPE, $rdbRepo],
                [EmailAddress::ENTITY_TYPE, $emailAddressRepo],
            ]);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($deniedAccount);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(static function (string|Entity $subject, ?string $action) use ($deniedAccount): bool {
                if ($subject === $deniedAccount) {
                    return false;
                }

                return true;
            });
        $acl->method('getScopeForbiddenAttributeList')
            ->with(Contact::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(['secretNote']);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->willReturn([]);
        $fieldUtil->method('getEntityTypeAttributeList')
            ->with(Contact::ENTITY_TYPE)
            ->willReturn(['name', 'firstName', 'secretNote']);

        $recordService = $this->createMock(RecordService::class);
        $rsc = $this->createMock(ServiceContainer::class);
        $rsc->method('get')->with(Contact::ENTITY_TYPE)->willReturn($recordService);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $service = new InsertFieldService(
            $entityManager,
            $acl,
            $this->createSimpleFormatter(),
            $fieldUtil,
            $rsc,
            $metadata,
        );

        // Case 1 & 2: Account denied at entity level after scope passes; Contact 'to' authorized and filtered
        $res1 = $service->getData(Account::ENTITY_TYPE, 'acc-1', 'bob@example.com');
        $this->assertFalse(property_exists($res1, 'parent'));
        $this->assertTrue(property_exists($res1, 'to'));
        $this->assertSame(Contact::ENTITY_TYPE, $res1->to->entityType);
        $this->assertSame('c-1', $res1->to->id);
        $this->assertSame('Bob Smith', $res1->to->name);
        $this->assertSame('Bob', $res1->to->values->firstName ?? null);
        $this->assertFalse(property_exists($res1->to->values, 'secretNote'));

        // Case 3: User returned by getEntityByAddress is explicitly excluded from 'to'
        $res2 = $service->getData(null, null, 'internal@example.com');
        $this->assertFalse(property_exists($res2, 'to'));
    }
}
