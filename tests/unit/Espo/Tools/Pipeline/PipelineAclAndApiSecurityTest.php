<?php

namespace tests\unit\Espo\Tools\Pipeline;

use Espo\Classes\Acl\Common\Pipeline\PipelineLinkChecker;
use Espo\Classes\Acl\Common\Pipeline\PipelineStageLinkChecker;
use Espo\Classes\Acl\Pipeline\AccessChecker as PipelineAccessChecker;
use Espo\Classes\Acl\PipelineStage\AccessChecker as PipelineStageAccessChecker;
use Espo\Classes\AclPortal\Pipeline\AccessChecker as PortalPipelineAccessChecker;
use Espo\Classes\AclPortal\PipelineStage\AccessChecker as PortalPipelineStageAccessChecker;
use Espo\Classes\Select\Pipeline\AccessControlFilters\Mandatory as PipelineMandatoryFilter;
use Espo\Classes\Select\PipelineStage\AccessControlFilters\Mandatory as PipelineStageMandatoryFilter;
use Espo\Core\Acl;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Name\Field;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Pipeline\Api\PostMove;
use Espo\Tools\Pipeline\Api\PostStageMove;
use Espo\Tools\Pipeline\Data\PipelineData;
use Espo\Tools\Pipeline\Data\StageData;
use Espo\Tools\Pipeline\MoveService;
use Espo\Tools\Pipeline\PipelineDataProvider;
use Espo\Tools\Pipeline\PipelineDataUserFilter;
use Espo\Tools\Pipeline\StageMoveService;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

class PipelineAclAndApiSecurityTest extends TestCase
{
    /**
     * @param string[] $teamIds
     */
    private function makeUser(
        string $id,
        string $type = User::TYPE_REGULAR,
        array $teamIds = [],
        ?array $scopes = null,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $isAdmin = in_array($type, [User::TYPE_ADMIN, User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM], true);
        $isEffectiveAdmin = $isAdmin && ($scopes === null || in_array('Admin', $scopes, true));
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('getTeamIdList')->willReturn($teamIds);
        $user->method('getScopes')->willReturn($scopes);

        return $user;
    }

