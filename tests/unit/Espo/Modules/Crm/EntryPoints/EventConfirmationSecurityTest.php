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

namespace tests\unit\Espo\Modules\Crm\EntryPoints;

use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\HookManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Client\ActionRenderer\Params;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\EntryPoints\EventConfirmation;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class EventConfirmationSecurityTest extends TestCase
{
    /**
     * @param array<string, ?string> $queryParams
     * @return Request&MockObject
     */
    private function createRequest(array $queryParams): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getQueryParam')
            ->willReturnCallback(static fn (string $name): ?string => $queryParams[$name] ?? null);

        return $request;
    }

    private function createResponse(): ResponseWrapper
    {
        return new ResponseWrapper(new Psr7Response());
    }

    /**
     * @return UniqueId&MockObject
     */
    private function createUniqueId(stdClass $data): UniqueId
    {
        $uniqueId = $this->createMock(UniqueId::class);
        $uniqueId->method('getData')->willReturn($data);

        return $uniqueId;
    }

    /**
     * @param array<string, mixed> $values
     * @return Entity&MockObject
     */
    private function createEntityMock(string $entityType, string $id, array $values = []): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('get')
            ->willReturnCallback(static fn (string $attr): mixed => $values[$attr] ?? null);

        return $entity;
    }

    /**
     * @return Metadata&MockObject
     */
    private function createStandardEventMetadata(): Metadata
    {
        $metadata = $this->createMock(Metadata::class);

        $metadata->method('get')->willReturnCallback(
            static function (array|string $key): mixed {
                return match ($key) {
                    ['scopes', Meeting::ENTITY_TYPE, 'activity'],
                    ['scopes', Meeting::ENTITY_TYPE, 'calendar'],
                    ['scopes', Meeting::ENTITY_TYPE, 'stream'],
                    ['scopes', Call::ENTITY_TYPE, 'activity'],
                    ['scopes', Call::ENTITY_TYPE, 'calendar'],
                    ['scopes', 'Email', 'activity'] => true,
                    ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'status'],
                    ['entityDefs', Call::ENTITY_TYPE, 'fields', 'status'],
                    ['entityDefs', 'Email', 'fields', 'status'] => [
                        'type' => 'enum',
                        'options' => ['Planned', 'Held', 'Not Held'],
                    ],
                    ['entityDefs', Meeting::ENTITY_TYPE, 'links', Meeting::LINK_USERS],
                    ['entityDefs', Call::ENTITY_TYPE, 'links', Meeting::LINK_USERS] => [
                        'type' => 'hasMany',
                        'entity' => User::ENTITY_TYPE,
                        'additionalColumns' => [
                            'status' => ['type' => 'varchar'],
                        ],
                    ],
                    ['entityDefs', Meeting::ENTITY_TYPE, 'links', Meeting::LINK_CONTACTS],
                    ['entityDefs', Call::ENTITY_TYPE, 'links', Meeting::LINK_CONTACTS] => [
                        'type' => 'hasMany',
                        'entity' => Contact::ENTITY_TYPE,
                        'additionalColumns' => [
                            'status' => ['type' => 'varchar'],
                        ],
                    ],
                    ['entityDefs', Meeting::ENTITY_TYPE, 'links', 'assignedUser'] => [
                        'type' => 'belongsTo',
                        'entity' => User::ENTITY_TYPE,
                    ],
                    ['entityDefs', Meeting::ENTITY_TYPE, 'links', 'teams'] => [
                        'type' => 'hasMany',
                        'entity' => 'Team',
                    ],
                    ['entityDefs', 'Email', 'links', 'users'] => [
                        'type' => 'hasMany',
                        'entity' => User::ENTITY_TYPE,
                        'additionalColumns' => [
                            'inTrash' => ['type' => 'bool'],
                        ],
                    ],
                    ['entityDefs', 'Account', 'links', 'contacts'] => [
                        'type' => 'hasMany',
                        'entity' => Contact::ENTITY_TYPE,
                    ],
                    ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'acceptanceStatus', 'style', Meeting::ATTENDEE_STATUS_ACCEPTED] => 'success',
                    ['entityDefs', Call::ENTITY_TYPE, 'fields', 'status', 'style', Meeting::STATUS_HELD] => 'success',
                    default => null,
                };
            }
        );

        return $metadata;
    }

    /**
     * @return Language&MockObject
     */
    private function createLanguageMock(): Language
    {
        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturnArgument(0);
        $language->method('translateOption')->willReturnArgument(0);
        $language->method('get')->willReturn([
            'Accepted' => 'Accepted',
            'Declined' => 'Declined',
            'Tentative' => 'Tentative',
        ]);

        return $language;
    }

    /**
     * @return RDBRepository<UniqueId>&MockObject
     */
    private function createUniqueIdRepository(string $expectedUid, ?UniqueId $result): RDBRepository
    {
        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('findOne')->willReturn($result);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')
            ->with(['name' => $expectedUid])
            ->willReturn($builder);

        return $repo;
    }

    private function assertNoCacheHeaders(ResponseWrapper $response): void
    {
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
    }

    public function testUnrelatedInviteeReturns404WithoutLeakingEventNameOrStatus(): void
    {
        $uidToken = 'uid-removed-invitee';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => Meeting::ENTITY_TYPE,
            'eventId' => 'meeting-1',
            'inviteeType' => Contact::ENTITY_TYPE,
            'inviteeId' => 'contact-1',
            'link' => Meeting::LINK_CONTACTS,
            'dateStart' => '2026-12-20 10:00:00',
        ]);

        $event = $this->createEntityMock(Meeting::ENTITY_TYPE, 'meeting-1', [
            Field::NAME => 'Top Secret M&A Discussion',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2026-12-20 10:00:00',
        ]);
        $invitee = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-1');

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('isRelated')->with($invitee)->willReturn(false);
        $relation->expects($this->never())->method('getColumn');
        $relation->expects($this->never())->method('updateColumns');

        $eventRepo = $this->createMock(RDBRepository::class);
        $eventRepo->method('getRelation')->with($event, Meeting::LINK_CONTACTS)->willReturn($relation);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($eventRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Meeting::ENTITY_TYPE, 'meeting-1'] => $event,
                [Contact::ENTITY_TYPE, 'contact-1'] => $invitee,
                default => null,
            }
        );
        $entityManager->method('getRDBRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($eventRepo);
        $entityManager->expects($this->never())->method('createEntity');

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $hookManager,
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNull($capturedParams->getData());
        $this->assertNoCacheHeaders($response);
    }

    /**
     * @return array<string, array{stdClass}>
     */
    public static function malformedUniqueIdDataProvider(): array
    {
        return [
            'cross-subsystem empty data' => [(object) []],
            'cross-subsystem unrelated payload' => [(object) ['purpose' => 'passwordReset', 'userId' => 'u-1']],
            'empty eventType' => [(object) [
                'eventType' => '',
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'whitespace eventType' => [(object) [
                'eventType' => '   ',
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'non-string eventType array' => [(object) [
                'eventType' => [Meeting::ENTITY_TYPE],
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'non-string eventId int' => [(object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 12345,
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'non-string inviteeType bool' => [(object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 'm-1',
                'inviteeType' => true,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'non-string inviteeId object' => [(object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => (object) ['id' => 'c-1'],
                'link' => Meeting::LINK_CONTACTS,
            ]],
            'non-string link array' => [(object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => [Meeting::LINK_CONTACTS],
            ]],
            'non-string dateStart' => [(object) [
                'eventType' => Meeting::ENTITY_TYPE,
                'eventId' => 'm-1',
                'inviteeType' => Contact::ENTITY_TYPE,
                'inviteeId' => 'c-1',
                'link' => Meeting::LINK_CONTACTS,
                'dateStart' => ['2026-12-20'],
            ]],
        ];
    }

    #[DataProvider('malformedUniqueIdDataProvider')]
    public function testMalformedOrCrossSubsystemUniqueIdDataReturns404Without500(stdClass $badData): void
    {
        $uidToken = 'uid-malformed';
        $uniqueId = $this->createUniqueId($badData);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('getRDBRepository');

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $hookManager,
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNull($capturedParams->getData());
        $this->assertNoCacheHeaders($response);
    }

    /**
     * @return array<string, array{string, string, string, bool, bool}>
     */
    public static function invalidEntityOrLinkProvider(): array
    {
        return [
            'missing event repository' => ['NonExistentEvent', Contact::ENTITY_TYPE, Meeting::LINK_CONTACTS, false, true],
            'missing invitee repository' => [Meeting::ENTITY_TYPE, 'NonExistentInvitee', Meeting::LINK_CONTACTS, true, false],
            'non-event entity Account' => ['Account', Contact::ENTITY_TYPE, 'contacts', true, true],
            'non-existent link on Meeting' => [Meeting::ENTITY_TYPE, Contact::ENTITY_TYPE, 'nonExistentLink', true, true],
            'link entity mismatch (users -> Contact)' => [Meeting::ENTITY_TYPE, Contact::ENTITY_TYPE, Meeting::LINK_USERS, true, true],
            'belongsTo link on Meeting (assignedUser)' => [Meeting::ENTITY_TYPE, User::ENTITY_TYPE, 'assignedUser', true, true],
            'hasMany link without status column (teams)' => [Meeting::ENTITY_TYPE, 'Team', 'teams', true, true],
            'Email users link without status column' => ['Email', User::ENTITY_TYPE, 'users', true, true],
        ];
    }

    #[DataProvider('invalidEntityOrLinkProvider')]
    public function testInvalidRepositoryOrEntityOrLinkReturns404Without500(
        string $eventType,
        string $inviteeType,
        string $link,
        bool $hasEventRepo,
        bool $hasInviteeRepo,
    ): void {
        $uidToken = 'uid-invalid-target';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => $eventType,
            'eventId' => 'ev-1',
            'inviteeType' => $inviteeType,
            'inviteeId' => 'inv-1',
            'link' => $link,
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $type): bool => match ($type) {
                $eventType => $hasEventRepo,
                $inviteeType => $hasInviteeRepo,
                default => false,
            });
        $entityManager->method('getRepository')
            ->willReturn($this->createMock(RDBRepository::class));
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('getRDBRepository');

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $hookManager,
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'decline']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNoCacheHeaders($response);
    }

    public function testEventWithoutStatusFieldInMetadataReturns404Without500(): void
    {
        $uidToken = 'uid-no-status-field';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => 'CustomActivity',
            'eventId' => 'ca-1',
            'inviteeType' => Contact::ENTITY_TYPE,
            'inviteeId' => 'c-1',
            'link' => 'contacts',
        ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array|string $key): mixed => match ($key) {
                ['scopes', 'CustomActivity', 'activity'] => true,
                ['entityDefs', 'CustomActivity', 'links', 'contacts'] => [
                    'type' => 'hasMany',
                    'entity' => Contact::ENTITY_TYPE,
                    'additionalColumns' => ['status' => ['type' => 'varchar']],
                ],
                default => null,
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->with('CustomActivity')
            ->willReturn($this->createMock(RDBRepository::class));
        $entityManager->expects($this->never())->method('getEntityById');

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $this->createMock(HookManager::class),
            $actionRenderer,
            $metadata,
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'tentative']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNoCacheHeaders($response);
    }

    public function testValidConfirmationUpdatesStatusCreatesNoteAndSetsNoStoreHeaders(): void
    {
        $uidToken = 'uid-valid-accept';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => Meeting::ENTITY_TYPE,
            'eventId' => 'meeting-valid',
            'inviteeType' => Contact::ENTITY_TYPE,
            'inviteeId' => 'contact-valid',
            'link' => Meeting::LINK_CONTACTS,
            'dateStart' => '2026-12-20 10:00:00',
        ]);

        $event = $this->createEntityMock(Meeting::ENTITY_TYPE, 'meeting-valid', [
            Field::NAME => 'Quarterly Sync',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2026-12-20 10:00:00',
        ]);
        $invitee = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-valid');

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('isRelated')->with($invitee)->willReturn(true);
        $relation->expects($this->once())
            ->method('getColumn')
            ->with($invitee, 'status')
            ->willReturn(Meeting::ATTENDEE_STATUS_NONE);
        $relation->expects($this->once())
            ->method('updateColumns')
            ->with($invitee, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);

        $eventRepo = $this->createMock(RDBRepository::class);
        $eventRepo->method('getRelation')->with($event, Meeting::LINK_CONTACTS)->willReturn($relation);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($eventRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Meeting::ENTITY_TYPE, 'meeting-valid'] => $event,
                [Contact::ENTITY_TYPE, 'contact-valid'] => $invitee,
                default => null,
            }
        );
        $entityManager->method('getRDBRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($eventRepo);
        $entityManager->expects($this->once())
            ->method('createEntity')
            ->with(Note::ENTITY_TYPE, $this->isArray(), []);

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->once())
            ->method('process')
            ->with(Meeting::ENTITY_TYPE, 'afterConfirmation', $event, [], $this->isArray());

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $hookManager,
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('crm:controllers/event-confirmation', $capturedParams->getController());
        $this->assertSame('confirmEvent', $capturedParams->getAction());

        $data = $capturedParams->getData();
        $this->assertIsArray($data);
        $this->assertSame('Quarterly Sync', $data['eventName'] ?? null);
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $data['status'] ?? null);
        $this->assertNoCacheHeaders($response);
    }

    public function testHeldEventForRelatedInviteeRendersStatusWithNoStoreHeaders(): void
    {
        $uidToken = 'uid-held-event';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => Call::ENTITY_TYPE,
            'eventId' => 'call-1',
            'inviteeType' => User::ENTITY_TYPE,
            'inviteeId' => 'user-1',
            'link' => Meeting::LINK_USERS,
        ]);

        $event = $this->createEntityMock(Call::ENTITY_TYPE, 'call-1', [
            Field::NAME => 'Completed Call',
            'status' => Meeting::STATUS_HELD,
        ]);
        $invitee = $this->createEntityMock(User::ENTITY_TYPE, 'user-1');

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('isRelated')->with($invitee)->willReturn(true);
        $relation->expects($this->never())->method('updateColumns');

        $eventRepo = $this->createMock(RDBRepository::class);
        $eventRepo->method('getRelation')->with($event, Meeting::LINK_USERS)->willReturn($relation);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->with(Call::ENTITY_TYPE)
            ->willReturn($eventRepo);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Call::ENTITY_TYPE, 'call-1'] => $event,
                [User::ENTITY_TYPE, 'user-1'] => $invitee,
                default => null,
            }
        );
        $entityManager->method('getRDBRepository')
            ->with(Call::ENTITY_TYPE)
            ->willReturn($eventRepo);

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $this->createMock(HookManager::class),
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('crm:controllers/event-confirmation', $capturedParams->getController());
        $this->assertSame('confirmEvent', $capturedParams->getAction());

        $data = $capturedParams->getData();
        $this->assertIsArray($data);
        $this->assertSame('Completed Call', $data['eventName'] ?? null);
        $this->assertNoCacheHeaders($response);
    }

    public function testUnknownUniqueIdReturns404WithNoStoreHeaders(): void
    {
        $uidToken = 'uid-does-not-exist';

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, null));

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $this->createMock(HookManager::class),
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNoCacheHeaders($response);
    }

    public function testMissingUidOrInvalidActionThrowsBadRequest(): void
    {
        $entryPoint = new EventConfirmation(
            $this->createMock(EntityManager::class),
            $this->createMock(HookManager::class),
            $this->createMock(ActionRenderer::class),
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        try {
            $entryPoint->run($this->createRequest(['action' => 'accept']), $this->createResponse());
            $this->fail('Expected BadRequest when uid is missing.');
        } catch (BadRequest) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(BadRequest::class);
        $entryPoint->run($this->createRequest(['uid' => 'uid-1', 'action' => 'invalid']), $this->createResponse());
    }

    public function testNonRdbEventRepositoryReturns404Without500(): void
    {
        $uidToken = 'uid-non-rdb-event';
        $uniqueId = $this->createUniqueId((object) [
            'eventType' => Meeting::ENTITY_TYPE,
            'eventId' => 'meeting-non-rdb',
            'inviteeType' => Contact::ENTITY_TYPE,
            'inviteeId' => 'contact-1',
            'link' => Meeting::LINK_CONTACTS,
        ]);

        $nonRdbRepo = $this->createMock(Repository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(UniqueId::class)
            ->willReturn($this->createUniqueIdRepository($uidToken, $uniqueId));
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->with(Meeting::ENTITY_TYPE)
            ->willReturn($nonRdbRepo);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('getRDBRepository');

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $capturedParams = null;
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Response::class),
                $this->callback(static function (Params $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            );

        $entryPoint = new EventConfirmation(
            $entityManager,
            $hookManager,
            $actionRenderer,
            $this->createStandardEventMetadata(),
            $this->createLanguageMock(),
        );

        $response = $this->createResponse();
        $entryPoint->run(
            $this->createRequest(['uid' => $uidToken, 'action' => 'accept']),
            $response,
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame('controllers/base', $capturedParams->getController());
        $this->assertSame('error404', $capturedParams->getAction());
        $this->assertNoCacheHeaders($response);
    }
}
