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

namespace Espo\Core\WebSocket;

use Espo\Core\Utils\Json;
use GuzzleHttp\Psr7\Query;

use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Wamp\ServerProtocol as WAMP;
use Ratchet\Wamp\Topic;
use Ratchet\Wamp\WampConnection;
use Ratchet\Wamp\WampServerInterface;

use React\ChildProcess\Process;
use Symfony\Component\Process\PhpExecutableFinder;

use Exception;
use RuntimeException;
use SplObjectStorage;
use stdClass;

class Pusher implements WampServerInterface
{
    /** @var string[] */
    private $categoryList;
    /** @var array<string, array<string, mixed>> */
    protected $categoriesData;
    protected bool $isDebugMode = false;
    /** @var array<string, string> */
    protected $connectionIdUserIdMap = [];
    /** @var array<string, string[]> */
    protected $userIdConnectionIdListMap = [];
    /** @var array<string, string[]> */
    protected $connectionIdTopicIdListMap = [];
    /** @var array<string, ConnectionInterface> */
    protected $connections = [];
    /** @var array<string, Topic<object>> */
    protected $topicHash = [];
    /** @var array<string, array<string, true>> */
    private array $topicIdConnectionIdMap = [];
    /** @var array<string, array<string, int>> */
    private array $pendingSubscriptionMap = [];
    private int $pendingSubscriptionSeq = 0;
    /** @var array<string, ConnectionInterface> */
    private array $pendingOpenConnections = [];
    private string $phpExecutablePath;

    /**
     * @param array<string, array<string, mixed>> $categoriesData
     */
    public function __construct(
        array $categoriesData = [],
        ?string $phpExecutablePath = null,
        bool $isDebugMode = false
    ) {
        $this->categoryList = array_keys($categoriesData);
        $this->categoriesData = $categoriesData;

        if (!$phpExecutablePath) {
            $phpExecutablePath = (new PhpExecutableFinder)->find() ?: null;
        }

        if (!$phpExecutablePath) {
            if ($isDebugMode) {
                $this->log("Error: No php-executable-path.");
            }

            throw new RuntimeException("No php-executable-path.");
        }

        $this->phpExecutablePath = $phpExecutablePath;
        $this->isDebugMode = $isDebugMode;
    }

    /**
     * @param Topic<object> $topic
     * @return void
     */
    public function onSubscribe(ConnectionInterface $conn, $topic)
    {
        $topicId = $topic->getId();

        if (!$topicId) {
            $this->removeFromTopic($topic, $conn);

            return;
        }

        if (!$this->isTopicAllowed($topicId)) {
            $this->removeFromTopic($topic, $conn);

            return;
        }

        $connectionId = $this->normalizeConnectionId($conn);

        if ($connectionId === '') {
            throw new RuntimeException();
        }

        $userId = $this->getUserIdByConnection($conn);

        if (!$userId) {
            $this->removeFromTopic($topic, $conn);

            return;
        }

        if (!isset($this->connectionIdTopicIdListMap[$connectionId])) {
            $this->connectionIdTopicIdListMap[$connectionId] = [];
        }

        if (
            isset($this->pendingSubscriptionMap[$connectionId][$topicId]) ||
            isset($this->topicIdConnectionIdMap[$topicId][$connectionId])
        ) {
            return;
        }

        $checkCommand = $this->getAccessCheckCommandForTopic($conn, $topic);

        if ($checkCommand) {
            // Keep $conn inside $topic while AclCheck is pending so Ratchet's TopicManager::onClose()
            // does not see count() === 0 and evict the Topic when an unrelated client disconnects.
            // onMessageReceive() only delivers to authorized subscribers in topicIdConnectionIdMap /
            // connectionIdTopicIdListMap, so pending connections never receive premature broadcasts.
            $token = ++$this->pendingSubscriptionSeq;
            $this->pendingSubscriptionMap[$connectionId][$topicId] = $token;

            $checkCommand = $checkCommand . ' 2>&1';

            $this->runCommandAsync(
                $checkCommand,
                function ($exitCode) use ($conn, $topic, $connectionId, $topicId, $userId, $token): void {
                    $isMatchingPending = ($this->pendingSubscriptionMap[$connectionId][$topicId] ?? null) === $token;

                    if ($isMatchingPending) {
                        unset($this->pendingSubscriptionMap[$connectionId][$topicId]);

                        if (empty($this->pendingSubscriptionMap[$connectionId])) {
                            unset($this->pendingSubscriptionMap[$connectionId]);
                        }
                    }

                    if (
                        !$isMatchingPending ||
                        ($this->connections[$connectionId] ?? null) !== $conn ||
                        ($this->connectionIdUserIdMap[$connectionId] ?? null) !== $userId
                    ) {
                        return;
                    }

                    if ($exitCode !== 0) {
                        $this->removeFromTopic($topic, $conn);

                        if ($this->isDebugMode) {
                            $this->log("$connectionId: check access failed for topic $topicId for user $userId");
                        }

                        return;
                    }

                    if ($this->isDebugMode) {
                        $this->log("$connectionId: check access succeed for topic $topicId for user $userId");
                    }

                    $this->addToTopic($topic, $conn);
                    $this->addTopicForUser($connectionId, $topic, $userId);
                }
            );

            return;
        }

        $this->addTopicForUser($connectionId, $topic, $userId);
    }

