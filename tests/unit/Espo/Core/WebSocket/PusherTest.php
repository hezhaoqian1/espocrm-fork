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

namespace tests\unit\Espo\Core\WebSocket;

use Espo\Core\WebSocket\Pusher;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Note;
use Espo\Hooks\Note\WebSocketSubmit;
use Espo\ORM\Repository\Option\SaveOptions;
use PHPUnit\Framework\TestCase;
use Ratchet\Wamp\Topic;
use Ratchet\Wamp\TopicManager;
use Ratchet\Wamp\WampConnection;
use ReflectionMethod;
use ReflectionProperty;

class PusherTest extends TestCase
{
    public function testOnSubscribeRemovesUnauthenticatedAndDisallowedConnectionsFromTopic(): void
    {
        $pusher = new Pusher(
            categoriesData: [
                'streamUpdate' => [
                    'paramList' => ['scope', 'id'],
                    'accessCheckCommand' => 'AclCheck --userId=:userId --scope=:scope --id=:id --action=stream',
                ],
                'newNotification' => [],
            ],
            phpExecutablePath: PHP_BINARY,
        );

        // 1. Disallowed topic: Ratchet TopicManager adds conn to Topic before calling onSubscribe().
        $connDisallowed = $this->createWampConnection('conn-disallowed');
        $disallowedTopic = new Topic('forbiddenTopic.Case.1');
        $disallowedTopic->add($connDisallowed);

        $pusher->onSubscribe($connDisallowed, $disallowedTopic);

        $this->assertFalse(
            $disallowedTopic->has($connDisallowed),
            'Disallowed topic subscription must remove connection from Ratchet Topic.'
        );

        // 2. Unauthenticated connection (no userId bound yet): must be removed from Topic.
        $connUnauth = $this->createWampConnection('conn-unauth');
        $streamTopic = new Topic('streamUpdate.Case.secret1');
        $streamTopic->add($connUnauth);

        $pusher->onSubscribe($connUnauth, $streamTopic);

        $this->assertFalse(
            $streamTopic->has($connUnauth),
            'Unauthenticated connection must be removed from Topic on subscribe.'
        );
    }

    public function testOnMessageReceiveDoesNotBroadcastToUnauthorizedConnectionsInTopic(): void
    {
        $pusher = new Pusher(
            categoriesData: [
                'streamUpdate' => [
                    'paramList' => ['scope', 'id'],
                    'accessCheckCommand' => 'AclCheck --userId=:userId --scope=:scope --id=:id --action=stream',
                ],
            ],
            phpExecutablePath: PHP_BINARY,
        );

        $authorizedEvents = [];
        $unauthorizedEvents = [];

        $connAuthorized = $this->createWampConnection('conn-auth', $authorizedEvents);
        $connUnauthorized = $this->createWampConnection('conn-denied', $unauthorizedEvents);

        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $connAuthorized, 'user-authorized');
        $subscribeUser->invoke($pusher, $connUnauthorized, 'user-denied');

        $topicId = 'streamUpdate.Case.case123';
        $topic = new Topic($topicId);
        // Simulate Ratchet TopicManager adding both connections to the shared Topic object,
        // while only connAuthorized passed AclCheck and was registered via addTopicForUser().
        $topic->add($connAuthorized);
        $topic->add($connUnauthorized);

        $connTopicProp = new ReflectionProperty($pusher, 'connectionIdTopicIdListMap');
        $connTopicProp->setValue($pusher, ['conn-auth' => []]);

        $addTopicForUser = new ReflectionMethod($pusher, 'addTopicForUser');
        $addTopicForUser->invoke($pusher, 'conn-auth', $topic, 'user-authorized');

