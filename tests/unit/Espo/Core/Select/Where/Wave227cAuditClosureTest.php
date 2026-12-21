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

namespace tests\unit\Espo\Core\Select\Where;

use Espo\Classes\FieldConverters\RelationshipRole;
use Espo\Core\Acl;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Select\AccessControl\Applier as AccessControlApplier;
use Espo\Core\Select\Helpers\EntityHelper;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Select\Where\Checker;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\Converter\Params as ConverterParams;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\ForeignAccessControlProvider;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverterFactory;
use Espo\Core\Select\Where\ItemConverters\InCategory;
use Espo\Core\Select\Where\ItemGeneralConverter;
use Espo\Core\Select\Where\Params as WhereParams;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as OpportunityReportUtil;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Wave #227c TDD tests covering:
 * - Post-#227 strict 6-class audit Findings #1, #2, #4, #5
 * - QA [05:42] Wave #227 red-team W227-01..06
 */
class Wave227cAuditClosureTest extends TestCase
{
    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer, Defs, EntityManager}
     */
    private function createComposersAndOrm(): array
    {
        $rawMetadata = [
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountName' => [
                        'type' => AttributeType::FOREIGN,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                    'folderId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'accountAnyId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'hasPortalUser' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountIsInactive' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'title' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'opportunityRole' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountName' => [
                        'type' => AttributeType::FOREIGN,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                    'folderId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'accountAnyId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'hasPortalUser' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountIsInactive' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'title' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'opportunityRole' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'account' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreignKey' => 'id',
                    ],
                    'accounts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Account',
                        'relationName' => 'accountContact',
                        'midKeys' => ['contactId', 'accountId'],
                    ],
                    'opportunities' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Opportunity',
                        'relationName' => 'contactOpportunity',
                        'midKeys' => ['contactId', 'opportunityId'],
                    ],
                    'portalUser' => [
                        'type' => RelationType::HAS_ONE,
                        'entity' => User::ENTITY_TYPE,
                        'key' => 'id',
                        'foreignKey' => 'contactId',
                    ],
                    'createdBy' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => User::ENTITY_TYPE,
                        'key' => 'createdById',
                        'foreignKey' => 'id',
                    ],
                    'folder' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'DocumentFolder',
                        'key' => 'folderId',
                        'foreignKey' => 'id',
                    ],
                    'categories' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'DocumentFolder',
                        'relationName' => 'contactDocumentFolder',
                        'midKeys' => ['contactId', 'documentFolderId'],
                    ],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'AccountContact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'isInactive' => ['type' => AttributeType::BOOL],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'isInactive' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactRole' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactRole' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'relationName' => 'contactOpportunity',
                        'midKeys' => ['opportunityId', 'contactId'],
                        'conditions' => [
                            ['role!=' => 'Archived'],
                        ],
                    ],
                ],
            ],
            'ContactOpportunity' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'opportunityId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'opportunityId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'position' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'position' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'teamUser',
                        'midKeys' => ['userId', 'teamId'],
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'TeamUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'teamId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'teamId' => ['type' => AttributeType::FOREIGN_ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Meeting' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'relationName' => 'contactMeeting',
                        'midKeys' => ['meetingId', 'contactId'],
                    ],
                    'leads' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Lead',
                        'relationName' => 'leadMeeting',
                        'midKeys' => ['meetingId', 'leadId'],
                    ],
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'relationName' => 'meetingUser',
                        'midKeys' => ['meetingId', 'userId'],
                    ],
                ],
            ],
            'ContactMeeting' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'LeadMeeting' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'leadId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'leadId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'MeetingUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Call' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'relationName' => 'callContact',
                        'midKeys' => ['callId', 'contactId'],
                    ],
                    'leads' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Lead',
                        'relationName' => 'callLead',
                        'midKeys' => ['callId', 'leadId'],
                    ],
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'relationName' => 'callUser',
                        'midKeys' => ['callId', 'userId'],
                    ],
                ],
            ],
            'CallContact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'CallLead' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'leadId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'leadId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'CallUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Lead' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Email' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'body' => ['type' => AttributeType::TEXT],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'body' => ['type' => AttributeType::TEXT],
                ],
                'relations' => [
                    'attachments' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => Attachment::ENTITY_TYPE,
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                        'conditions' => [
                            'OR' => [
                                ['field' => null],
                                ['field' => 'attachments'],
                            ],
                        ],
                    ],
                    'customAttachments' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Attachment::ENTITY_TYPE,
                        'relationName' => 'emailAttachment',
                        'midKeys' => ['emailId', 'attachmentId'],
                    ],
                ],
            ],
            'Note' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'post' => ['type' => AttributeType::TEXT],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'post' => ['type' => AttributeType::TEXT],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [
                    'attachments' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => Attachment::ENTITY_TYPE,
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                        'conditions' => [
                            'OR' => [
                                ['field' => null],
                                ['field' => 'attachments'],
                            ],
                        ],
                    ],
                    'customAttachments' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Attachment::ENTITY_TYPE,
                        'relationName' => 'emailAttachment',
                        'midKeys' => ['emailId', 'attachmentId'],
                    ],
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'relationName' => 'noteUser',
                        'midKeys' => ['noteId', 'userId'],
                    ],
                ],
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
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'DocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'DocumentFolderPath' => [
                'attributes' => [
                    'ascendorId' => ['type' => AttributeType::FOREIGN_ID],
                    'descendorId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'ascendorId' => ['type' => AttributeType::FOREIGN_ID],
                    'descendorId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'ContactDocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'documentFolderId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'documentFolderId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
        ];

        $dataProvider = $this->createMock(MetadataDataProvider::class);
        $dataProvider->method('get')->willReturn($rawMetadata);
        $ormMetadata = new OrmMetadata($dataProvider);
        $ormDefs = new Defs(new DefsData($ormMetadata));

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "\\'", $v) . "'"
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getMetadata')->willReturn($ormMetadata);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static function (string $entityType) use ($rawMetadata, $em): Entity {
                $defs = $rawMetadata[$entityType] ?? ['fields' => [], 'relations' => []];

                return new BaseEntity($entityType, $defs, $em);
            }
        );

        $em->method('getNewEntity')->willReturnCallback(
            static fn (string $entityType): Entity => $entityFactory->create($entityType)
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            $ormDefs,
            $em,
        ];
    }

    private function createMockUser(string $id, bool $isSystem = false, bool $isPortal = false): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isFetched')->willReturn(true);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    public function testInCategoryBelongsToUsesSelfContainedSubqueryConstrainsAscendorAndFailsClosedOnNullUser(): void
    {
        [$mysql, $pgsql, $ormDefs] = $this->createComposersAndOrm();

        $allowedFolderSq = SelectBuilder::create()
            ->from('DocumentFolder')
            ->select(['id'])
            ->where(['createdById' => 'user-1'])
            ->build();

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getAllowedIdSubQuery')->willReturnCallback(
            static fn (string $foreignEntityType): Select|false|null => $foreignEntityType === 'DocumentFolder'
                ? $allowedFolderSq
                : null
        );

        $user = $this->createMockUser('user-1');
        $converter = new InCategory('Contact', $ormDefs, $user, $provider);

        // 1. Finding #1 / W227-05: Two BELONGS_TO inCategory predicates combined with OR must NOT mutate outer
        //    queryBuilder with duplicate `JOIN document_folder_path AS documentFolderPath` (1066 / 42712 crash
        //    & OR silent row loss on folder_id IS NULL).
        $qb = SelectBuilder::create()->from('Contact')->select(['id']);
        $part1 = $converter->convert($qb, Item::fromRaw(['type' => 'inCategory', 'attribute' => 'folder', 'value' => 'f1']));
        $part2 = $converter->convert($qb, Item::fromRaw(['type' => 'inCategory', 'attribute' => 'folder', 'value' => 'f2']));
        $qb->where(['OR' => [$part1->getRaw(), $part2->getRaw(), ['firstName' => 'Public']]]);

        $built = $qb->build();
        $this->assertSame([], $built->getJoins(), 'Finding #1: BELONGS_TO InCategory must NOT add outer INNER JOINs.');
        $this->assertSame([], $built->getLeftJoins(), 'Finding #1: BELONGS_TO InCategory must NOT add outer LEFT JOINs.');

        $sqlMysql = $mysql->composeSelect($built);
        $sqlPgsql = $pgsql->composeSelect($built);

        $this->assertStringContainsString('contact.folder_id IN (SELECT documentFolderPath.descendor_id', $sqlMysql);
        $this->assertStringContainsString('"contact"."folder_id" IN (SELECT "documentFolderPath"."descendor_id"', $sqlPgsql);
        $this->assertStringContainsString("documentFolderPath.ascendor_id IN (SELECT document_folder.id AS `id` FROM `document_folder` WHERE document_folder.created_by_id = 'user-1'", $sqlMysql);
        $this->assertStringContainsString('"documentFolderPath"."ascendor_id" IN (SELECT "document_folder"."id" AS "id" FROM "document_folder" WHERE "document_folder"."created_by_id" = \'user-1\'', $sqlPgsql);

        // 2. W227-05: MANY_MANY inCategory also constrains ascendorId as defense-in-depth.
        $qbMany = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbMany->where($converter->convert($qbMany, Item::fromRaw(['type' => 'inCategory', 'attribute' => 'categories', 'value' => 'f1'])));
        $sqlManyMysql = $mysql->composeSelect($qbMany->build());
        $this->assertStringContainsString("documentFolderPath.ascendor_id IN (SELECT document_folder.id AS `id` FROM `document_folder` WHERE document_folder.created_by_id = 'user-1'", $sqlManyMysql);

        // 3. W227-01 / Finding #1: InCategory constructed with $user = null and default applyAccessControl=true MUST fail closed!
        $converterNullUser = new InCategory('Contact', $ormDefs);
        $qbNullUser = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbNullUser->where($converterNullUser->convert($qbNullUser, Item::fromRaw(['type' => 'inCategory', 'attribute' => 'folder', 'value' => 'f1'])));
        $sqlNullUserMysql = $mysql->composeSelect($qbNullUser->build());
        $sqlNullUserPgsql = $pgsql->composeSelect($qbNullUser->build());
        $this->assertStringContainsString('AND 0', $sqlNullUserMysql, 'W227-01: InCategory with null user must fail closed on MariaDB.');
        $this->assertStringContainsString('AND false', $sqlNullUserPgsql, 'W227-01: InCategory with null user must fail closed on PostgreSQL.');
    }

    public function testConverterAlwaysIsolatesAccessControlledJoinsIntoSubQueryToPreventOuterProjectionAndApplierConflicts(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getJoinConditions')->willReturnCallback(
            static fn (string $e, string $link): ?array => $e === 'Contact' && $link === 'account'
                ? ['id=s' => $allowedAccountSq]
                : null
        );

        $user = $this->createMockUser('user-1');
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $metadata = $this->createMock(Metadata::class);

        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            $scanner,
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $metadata,
            $appConfig,
            $provider,
        );
        $converter = new Converter($itemGeneral, $scanner, $user, $provider);

        // W227-03: Outer query has NO explicit leftJoin('account') yet (implicit SELECT accountName + ORDER BY accountName,
        //          AND subsequent Applier calls join('account')). Converter MUST isolate into contact.id IN (SELECT ...)
        //          so outer queryBuilder gets ZERO `account` join pollution!
        $qb = SelectBuilder::create()->from('Contact')->select(['id', 'accountName']);
        $whereClause = $converter->convert(
            $qb,
            Item::fromRaw([
                'type' => Type::OR,
                'value' => [
                    ['type' => Type::EQUALS, 'attribute' => 'firstName', 'value' => 'Alice'],
                    ['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Secret'],
                ],
            ]),
            new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true)
        );
        $qb->where($whereClause);

        $this->assertFalse(
            $qb->hasJoinAlias('account'),
            'W227-03: Outer SelectBuilder must NOT receive ACL-restricted `account` LEFT JOIN.'
        );

        // Subsequent Applier joining `account` on the outer query must remain unaffected and valid SQL on both dialects.
        $qb->order('accountName', 'ASC');
        $sqlMysql = $mysql->composeSelect($qb->build());
        $sqlPgsql = $pgsql->composeSelect($qb->build());

        $this->assertStringContainsString(
            'contact.id IN (SELECT contact.id AS `id` FROM `contact` LEFT JOIN `account` AS `account` ON contact.account_id = account.id AND account.deleted = 0 AND account.id IN (SELECT account.id',
            $sqlMysql,
            'W227-03: ACL-constrained Where join must be isolated into subquery on MariaDB.'
        );
        $this->assertStringContainsString(
            '"contact"."id" IN (SELECT "contact"."id" AS "id" FROM "contact" LEFT JOIN "account" AS "account" ON "contact"."account_id" = "account"."id" AND "account"."deleted" = false AND "account"."id" IN (SELECT "account"."id"',
            $sqlPgsql,
            'W227-03: ACL-constrained Where join must be isolated into subquery on PostgreSQL.'
        );
    }

    public function testForeignAccessControlProviderRestrictsAttachmentForbiddenFieldsInlineBodyCrossRelatedSystemUserAndReentrancyFinally(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $metaMap = [
            'scopes.Attachment.acl' => false,
            'scopes.User.acl' => true,
            'selectDefs.User.accessControlFilterClassNameMap' => ['mandatory' => 'Mandatory'],
            'entityDefs.Email.fields' => [
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
                'secretDocs' => ['type' => 'attachmentMultiple'],
            ],
            'entityDefs.Note.fields' => [
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
            'entityDefs.Document.fields' => [
                'file' => ['type' => 'file'],
            ],
        ];
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $metaMap[implode('.', $path)] ?? null
        );

        $forbiddenByScope = [
            'Email' => ['body', 'secretDocs'],
            'Note' => [],
            'Document' => [],
        ];

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope): string => match ($scope) {
                User::ENTITY_TYPE => Table::LEVEL_TEAM,
                default => Table::LEVEL_OWN,
            }
        );
        $acl->method('getMapData')->willReturn((object) [
            'table' => (object) [
                Attachment::ENTITY_TYPE => (object) ['read' => 'own'],
                User::ENTITY_TYPE => (object) ['read' => 'team'],
            ],
        ]);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenByScope): array {
                return $forbiddenByScope[$scope] ?? [];
            }
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->willReturn($acl);

        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($aclManager);

        $throwOnce = false;
        $factory = $this->createMock(InjectableFactory::class);
        $factory->method('createWithBinding')->willReturnCallback(
            function () use (&$throwOnce): object {
                $applier = $this->createMock(AccessControlApplier::class);
                $applier->method('apply')->willReturnCallback(
                    static function (SelectBuilder $qb) use (&$throwOnce): void {
                        if ($throwOnce) {
                            $throwOnce = false;
                            throw new RuntimeException('Simulated filter failure');
                        }
                        $qb->where(['id' => 'team-user-1']);
                    }
                );

                return $applier;
            }
        );

        $provider = new ForeignAccessControlProvider($factory, $uamp, $metadata, $ormDefs);
        $user = $this->createMockUser('user-team');

        // 1. Finding #5 + W227-02: Email.attachments (HAS_CHILDREN) with forbidden `body` (wysiwyg) and `secretDocs` (attachmentMultiple)
        //    must block `Inline Attachment`, block `secretDocs`, block ambiguous NULL/'' field, and block cross-entity `relatedType`.
        $emailJoinCond = $provider->getJoinConditions(Email::ENTITY_TYPE, 'attachments', $user);
        $this->assertNotNull($emailJoinCond, 'Finding #5: Email.attachments join must enforce forbidden field & inline attachment restrictions.');

        $qbEmail = SelectBuilder::create()->from(Email::ENTITY_TYPE)->select(['id'])->leftJoin('attachments', null, $emailJoinCond);
        $emailSqlMysql = $mysql->composeSelect($qbEmail->build());
        $emailSqlPgsql = $pgsql->composeSelect($qbEmail->build());

        $this->assertStringContainsString("attachments.field NOT IN ('body','secretDocs')", $emailSqlMysql);
        $this->assertStringContainsString('attachments.field IS NOT NULL', $emailSqlMysql);
        $this->assertStringContainsString("attachments.role <> 'Inline Attachment'", $emailSqlMysql);
        $this->assertStringContainsString("attachments.related_type = 'Email'", $emailSqlMysql);
        $this->assertStringContainsString('"attachments"."role" <> \'Inline Attachment\'', $emailSqlPgsql);

        // 1b. When only `body` is forbidden (no forbidden attachmentMultiple), preserve legacy `field IS NULL` rows (3VL-safe)!
        $forbiddenByScope['Email'] = ['body'];
        $emailBodyOnlyCond = $provider->getJoinConditions(Email::ENTITY_TYPE, 'attachments', $user);
        $this->assertNotNull($emailBodyOnlyCond);
        $qbEmailBodyOnly = SelectBuilder::create()->from(Email::ENTITY_TYPE)->select(['id'])->leftJoin('attachments', null, $emailBodyOnlyCond);
        $bodyOnlySql = $mysql->composeSelect($qbEmailBodyOnly->build());
        $this->assertStringContainsString("(attachments.field IS NULL OR attachments.field NOT IN ('body'))", $bodyOnlySql);
        $this->assertStringContainsString("(attachments.role IS NULL OR attachments.role <> 'Inline Attachment')", $bodyOnlySql);

        // 1c. Positive BC controls: Document.file (BELONGS_TO) enforces parent/related/orphan ownership while
        //     still allowing the Document's own related Attachment (relatedType='Document' AND relatedId=document.id);
        //     R2 #2: Note.attachments enforces `related` guard while preserving stream-parent (`relatedType = note.parent_type AND relatedId = note.parent_id`)!
        $docFileCond = $provider->getJoinConditions('Document', 'file', $user);
        $this->assertNotNull($docFileCond, 'Wave #227d Finding #3: Document.file must enforce parent/related/orphan ownership.');
        $qbDocFile = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('file', null, $docFileCond);
        $this->assertStringContainsString(
            "file.related_type = 'Document' AND file.related_id = document.id",
            $mysql->composeSelect($qbDocFile->build())
        );
        $noteAttCond = $provider->getJoinConditions(Note::ENTITY_TYPE, 'attachments', $user);
        $this->assertNotNull($noteAttCond, 'R2 #2: Note.attachments must enforce related-entity guard.');
        $qbNoteAtt = SelectBuilder::create()->from(Note::ENTITY_TYPE)->select(['id'])->leftJoin('attachments', null, $noteAttCond);
        $noteAttSqlMysql = $mysql->composeSelect($qbNoteAtt->build());
        $noteAttSqlPgsql = $pgsql->composeSelect($qbNoteAtt->build());
        $this->assertStringContainsString("attachments.related_type = note.parent_type AND attachments.related_id = note.parent_id", $noteAttSqlMysql);
        $this->assertStringContainsString('"attachments"."related_type" = "note"."parent_type" AND "attachments"."related_id" = "note"."parent_id"', $noteAttSqlPgsql);

        // 2. W227-04: Default getAllowedIdSubQuery('User', $user) for User read=team MUST NOT include `type = system`!
        $userSqDefault = $provider->getAllowedIdSubQuery(User::ENTITY_TYPE, $user);
        $this->assertInstanceOf(Select::class, $userSqDefault);
        $this->assertStringNotContainsString(
            User::TYPE_SYSTEM,
            $mysql->composeSelect($userSqDefault),
            'W227-04: Default User ACL subquery must NOT expose system user to User read=team/own.'
        );

        // 2b. Note.users isLinked MUST still opt-in to includeSystemUser so #157 R1 B1 stays intact!
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $noteConverter = new ItemGeneralConverter(
            Note::ENTITY_TYPE,
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            new Scanner($em),
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $metadata,
            $appConfig,
            $provider,
        );
        $noteConverter->setApplyAccessControl(true);
        $qbNote = SelectBuilder::create()->from(Note::ENTITY_TYPE)->select(['id']);
        $qbNote->where($noteConverter->convert($qbNote, Item::fromRaw(['type' => Type::IS_LINKED_WITH_ANY, 'attribute' => 'users'])));
        $this->assertStringContainsString(
            "user.type = 'system'",
            $mysql->composeSelect($qbNote->build()),
            'W227-04 BC (#157 R1 B1): Note.users isLinked must still preserve system-user-linked notes.'
        );

        // 3. W227-06: Exception during computeAllowedIdSubQuery must clear static $inProgress via finally!
        $throwOnce = true;
        $this->assertFalse($provider->getAllowedIdSubQuery(User::ENTITY_TYPE, $user));
        $this->assertInstanceOf(
            Select::class,
            $provider->getAllowedIdSubQuery(User::ENTITY_TYPE, $user),
            'W227-06: $inProgress must be cleaned up after exception so subsequent calls succeed.'
        );
    }

    public function testUserMetadataPositionNotEqualsTypoFixed(): void
    {
        $path = __DIR__ . '/../../../../../../application/Espo/Resources/metadata/entityDefs/User.json';
        $json = file_get_contents($path);
        $this->assertIsString($json);
        /** @var array<string, mixed> $defs */
        $defs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $notEqualsWhere = $defs['fields']['position']['where']['<>']['whereClause'] ?? [];
        $this->assertIsArray($notEqualsWhere);

        $this->assertArrayHasKey(
            'id!=s',
            $notEqualsWhere,
            'Finding #4: User.json fields.position.where["<>"] must use "id!=s" instead of typo "id=!s".'
        );
        $this->assertArrayNotHasKey(
            'id=!s',
            $notEqualsWhere,
            'Finding #4: Typo key "id=!s" must be removed from User.json.'
        );
    }

    public function testCheckerEnforcesScopeFieldLinkAndTargetIdAclOnAllBuiltInCustomWhereAttributes(): void
    {
        [, , $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedScopes = ['Contact' => true, 'Account' => true, 'User' => true, 'Team' => true, 'Opportunity' => true, 'Meeting' => true, 'Call' => true, 'Lead' => true];
        $forbiddenFieldsByScope = [];
        $forbiddenLinksByScope = [];
        $forbiddenAttrsByScope = [];
        $readableEntities = [];

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getNewEntity')->willReturnCallback(
            static function (string $entityType) use ($ormDefs, $em): Entity {
                $eDefs = $ormDefs->getEntity($entityType);
                $fields = [];
                foreach ($eDefs->getAttributeNameList() as $a) {
                    $fields[$a] = ['type' => $eDefs->getAttribute($a)->getType()];
                }
                $relations = [];
                foreach ($eDefs->getRelationNameList() as $r) {
                    $rel = $eDefs->getRelation($r);
                    $relations[$r] = [
                        'type' => $rel->getType(),
                        'entity' => $rel->hasForeignEntityType() ? $rel->getForeignEntityType() : null,
                    ];
                }

                return new BaseEntity($entityType, ['attributes' => $fields, 'fields' => $fields, 'relations' => $relations], $em);
            }
        );
        $em->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use (&$readableEntities): ?Entity {
                return $readableEntities[$entityType . ':' . $id]['entity'] ?? null;
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope) use (&$allowedScopes): bool {
                return $allowedScopes[$scope] ?? false;
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenFieldsByScope): array {
                return $forbiddenFieldsByScope[$scope] ?? [];
            }
        );
        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenLinksByScope): array {
                return $forbiddenLinksByScope[$scope] ?? [];
            }
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenAttrsByScope): array {
                return $forbiddenAttrsByScope[$scope] ?? [];
            }
        );
        $acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e) use (&$readableEntities): bool {
                return $readableEntities[$e->getEntityType() . ':' . $e->getId()]['readable'] ?? false;
            }
        );

        $sys = $this->createMock(SystemRestriction::class);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);

        $helper = new EntityHelper($ormDefs);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['entityDefs', 'Opportunity', 'fields', 'contactRole', 'converterClassName'] => RelationshipRole::class,
            ['entityDefs', 'Opportunity', 'fields', 'contactRole', 'converterData'] => ['link' => 'contacts', 'column' => 'role', 'relationName' => 'contactOpportunity', 'nearKey' => 'opportunityId'],
            ['entityDefs', 'Contact', 'fields', 'opportunityRole', 'converterClassName'] => RelationshipRole::class,
            ['entityDefs', 'Contact', 'fields', 'opportunityRole', 'converterData'] => ['link' => 'opportunities', 'column' => 'role', 'relationName' => 'contactOpportunity', 'nearKey' => 'contactId'],
            default => null,
        });

        $makeChecker = static function (string $entityType) use ($em, $acl, $sys, $helper, $metadata): Checker {
            $checker = new Checker($entityType, $em, $acl, $sys, $helper);
            $checker->setMetadata($metadata);

            return $checker;
        };

        $strictParams = WhereParams::fromAssoc(['forbidComplexExpressions' => true, 'applyPermissionCheck' => true]);

        $readableAcc = new BaseEntity('Account', ['fields' => ['id' => ['type' => AttributeType::ID]]], $em);
        $readableAcc->set('id', 'acc-own');
        $secretAcc = new BaseEntity('Account', ['fields' => ['id' => ['type' => AttributeType::ID]]], $em);
        $secretAcc->set('id', 'acc-secret');
        $readableEntities['Account:acc-own'] = ['entity' => $readableAcc, 'readable' => true];
        $readableEntities['Account:acc-secret'] = ['entity' => $secretAcc, 'readable' => false];

        // 1. Contact.accountAnyId: blocks unreadable target Account ID, missing ID, and Account=no; allows readable ID.
        $contactChecker = $makeChecker('Contact');
        $contactChecker->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => 'acc-own']), $strictParams);

        foreach (['acc-secret', 'acc-missing'] as $badId) {
            $blocked = false;
            try {
                $contactChecker->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => $badId]), $strictParams);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Finding #2: Contact.accountAnyId must throw Forbidden for target ID '$badId'.");
        }

        $badReq = false;
        try {
            $contactChecker->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => 12345]), $strictParams);
        } catch (BadRequest) {
            $badReq = true;
        }
        $this->assertTrue($badReq, 'Finding #2: Contact.accountAnyId must throw BadRequest for non-string ID.');

        // 2. Contact.title, Contact.accountIsInactive, Contact.accountAnyId blocked when Account scope denied!
        $allowedScopes['Account'] = false;
        foreach (
            [
                ['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'CEO'],
                ['type' => Type::IS_TRUE, 'attribute' => 'accountIsInactive'],
                ['type' => Type::IS_NULL, 'attribute' => 'accountAnyId'],
            ] as $rawItem
        ) {
            $blocked = false;
            try {
                $contactChecker->check(Item::fromRaw($rawItem), $strictParams);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Finding #2: Contact.{$rawItem['attribute']} must throw Forbidden when Account=no.");
        }
        $allowedScopes['Account'] = true;

        // 3. Contact.hasPortalUser blocked when User=no or Contact.portalUser forbidden!
        $allowedScopes['User'] = false;
        $portalBlocked = false;
        try {
            $contactChecker->check(Item::fromRaw(['type' => Type::IS_TRUE, 'attribute' => 'hasPortalUser']), $strictParams);
        } catch (Forbidden) {
            $portalBlocked = true;
        }
        $this->assertTrue($portalBlocked, 'Finding #2: Contact.hasPortalUser must throw Forbidden when User=no.');
        $allowedScopes['User'] = true;

        // 4. User.position blocked when Team=no!
        $allowedScopes['Team'] = false;
        $posBlocked = false;
        try {
            $makeChecker('User')->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'position', 'value' => 'Director']), $strictParams);
        } catch (Forbidden) {
            $posBlocked = true;
        }
        $this->assertTrue($posBlocked, 'Finding #2: User.position must throw Forbidden when Team=no.');
        $allowedScopes['Team'] = true;

        // 5. RelationshipRole fields (Opportunity.contactRole & Contact.opportunityRole) blocked when foreign scope denied!
        $allowedScopes['Contact'] = false;
        $oppRoleBlocked = false;
        try {
            $makeChecker('Opportunity')->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'contactRole', 'value' => 'Decision Maker']), $strictParams);
        } catch (Forbidden) {
            $oppRoleBlocked = true;
        }
        $this->assertTrue($oppRoleBlocked, 'Finding #2: Opportunity.contactRole must throw Forbidden when Contact=no.');
        $allowedScopes['Contact'] = true;

        $allowedScopes['Opportunity'] = false;
        $contactOppRoleBlocked = false;
        try {
            $contactChecker->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'opportunityRole', 'value' => 'Influencer']), $strictParams);
        } catch (Forbidden) {
            $contactOppRoleBlocked = true;
        }
        $this->assertTrue($contactOppRoleBlocked, 'Finding #2: Contact.opportunityRole must throw Forbidden when Opportunity=no.');
        $allowedScopes['Opportunity'] = true;

        // 6. Meeting.acceptanceStatus & Call.acceptanceStatus: ALLOWED when at least one attendee link is readable
        //    (e.g. Portal user with Lead=no & User=no, Contact=yes), FORBIDDEN when ALL 3 attendee links are denied!
        $allowedScopes['Lead'] = false;
        $allowedScopes['User'] = false;
        $makeChecker('Meeting')->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => 'Accepted']), $strictParams);
        $makeChecker('Call')->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => 'Accepted']), $strictParams);

        $allowedScopes['Contact'] = false;
        foreach (['Meeting', 'Call'] as $eventType) {
            $blocked = false;
            try {
                $makeChecker($eventType)->check(Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => 'Accepted']), $strictParams);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Finding #2: {$eventType}.acceptanceStatus must throw Forbidden when all 3 attendee links are denied.");
        }

        // 7. R3 #1: Type::EXPRESSION with trailing whitespace after `:` (`'title: '`, `'title!=: '`) MUST NOT bypass Checker
        //    even when forbidComplexExpressions=false!
        $allowComplexParams = WhereParams::fromAssoc(['forbidComplexExpressions' => false, 'applyPermissionCheck' => true]);
        $allowedScopes['Account'] = false;

        foreach (['title: ', 'title!=: '] as $paddedExprAttr) {
            $blocked = false;
            try {
                $contactChecker->check(Item::fromRaw(['type' => Type::EXPRESSION, 'attribute' => $paddedExprAttr]), $allowComplexParams);
            } catch (BadRequest|Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "R3 #1: Checker must reject Type::EXPRESSION '{$paddedExprAttr}' even when forbidComplexExpressions=false.");
        }
    }

    public function testItemGeneralConverterEnforcesForeignRecordAclOnAllBuiltInCustomWhereAttributes(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()->from('Account')->select(['id'])->where(['assignedUserId' => 'user-1'])->build();
        $allowedTeamSq = SelectBuilder::create()->from('Team')->select(['id'])->where(['name' => 'TeamA'])->build();
        $allowedContactSq = SelectBuilder::create()->from('Contact')->select(['id'])->where(['lastName' => 'Visible'])->build();
        $allowedUserSq = SelectBuilder::create()->from('User')->select(['id'])->where(['userName' => 'portal-visible'])->build();

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getAllowedIdSubQuery')->willReturnCallback(
            static fn (string $foreignEntityType): Select|false|null => match ($foreignEntityType) {
                'Account' => $allowedAccountSq,
                'Team' => $allowedTeamSq,
                'Contact' => $allowedContactSq,
                'User' => $allowedUserSq,
                'Lead' => false,
                default => null,
            }
        );
        $provider->method('getJoinConditions')->willReturnCallback(
            static fn (string $e, string $link): ?array => $e === 'Contact' && $link === 'portalUser'
                ? ['id=s' => $allowedUserSq]
                : null
        );
        if (method_exists(ForeignAccessControlProvider::class, 'isLinkReadable')) {
            $provider->method('isLinkReadable')->willReturnCallback(
                static fn (string $e, string $link): bool => !in_array($link, ['leads'], true)
            );
        }

        $user = $this->createMockUser('user-1');
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('Rnd');
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['entityDefs', 'Opportunity', 'fields', 'contactRole', 'converterClassName'] => RelationshipRole::class,
            ['entityDefs', 'Opportunity', 'fields', 'contactRole', 'converterData'] => ['link' => 'contacts', 'column' => 'role', 'relationName' => 'contactOpportunity', 'nearKey' => 'opportunityId'],
            default => null,
        });

        $itemConverterFactory = $this->createMock(ItemConverterFactory::class);
        $makeConverter = static function (string $entityType) use ($user, $config, $appConfig, $em, $itemConverterFactory, $randomGen, $ormDefs, $metadata, $provider): ItemGeneralConverter {
            $c = new ItemGeneralConverter(
                $entityType,
                $user,
                new DefaultDateTimeItemTransformer($config, $appConfig),
                new Scanner($em),
                $itemConverterFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
                $provider,
            );
            $c->setApplyAccessControl(true);

            return $c;
        };

        $contactConv = $makeConverter('Contact');

        // 1. Contact.accountAnyId (equals & isNull)
        $qbAnyEq = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbAnyEq->where($contactConv->convert($qbAnyEq, Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => 'acc-1'])));
        $sqlAnyEq = $mysql->composeSelect($qbAnyEq->build());
        $this->assertStringContainsString("account_contact.account_id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'", $sqlAnyEq);

        $qbAnyNull = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbAnyNull->where($contactConv->convert($qbAnyNull, Item::fromRaw(['type' => Type::IS_NULL, 'attribute' => 'accountAnyId'])));
        $sqlAnyNull = $mysql->composeSelect($qbAnyNull->build());
        $this->assertStringContainsString("((contact.account_id IS NULL) OR (contact.account_id NOT IN (SELECT account.id", $sqlAnyNull);

        // 2. Contact.hasPortalUser (isTrue) -> isolated subquery with portalUser join conditions (no outer join).
        $qbPortal = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbPortal->where($contactConv->convert($qbPortal, Item::fromRaw(['type' => Type::IS_TRUE, 'attribute' => 'hasPortalUser'])));
        $this->assertSame([], $qbPortal->build()->getLeftJoins());
        $sqlPortalMysql = $mysql->composeSelect($qbPortal->build());
        $sqlPortalPgsql = $pgsql->composeSelect($qbPortal->build());
        $this->assertStringContainsString("user.user_name = 'portal-visible'", $sqlPortalMysql);
        $this->assertStringContainsString('"user"."user_name" = \'portal-visible\'', $sqlPortalPgsql);

        // 3. Contact.accountIsInactive (isTrue) -> AccountContact constrained by Account ACL.
        $qbInactive = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbInactive->where($contactConv->convert($qbInactive, Item::fromRaw(['type' => Type::IS_TRUE, 'attribute' => 'accountIsInactive'])));
        $this->assertStringContainsString(
            "account_id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbInactive->build())
        );

        // 4. Contact.title (contains, notEquals, isNull) -> AccountContact constrained by Account ACL + 3VL contactId != null.
        $qbTitle = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbTitle->where($contactConv->convert($qbTitle, Item::fromRaw(['type' => Type::NOT_EQUALS, 'attribute' => 'title', 'value' => 'CEO'])));
        $sqlTitle = $mysql->composeSelect($qbTitle->build());
        $this->assertStringContainsString("account_contact.account_id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'", $sqlTitle);
        $this->assertStringContainsString('account_contact.contact_id IS NOT NULL', $sqlTitle);

        // 5. User.position (notEquals) -> TeamUser constrained by Team ACL.
        $userConv = $makeConverter('User');
        $qbPos = SelectBuilder::create()->from('User')->select(['id']);
        $qbPos->where($userConv->convert($qbPos, Item::fromRaw(['type' => Type::NOT_EQUALS, 'attribute' => 'position', 'value' => 'Manager'])));
        $sqlPos = $mysql->composeSelect($qbPos->build());
        $this->assertStringContainsString("team_user.team_id IN (SELECT team.id AS `id` FROM `team` WHERE team.name = 'TeamA'", $sqlPos);

        // 6. Opportunity.contactRole (RelationshipRole) -> ContactOpportunity constrained by Contact ACL.
        $oppConv = $makeConverter('Opportunity');
        $qbOppRole = SelectBuilder::create()->from('Opportunity')->select(['id']);
        $qbOppRole->where($oppConv->convert($qbOppRole, Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'contactRole', 'value' => 'Decision Maker'])));
        $sqlOppRole = $mysql->composeSelect($qbOppRole->build());
        $this->assertStringContainsString("contact_opportunity.contact_id IN (SELECT contact.id AS `id` FROM `contact` WHERE contact.last_name = 'Visible'", $sqlOppRole);

        // 7. Meeting.acceptanceStatus & Call.acceptanceStatus: omits forbidden `leads` (LeadMeeting/CallLead)
        //    and constrains surviving `contacts` & `users` branches!
        foreach (['Meeting' => ['contact_meeting', 'lead_meeting', 'meeting_user'], 'Call' => ['call_contact', 'call_lead', 'call_user']] as $eventType => [$cTbl, $lTbl, $uTbl]) {
            $evConv = $makeConverter($eventType);
            $qbEv = SelectBuilder::create()->from($eventType)->select(['id']);
            $qbEv->where($evConv->convert($qbEv, Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => 'Accepted'])));
            $sqlEv = $mysql->composeSelect($qbEv->build());
            $this->assertStringContainsString($cTbl, $sqlEv, "Finding #2: {$eventType}.acceptanceStatus must keep readable contacts branch.");
            $this->assertStringContainsString($uTbl, $sqlEv, "Finding #2: {$eventType}.acceptanceStatus must keep readable users branch.");
            $this->assertStringNotContainsString($lTbl, $sqlEv, "Finding #2: {$eventType}.acceptanceStatus must OMIT forbidden leads branch.");
            $this->assertStringContainsString("contact.last_name = 'Visible'", $sqlEv);
            $this->assertStringContainsString("user.user_name = 'portal-visible'", $sqlEv);
        }
    }

    public function testOpportunityReportUtilRetainsAliasedCorrelatedOuterJoinsAndCarriesLegacyEntityTypeOnSelectParams(): void
    {
        [, , , $em] = $this->createComposersAndOrm();
        $util = new OpportunityReportUtil($this->createMock(Metadata::class), $em);

        // 1. 0e5c63d5 Finding #1a [MEDIUM]: Correlated EXISTS subquery with explicit `fromAlias` (`from('Account', 'childAccount')`)
        //    referencing outer `account.id` MUST retain the outer `LEFT JOIN account` (aliasing hides base table name `account` in SQL!).
        $qb1 = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('account')
            ->join('teams')
            ->having([
                'EXISTS' => SelectBuilder::create()
                    ->from('Account', 'childAccount')
                    ->select(['id'])
                    ->where(['parentId:' => 'account.id'])
                    ->build(),
            ]);

        $util->handleDistinctReportQueryBuilder($qb1, ['teams.id' => 't1']);
        $raw1 = $qb1->build()->getRaw();
        $joinedAliases1 = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $raw1['joins'] ?? []
        );
        $this->assertContains(
            'account',
            $joinedAliases1,
            '0e5c63d5 #1a: Outer `account` join referenced by aliased correlated subquery (`from(Account, childAccount)`) must be retained.'
        );
        $this->assertNotContains('teams', $joinedAliases1);

        // 2. 0e5c63d5 Finding #1b [MEDIUM]: Multi-word entity without `fromAlias` (`from('EmailAddress')` -> SQL table `email_address`)
        //    must NOT mask an outer camelCase join `emailAddress` referenced as `emailAddress.name`!
        $qb2 = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('EmailAddress', 'emailAddress')
            ->join('teams')
            ->having([
                'EXISTS' => SelectBuilder::create()
                    ->from('EmailAddress')
                    ->select(['id'])
                    ->where(['name:' => 'emailAddress.name'])
                    ->build(),
            ]);

        $util->handleDistinctReportQueryBuilder($qb2, ['teams.id' => 't1']);
        $raw2 = $qb2->build()->getRaw();
        $joinedAliases2 = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $raw2['joins'] ?? []
        );
        $this->assertContains(
            'emailAddress',
            $joinedAliases2,
            '0e5c63d5 #1b: Outer camelCase `emailAddress` join must not be masked by unaliased `from(EmailAddress)` (SQL table `email_address`).'
        );

        // 3. 0e5c63d5 Finding #2 [LOW]: Legacy raw-array `=s` with `entityType` + `selectParams` omitting `from`
        //    must treat `team` as subquery-local so inner-only 1-to-N `teams` (`team`) join is NOT retained on outer query!
        $qb3 = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('teams', 'team')
            ->having([
                'MAX:accountId=s' => [
                    'entityType' => 'Team',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['team.deleted' => false],
                    ],
                ],
            ]);

        $util->handleDistinctReportQueryBuilder($qb3, ['team.id' => ['t1']]);
        $raw3 = $qb3->build()->getRaw();
        $joinedAliases3 = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $raw3['joins'] ?? []
        );
        $this->assertNotContains(
            'team',
            $joinedAliases3,
            '0e5c63d5 #2: Legacy raw-array `=s` with entityType=Team + selectParams must not falsely retain outer 1-to-N `team` join.'
        );
    }

    public function testR1FindingsOperatorFallthroughOrKeyCollisionSameEntityRelatedManyManyAttachmentAndLiteralStripping(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        // --- 1. R1 #2 & #3 & #4: Email.attachments with real LinkConverters\Attachments `'OR'` relationConditions
        //        and NO forbidden fields, plus custom MANY_MANY to Attachment ---
        $metaMap = [
            'scopes.Attachment.acl' => false,
            'entityDefs.Email.fields' => [
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
        ];
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $metaMap[implode('.', $path)] ?? null
        );

        $forbiddenEmailFields = [];
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getMapData')->willReturn((object) ['table' => (object) [Attachment::ENTITY_TYPE => (object) ['read' => 'own']]]);
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenEmailFields): array {
                return $scope === Email::ENTITY_TYPE ? $forbiddenEmailFields : [];
            }
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($aclMgr);

        $provider = new ForeignAccessControlProvider(
            $this->createMock(InjectableFactory::class),
            $uamp,
            $metadata,
            $ormDefs,
        );
        $user = $this->createMockUser('user-r1');

        // R1 #2 + #3: Zero forbidden fields on Email -> relationConditions `'OR'` MUST NOT overwrite ACL `related` guard!
        $noForbiddenCond = $provider->getJoinConditions(Email::ENTITY_TYPE, 'attachments', $user);
        $this->assertNotNull($noForbiddenCond);
        $qbRel = SelectBuilder::create()->from(Email::ENTITY_TYPE)->select(['id'])->leftJoin('attachments', null, $noForbiddenCond);
        $sqlRelMysql = $mysql->composeSelect($qbRel->build());
        $sqlRelPgsql = $pgsql->composeSelect($qbRel->build());

        // Both LinkConverters\Attachments condition AND full cross-entity/same-entity/half-bound related guard MUST survive!
        $this->assertStringContainsString("attachments.field IS NULL OR attachments.field = 'attachments'", $sqlRelMysql);
        $this->assertStringContainsString("attachments.related_type = 'Email' AND attachments.related_id = email.id", $sqlRelMysql);
        $this->assertStringContainsString('attachments.related_type IS NULL', $sqlRelMysql);
        $this->assertStringContainsString('"attachments"."related_type" = \'Email\' AND "attachments"."related_id" = "email"."id"', $sqlRelPgsql);

        // R1 #4: Custom MANY_MANY to Attachment with forbidden `Email.body` must wrap in Attachment subquery (never mid.role)!
        $forbiddenEmailFields = ['body'];
        $manyManyAttCond = $provider->getJoinConditions(Email::ENTITY_TYPE, 'customAttachments', $user);
        $this->assertNotNull($manyManyAttCond);
        $this->assertArrayHasKey('attachmentId=s', $manyManyAttCond);
        $qbManyAtt = SelectBuilder::create()->from(Email::ENTITY_TYPE)->select(['id'])->leftJoin('customAttachments', null, $manyManyAttCond);
        $sqlManyAttMysql = $mysql->composeSelect($qbManyAtt->build());
        $this->assertStringContainsString("customAttachmentsMiddle.attachment_id IN (SELECT attachment.id AS `id` FROM `attachment`", $sqlManyAttMysql);
        $this->assertStringNotContainsString('customAttachmentsMiddle.role', $sqlManyAttMysql);

        // --- 2. R1 #1: Unhandled operators (`on`, `notOn`, `ever`, `expression`, `today`, `isTrue`) NEVER bypass ACL ---
        $allowedAccountSq = SelectBuilder::create()->from('Account')->select(['id'])->where(['assignedUserId' => 'user-r1'])->build();
        $allowedContactSq = SelectBuilder::create()->from('Contact')->select(['id'])->where(['lastName' => 'Visible'])->build();
        $allowedUserSq = SelectBuilder::create()->from('User')->select(['id'])->where(['userName' => 'u1'])->build();

        $mockProvider = $this->createMock(ForeignAccessControlProvider::class);
        $mockProvider->method('getAllowedIdSubQuery')->willReturnCallback(
            static fn (string $e): Select|false|null => match ($e) {
                'Account' => $allowedAccountSq,
                'Contact' => $allowedContactSq,
                'User' => $allowedUserSq,
                'Lead' => false,
                default => null,
            }
        );
        $mockProvider->method('getJoinConditions')->willReturn(['id=s' => $allowedUserSq]);
        $mockProvider->method('isLinkReadable')->willReturnCallback(
            static fn (string $e, string $link): bool => $link !== 'leads'
        );

        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('R1');
        $itemConvFactory = $this->createMock(ItemConverterFactory::class);

        $makeConv = static function (string $entityType) use ($user, $config, $appConfig, $em, $itemConvFactory, $randomGen, $ormDefs, $metadata, $mockProvider): ItemGeneralConverter {
            $c = new ItemGeneralConverter(
                $entityType,
                $user,
                new DefaultDateTimeItemTransformer($config, $appConfig),
                new Scanner($em),
                $itemConvFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
                $mockProvider,
            );
            $c->setApplyAccessControl(true);

            return $c;
        };

        // `on` / `notOn` / `ever` must compile WITH foreign ACL (never fall through to raw attribute)!
        $contactConv = $makeConv('Contact');
        $qbOnAny = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbOnAny->where($contactConv->convert($qbOnAny, Item::fromRaw(['type' => Type::ON, 'attribute' => 'accountAnyId', 'value' => 'acc-1'])));
        $this->assertStringContainsString("account_contact.account_id IN (SELECT account.id", $mysql->composeSelect($qbOnAny->build()));

        $qbOnPortal = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbOnPortal->where($contactConv->convert($qbOnPortal, Item::fromRaw(['type' => Type::ON, 'attribute' => 'hasPortalUser', 'value' => true])));
        $this->assertStringContainsString("user.user_name = 'u1'", $mysql->composeSelect($qbOnPortal->build()));

        $qbEverTitle = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbEverTitle->where($contactConv->convert($qbEverTitle, Item::fromRaw(['type' => Type::EVER, 'attribute' => 'title', 'value' => 'ignored'])));
        $this->assertStringContainsString("account_contact.account_id IN (SELECT account.id", $mysql->composeSelect($qbEverTitle->build()));

        $meetConv = $makeConv('Meeting');
        $qbOnMeet = SelectBuilder::create()->from('Meeting')->select(['id']);
        $qbOnMeet->where($meetConv->convert($qbOnMeet, Item::fromRaw(['type' => Type::ON, 'attribute' => 'acceptanceStatus', 'value' => 'Accepted'])));
        $sqlOnMeet = $mysql->composeSelect($qbOnMeet->build());
        $this->assertStringNotContainsString('lead_meeting', $sqlOnMeet);
        $this->assertStringContainsString("contact.last_name = 'Visible'", $sqlOnMeet);

        // Unsupported operators (`expression` incl. trailing `:` / operator suffixes, `today`, `isTrue` on varchar, `null` on acceptanceStatus) MUST throw BadRequest!
        foreach (
            [
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'title']],
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'title:']],
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'title!=']],
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'title!=: ']],
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'accountAnyId']],
                ['Contact', ['type' => Type::EXPRESSION, 'attribute' => 'accountAnyId!=']],
                ['Contact', ['type' => Type::TODAY, 'attribute' => 'accountAnyId']],
                ['Contact', ['type' => Type::IS_TRUE, 'attribute' => 'title']],
                ['Contact', ['type' => Type::IS_NULL, 'attribute' => 'hasPortalUser']],
                ['User', ['type' => Type::EXPRESSION, 'attribute' => 'position!=:']],
                ['Opportunity', ['type' => Type::EXPRESSION, 'attribute' => 'contactRole!=']],
                ['Meeting', ['type' => Type::EXPRESSION, 'attribute' => 'acceptanceStatus']],
                ['Meeting', ['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => null]],
            ] as [$eType, $rawItem]
        ) {
            $threw = false;
            try {
                $makeConv($eType)->convert(SelectBuilder::create()->from($eType), Item::fromRaw($rawItem));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "R1 #1: Unsupported operator '{$rawItem['type']}' on {$eType}.{$rawItem['attribute']} must throw BadRequest.");
        }

        // --- 3. W227B-02 & W227B-03: Opportunity\Report\Util literal stripping & empty selectParams ---
        $util = new OpportunityReportUtil($metadata, $em);

        // Trailing backslash in PG/NO_BACKSLASH_ESCAPES literal must NOT swallow outer `assignedUser`!
        $qbBs = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('account')
            ->leftJoin('assignedUser')
            ->join('teams')
            ->having([
                "account.path = 'C:\\' AND assignedUser.status = 'Active':" => null,
            ]);
        $util->handleDistinctReportQueryBuilder($qbBs, ['teams.id' => 't1']);
        $bsAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbBs->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('assignedUser', $bsAliases, 'W227B-02: Trailing backslash literal must not swallow outer assignedUser join.');
        $this->assertNotContains('teams', $bsAliases);

        // Double-quoted ORM literal "teams.id" must NOT retain outer 1-to-N `teams`, while PG `"account"."id"` MUST retain `account`!
        $qbDq = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('account')
            ->join('teams')
            ->having([
                'CONCAT:("account"."id", "teams.id")=' => 'x',
            ]);
        $util->handleDistinctReportQueryBuilder($qbDq, ['teams.id' => 't1']);
        $dqAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbDq->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('account', $dqAliases, 'W227B-02: PG double-quoted identifier `"account"."id"` must retain `account`.');
        $this->assertNotContains('teams', $dqAliases, 'W227B-02: Double-quoted ORM string literal `"teams.id"` must not retain `teams`.');

        // --- 4. R2 #1: Single-pass scanner across mixed quotes, even-count backslash escapes, and `\"` escapes ---
        // (a) Apostrophes inside double-quoted ORM literals must NOT swallow outer `assignedUser.name`!
        $qbMix = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('assignedUser')
            ->join('teams')
            ->having([
                'CONCAT:("O\'Brien", assignedUser.name, "D\'Angelo")=' => 'x',
            ]);
        $util->handleDistinctReportQueryBuilder($qbMix, ['teams.id' => 't1']);
        $mixAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbMix->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('assignedUser', $mixAliases, 'R2 #1a: Apostrophes inside double-quoted literals must not swallow outer assignedUser.');
        $this->assertNotContains('teams', $mixAliases);

        // (b) Even number of backslash-escaped single-quoted literals (`\'`) must NOT defeat fallback or expose `teams.id`!
        $qbEvenBs = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('account')
            ->leftJoin('assignedUser')
            ->join('teams')
            ->having([
                "account.a = 'it\\'s teams.id' AND assignedUser.b = 'O\\'Brien':" => null,
            ]);
        $util->handleDistinctReportQueryBuilder($qbEvenBs, ['teams.id' => 't1']);
        $evenBsAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbEvenBs->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('assignedUser', $evenBsAliases, 'R2 #1b: Even-count backslash-escaped single-quoted literals must retain assignedUser.');
        $this->assertNotContains('teams', $evenBsAliases, 'R2 #1b: Even-count backslash-escaped single-quoted literals must not expose teams.id.');

        // (c) Backslash-escaped double quotes `\"` inside double-quoted ORM literals must NOT expose `teams.id` or swallow `assignedUser`!
        $qbEscDq = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('assignedUser')
            ->join('teams')
            ->having([
                'CONCAT:("a\\" teams.id", assignedUser.name, "b\\"c")=' => 'x',
            ]);
        $util->handleDistinctReportQueryBuilder($qbEscDq, ['teams.id' => 't1']);
        $escDqAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbEscDq->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('assignedUser', $escDqAliases, 'R2 #1c: Backslash-escaped double quotes must retain assignedUser.');
        $this->assertNotContains('teams', $escDqAliases, 'R2 #1c: Backslash-escaped double quotes must not expose teams.id.');

        // --- 5. R2 #3: Integer-keyed relation conditions on Opportunity.contacts MUST NOT overwrite `role != null` or `opportunityId != null`! ---
        $oppConv = $makeConv('Opportunity');
        $qbRoleNull = SelectBuilder::create()->from('Opportunity')->select(['id']);
        $qbRoleNull->where($oppConv->convert($qbRoleNull, Item::fromRaw(['type' => Type::IS_NULL, 'attribute' => 'contactRole'])));
        $sqlRoleNull = $mysql->composeSelect($qbRoleNull->build());
        $this->assertStringContainsString('contact_opportunity.role IS NOT NULL', $sqlRoleNull, 'R2 #3: Integer-keyed relation condition must not overwrite role IS NOT NULL.');
        $this->assertStringContainsString('contact_opportunity.opportunity_id IS NOT NULL', $sqlRoleNull, 'R2 #3: Integer-keyed relation condition must not overwrite 3VL nearKey IS NOT NULL.');
        $this->assertStringContainsString("contact_opportunity.role <> 'Archived'", $sqlRoleNull, 'R2 #3: Relation condition must still be applied.');

        // --- 6. R2 #4: isLinked / isNotLinked on custom MANY_MANY Attachment relation enforces Attachment join conditions! ---
        $emailConvRealProvider = new ItemGeneralConverter(
            Email::ENTITY_TYPE,
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            new Scanner($em),
            $itemConvFactory,
            $randomGen,
            $ormDefs,
            $config,
            $metadata,
            $appConfig,
            $provider,
        );
        $emailConvRealProvider->setApplyAccessControl(true);

        foreach ([Type::IS_LINKED_WITH_ANY, Type::IS_LINKED_WITH_NONE] as $linkOp) {
            $qbAttLinked = SelectBuilder::create()->from(Email::ENTITY_TYPE)->select(['id']);
            $qbAttLinked->where($emailConvRealProvider->convert($qbAttLinked, Item::fromRaw(['type' => $linkOp, 'attribute' => 'customAttachments'])));
            $sqlAttLinked = $mysql->composeSelect($qbAttLinked->build());
            $this->assertStringContainsString(
                "attachment.role <> 'Inline Attachment'",
                $sqlAttLinked,
                "R2 #4: {$linkOp} on custom MANY_MANY Attachment relation must enforce Attachment join conditions."
            );
        }
    }
}