    /**
     * @param string[] $teamIds
     */
    private function makePipeline(
        string $id,
        ?string $entityType = 'Opportunity',
        ?bool $isAvailableForAll = true,
        ?string $status = Pipeline::STATUS_ACTIVE,
        array $teamIds = [],
    ): Pipeline {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'entityType' => ['type' => AttributeType::VARCHAR],
                'isAvailableForAll' => ['type' => AttributeType::BOOL],
                'status' => ['type' => AttributeType::VARCHAR],
                'order' => ['type' => AttributeType::INT],
            ],
        ];

        $pipeline = $this->getMockBuilder(Pipeline::class)
            ->setConstructorArgs([Pipeline::ENTITY_TYPE, $defs])
            ->onlyMethods(['getTeams'])
            ->getMock();

        $pipeline->set('id', $id);
        $pipeline->set('name', "Pipeline $id");

        if ($entityType !== null) {
            $pipeline->set(Pipeline::FIELD_ENTITY_TYPE, $entityType);
        }

        if ($isAvailableForAll !== null) {
            $pipeline->set(Pipeline::FIELD_IS_AVAILABLE_FOR_ALL, $isAvailableForAll);
        }

        if ($status !== null) {
            $pipeline->set(Pipeline::FIELD_STATUS, $status);
        }

        $pipeline->method('getTeams')->willReturn(LinkMultiple::create()->withAddedIdList($teamIds));

        return $pipeline;
    }

    private function makeStage(string $id, ?Pipeline $pipeline): PipelineStage
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'pipelineId' => ['type' => AttributeType::FOREIGN_ID],
                'mappedStatus' => ['type' => AttributeType::VARCHAR],
                'order' => ['type' => AttributeType::INT],
            ],
        ];

        $stage = $this->getMockBuilder(PipelineStage::class)
            ->setConstructorArgs([PipelineStage::ENTITY_TYPE, $defs])
            ->onlyMethods(['getPipeline'])
            ->getMock();

        $stage->set('id', $id);

        if ($pipeline !== null) {
            $stage->set(PipelineStage::ATTR_PIPELINE_ID, $pipeline->getId());
            $stage->method('getPipeline')->willReturn($pipeline);
        } else {
            $stage->method('getPipeline')->willThrowException(new UnexpectedValueException('No pipeline.'));
        }

        return $stage;
    }

    private function makeTargetEntity(string $entityType, mixed $pipelineId = null): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Field::PIPELINE . 'Id' ? $pipelineId : null
        );

        return $entity;
    }

    /**
     * Configures a mock AclManager / PortalAclManager to behave like real EspoCRM DefaultTable + ScopeChecker.
     *
     * @param array<string, bool|array<string, bool>> $scopeRules Map of scope => bool (boolean scope) or [action => bool]
     * @param ?callable(User, Entity): bool $entityReadCallback
     */
    private function makeAclManagerMock(
        string $className,
        array $scopeRules,
        ?callable $entityReadCallback = null,
    ): AclManager {
        /** @var AclManager $aclManager */
        $aclManager = $this->createMock($className);

        $checkScope = static function (User $user, string $scope, ?string $action = null) use ($scopeRules): bool {
            if (!array_key_exists($scope, $scopeRules)) {
                return false;
            }

            $rule = $scopeRules[$scope];

            if (is_bool($rule)) {
                return $rule;
            }

            if ($action === null) {
                // Mirrors ScopeChecker::check($data, null): an object scope (even all-'no') returns true for null action!
                return true;
            }

            return $rule[$action] ?? false;
        };

        $aclManager->method('checkScope')->willReturnCallback($checkScope);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static function (User $user, Entity $entity) use ($entityReadCallback): bool {
                return $entityReadCallback !== null ? $entityReadCallback($user, $entity) : false;
            }
        );
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $user, string|Entity $subject, ?string $action = null) use ($checkScope, $entityReadCallback): bool {
                if (is_string($subject)) {
                    return $checkScope($user, $subject, $action);
                }

                if (($action === null || $action === Table::ACTION_READ) && $entityReadCallback !== null) {
                    return $entityReadCallback($user, $subject);
                }

                return false;
            }
        );

        return $aclManager;
    }

    /**
     * @param array<string, bool|array<string, bool>> $scopeRules
     * @param ?callable(Entity): bool $entityReadCallback
     */
    private function makeAclMock(
        array $scopeRules,
        ?callable $entityReadCallback = null,
    ): Acl {
        $acl = $this->createMock(Acl::class);

        $checkScope = static function (string $scope, ?string $action = null) use ($scopeRules): bool {
            if (!array_key_exists($scope, $scopeRules)) {
                return false;
            }

            $rule = $scopeRules[$scope];

            if (is_bool($rule)) {
                return $rule;
            }

            if ($action === null) {
                return true;
            }

            return $rule[$action] ?? false;
        };

        $acl->method('checkScope')->willReturnCallback($checkScope);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $entity): bool => $entityReadCallback !== null ? $entityReadCallback($entity) : false
        );
        $acl->method('tryCheck')->willReturnCallback(
            static function (string|Entity $subject, ?string $action = null) use ($checkScope, $entityReadCallback): bool {
                if (is_string($subject)) {
                    return $checkScope($subject, $action);
                }

                if (($action === null || $action === Table::ACTION_READ) && $entityReadCallback !== null) {
                    return $entityReadCallback($subject);
                }

                return false;
            }
        );

        return $acl;
    }

    public function testAclPortalPipelineAccessCheckerFixesBooleanInversionAndGuards(): void
    {
        $portalUser = $this->makeUser('portal-1', User::TYPE_PORTAL, ['team-1']);

        /** @var PortalAclManager $portalAclManager */
        $portalAclManager = $this->makeAclManagerMock(PortalAclManager::class, [
            'Case' => [Table::ACTION_READ => true, Table::ACTION_CREATE => false, Table::ACTION_EDIT => false],
            'Lead' => [Table::ACTION_READ => false, Table::ACTION_CREATE => true, Table::ACTION_EDIT => false],
            'NoActions' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => false],
        ]);

        $checker = new PortalPipelineAccessChecker($portalAclManager);

        $allCasePipeline = $this->makePipeline('p-case-all', 'Case', true);
        $teamCasePipeline = $this->makePipeline('p-case-team', 'Case', false, Pipeline::STATUS_ACTIVE, ['team-1']);
        $createOnlyLeadPipeline = $this->makePipeline('p-lead-all', 'Lead', true);
        $noActionsPipeline = $this->makePipeline('p-no-act', 'NoActions', true);
        $nullEntityTypePipeline = $this->makePipeline('p-null-et', null, true);
        $emptyEntityTypePipeline = $this->makePipeline('p-empty-et', '', true);
        $nullAvailablePipeline = $this->makePipeline('p-null-avail', 'Case', null);

        // CRITICAL: Inverted boolean check was returning FALSE on ScopeData(true) and TRUE on ScopeData(false)!
        $this->assertTrue(
            $checker->checkEntityRead($portalUser, $allCasePipeline, ScopeData::fromRaw(true)),
            'Portal user with ScopeData(true) must be allowed to read available-for-all Case pipeline.'
        );
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $allCasePipeline, ScopeData::fromRaw(false)),
            'Portal user with ScopeData(false) must be DENIED even on available-for-all pipeline.'
        );

        // Portal must never read team-restricted pipelines.
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $teamCasePipeline, ScopeData::fromRaw(true)),
            'Portal user must be denied team-restricted pipeline.'
        );

        // Portal with create=yes, read=no must still be allowed to read pipeline metadata to create records.
        $this->assertTrue(
            $checker->checkEntityRead($portalUser, $createOnlyLeadPipeline, ScopeData::fromRaw(true)),
            'Portal user with create=yes, read=no on target entity must be allowed to read available-for-all pipeline.'
        );

        // Role with all actions='no' (read/create/edit all false) must be DENIED.
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $noActionsPipeline, ScopeData::fromRaw(true)),
            'Portal user with all actions=no on target entity must be denied pipeline read.'
        );

        // Null/empty entityType or null isAvailableForAll must fail closed cleanly (no TypeError 500).
        $this->assertFalse($checker->checkEntityRead($portalUser, $nullEntityTypePipeline, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($portalUser, $emptyEntityTypePipeline, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($portalUser, $nullAvailablePipeline, ScopeData::fromRaw(true)));
    }

    public function testAclPortalPipelineStageAccessCheckerFixesInversionOrphanCrashAndPipelineAcl(): void
    {
        $portalUser = $this->makeUser('portal-1', User::TYPE_PORTAL);
        $casePipeline = $this->makePipeline('p-case', 'Case', true);
        $stage = $this->makeStage('s-1', $casePipeline);
        $orphanStage = $this->makeStage('s-orphan', null);

        /** @var PortalAclManager $allowPipelineAcl */
        $allowPipelineAcl = $this->makeAclManagerMock(
            PortalAclManager::class,
            ['Case' => [Table::ACTION_READ => true], Pipeline::ENTITY_TYPE => true],
            static fn (User $u, Entity $e): bool => $e === $casePipeline
        );

        $checkerAllow = new PortalPipelineStageAccessChecker($allowPipelineAcl);

        // CRITICAL: Inverted boolean check!
        $this->assertTrue(
            $checkerAllow->checkEntityRead($portalUser, $stage, ScopeData::fromRaw(true)),
            'Portal user with ScopeData(true) must be allowed to read stage of readable pipeline.'
        );
        $this->assertFalse(
            $checkerAllow->checkEntityRead($portalUser, $stage, ScopeData::fromRaw(false)),
            'Portal user with ScopeData(false) must be DENIED stage read.'
        );

        // Orphaned stage must return false cleanly instead of throwing UnexpectedValueException (500).
        $this->assertFalse(
            $checkerAllow->checkEntityRead($portalUser, $orphanStage, ScopeData::fromRaw(true)),
            'Orphan PipelineStage must return false instead of throwing UnexpectedValueException.'
        );

        // When parent Pipeline read is denied (e.g., Pipeline scope disabled), stage read must also be denied.
        /** @var PortalAclManager $denyPipelineAcl */
        $denyPipelineAcl = $this->makeAclManagerMock(
            PortalAclManager::class,
            ['Case' => [Table::ACTION_READ => true], Pipeline::ENTITY_TYPE => false],
            static fn (User $u, Entity $e): bool => false
        );

        $checkerDeny = new PortalPipelineStageAccessChecker($denyPipelineAcl);
        $this->assertFalse(
            $checkerDeny->checkEntityRead($portalUser, $stage, ScopeData::fromRaw(true)),
            'Stage read must be denied when parent Pipeline is not readable.'
        );
    }

    public function testAclPipelineAccessCheckerEnforcesScopeDataTargetActionsAndPortalSafety(): void
    {
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);
        $regularUser = $this->makeUser('user-1', User::TYPE_REGULAR, ['team-1']);
        $portalUser = $this->makeUser('portal-1', User::TYPE_PORTAL, ['team-1']);

        $aclManager = $this->makeAclManagerMock(AclManager::class, [
            'Opportunity' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => true],
            'NoActions' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => false],
        ]);

        $checker = new PipelineAccessChecker($aclManager);

        $teamOppPipeline = $this->makePipeline('p-opp-team', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-1']);
        $otherTeamOppPipeline = $this->makePipeline('p-opp-other', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-2']);
        $noActionsPipeline = $this->makePipeline('p-no-act', 'NoActions', true);
        $nullEntityTypePipeline = $this->makePipeline('p-null-et', null, true);

        // Admin must respect ScopeData(false) when scope is disabled.
        $this->assertFalse($checker->checkCreate($admin, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEdit($admin, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkDelete($admin, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEntityCreate($admin, $teamOppPipeline, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEntityEdit($admin, $teamOppPipeline, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEntityDelete($admin, $teamOppPipeline, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEntityRead($admin, $teamOppPipeline, ScopeData::fromRaw(false)));

        // Admin with ScopeData(true) has full CRED access.
        $this->assertTrue($checker->checkCreate($admin, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkEdit($admin, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkDelete($admin, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkEntityRead($admin, $teamOppPipeline, ScopeData::fromRaw(true)));

        // PipelineTest pattern: regular user with edit=team, read=no on Opportunity can read team pipeline.
        $this->assertTrue($checker->checkEntityRead($regularUser, $teamOppPipeline, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($regularUser, $otherTeamOppPipeline, ScopeData::fromRaw(true)));

        // All actions 'no' on target entity must be DENIED.
        $this->assertFalse($checker->checkEntityRead($regularUser, $noActionsPipeline, ScopeData::fromRaw(true)));

        // Null entityType must return false cleanly without TypeError.
        $this->assertFalse($checker->checkEntityRead($regularUser, $nullEntityTypePipeline, ScopeData::fromRaw(true)));

        // Portal user accidentally checked via internal checker must NEVER match team intersection.
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $teamOppPipeline, ScopeData::fromRaw(true)),
            'Portal user must never gain team-restricted Pipeline access through internal AccessChecker.'
        );
    }

    public function testAclPipelineStageAccessCheckerHandlesOrphanCrashScopeFalseAndPipelineDelegation(): void
    {
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);
        $regularUser = $this->makeUser('user-1', User::TYPE_REGULAR, ['team-1']);

        $allowedPipeline = $this->makePipeline('p-allow', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-1']);
        $deniedPipeline = $this->makePipeline('p-deny', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-2']);
        $allowedStage = $this->makeStage('s-allow', $allowedPipeline);
        $deniedStage = $this->makeStage('s-deny', $deniedPipeline);
        $orphanStage = $this->makeStage('s-orphan', null);

        $aclManager = $this->makeAclManagerMock(
            AclManager::class,
            ['Opportunity' => [Table::ACTION_READ => true], Pipeline::ENTITY_TYPE => true],
            static fn (User $u, Entity $e): bool => $e === $allowedPipeline
        );

        $checker = new PipelineStageAccessChecker($aclManager);

        // Admin respects ScopeData(false) and still reads orphan stages when ScopeData(true).
        $this->assertFalse($checker->checkEntityRead($admin, $allowedStage, ScopeData::fromRaw(false)));
        $this->assertFalse($checker->checkEdit($admin, ScopeData::fromRaw(false)));
        $this->assertTrue($checker->checkEntityRead($admin, $orphanStage, ScopeData::fromRaw(true)));

        // Orphaned stage for non-admin must return false cleanly (no UnexpectedValueException 500).
        $this->assertFalse(
            $checker->checkEntityRead($regularUser, $orphanStage, ScopeData::fromRaw(true)),
            'Orphan PipelineStage must fail closed instead of throwing UnexpectedValueException.'
        );

        // Delegates to parent Pipeline readability.
        $this->assertTrue($checker->checkEntityRead($regularUser, $allowedStage, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($regularUser, $deniedStage, ScopeData::fromRaw(true)));
    }

    public function testPipelineLinkCheckerFixesPortalInversionCrossEntityInactiveAndAcl(): void
    {
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);
        $regularInTeam = $this->makeUser('user-1', User::TYPE_REGULAR, ['team-1']);
        $regularOtherTeam = $this->makeUser('user-2', User::TYPE_REGULAR, ['team-2']);
        $portalWithTeam = $this->makeUser('portal-1', User::TYPE_PORTAL, ['team-1']);

        $opp = $this->makeTargetEntity('Opportunity');

        $teamOppPipeline = $this->makePipeline('p-team', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-1']);
        $allOppPipeline = $this->makePipeline('p-all', 'Opportunity', true, Pipeline::STATUS_ACTIVE);
        $inactiveOppPipeline = $this->makePipeline('p-inactive', 'Opportunity', true, 'Inactive');
        $casePipeline = $this->makePipeline('p-case', 'Case', true, Pipeline::STATUS_ACTIVE);
        $nullEntityPipeline = $this->makePipeline('p-null', null, true, Pipeline::STATUS_ACTIVE);

        $checkerNoAcl = new PipelineLinkChecker();

        // CRITICAL: Inverted `!$user->isPortal()` denied regular team members and allowed portal users!
        $this->assertTrue(
            $checkerNoAcl->check($regularInTeam, $opp, $teamOppPipeline),
            'Regular user in pipeline team must be allowed to link active team-restricted pipeline.'
        );
        $this->assertFalse(
            $checkerNoAcl->check($regularOtherTeam, $opp, $teamOppPipeline),
            'Regular user outside pipeline team must be denied.'
        );
        $this->assertFalse(
            $checkerNoAcl->check($portalWithTeam, $opp, $teamOppPipeline),
            'Portal user must NEVER be allowed to link team-restricted pipeline.'
        );
        $this->assertTrue($checkerNoAcl->check($portalWithTeam, $opp, $allOppPipeline));

        // Cross-entity pipeline linking must be rejected for everyone (including admin).
        $this->assertFalse($checkerNoAcl->check($regularInTeam, $opp, $casePipeline));
        $this->assertFalse($checkerNoAcl->check($portalWithTeam, $opp, $casePipeline));
        $this->assertFalse($checkerNoAcl->check($admin, $opp, $casePipeline));

        // Null entityType must fail closed without TypeError.
        $this->assertFalse($checkerNoAcl->check($regularInTeam, $opp, $nullEntityPipeline));

        // Non-admins must not link Inactive pipelines; admin may still maintain records.
        $this->assertFalse($checkerNoAcl->check($regularInTeam, $opp, $inactiveOppPipeline));
        $this->assertFalse($checkerNoAcl->check($portalWithTeam, $opp, $inactiveOppPipeline));
        $this->assertTrue($checkerNoAcl->check($admin, $opp, $inactiveOppPipeline));

        // When Acl denies Pipeline read (e.g. Pipeline scope disabled), linking must be denied!
        $denyAcl = $this->makeAclMock([Pipeline::ENTITY_TYPE => false], static fn (): bool => false);
        $checkerWithDenyAcl = new PipelineLinkChecker($denyAcl);
        $this->assertFalse(
            $checkerWithDenyAcl->check($regularInTeam, $opp, $allOppPipeline),
            'Linking must be denied when Acl denies entity read on Pipeline.'
        );
    }

    public function testPipelineStageLinkCheckerHandlesOrphanCrossEntityTeamPortalAndAcl(): void
    {
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);
        $regularInTeam = $this->makeUser('user-1', User::TYPE_REGULAR, ['team-1']);
        $regularOtherTeam = $this->makeUser('user-2', User::TYPE_REGULAR, ['team-2']);
        $portalWithTeam = $this->makeUser('portal-1', User::TYPE_PORTAL, ['team-1']);

        $teamOppPipeline = $this->makePipeline('p-team', 'Opportunity', false, Pipeline::STATUS_ACTIVE, ['team-1']);
        $inactiveTeamOppPipeline = $this->makePipeline('p-inactive', 'Opportunity', false, 'Inactive', ['team-1']);
        $allOppPipeline = $this->makePipeline('p-all', 'Opportunity', true, Pipeline::STATUS_ACTIVE);
        $casePipeline = $this->makePipeline('p-case', 'Case', true, Pipeline::STATUS_ACTIVE);

        $teamStage = $this->makeStage('s-team', $teamOppPipeline);
        $inactiveStage = $this->makeStage('s-inactive', $inactiveTeamOppPipeline);
        $allStage = $this->makeStage('s-all', $allOppPipeline);
        $caseStage = $this->makeStage('s-case', $casePipeline);
        $orphanStage = $this->makeStage('s-orphan', null);

        $oppTeam = $this->makeTargetEntity('Opportunity', 'p-team');
        $oppInactive = $this->makeTargetEntity('Opportunity', 'p-inactive');
        $oppAll = $this->makeTargetEntity('Opportunity', 'p-all');
        $oppCasePipe = $this->makeTargetEntity('Opportunity', 'p-case');
        $oppNoPipe = $this->makeTargetEntity('Opportunity', null);
        $oppBadPipeId = $this->makeTargetEntity('Opportunity', ['not-a-string']);

        $checker = new PipelineStageLinkChecker();

        // Orphan stage must return false cleanly (no UnexpectedValueException 500).
        $this->assertFalse($checker->check($regularInTeam, $oppTeam, $orphanStage));
        $this->assertFalse($checker->check($admin, $oppTeam, $orphanStage));

        // Missing/non-string pipelineId or mismatched pipelineId must return false.
        $this->assertFalse($checker->check($regularInTeam, $oppNoPipe, $teamStage));
        $this->assertFalse($checker->check($regularInTeam, $oppBadPipeId, $teamStage));
        $this->assertFalse($checker->check($regularInTeam, $oppAll, $teamStage));

        // Cross-entity stage linking must be denied for everyone (including admin).
        $this->assertFalse($checker->check($regularInTeam, $oppCasePipe, $caseStage));
        $this->assertFalse($checker->check($portalWithTeam, $oppCasePipe, $caseStage));
        $this->assertFalse($checker->check($admin, $oppCasePipe, $caseStage));

        // Team & Portal isolation on stage linking!
        $this->assertTrue($checker->check($regularInTeam, $oppTeam, $teamStage));
        $this->assertFalse($checker->check($regularOtherTeam, $oppTeam, $teamStage));
        $this->assertFalse($checker->check($portalWithTeam, $oppTeam, $teamStage));
        $this->assertTrue($checker->check($portalWithTeam, $oppAll, $allStage));

        // Existing record already on an Inactive pipeline (that user has access to) may still change stages.
        $this->assertTrue($checker->check($regularInTeam, $oppInactive, $inactiveStage));
        $this->assertFalse($checker->check($regularOtherTeam, $oppInactive, $inactiveStage));

        // When Acl denies stage read (e.g. PipelineStage scope disabled), linking must be denied!
        $denyAcl = $this->makeAclMock([PipelineStage::ENTITY_TYPE => false], static fn (): bool => false);
        $checkerWithDenyAcl = new PipelineStageLinkChecker($denyAcl);
        $this->assertFalse($checkerWithDenyAcl->check($regularInTeam, $oppAll, $allStage));
    }

    public function testPipelineDataUserFilterEnforcesPipelineScopeStageScopeAndTargetActions(): void
    {
        $stage1 = new StageData('s-1', 'Open', 'Prospecting', null);
        $oppAll = new PipelineData('p-opp-all', 'Opp All', 'Opportunity', [$stage1], true, [], null);
        $oppTeam1 = new PipelineData('p-opp-t1', 'Opp T1', 'Opportunity', [$stage1], false, ['team-1'], null);
        $oppTeam2 = new PipelineData('p-opp-t2', 'Opp T2', 'Opportunity', [$stage1], false, ['team-2'], null);
        $caseAll = new PipelineData('p-case-all', 'Case All', 'Case', [$stage1], true, [], null);
        $noActAll = new PipelineData('p-no-act', 'NoAct All', 'NoActions', [$stage1], true, [], null);

        $rawData = [
            'Opportunity' => [$oppAll, $oppTeam1, $oppTeam2],
            'Case' => [$caseAll],
            'NoActions' => [$noActAll],
        ];

        // 1. Regular user with Pipeline scope DENIED must receive empty array.
        $regularUser = $this->makeUser('u-1', User::TYPE_REGULAR, ['team-1']);
        $aclDenyPipeline = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => false,
            PipelineStage::ENTITY_TYPE => true,
            'Opportunity' => [Table::ACTION_READ => true],
            'Case' => [Table::ACTION_READ => true],
        ]);
        $this->assertSame([], (new PipelineDataUserFilter($aclDenyPipeline, $regularUser))->filter($rawData));

        // 2. Portal user with Pipeline scope DENIED must receive empty array.
        $portalUser = $this->makeUser('p-1', User::TYPE_PORTAL, ['team-1']);
        $this->assertSame([], (new PipelineDataUserFilter($aclDenyPipeline, $portalUser))->filter($rawData));

        // 3. Regular user with Pipeline=true, PipelineStage=false: pipelines kept, stages stripped!
        $aclDenyStage = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => true,
            PipelineStage::ENTITY_TYPE => false,
            'Opportunity' => [Table::ACTION_EDIT => true],
            'Case' => [Table::ACTION_CREATE => true],
            'NoActions' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => false],
        ]);
        $filteredNoStages = (new PipelineDataUserFilter($aclDenyStage, $regularUser))->filter($rawData);
        $this->assertArrayHasKey('Opportunity', $filteredNoStages);
        $this->assertArrayHasKey('Case', $filteredNoStages);
        $this->assertArrayNotHasKey('NoActions', $filteredNoStages, 'All-no target entity must be stripped.');
        $this->assertCount(2, $filteredNoStages['Opportunity']);
        $this->assertSame([], $filteredNoStages['Opportunity'][0]->stages, 'Stages must be stripped when PipelineStage scope is denied.');
        $this->assertSame([], $filteredNoStages['Case'][0]->stages);

        // 4. Regular user with Pipeline=true, PipelineStage=true, Opportunity edit-only, Case create-only, NoActions all-no.
        $aclNormal = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => true,
            PipelineStage::ENTITY_TYPE => true,
            'Opportunity' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => true],
            'Case' => [Table::ACTION_READ => false, Table::ACTION_CREATE => true, Table::ACTION_EDIT => false],
            'NoActions' => [Table::ACTION_READ => false, Table::ACTION_CREATE => false, Table::ACTION_EDIT => false],
        ]);
        $filtered = (new PipelineDataUserFilter($aclNormal, $regularUser))->filter($rawData);
        $this->assertSame(['Opportunity', 'Case'], array_keys($filtered));
        $this->assertSame(['p-opp-all', 'p-opp-t1'], array_map(static fn (PipelineData $p): string => $p->id, $filtered['Opportunity']));
        $this->assertCount(1, $filtered['Opportunity'][0]->stages);

        // 5. Portal user only gets isAvailableForAll pipelines (never team pipelines).
        $filteredPortal = (new PipelineDataUserFilter($aclNormal, $portalUser))->filter($rawData);
        $this->assertSame(['p-opp-all'], array_map(static fn (PipelineData $p): string => $p->id, $filteredPortal['Opportunity']));

        // 6. Effective admin gets full data unchanged.
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);
        $this->assertSame($rawData, (new PipelineDataUserFilter($aclDenyPipeline, $admin))->filter($rawData));
    }

    public function testSelectMandatoryFiltersFailClosedOnEmptyOrDeniedScope(): void
    {
        $regularUser = $this->makeUser('u-1', User::TYPE_REGULAR, ['team-1']);
        $admin = $this->makeUser('admin-1', User::TYPE_ADMIN);

        $oppTeam1 = new PipelineData('p-opp-t1', 'Opp T1', 'Opportunity', [], false, ['team-1'], null);
        $caseTeam2 = new PipelineData('p-case-t2', 'Case T2', 'Case', [], false, ['team-2'], null);

        $provider = $this->createMock(PipelineDataProvider::class);
        $provider->method('get')->willReturn([
            'Opportunity' => [$oppTeam1],
            'Case' => [$caseTeam2],
        ]);

        // 1. Denied Pipeline scope -> both filters fail closed with id = null and no pipeline join on PipelineStage.
        $aclDenyPipeline = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => false,
            PipelineStage::ENTITY_TYPE => true,
            'Opportunity' => [Table::ACTION_READ => true],
        ]);
        $userFilterDeny = new PipelineDataUserFilter($aclDenyPipeline, $regularUser);

        $qbPipeDeny = SelectBuilder::create()->from(Pipeline::ENTITY_TYPE);
        (new PipelineMandatoryFilter($regularUser, $provider, $userFilterDeny))->apply($qbPipeDeny);
        $this->assertSame([Attribute::ID => null], $qbPipeDeny->build()->getWhere()?->getRaw());

        $qbStageDeny = SelectBuilder::create()->from(PipelineStage::ENTITY_TYPE);
        (new PipelineStageMandatoryFilter($regularUser, $provider, $userFilterDeny, $aclDenyPipeline))->apply($qbStageDeny);
        $builtStageDeny = $qbStageDeny->build();
        $this->assertSame([Attribute::ID => null], $builtStageDeny->getWhere()?->getRaw());
        $this->assertSame([], $builtStageDeny->getJoins());

        // 2. Pipeline=true, PipelineStage=false -> PipelineStage mandatory filter MUST fail closed with id = null!
        $aclDenyStageOnly = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => true,
            PipelineStage::ENTITY_TYPE => false,
            'Opportunity' => [Table::ACTION_READ => true],
        ]);
        $userFilterAllowPipe = new PipelineDataUserFilter($aclDenyStageOnly, $regularUser);
        $qbStageOnlyDenied = SelectBuilder::create()->from(PipelineStage::ENTITY_TYPE);
        (new PipelineStageMandatoryFilter($regularUser, $provider, $userFilterAllowPipe, $aclDenyStageOnly))->apply($qbStageOnlyDenied);
        $this->assertSame([Attribute::ID => null], $qbStageOnlyDenied->build()->getWhere()?->getRaw());
        $this->assertSame([], $qbStageOnlyDenied->build()->getJoins());

        // 3. Allowed Opportunity (has p-opp-t1) + allowed Case (0 accessible pipelines) -> only Opportunity & p-opp-t1 in where.
        $aclAllowBoth = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => true,
            PipelineStage::ENTITY_TYPE => true,
            'Opportunity' => [Table::ACTION_READ => true],
            'Case' => [Table::ACTION_READ => true],
        ]);
        $userFilterAllowBoth = new PipelineDataUserFilter($aclAllowBoth, $regularUser);

        $qbPipeOk = SelectBuilder::create()->from(Pipeline::ENTITY_TYPE);
        (new PipelineMandatoryFilter($regularUser, $provider, $userFilterAllowBoth))->apply($qbPipeOk);
        $this->assertSame([
            Pipeline::FIELD_ENTITY_TYPE => ['Opportunity'],
            Attribute::ID => ['p-opp-t1'],
        ], $qbPipeOk->build()->getWhere()?->getRaw());

        $qbStageOk = SelectBuilder::create()->from(PipelineStage::ENTITY_TYPE);
        (new PipelineStageMandatoryFilter($regularUser, $provider, $userFilterAllowBoth, $aclAllowBoth))->apply($qbStageOk);
        $builtStageOk = $qbStageOk->build();
        $this->assertCount(1, $builtStageOk->getJoins());
        $this->assertSame([
            'pipelineAccess.' . Pipeline::FIELD_ENTITY_TYPE => ['Opportunity'],
            'pipelineAccess.' . Attribute::ID => ['p-opp-t1'],
        ], $builtStageOk->getWhere()?->getRaw());

        // 4. Effective admin -> no mandatory restriction added (can manage Inactive pipelines).
        $qbAdmin = SelectBuilder::create()->from(Pipeline::ENTITY_TYPE);
        (new PipelineMandatoryFilter($admin, $provider, $userFilterAllowBoth))->apply($qbAdmin);
        $this->assertNull($qbAdmin->build()->getWhere());
    }

    public function testPostMoveClosesExistenceOracleAndRejectsMalformedInputWithBadRequest(): void
    {
        // 1. Existence oracle test: non-admin has Pipeline scope read=true, edit=false.
        //    Must get 403 Forbidden WITHOUT querying EntityProvider!
        $nonAdminAcl = $this->makeAclMock([
            Pipeline::ENTITY_TYPE => [
                Table::ACTION_READ => true,
                Table::ACTION_EDIT => false,
            ],
        ]);

        $entityProviderNever = $this->createMock(EntityProvider::class);
        $entityProviderNever->expects($this->never())->method('getByClass');

        $moveServiceNever = $this->createMock(MoveService::class);
        $moveServiceNever->expects($this->never())->method('move');

        $nonAdminAction = new PostMove($entityProviderNever, $nonAdminAcl, $moveServiceNever);
        $reqNonExistent = $this->makeApiRequest(['id' => 'does-not-exist', 'type' => MoveService::TYPE_UP]);

        $thrownForbidden = false;
        try {
            $nonAdminAction->process($reqNonExistent);
        } catch (Forbidden) {
            $thrownForbidden = true;
        }
        $this->assertTrue($thrownForbidden, 'Non-admin must get Forbidden BEFORE EntityProvider lookup (no 404/403 oracle).');

        // 2. Admin validation tests: empty/whitespace id, invalid type, malformed whereGroup -> 400 BadRequest (never 500!).
        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('checkEntityEdit')->willReturn(true);

        $entityProviderNoDb = $this->createMock(EntityProvider::class);
        $entityProviderNoDb->expects($this->never())->method('getByClass');

        $adminActionNoDb = new PostMove($entityProviderNoDb, $adminAcl, $moveServiceNever);

        // Empty and whitespace IDs -> 400 BadRequest without DB hit.
        foreach (['', '   ', "\t\n"] as $badId) {
            $threw = false;
            try {
                $adminActionNoDb->process($this->makeApiRequest(['id' => $badId, 'type' => MoveService::TYPE_UP]));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "Blank id '$badId' must throw BadRequest.");
        }

        // Invalid types -> 400 BadRequest.
        foreach (['invalid', '', '0', 'UP'] as $badType) {
            $threw = false;
            try {
                $adminActionNoDb->process($this->makeApiRequest(['id' => 'p-1', 'type' => $badType]));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "Invalid type '$badType' must throw BadRequest.");
        }

        // Malformed whereGroup payloads -> 400 BadRequest (NOT 500 InvalidArgumentException / TypeError!).
        $malformedPayloads = [
            'scalar string' => (object) ['whereGroup' => 'bad'],
            'scalar int' => (object) ['whereGroup' => 123],
            'scalar bool true' => (object) ['whereGroup' => true],
            'scalar bool false' => (object) ['whereGroup' => false],
            'object instead of list' => (object) ['whereGroup' => (object) ['foo' => 'bar']],
            'list containing scalar string' => (object) ['whereGroup' => ['bad']],
            'list containing int' => (object) ['whereGroup' => [42]],
            'where item missing attribute' => (object) ['whereGroup' => [(object) ['type' => 'equals']]],
            'textFilter with array value' => (object) ['whereGroup' => [(object) ['type' => 'textFilter', 'value' => ['evil']]]],
            'primary with object value' => (object) ['whereGroup' => [(object) ['type' => 'primary', 'value' => (object) ['a' => 1]]]],
            'bool filter with non-string item' => (object) ['whereGroup' => [(object) ['type' => 'bool', 'value' => [123]]]],
            'nested and with scalar item' => (object) ['whereGroup' => [(object) ['type' => 'and', 'value' => ['bad']]]],
            'nested and with non-array value' => (object) ['whereGroup' => [(object) ['type' => 'and', 'value' => 'bad']]],
            'non-string attribute array' => (object) ['whereGroup' => [(object) ['type' => 'equals', 'attribute' => ['evil'], 'value' => 'x']]],
            'non-string field object' => (object) ['whereGroup' => [(object) ['type' => 'equals', 'field' => (object) ['a' => 1], 'value' => 'x']]],
            'associative not value' => (object) ['whereGroup' => [(object) ['type' => 'not', 'value' => (object) ['type' => 'equals', 'attribute' => 'name', 'value' => 'x']]]],
            'associative subQueryIn value' => (object) ['whereGroup' => [(object) ['type' => 'subQueryIn', 'value' => (object) ['type' => 'equals', 'attribute' => 'name', 'value' => 'x']]]],
            'nested textFilter inside and' => (object) ['whereGroup' => [(object) ['type' => 'and', 'value' => [(object) ['type' => 'textFilter', 'value' => 'foo']]]]],
            'nested primary inside and' => (object) ['whereGroup' => [(object) ['type' => 'and', 'value' => [(object) ['type' => 'primary', 'value' => 'active']]]]],
            'nested bool inside and' => (object) ['whereGroup' => [(object) ['type' => 'and', 'value' => [(object) ['type' => 'bool', 'value' => ['onlyMy']]]]]],
            'empty bool value list' => (object) ['whereGroup' => [(object) ['type' => 'bool', 'value' => []]]],
            'empty primary value' => (object) ['whereGroup' => [(object) ['type' => 'primary', 'value' => '']]],
            'falsy primary value zero' => (object) ['whereGroup' => [(object) ['type' => 'primary', 'value' => '0']]],
            'unknown key on logical and' => (object) ['whereGroup' => [(object) ['type' => 'and', 'unknownKey' => 'boom', 'value' => []]]],
        ];

        foreach ($malformedPayloads as $label => $body) {
            $threw = false;
            try {
                $adminActionNoDb->process($this->makeApiRequest(['id' => 'p-1', 'type' => MoveService::TYPE_UP], $body));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "Malformed whereGroup ($label) must throw BadRequest (400), not 500.");
        }

        // 3. Valid admin request with valid whereGroup succeeds!
        $pipeline = $this->makePipeline('p-1', 'Opportunity', true);
        $entityProviderOk = $this->createMock(EntityProvider::class);
        $entityProviderOk->expects($this->once())
            ->method('getByClass')
            ->with(Pipeline::class, 'p-1')
            ->willReturn($pipeline);

        $capturedParams = null;
        $moveServiceOk = $this->createMock(MoveService::class);
        $moveServiceOk->expects($this->once())
            ->method('move')
            ->with(
                $pipeline,
                MoveService::TYPE_DOWN,
                $this->callback(static function (SearchParams $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                })
            );

        $validBody = (object) [
            'whereGroup' => [
                (object) ['type' => 'equals', 'attribute' => 'entityType', 'value' => 'Opportunity'],
                (object) ['type' => 'primary', 'value' => 'active'],
                (object) ['type' => 'bool', 'value' => ['onlyMy']],
            ],
        ];

        $okAction = new PostMove($entityProviderOk, $adminAcl, $moveServiceOk);
        $resp = $okAction->process($this->makeApiRequest(['id' => 'p-1', 'type' => MoveService::TYPE_DOWN], $validBody));
        $this->assertSame('true', (string) $resp->getBody());
        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $this->assertSame('active', $capturedParams->getPrimaryFilter());
        $this->assertSame(['onlyMy'], $capturedParams->getBoolFilterList());
    }

    public function testPostStageMoveClosesExistenceOracleAndRejectsInvalidParams(): void
    {
        // 1. Existence oracle closed: non-admin has PipelineStage read=true, edit=false -> 403 BEFORE getByClass.
        $nonAdminAcl = $this->makeAclMock([
            PipelineStage::ENTITY_TYPE => [
                Table::ACTION_READ => true,
                Table::ACTION_EDIT => false,
            ],
        ]);

        $entityProviderNever = $this->createMock(EntityProvider::class);
        $entityProviderNever->expects($this->never())->method('getByClass');

        $stageMoveNever = $this->createMock(StageMoveService::class);
        $stageMoveNever->expects($this->never())->method('moveUp');
        $stageMoveNever->expects($this->never())->method('moveDown');

        $nonAdminAction = new PostStageMove($entityProviderNever, $nonAdminAcl, $stageMoveNever);

        $thrownForbidden = false;
        try {
            $nonAdminAction->process($this->makeApiRequest(['id' => 'missing-stage', 'type' => MoveService::TYPE_UP]));
        } catch (Forbidden) {
            $thrownForbidden = true;
        }
        $this->assertTrue($thrownForbidden, 'Non-admin must get Forbidden BEFORE EntityProvider lookup on PostStageMove.');

        // 2. Admin validation: blank id & bad type -> 400 BadRequest without DB lookup.
        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('checkEntityEdit')->willReturn(true);

        $adminActionNoDb = new PostStageMove($entityProviderNever, $adminAcl, $stageMoveNever);

        foreach (['', '   '] as $badId) {
            $threw = false;
            try {
                $adminActionNoDb->process($this->makeApiRequest(['id' => $badId, 'type' => MoveService::TYPE_UP]));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "Blank id '$badId' on PostStageMove must throw BadRequest.");
        }

        foreach (['top', 'bottom', 'invalid', ''] as $badType) {
            $threw = false;
            try {
                $adminActionNoDb->process($this->makeApiRequest(['id' => 's-1', 'type' => $badType]));
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, "Unsupported type '$badType' on PostStageMove must throw BadRequest.");
        }

        // 3. Valid admin moveUp succeeds.
        $stage = $this->makeStage('s-1', $this->makePipeline('p-1'));
        $entityProviderOk = $this->createMock(EntityProvider::class);
        $entityProviderOk->expects($this->once())
            ->method('getByClass')
            ->with(PipelineStage::class, 's-1')
            ->willReturn($stage);

        $stageMoveOk = $this->createMock(StageMoveService::class);
        $stageMoveOk->expects($this->once())->method('moveUp')->with($stage);

        $okAction = new PostStageMove($entityProviderOk, $adminAcl, $stageMoveOk);
        $resp = $okAction->process($this->makeApiRequest(['id' => 's-1', 'type' => MoveService::TYPE_UP]));
        $this->assertSame('true', (string) $resp->getBody());
    }

    /**
     * @param array<string, ?string> $routeParams
     */
    private function makeApiRequest(array $routeParams, ?stdClass $body = null): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnCallback(
            static fn (string $name): ?string => $routeParams[$name] ?? null
        );
        $request->method('getParsedBody')->willReturn($body ?? (object) []);

        return $request;
    }
}
