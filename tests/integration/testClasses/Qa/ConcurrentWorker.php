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

declare(strict_types=1);

namespace tests\integration\testClasses\Qa;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Application;
use Espo\Core\Application\ApplicationParams;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\AuthenticationData;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use JsonException;
use Psr\Http\Message\ServerRequestInterface as Psr7Request;
use RuntimeException;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Response;
use Throwable;

/**
 * Isolated OS-process CLI worker for multi-process integration concurrency tests.
 *
 * Invoked via `php ConcurrentWorker.php <job-config.json>` with `cwd` pointing to
 * the live EspoCRM test install directory (`build/test`).
 */
final class ConcurrentWorker
{
    public const string ACTION_UPDATE_RECORD = 'updateRecord';
    public const string ACTION_RUN_IMPORT = 'runImport';

    private const int DEFAULT_BARRIER_TIMEOUT_SECONDS = 15;
    private const int BARRIER_POLL_INTERVAL_US = 5000;

    /**
     * @param array<int, string> $argv
     */
    public static function runFromCli(array $argv): int
    {
        $resultFile = null;

        try {
            $jobPath = $argv[1] ?? null;

            if (!is_string($jobPath) || $jobPath === '' || !is_file($jobPath)) {
                throw new RuntimeException('Worker requires a valid path to a JSON job file as argv[1].');
            }

            $rawJob = file_get_contents($jobPath);

            if ($rawJob === false) {
                throw new RuntimeException("Unable to read worker job file '$jobPath'.");
            }

            $decoded = json_decode($rawJob, true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($decoded)) {
                throw new RuntimeException("Worker job file '$jobPath' must decode to a JSON object.");
            }

            /** @var array<string, mixed> $job */
            $job = $decoded;

            $resultFileRaw = $job['resultFile'] ?? null;

            if (is_string($resultFileRaw) && $resultFileRaw !== '') {
                $resultFile = $resultFileRaw;
            }

            $installDir = self::requireNonEmptyString($job, 'installDir');
            $bootstrapPath = rtrim($installDir, '\\/') . DIRECTORY_SEPARATOR . 'bootstrap.php';

            if (!is_file($bootstrapPath)) {
                throw new RuntimeException("EspoCRM bootstrap.php not found at '$bootstrapPath'.");
            }

            require_once $bootstrapPath;

            self::fixUndefinedServerVariables();

            $result = (new self())->execute($job);

            self::emitResult($result, $resultFile);

            return ($result['status'] ?? null) === 'error' ? 1 : 0;
        } catch (Throwable $e) {
            $errorResult = [
                'status' => 'error',
                'pid' => getmypid() ?: 0,
                'exceptionClass' => $e::class,
                'httpCode' => (int) $e->getCode(),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ];

            self::emitResult($errorResult, $resultFile);

            return 1;
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function execute(array $job): array
    {
        $action = self::requireNonEmptyString($job, 'action');
        $username = self::requireNonEmptyString($job, 'username');
        $password = self::requireNonEmptyString($job, 'password');
        $readyFile = self::requireNonEmptyString($job, 'readyFile');
        $goFile = self::requireNonEmptyString($job, 'goFile');

        $timeoutRaw = $job['barrierTimeoutSeconds'] ?? self::DEFAULT_BARRIER_TIMEOUT_SECONDS;
        $barrierTimeoutSeconds = is_int($timeoutRaw) && $timeoutRaw > 0
            ? $timeoutRaw
            : self::DEFAULT_BARRIER_TIMEOUT_SECONDS;

        $application = new Application(
            new ApplicationParams(noErrorHandler: true)
        );

        $this->authenticateUser($application, $username, $password);

        $connectionId = $this->fetchDatabaseConnectionId($application);

        return match ($action) {
            self::ACTION_UPDATE_RECORD => $this->executeUpdateRecord(
                application: $application,
                job: $job,
                readyFile: $readyFile,
                goFile: $goFile,
                barrierTimeoutSeconds: $barrierTimeoutSeconds,
                connectionId: $connectionId,
            ),
            self::ACTION_RUN_IMPORT => $this->executeRunImport(
                application: $application,
                job: $job,
                readyFile: $readyFile,
                goFile: $goFile,
                barrierTimeoutSeconds: $barrierTimeoutSeconds,
                connectionId: $connectionId,
            ),
            default => throw new RuntimeException("Unsupported worker action '$action'."),
        };
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function executeUpdateRecord(
        Application $application,
        array $job,
        string $readyFile,
        string $goFile,
        int $barrierTimeoutSeconds,
        int $connectionId,
    ): array {
        $entityType = self::requireNonEmptyString($job, 'entityType');
        $recordId = self::requireNonEmptyString($job, 'recordId');

        $payloadRaw = $job['payload'] ?? null;

        if (!is_array($payloadRaw)) {
            throw new RuntimeException("Job key 'payload' must be an object/array.");
        }

        $useObservedVersionNumber = (bool) ($job['useObservedVersionNumber'] ?? false);
        $includeVersionNumberInPayload = (bool) ($job['includeVersionNumberInPayload'] ?? false);

        $recordService = $application
            ->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get($entityType);

        // Read target entity BEFORE barrier so both processes observe initial state & versionNumber
        // and warm their ORM/ACL state prior to simultaneous release.
        $initialEntity = $recordService
            ->read($recordId, ReadParams::create())
            ->getEntity();

        $observedVersionRaw = $initialEntity->has(Field::VERSION_NUMBER)
            ? $initialEntity->get(Field::VERSION_NUMBER)
            : null;

        $observedVersionNumber = is_int($observedVersionRaw) || is_numeric($observedVersionRaw)
            ? (int) $observedVersionRaw
            : null;

        $updateData = (object) $payloadRaw;
        $updateParams = UpdateParams::create();

        if ($useObservedVersionNumber) {
            if ($observedVersionNumber === null) {
                throw new RuntimeException(
                    "Expected non-null versionNumber on $entityType/$recordId before barrier."
                );
            }

            $updateParams = $updateParams->withVersionNumber($observedVersionNumber);

            if ($includeVersionNumberInPayload) {
                $updateData->{Field::VERSION_NUMBER} = $observedVersionNumber;
            }
        }

        $this->signalReadyAndWaitForGo($readyFile, $goFile, $barrierTimeoutSeconds);

        $startedAtUs = intdiv(hrtime(true), 1_000);

        try {
            $updatedEntity = $recordService
                ->update($recordId, $updateData, $updateParams)
                ->getEntity();

            $finishedAtUs = intdiv(hrtime(true), 1_000);

            $returnedVersionRaw = $updatedEntity->has(Field::VERSION_NUMBER)
                ? $updatedEntity->get(Field::VERSION_NUMBER)
                : null;

            $returnedVersionNumber = is_int($returnedVersionRaw) || is_numeric($returnedVersionRaw)
                ? (int) $returnedVersionRaw
                : null;

            return [
                'status' => 'ok',
                'pid' => getmypid() ?: 0,
                'connectionId' => $connectionId,
                'observedVersionNumber' => $observedVersionNumber,
                'returnedVersionNumber' => $returnedVersionNumber,
                'startedAtUs' => $startedAtUs,
                'finishedAtUs' => $finishedAtUs,
            ];
        } catch (Conflict $e) {
            $finishedAtUs = intdiv(hrtime(true), 1_000);

            return [
                'status' => 'conflict',
                'pid' => getmypid() ?: 0,
                'connectionId' => $connectionId,
                'observedVersionNumber' => $observedVersionNumber,
                'exceptionClass' => $e::class,
                'httpCode' => (int) $e->getCode(),
                'message' => $e->getMessage(),
                'body' => $e->getBody(),
                'startedAtUs' => $startedAtUs,
                'finishedAtUs' => $finishedAtUs,
            ];
        } catch (Forbidden $e) {
            $finishedAtUs = intdiv(hrtime(true), 1_000);

            return [
                'status' => 'forbidden',
                'pid' => getmypid() ?: 0,
                'connectionId' => $connectionId,
                'observedVersionNumber' => $observedVersionNumber,
                'exceptionClass' => $e::class,
                'httpCode' => (int) $e->getCode(),
                'message' => $e->getMessage(),
                'startedAtUs' => $startedAtUs,
                'finishedAtUs' => $finishedAtUs,
            ];
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function executeRunImport(
        Application $application,
        array $job,
        string $readyFile,
        string $goFile,
        int $barrierTimeoutSeconds,
        int $connectionId,
    ): array {
        $entityType = self::requireNonEmptyString($job, 'entityType');
        $attachmentId = self::requireNonEmptyString($job, 'attachmentId');
        $importAction = self::requireNonEmptyString($job, 'importAction');

        $attributeListRaw = $job['attributeList'] ?? null;

        if (!is_array($attributeListRaw)) {
            throw new RuntimeException("Job key 'attributeList' must be a list of strings.");
        }

        /** @var string[] $attributeList */
        $attributeList = [];

        foreach ($attributeListRaw as $attr) {
            if (!is_string($attr)) {
                throw new RuntimeException("Every item in 'attributeList' must be a string.");
            }

            $attributeList[] = $attr;
        }

        $updateByRaw = $job['updateBy'] ?? [];

        if (!is_array($updateByRaw)) {
            throw new RuntimeException("Job key 'updateBy' must be a list of integers.");
        }

        /** @var int[] $updateBy */
        $updateBy = [];

        foreach ($updateByRaw as $colIndex) {
            if (!is_int($colIndex)) {
                throw new RuntimeException("Every item in 'updateBy' must be an integer.");
            }

            $updateBy[] = $colIndex;
        }

        $headerRow = (bool) ($job['headerRow'] ?? true);
        $skipDuplicateChecking = (bool) ($job['skipDuplicateChecking'] ?? false);

        $container = $application->getContainer();
        $user = $container->getByClass(User::class);

        // Warm record service, ACL tables/restrictions, and currency config before the barrier so
        // both Import::run() calls collide tightly on MariaDB instead of cold file-cache loads.
        $container->getByClass(ServiceContainer::class)->get($entityType);
        $container->getByClass(AclManager::class)->getScopeForbiddenAttributeList(
            $user,
            $entityType,
            Table::ACTION_EDIT
        );
        $application->getInjectableFactory()->create(CurrencyConfigDataProvider::class)->getCurrencyRates();

        $importParams = ImportParams::create()
            ->withAction($importAction)
            ->withUpdateBy($updateBy)
            ->withHeaderRow($headerRow)
            ->withSkipDuplicateChecking($skipDuplicateChecking);

        $import = $application
            ->getInjectableFactory()
            ->create(Import::class)
            ->setUser($user)
            ->setEntityType($entityType)
            ->setParams($importParams)
            ->setAttachmentId($attachmentId)
            ->setAttributeList($attributeList);

        $this->signalReadyAndWaitForGo($readyFile, $goFile, $barrierTimeoutSeconds);

        $startedAtUs = intdiv(hrtime(true), 1_000);

        $result = $import->run();

        $finishedAtUs = intdiv(hrtime(true), 1_000);

        return [
            'status' => 'ok',
            'pid' => getmypid() ?: 0,
            'connectionId' => $connectionId,
            'importId' => $result->getId(),
            'countCreated' => $result->getCountCreated(),
            'countUpdated' => $result->getCountUpdated(),
            'countDuplicate' => $result->getCountDuplicate(),
            'countError' => $result->getCountError(),
            'startedAtUs' => $startedAtUs,
            'finishedAtUs' => $finishedAtUs,
        ];
    }

    private function authenticateUser(Application $application, string $username, string $password): void
    {
        $authenticationData = AuthenticationData::create()
            ->withUsername($username)
            ->withPassword($password);

        $auth = $application
            ->getInjectableFactory()
            ->create(Authentication::class);

        /** @var Psr7Request $psrRequest */
        $psrRequest = (new RequestFactory())->createRequest('POST', '');

        $request = new RequestWrapper($psrRequest);
        $response = new ResponseWrapper(new Response());

        $result = $auth->login($authenticationData, $request, $response);

        if (!$result->isSuccess()) {
            $reason = $result->getFailReason() ?? 'unknown';

            throw new RuntimeException("Authentication failed for user '$username': $reason.");
        }
    }

    private function fetchDatabaseConnectionId(Application $application): int
    {
        $em = $application->getContainer()->getByClass(EntityManager::class);

        $value = $em->getSqlExecutor()->execute('SELECT CONNECTION_ID()')->fetchColumn();

        return is_int($value) || is_numeric($value) ? (int) $value : 0;
    }

    private function signalReadyAndWaitForGo(
        string $readyFile,
        string $goFile,
        int $timeoutSeconds,
    ): void {
        $written = file_put_contents($readyFile, (string) (getmypid() ?: 0));

        if ($written === false) {
            throw new RuntimeException("Failed to write barrier ready marker '$readyFile'.");
        }

        $deadlineNs = hrtime(true) + ($timeoutSeconds * 1_000_000_000);

        while (hrtime(true) < $deadlineNs) {
            clearstatcache(true, $goFile);

            if (is_file($goFile)) {
                return;
            }

            usleep(self::BARRIER_POLL_INTERVAL_US);
        }

        throw new RuntimeException(
            "Timed out after {$timeoutSeconds}s waiting for barrier release file '$goFile'."
        );
    }

    /**
     * @param array<string, mixed> $job
     * @return non-empty-string
     */
    private static function requireNonEmptyString(array $job, string $key): string
    {
        $value = $job[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Job key '$key' must be a non-empty string.");
        }

        return $value;
    }

    private static function fixUndefinedServerVariables(): void
    {
        $names = [
            'REQUEST_METHOD',
            'REMOTE_ADDR',
            'SERVER_NAME',
            'SERVER_PORT',
            'REQUEST_URI',
            'HTTPS',
        ];

        foreach ($names as $name) {
            if (!array_key_exists($name, $_SERVER)) {
                $_SERVER[$name] = '';
            }
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function emitResult(array $result, ?string $resultFile): void
    {
        try {
            $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $e) {
            $fallback = json_encode(
                [
                    'status' => 'error',
                    'pid' => getmypid() ?: 0,
                    'message' => 'JSON encode failed: ' . $e->getMessage(),
                ],
                JSON_INVALID_UTF8_SUBSTITUTE
            );

            $json = is_string($fallback)
                ? $fallback
                : '{"status":"error","message":"JSON encode failed."}';
        }

        if ($resultFile !== null) {
            file_put_contents($resultFile, $json);
        }

        echo $json . "\n";
    }
}

$rawArgv = $_SERVER['argv'] ?? null;
$entryFile = is_array($rawArgv) && isset($rawArgv[0]) && is_string($rawArgv[0])
    ? realpath($rawArgv[0])
    : false;
$currentFile = realpath(__FILE__);

if (
    PHP_SAPI === 'cli' &&
    is_array($rawArgv) &&
    $entryFile !== false &&
    $currentFile !== false &&
    (DIRECTORY_SEPARATOR === '\\' ? strcasecmp($entryFile, $currentFile) === 0 : $entryFile === $currentFile)
) {
    /** @var array<int, string> $cliArgv */
    $cliArgv = array_values(array_map(static fn (mixed $arg): string => (string) $arg, $rawArgv));

    exit(ConcurrentWorker::runFromCli($cliArgv));
}