    /**
     * @param Topic<object> $topic
     * @return void
     */
    public function onUnSubscribe(ConnectionInterface $conn, $topic)
    {
        $topicId = $topic->getId();
        $this->removeFromTopic($topic, $conn);

        if (!$topicId) {
            return;
        }

        $connectionId = $this->normalizeConnectionId($conn);

        if ($connectionId === '') {
            throw new RuntimeException();
        }

        if (($this->connections[$connectionId] ?? null) !== $conn) {
            return;
        }

        unset($this->pendingSubscriptionMap[$connectionId][$topicId]);

        if (empty($this->pendingSubscriptionMap[$connectionId])) {
            unset($this->pendingSubscriptionMap[$connectionId]);
        }

        $this->removeTopicConnection($topicId, $connectionId);

        if (!$this->isTopicAllowed($topicId)) {
            return;
        }

        $userId = $this->getUserIdByConnection($conn);

        if (!$userId) {
            return;
        }

        if (!isset($this->connectionIdTopicIdListMap[$connectionId])) {
            return;
        }

        $index = array_search($topicId, $this->connectionIdTopicIdListMap[$connectionId]);

        if ($index === false) {
            return;
        }

        if ($this->isDebugMode) {
            $this->log("$connectionId: remove topic $topicId for user $userId");
        }

        unset($this->connectionIdTopicIdListMap[$connectionId][$index]);

        $this->connectionIdTopicIdListMap[$connectionId] =
            array_values($this->connectionIdTopicIdListMap[$connectionId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getCategoryData(string $topicId): array
    {
        $arr = explode('.', $topicId);

        $category = $arr[0];

        if (array_key_exists($category, $this->categoriesData)) {
            $data = $this->categoriesData[$category];
        } else if (array_key_exists($topicId, $this->categoriesData)) {
            $data = $this->categoriesData[$topicId];
        } else {
            $data = [];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function getParamsFromTopicId(string $topicId): array
    {
        $arr = explode('.', $topicId);

        $data = $this->getCategoryData($topicId);

        $params = [];

        if (array_key_exists('paramList', $data)) {
            foreach ($data['paramList'] as $i => $item) {
                /** @var string $item */

                if (isset($arr[$i + 1])) {
                    $params[$item] = $arr[$i + 1];
                } else {
                    $params[$item] = '';
                }
            }
        }

        return $params;
    }

    /**
     * @param Topic<object> $topic
     */
    private function getAccessCheckCommandForTopic(ConnectionInterface $conn, $topic): ?string
    {
        $topicId = $topic->getId();

        $params = $this->getParamsFromTopicId($topicId);
        $params['userId'] = $this->getUserIdByConnection($conn);

        if (!$params['userId']) {
            $conn->close();

            return null;
        }

        $data = $this->getCategoryData($topic->getId());

        if (!array_key_exists('accessCheckCommand', $data)) {
            return null;
        }

        $command = $this->phpExecutablePath . " command.php " . $data['accessCheckCommand'];

        $replace = [];

        foreach ($params as $key => $value) {
            $replace[':' . $key] = escapeshellarg($value);
        }

        return strtr($command, $replace);
    }

    /**
     * @param string $topicId
     * @return bool
     */
    private function isTopicAllowed($topicId)
    {
        [$category] = explode('.', $topicId);

        return in_array($topicId, $this->categoryList) || in_array($category, $this->categoryList);
    }

    /**
     * @param string $userId
     * @return string[]
     */
    private function getConnectionIdListByUserId($userId)
    {
        if (!isset($this->userIdConnectionIdListMap[$userId])) {
            return [];
        }

        return $this->userIdConnectionIdListMap[$userId];
    }

    /**
     * @return ?string
     */
    private function getUserIdByConnection(ConnectionInterface $conn)
    {
        $connectionId = $this->normalizeConnectionId($conn);

        if ($connectionId === '') {
            return null;
        }

        if (($this->connections[$connectionId] ?? null) !== $conn) {
            return null;
        }

        if (!isset($this->connectionIdUserIdMap[$connectionId])) {
            return null;
        }

        return $this->connectionIdUserIdMap[$connectionId];
    }

    /**
     * @param string $userId
     * @return void
     */
    private function subscribeUser(ConnectionInterface $conn, $userId)
    {
        $resourceId = $this->normalizeConnectionId($conn);

        $this->connectionIdUserIdMap[$resourceId] = $userId;

        if (!isset($this->userIdConnectionIdListMap[$userId])) {
            $this->userIdConnectionIdListMap[$userId] = [];
        }

        if (!in_array($resourceId, $this->userIdConnectionIdListMap[$userId])) {
            $this->userIdConnectionIdListMap[$userId][] = $resourceId;
        }

        $this->connections[$resourceId] = $conn;

        if ($this->isDebugMode) {
            $this->log("$resourceId: user $userId subscribed");
        }
    }

    /**
     * @param string $userId
     * @return void
     */
    private function unsubscribeUser(ConnectionInterface $conn, $userId)
    {
        $resourceId = $this->normalizeConnectionId($conn);

        unset($this->connectionIdUserIdMap[$resourceId]);

        if (isset($this->userIdConnectionIdListMap[$userId])) {
            $index = array_search($resourceId, $this->userIdConnectionIdListMap[$userId]);

            if ($index !== false) {
                unset($this->userIdConnectionIdListMap[$userId][$index]);
                $this->userIdConnectionIdListMap[$userId] = array_values($this->userIdConnectionIdListMap[$userId]);

                if ($this->userIdConnectionIdListMap[$userId] === []) {
                    unset($this->userIdConnectionIdListMap[$userId]);
                }
            }
        }

        if ($this->isDebugMode) {
            $this->log("$resourceId: user $userId unsubscribed");
        }
    }

    /**
     * @return void
     */
    public function onOpen(ConnectionInterface $conn)
    {
        $connectionId = $this->normalizeConnectionId($conn);

        if ($this->isDebugMode) {
            $this->log("$connectionId: open");
        }

        /** @var RequestInterface $httpRequest */
        $httpRequest = $conn->httpRequest ?? throw new RuntimeException();

        $query = $httpRequest->getUri()->getQuery();

        $params = Query::parse($query ?: '');

        if (
            empty($params['userId']) ||
            empty($params['authToken']) ||
            !is_string($params['userId']) ||
            !is_string($params['authToken'])
        ) {
            $this->closeConnection($conn);

            return;
        }

        $authToken = preg_replace('/[^a-zA-Z0-9\-]+/', '', $params['authToken']);
        $userId = preg_replace('/[^a-zA-Z0-9\-]+/', '', $params['userId']);

        if (!$authToken || !$userId || $connectionId === '') {
            $this->closeConnection($conn);

            return;
        }

        $this->pendingOpenConnections[$connectionId] = $conn;

        $command = "$this->phpExecutablePath command.php AuthTokenCheck $authToken $userId 2>&1";

        $this->runCommandAsync(
            $command,
            function ($exitCode) use ($conn, $userId, $connectionId): void {
                $isStillPending = ($this->pendingOpenConnections[$connectionId] ?? null) === $conn;

                if ($isStillPending) {
                    unset($this->pendingOpenConnections[$connectionId]);
                }

                if (!$isStillPending) {
                    return;
                }

                if ($exitCode !== 0) {
                    $this->closeConnection($conn);

                    return;
                }

                $this->subscribeUser($conn, $userId);

                $this->sendWelcome($conn);
            }
        );
    }

    /**
     * @return void
     */
    private function closeConnection(ConnectionInterface $conn)
    {
        $this->cleanupConnection($conn);

        $conn->close();
    }

    /**
     * @return void
     */
    public function onClose(ConnectionInterface $conn)
    {
        $connectionId = $this->normalizeConnectionId($conn);

        if ($this->isDebugMode) {
            $this->log("$connectionId: close");
        }

        $this->cleanupConnection($conn);
    }

    private function cleanupConnection(ConnectionInterface $conn): void
    {
        $connectionId = $this->normalizeConnectionId($conn);

        if ($connectionId === '') {
            return;
        }

        if (($this->pendingOpenConnections[$connectionId] ?? null) === $conn) {
            unset($this->pendingOpenConnections[$connectionId]);
        }

        if (($this->connections[$connectionId] ?? null) !== $conn) {
            return;
        }

        $userId = $this->getUserIdByConnection($conn);

        if ($userId) {
            $this->unsubscribeUser($conn, $userId);
        }

        foreach ($this->connectionIdTopicIdListMap[$connectionId] ?? [] as $topicId) {
            $this->removeTopicConnection($topicId, $connectionId);
        }

        unset(
            $this->connections[$connectionId],
            $this->connectionIdTopicIdListMap[$connectionId],
            $this->pendingSubscriptionMap[$connectionId],
        );
    }

    /**
     * @param string $id
     * @param Topic<object> $topic
     * @param array<string, mixed> $params
     * @return void
     */
    public function onCall(ConnectionInterface $conn, $id, $topic, array $params)
    {
        if (!method_exists($conn, 'callError')) {
            return;
        }

        $conn->callError($id, $topic, 'You are not allowed to make calls')
            ->close();
    }

    /**
     * @param Topic<object> $topic
     * @param string $event
     * @param array<int|string, mixed> $exclude
     * @param array<int|string, mixed> $eligible
     * @return void
     */
    public function onPublish(ConnectionInterface $conn, $topic, $event, array $exclude, array $eligible)
    {
        $topicId = $topic->getId();

        if ($topicId === '') {
            return;
        }

        $conn->close();
    }

    /**
     * @return void
     */
    public function onError(ConnectionInterface $conn, Exception $e)
    {
    }

    public function onMessageReceive(string $message): void
    {
        $data = json_decode($message);

        if (!$data instanceof stdClass || !property_exists($data, 'topicId')) {
            return;
        }

        $userId = $data->userId ?? null;
        $topicId = $data->topicId ?? null;

        if (!is_string($topicId) || $topicId === '') {
            return;
        }

        if (!$this->isTopicAllowed($topicId)) {
            return;
        }

        if (is_string($userId) && $userId !== '') {
            foreach ($this->getConnectionIdListByUserId($userId) as $connectionId) {
                if (!isset($this->connections[$connectionId])) {
                    continue;
                }

                if (!isset($this->connectionIdTopicIdListMap[$connectionId])) {
                    continue;
                }

                /** @var WampConnection $connection */
                $connection = $this->connections[$connectionId];

                if (in_array($topicId, $this->connectionIdTopicIdListMap[$connectionId], true)) {
                    if ($this->isDebugMode) {
                        $this->log("send $topicId for connection $connectionId");
                    }

                    $connection->event($topicId, $data);
                }
            }

            if ($this->isDebugMode) {
                $this->log("message $topicId for user $userId");
            }

            return;
        }

        $subscriberIds = array_keys($this->topicIdConnectionIdMap[$topicId] ?? []);

        if ($subscriberIds !== []) {
            foreach ($subscriberIds as $connectionId) {
                $connection = $this->connections[$connectionId] ?? null;

                if (
                    !$connection instanceof ConnectionInterface ||
                    !isset($this->connectionIdTopicIdListMap[$connectionId]) ||
                    !in_array($topicId, $this->connectionIdTopicIdListMap[$connectionId], true)
                ) {
                    $this->removeTopicConnection($topicId, $connectionId);

                    continue;
                }

                if ($connection instanceof WampConnection) {
                    $connection->event($topicId, $data);
                }
            }

            if ($this->isDebugMode) {
                $this->log("send $topicId to all");
            }
        }

        $topic = $this->topicHash[$topicId] ?? null;

        if ($topic) {
            $unauthorizedList = [];

            foreach ($topic as $connection) {
                if (!$connection instanceof ConnectionInterface) {
                    continue;
                }

                $connectionId = $this->normalizeConnectionId($connection);

                if (
                    $connectionId === '' ||
                    ($this->connections[$connectionId] ?? null) !== $connection ||
                    (
                        !isset($this->topicIdConnectionIdMap[$topicId][$connectionId]) &&
                        !isset($this->pendingSubscriptionMap[$connectionId][$topicId])
                    )
                ) {
                    $unauthorizedList[] = $connection;
                }
            }

            foreach ($unauthorizedList as $unauthorizedConnection) {
                $this->removeFromTopic($topic, $unauthorizedConnection);
            }
        }

        if ($this->isDebugMode) {
            $this->log("message $topicId for all");
        }
    }

    /**
     * @param Topic<object> $topic
     */
    private function removeFromTopic(
        Topic $topic,
        ConnectionInterface $conn,
        bool $detachSubscription = true
    ): void {
        if ($conn instanceof WampConnection) {
            $topic->remove($conn);

            if (
                $detachSubscription &&
                isset($conn->WAMP) &&
                isset($conn->WAMP->subscriptions) &&
                $conn->WAMP->subscriptions instanceof SplObjectStorage
            ) {
                $conn->WAMP->subscriptions->detach($topic);
            }
        }
    }

    /**
     * @param Topic<object> $topic
     */
    private function addToTopic(Topic $topic, ConnectionInterface $conn): void
    {
        if ($conn instanceof WampConnection) {
            $topic->add($conn);

            if (
                isset($conn->WAMP) &&
                isset($conn->WAMP->subscriptions) &&
                $conn->WAMP->subscriptions instanceof SplObjectStorage
            ) {
                $conn->WAMP->subscriptions->attach($topic);
            }
        }
    }

    private function removeTopicConnection(string $topicId, string $connectionId): void
    {
        unset($this->topicIdConnectionIdMap[$topicId][$connectionId]);

        if (empty($this->topicIdConnectionIdMap[$topicId])) {
            unset(
                $this->topicIdConnectionIdMap[$topicId],
                $this->topicHash[$topicId],
            );
        }
    }

    private function normalizeConnectionId(ConnectionInterface $conn): string
    {
        $resourceId = $conn->resourceId ?? null;

        if (is_int($resourceId) || is_string($resourceId)) {
            return (string) $resourceId;
        }

        return '';
    }

    /**
     * @param callable(?int): void $onExit
     */
    protected function runCommandAsync(string $command, callable $onExit): void
    {
        $process = new Process($command);
        $process->start();

        $process->on('exit', $onExit);
    }

    private function log(string $msg): void
    {
        echo "[" . date('Y-m-d H:i:s') . "] " . $msg . "\n";
    }

    private function addTopicForUser(string $connectionId, Topic $topic, string $userId): void
    {
        $topicId = $topic->getId();

        if (!$topicId) {
            return;
        }

        if (!isset($this->connectionIdTopicIdListMap[$connectionId])) {
            $this->connectionIdTopicIdListMap[$connectionId] = [];
        }

        if (!in_array($topicId, $this->connectionIdTopicIdListMap[$connectionId], true)) {
            if ($this->isDebugMode) {
                $this->log("$connectionId: add topic $topicId for user $userId");
            }

            $this->connectionIdTopicIdListMap[$connectionId][] = $topicId;
        }

        $this->topicIdConnectionIdMap[$topicId][$connectionId] = true;
        $this->topicHash[$topicId] = $topic;
    }

    private function sendWelcome(ConnectionInterface $conn): void
    {
        /**
         * @noinspection PhpPossiblePolymorphicInvocationInspection
         * @phpstan-ignore property.notFound
         */
        $sessionId = $conn->WAMP->sessionId;

        $conn->send(Json::encode([WAMP::MSG_WELCOME, $sessionId, 1]));
    }
}