        $pusher->onMessageReceive(json_encode([
            'topicId' => $topicId,
            'createdById' => 'user-admin',
            'noteId' => 'note-secret',
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(1, $authorizedEvents, 'Authorized subscriber must receive broadcast event.');
        $this->assertCount(
            0,
            $unauthorizedEvents,
            'Unauthorized connection still present in Ratchet Topic must NEVER receive broadcast event.'
        );
        $this->assertFalse(
            $topic->has($connUnauthorized),
            'Unauthorized connection must be evicted from Ratchet Topic.'
        );
    }

    public function testOnCloseClearsTopicSubscriptions(): void
    {
        $pusher = new Pusher(
            categoriesData: ['newNotification' => []],
            phpExecutablePath: PHP_BINARY,
        );

        $conn = $this->createWampConnection('conn-close');
        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $conn, 'user-1');

        $topic = new Topic('newNotification');
        $topic->add($conn);
        $pusher->onSubscribe($conn, $topic);

        $pusher->onClose($conn);

        $connTopicProp = new ReflectionProperty($pusher, 'connectionIdTopicIdListMap');
        /** @var array<string, string[]> $map */
        $map = $connTopicProp->getValue($pusher);

        $this->assertArrayNotHasKey(
            'conn-close',
            $map,
            'onClose() must clean up connectionIdTopicIdListMap entry.'
        );
    }

    public function testNoteWebSocketSubmitSkipsInternalNotes(): void
    {
        $submittedTopics = [];

        $submission = $this->createMock(WebSocketSubmission::class);
        $submission->method('submit')
            ->willReturnCallback(function (string $topic) use (&$submittedTopics): void {
                $submittedTopics[] = $topic;
            });

        $hook = new WebSocketSubmit($submission);

        $internalNote = $this->createMock(Note::class);
        $internalNote->method('isInternal')->willReturn(true);
        $internalNote->method('isNew')->willReturn(false);
        $internalNote->method('getId')->willReturn('note-int-1');
        $internalNote->method('getParentId')->willReturn('case-1');
        $internalNote->method('getParentType')->willReturn('Case');
        $internalNote->method('getCreatedById')->willReturn('admin-1');

        $hook->afterSave($internalNote, SaveOptions::fromAssoc([]));

        $this->assertSame(
            [],
            $submittedTopics,
            'Internal Note must NOT broadcast streamUpdate or recordUpdate over shared WebSocket topics.'
        );

        $publicNote = $this->createMock(Note::class);
        $publicNote->method('isInternal')->willReturn(false);
        $publicNote->method('isNew')->willReturn(true);
        $publicNote->method('getId')->willReturn('note-pub-1');
        $publicNote->method('getParentId')->willReturn('case-1');
        $publicNote->method('getParentType')->willReturn('Case');
        $publicNote->method('getCreatedById')->willReturn('admin-1');

        $hook->afterSave($publicNote, SaveOptions::fromAssoc([]));

        $this->assertSame(
            ['streamUpdate.Case.case-1'],
            $submittedTopics,
            'Public Note must still broadcast streamUpdate normally.'
        );
    }

    public function testSplitBrainTopicStillDeliversToAllAuthorizedSubscribers(): void
    {
        $pusher = new Pusher(
            categoriesData: [
                'streamUpdate' => [
                    'paramList' => ['scope', 'id'],
                    'accessCheckCommand' => 'AclCheck --userId=:userId --scope=:scope --id=:id --action=stream',
                ],
            ],
            phpExecutablePath: PHP_BINARY,
        );

        $eventsA = [];
        $eventsB = [];
        $connA = $this->createWampConnection('conn-a', $eventsA);
        $connB = $this->createWampConnection('conn-b', $eventsB);

        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $connA, 'user-a');
        $subscribeUser->invoke($pusher, $connB, 'user-b');

        $addTopicForUser = new ReflectionMethod($pusher, 'addTopicForUser');
        $topicId = 'streamUpdate.Case.split1';

        // Conn A registered on Topic #1, then Ratchet cleaned Topic #1 and Conn B created Topic #2.
        $topic1 = new Topic($topicId);
        $topic1->add($connA);
        $addTopicForUser->invoke($pusher, 'conn-a', $topic1, 'user-a');

        $topic2 = new Topic($topicId);
        $topic2->add($connB);
        $addTopicForUser->invoke($pusher, 'conn-b', $topic2, 'user-b');

        $pusher->onMessageReceive(json_encode([
            'topicId' => $topicId,
            'createdById' => 'admin-1',
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(1, $eventsA, 'Conn A must still receive broadcasts even after Topic split-brain.');
        $this->assertCount(1, $eventsB, 'Conn B must receive broadcasts.');
    }

    public function testPreWelcomeSubscribeDetachesFromWampSubscriptionsAllowingResubscribe(): void
    {
        $pusher = new Pusher(
            categoriesData: ['newNotification' => []],
            phpExecutablePath: PHP_BINARY,
        );

        $conn = $this->createWampConnection('conn-pre');
        $conn->WAMP->subscriptions = new \SplObjectStorage();
        $topic = new Topic('newNotification');
        $topic->add($conn);
        $conn->WAMP->subscriptions->attach($topic);

        // Pre-welcome subscribe (user not authenticated yet) must detach from WAMP->subscriptions too.
        $pusher->onSubscribe($conn, $topic);

        $this->assertFalse($topic->has($conn));
        $this->assertFalse(
            $conn->WAMP->subscriptions->contains($topic),
            'Denied/unauthenticated subscribe must detach Topic from $conn->WAMP->subscriptions.'
        );
    }

    public function testFdReuseCannotImpersonateOrWipeNewConnection(): void
    {
        $pusher = new Pusher(
            categoriesData: ['newNotification' => []],
            phpExecutablePath: PHP_BINARY,
        );

        $eventsNew = [];
        $connOld = $this->createWampConnection('42');
        $connNew = $this->createWampConnection('42', $eventsNew);

        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $connNew, 'user-new');

        // Old connection sharing recycled FD '42' must NOT resolve user-new or wipe connNew on close!
        $getUserId = new ReflectionMethod($pusher, 'getUserIdByConnection');
        $this->assertNull($getUserId->invoke($pusher, $connOld));
        $this->assertSame('user-new', $getUserId->invoke($pusher, $connNew));

        $pusher->onClose($connOld);

        $this->assertSame(
            'user-new',
            $getUserId->invoke($pusher, $connNew),
            'Closing stale connection with recycled FD must not evict new connection.'
        );

        // Malformed JSON must be ignored without TypeError.
        $pusher->onMessageReceive('not-valid-json');
        $pusher->onMessageReceive('123');
        $this->assertSame([], $eventsNew);
    }

    public function testTopicManagerPreWelcomeResubscribeAndPendingDuplicateAndUnsubscribe(): void
    {
        $spawnedCallbacks = [];
        $pusher = new class (
            [
                'newNotification' => [],
                'streamUpdate' => [
                    'paramList' => ['scope', 'id'],
                    'accessCheckCommand' => 'AclCheck --userId=:userId --scope=:scope --id=:id --action=stream',
                ],
            ],
            PHP_BINARY,
            $spawnedCallbacks,
        ) extends Pusher {
            /** @var list<callable(?int): void> */
            private array $callbacks;

            /**
             * @param array<string, array<string, mixed>> $categoriesData
             * @param list<callable(?int): void> $callbacks
             */
            public function __construct(array $categoriesData, string $phpExecutablePath, array &$callbacks)
            {
                parent::__construct($categoriesData, $phpExecutablePath);
                $this->callbacks = &$callbacks;
            }

            protected function runCommandAsync(string $command, callable $onExit): void
            {
                $this->callbacks[] = $onExit;
            }
        };

        $topicManager = new TopicManager($pusher);

        $events = [];
        $conn = $this->createWampConnection('conn-tm-1', $events);
        $conn->WAMP->subscriptions = new \SplObjectStorage();

        // 1. Pre-welcome subscribe via TopicManager must be rejected AND detached from WAMP->subscriptions,
        //    so re-subscribing after authentication succeeds!
        $topicManager->onSubscribe($conn, 'newNotification');

        $this->assertSame(
            0,
            $conn->WAMP->subscriptions->count(),
            'Pre-welcome subscribe must detach Topic from WAMP->subscriptions.'
        );

        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $conn, 'user-tm-1');

        $topicManager->onSubscribe($conn, 'newNotification');

        $this->assertSame(
            1,
            $conn->WAMP->subscriptions->count(),
            'Post-welcome resubscribe via TopicManager must succeed.'
        );

        $pusher->onMessageReceive(json_encode([
            'topicId' => 'newNotification',
            'userId' => 'user-tm-1',
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(1, $events, 'Authenticated subscriber must receive events after resubscribing.');

        // 2. Pending async AclCheck subscribe:
        //    - $conn stays in Topic so TopicManager::onClose() does not evict Topic on unrelated disconnects
        //    - onMessageReceive() delivers strictly to authorized subscribers (zero premature broadcasts)
        //    - $topic stays in $conn->WAMP->subscriptions so duplicate SUBSCRIBE is deduplicated (no fork flood)
        //    - mid-flight UNSUBSCRIBE reaches Pusher::onUnSubscribe() and cancels $pendingSubscriptionMap
        //    - late exit(0) after UNSUBSCRIBE does NOT subscribe the connection!
        $topicId = 'streamUpdate.Case.case-tm-1';
        $topicManager->onSubscribe($conn, $topicId);

        $seqProp = new ReflectionProperty(Pusher::class, 'pendingSubscriptionSeq');
        $pendingProp = new ReflectionProperty(Pusher::class, 'pendingSubscriptionMap');
        $topicLookupProp = new ReflectionProperty($topicManager, 'topicLookup');
        /** @var array<string, Topic<object>> $topicLookup */
        $topicLookup = $topicLookupProp->getValue($topicManager);
        $streamTopic = $topicLookup[$topicId];

        $this->assertCount(1, $spawnedCallbacks);
        $this->assertTrue(
            $streamTopic->has($conn),
            'Pending connection must stay in Ratchet Topic so TopicManager::onClose() does not evict Topic on unrelated disconnects.'
        );
        $this->assertTrue(
            $conn->WAMP->subscriptions->contains($streamTopic),
            'Pending Topic must stay in WAMP->subscriptions so TopicManager deduplicates and routes UNSUBSCRIBE.'
        );
        $this->assertSame(1, $seqProp->getValue($pusher));

        // Events arriving while AclCheck is pending must NEVER be delivered to the pending connection.
        $pusher->onMessageReceive(json_encode(['topicId' => $topicId, 'noteId' => 'pending-secret'], JSON_THROW_ON_ERROR));
        $this->assertCount(1, $events, 'Pending connection must NOT receive broadcasts before AclCheck succeeds.');

        // Duplicate SUBSCRIBE during pending window must be blocked by TopicManager without spawning another process.
        $topicManager->onSubscribe($conn, $topicId);
        $this->assertSame(
            1,
            $seqProp->getValue($pusher),
            'Duplicate SUBSCRIBE during pending AclCheck must NOT spawn a second child process.'
        );
        $this->assertCount(1, $spawnedCallbacks);

        // Mid-flight UNSUBSCRIBE must reach Pusher::onUnSubscribe(), clear pendingSubscriptionMap, and detach Topic.
        $topicManager->onUnsubscribe($conn, $topicId);
        /** @var array<string, array<string, int>> $pendingMap */
        $pendingMap = $pendingProp->getValue($pusher);

        $this->assertArrayNotHasKey(
            'conn-tm-1',
            $pendingMap,
            'Mid-flight UNSUBSCRIBE via TopicManager must cancel pending AclCheck subscription.'
        );
        $this->assertFalse(
            $conn->WAMP->subscriptions->contains($streamTopic),
            'UNSUBSCRIBE must detach Topic from WAMP->subscriptions.'
        );

        // 3. Stale token race: resubscribe spawns callback #2; stale callback #1 exiting 0 must NOT grant access!
        $topicManager->onSubscribe($conn, $topicId);
        $this->assertCount(2, $spawnedCallbacks);
        $this->assertSame(2, $seqProp->getValue($pusher));

        // Stale callback #1 finishes with exitCode=0 -> must be rejected (token mismatch)!
        ($spawnedCallbacks[0])(0);
        $pusher->onMessageReceive(json_encode(['topicId' => $topicId], JSON_THROW_ON_ERROR));
        $this->assertCount(1, $events, 'Stale AclCheck callback #1 must NOT subscribe connection.');

        // Callback #2 finishes with exitCode=1 (denied) -> must detach from WAMP->subscriptions allowing future retry.
        ($spawnedCallbacks[1])(1);
        $topicLookup2 = $topicLookupProp->getValue($topicManager);
        $streamTopic2 = $topicLookup2[$topicId] ?? $streamTopic;
        $this->assertFalse(
            $conn->WAMP->subscriptions->contains($streamTopic2),
            'Denied AclCheck must detach Topic from WAMP->subscriptions so client can resubscribe later.'
        );
    }

    public function testTopicManagerUnrelatedDisconnectDuringPendingAclCheckDoesNotEvictTopic(): void
    {
        $spawnedCallbacks = [];
        $pusher = new class (
            [
                'streamUpdate' => [
                    'paramList' => ['scope', 'id'],
                    'accessCheckCommand' => 'AclCheck --userId=:userId --scope=:scope --id=:id --action=stream',
                ],
            ],
            PHP_BINARY,
            $spawnedCallbacks,
        ) extends Pusher {
            /** @var list<callable(?int): void> */
            private array $callbacks;

            /**
             * @param array<string, array<string, mixed>> $categoriesData
             * @param list<callable(?int): void> $callbacks
             */
            public function __construct(array $categoriesData, string $phpExecutablePath, array &$callbacks)
            {
                parent::__construct($categoriesData, $phpExecutablePath);
                $this->callbacks = &$callbacks;
            }

            protected function runCommandAsync(string $command, callable $onExit): void
            {
                $this->callbacks[] = $onExit;
            }
        };

        $topicManager = new TopicManager($pusher);

        $eventsA = [];
        $connA = $this->createWampConnection('conn-a-evict', $eventsA);
        $connA->WAMP->subscriptions = new \SplObjectStorage();

        $connB = $this->createWampConnection('conn-b-evict');
        $connB->WAMP->subscriptions = new \SplObjectStorage();

        $subscribeUser = new ReflectionMethod($pusher, 'subscribeUser');
        $subscribeUser->invoke($pusher, $connA, 'user-a');
        $subscribeUser->invoke($pusher, $connB, 'user-b');

        $topicId = 'streamUpdate.Case.case-evict-1';
        $topicManager->onSubscribe($connA, $topicId);

        $this->assertCount(1, $spawnedCallbacks);

        // Unrelated client B disconnects while Conn A's AclCheck is still pending.
        $topicManager->onClose($connB);

        $topicLookupProp = new ReflectionProperty($topicManager, 'topicLookup');
        /** @var array<string, Topic<object>> $topicLookupAfterClose */
        $topicLookupAfterClose = $topicLookupProp->getValue($topicManager);

        $this->assertArrayHasKey(
            $topicId,
            $topicLookupAfterClose,
            'AUDIT-01: Unrelated client disconnect must NOT evict Topic from TopicManager while AclCheck is pending.'
        );

        // Duplicate SUBSCRIBE by Conn A while pending must NOT fork a second AclCheck process.
        $topicManager->onSubscribe($connA, $topicId);
        $this->assertCount(
            1,
            $spawnedCallbacks,
            'AUDIT-01: Duplicate SUBSCRIBE after unrelated disconnect must NOT spawn duplicate AclCheck.'
        );

        // Broadcast while pending must NOT deliver to Conn A and must NOT evict Conn A from Topic.
        $pusher->onMessageReceive(json_encode(['topicId' => $topicId, 'noteId' => 'early-secret'], JSON_THROW_ON_ERROR));
        $this->assertCount(0, $eventsA, 'Pending subscriber must NOT receive broadcasts before AclCheck succeeds.');

        // Also cover onMessageReceive cleanup loop when an authorized Conn C shares the same Topic with pending Conn A.
        $eventsC = [];
        $connC = $this->createWampConnection('conn-c-auth', $eventsC);
        $connC->WAMP->subscriptions = new \SplObjectStorage();
        $subscribeUser->invoke($pusher, $connC, 'user-c');

        $topicManager->onSubscribe($connC, $topicId);
        $this->assertCount(2, $spawnedCallbacks);
        // Authorize Conn C while Conn A is STILL pending.
        ($spawnedCallbacks[1])(0);

        $pusher->onMessageReceive(json_encode(['topicId' => $topicId, 'noteId' => 'broadcast-while-a-pending'], JSON_THROW_ON_ERROR));
        $this->assertCount(1, $eventsC, 'Authorized Conn C must receive broadcast on shared Topic.');
        $this->assertCount(0, $eventsA, 'Pending Conn A must NOT receive broadcast on shared Topic.');

        // Unsubscribe Conn C while Conn A is STILL pending -> Topic must remain in TopicManager because Conn A is still attached!
        $topicManager->onUnsubscribe($connC, $topicId);
        /** @var array<string, Topic<object>> $topicLookupWhileAPending */
        $topicLookupWhileAPending = $topicLookupProp->getValue($topicManager);
        $this->assertArrayHasKey(
            $topicId,
            $topicLookupWhileAPending,
            'AUDIT-01: onMessageReceive cleanup loop must NOT detach pending Conn A from Topic.'
        );

        // AclCheck succeeds -> Conn A receives broadcasts -> then UNSUBSCRIBE cleanly removes Conn A!
        ($spawnedCallbacks[0])(0);

        $pusher->onMessageReceive(json_encode(['topicId' => $topicId, 'noteId' => 'allowed-1'], JSON_THROW_ON_ERROR));
        $this->assertCount(1, $eventsA, 'Authorized subscriber must receive broadcast after AclCheck succeeds.');

        $topicManager->onUnsubscribe($connA, $topicId);

        $pusher->onMessageReceive(json_encode(['topicId' => $topicId, 'noteId' => 'after-unsub'], JSON_THROW_ON_ERROR));
        $this->assertCount(
            1,
            $eventsA,
            'AUDIT-01: Post-auth UNSUBSCRIBE via TopicManager must succeed even if an unrelated client disconnected during pending AclCheck.'
        );
    }

    /**
     * @param list<array{0: string, 1: mixed}> $events
     */
    private function createWampConnection(string $resourceId, array &$events = []): WampConnection
    {
        $inner = new class ($resourceId) implements \Ratchet\ConnectionInterface {
            public string $resourceId;
            public ?\stdClass $WAMP = null;

            public function __construct(string $resourceId)
            {
                $this->resourceId = $resourceId;
            }

            public function send($data): self
            {
                return $this;
            }

            public function close(): void
            {
            }
        };

        $conn = new class ($inner, $events) extends WampConnection {
            /** @var list<array{0: string, 1: mixed}> */
            private array $capturedEvents;

            /**
             * @param list<array{0: string, 1: mixed}> $events
             */
            public function __construct(\Ratchet\ConnectionInterface $conn, array &$events)
            {
                parent::__construct($conn);
                $this->capturedEvents = &$events;
            }

            public function event($topic, $msg): self
            {
                $this->capturedEvents[] = [(string) $topic, $msg];

                return $this;
            }
        };

        return $conn;
    }
}
