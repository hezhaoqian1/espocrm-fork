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

namespace Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\User;

use GuzzleHttp\Psr7\Utils;
use LasseRafn\InitialAvatarGenerator\InitialAvatar;
use LasseRafn\StringScript;

/**
 * @noinspection PhpUnused
 */
class Avatar extends Image
{
    private const string FIELD_AVATAR = 'avatar';
    private const string FIELD_AVATAR_COLOR = 'avatarColor';

    protected $allowedRelatedTypeList = [User::ENTITY_TYPE];
    protected $allowedFieldList = [self::FIELD_AVATAR];

    private string $systemColor = '#a4b5bd';
    private string $portalColor = '#c9a3d1';

    private string $lightTextColor = '#FFF';
    private string $darkTextColor = '#6e6e6e';
    private int $darkThreshold = 200;

    /**
     * @noinspection SpellCheckingInspection
     * @var string[]
     */
    private array $colorList = [
        '#6fa8d6', // blue
        '#e3bf59', // yellow
        '#d4729b', // red
        '#8093BD', // gray blue
        '#7cbac4', // blue in green
        '#8a7cc2', // purple
        '#77c9b9', // green
        '#d6aa6b', // dark yellow
        '#e6859d', // red
    ];

    /**
     * @noinspection SpellCheckingInspection
     * The explicintly specified font prevents warnings in some environments.
     */
    private string $fontFile = 'vendor/lasserafn/php-initial-avatar-generator/src/fonts/OpenSans-Semibold.ttf';

    private int $maxAge = 600;
    private int $staleWhileRevalidate = 864000;

    public function __construct(
        FileStorageManager $fileStorageManager,
        FileManager $fileManager,
        Acl $acl,
        EntityManager $entityManager,
        Config $config,
        Metadata $metadata,
        private User $user,
    ) {
        parent::__construct(
            $fileStorageManager,
            $fileManager,
            $acl,
            $entityManager,
            $config,
            $metadata,
        );
    }

    /**
     * @param string[] $forbiddenAttributes
     */
    private function getColor(User $user, bool $isSelf, array $forbiddenAttributes): string
    {
        if ($user->getUserName() === SystemUser::NAME) {
            return $this->metadata->get(['app', 'avatars', 'systemColor']) ?? $this->systemColor;
        }

        if ($user->isPortal()) {
            return $this->metadata->get(['app', 'avatars', 'portalColor']) ?? $this->portalColor;
        }

        $avatarColor = $user->getAvatarColor();

        if ($avatarColor && ($isSelf || $this->canReadUserField(self::FIELD_AVATAR_COLOR, $forbiddenAttributes))) {
            return $avatarColor;
        }

        $hash = $user->getId();

        $length = strlen($hash);

        $sum = 0;

        for ($i = 0; $i < $length; $i++) {
            $sum += ord($hash[$i]);
        }

        $x = $sum % 128 + 1;

        $colorList = $this->metadata->get(['app', 'avatars', 'colorList']) ?? $this->colorList;

        if ($x === 128) {
            $x--;
        }

        $index = intval($x * count($colorList) / 128);

        return $colorList[$index];
    }

    /**
     * @throws BadRequest
     * @throws Error
     * @throws NotFoundSilent
     * @throws ForbiddenSilent
     * @throws NotFound
     */
    public function run(Request $request, Response $response): void
    {
        $userId = $request->getQueryParam('id');
        $size = $request->getQueryParam('size') ?? 'small';

        if (!$userId) {
            throw new BadRequest();
        }

        $sizes = $this->getSizes()[$size] ?? null;

        if (empty($sizes)) {
            $this->renderBlank($request, $response);

            return;
        }

        $targetUser = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$targetUser) {
            $this->renderBlank($request, $response);

            return;
        }

        $isSelf = !$this->user->isSystem() &&
            $this->user->hasId() &&
            $targetUser->getId() === $this->user->getId();

        if (!$this->canAccessTargetUser($targetUser, $isSelf)) {
            $this->renderBlank($request, $response);

            return;
        }

        $forbiddenAttributes = $isSelf ?
            [] :
            $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);

        $avatarId = $targetUser->getAvatarId();

        if ($avatarId && ($isSelf || $this->canReadUserField(self::FIELD_AVATAR, $forbiddenAttributes))) {
            $avatarAttachment = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->getById($avatarId);

            if ($this->isValidAvatarAttachment($avatarAttachment, $targetUser)) {
                $disableAccessCheck = $this->user->isPortal() && !$isSelf;

                $hasAttachmentAccess = $disableAccessCheck ?
                    $this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_READ) :
                    $this->acl->checkEntity($avatarAttachment);

                if ($hasAttachmentAccess) {
                    $normalizedFileType = self::normalizeMimeType($avatarAttachment->getType());
                    $isNoInline = $this->isNoInlineMimeType($normalizedFileType);
                    $etagSubject = $targetUser->getId() . ':' . $avatarId;
                    $vary = null;

                    if ($isNoInline) {
                        $disposition = $this->chooseDisposition(true, $request);
                        $etagSubject .= ':' . $disposition;
                        $vary = 'Sec-Fetch-Dest';
                    }

                    $etag = $this->composeEtag(
                        'image',
                        $etagSubject,
                        $size,
                    );

                    if ($this->processEtagMatch($request, $response, $etag, $vary)) {
                        return;
                    }

                    $this->show(
                        request: $request,
                        response: $response,
                        id: $avatarId,
                        size: $size,
                        disableAccessCheck: $disableAccessCheck,
                        noCacheHeaders: true,
                    );

                    $response
                        ->setHeader('Cache-Control', $this->composeCacheControlHeader())
                        ->setHeader('Etag', $etag)
                        ->setHeader('X-Content-Type-Options', 'nosniff');

                    return;
                }
            }
        }

        $resolvedName = $this->resolveInitialsName($targetUser, $userId, $isSelf, $forbiddenAttributes);

        if ($resolvedName === null) {
            $this->renderBlank($request, $response);

            return;
        }

        [$name, $fallbackName] = $resolvedName;

        $textColors = $this->getTextColors();

        $width = $sizes[0];
        $color = $this->getColor($targetUser, $isSelf, $forbiddenAttributes);
        $textColor = $this->isDark($color) ? $textColors[0] : $textColors[1];

        $avatar = (new InitialAvatar())->name($name);
        $effectiveName = $name;

        if (!self::isAllowedLanguage($avatar)) {
            $effectiveName = $fallbackName;
            $avatar = $avatar->name($effectiveName);
        }

        $etag = $this->composeEtag(
            'initials',
            $targetUser->getId() . ':' . $color . ':' . $effectiveName,
            $size,
        );

        if ($this->processEtagMatch($request, $response, $etag)) {
            return;
        }

        $image = $avatar
            ->width($width)
            ->height($width)
            ->color($textColor)
            ->fontSize(0.56)
            ->preferBold()
            ->font($this->fontFile)
            ->background($color)
            ->generate();

        $response
            ->setHeader('Cache-Control', $this->composeCacheControlHeader())
            ->setHeader('Content-Type', 'image/png')
            ->setHeader('Etag', $etag)
            ->setHeader('X-Content-Type-Options', 'nosniff');

        $pointer = $image->toPng()->toFilePointer();

        $stream = Utils::streamFor($pointer);

        $response->writeBody($stream);
    }

    private function canAccessTargetUser(User $targetUser, bool $isSelf): bool
    {
        if ($this->user->isPortal()) {
            if (!$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }

            if ($isSelf) {
                return true;
            }

            return $this->isActiveSupportAgent($targetUser);
        }

        if ($isSelf) {
            return true;
        }

        return $this->acl->checkEntityRead($targetUser);
    }

    private function isActiveSupportAgent(User $targetUser): bool
    {
        if (!$targetUser->isActive()) {
            return false;
        }

        $type = $targetUser->getType();

        return $type === User::TYPE_REGULAR || $type === User::TYPE_ADMIN;
    }

    /**
     * @param string[] $forbiddenAttributes
     */
    private function canReadUserField(string $field, array $forbiddenAttributes): bool
    {
        if (!$this->acl->checkField(User::ENTITY_TYPE, $field)) {
            return false;
        }

        if (in_array($field, $forbiddenAttributes, true)) {
            return false;
        }

        if (
            $field === self::FIELD_AVATAR &&
            (
                in_array('avatarId', $forbiddenAttributes, true) ||
                in_array('avatarName', $forbiddenAttributes, true)
            )
        ) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true Attachment $attachment
     */
    private function isValidAvatarAttachment(?Attachment $attachment, User $targetUser): bool
    {
        if (!$attachment) {
            return false;
        }

        if ($attachment->isBeingUploaded()) {
            return false;
        }

        if (!$this->isAllowedAttachmentType($attachment->getType())) {
            return false;
        }

        if ($attachment->getRelatedType() !== User::ENTITY_TYPE) {
            return false;
        }

        if ($attachment->getRelatedId() !== $targetUser->getId()) {
            return false;
        }

        if ($attachment->getTargetField() !== self::FIELD_AVATAR) {
            return false;
        }

        $parentId = $attachment->getParentId();
        $parentType = $attachment->getParentType();

        if (
            ($parentId !== null && $parentId !== '') ||
            ($parentType !== null && $parentType !== '')
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param string[] $forbiddenAttributes
     * @return ?array{string, string}
     */
    private function resolveInitialsName(
        User $targetUser,
        string $userId,
        bool $isSelf,
        array $forbiddenAttributes,
    ): ?array {
        if ($isSelf) {
            $name = $targetUser->getName() ?? $targetUser->getUserName() ?? $userId;

            if ($name === '') {
                $name = $userId;
            }

            $fallback = $targetUser->getUserName() ?? $userId;

            if ($fallback === '') {
                $fallback = $userId;
            }

            return [$name, $fallback];
        }

        $canReadName = $this->canReadUserField(Field::NAME, $forbiddenAttributes);
        $canReadUserName = $this->canReadUserField(User::FIELD_USER_NAME, $forbiddenAttributes);

        if ($this->user->isPortal()) {
            if (!$canReadName) {
                return null;
            }

            $name = $this->extractReadablePersonName($targetUser, false);

            if ($name === null || $name === '') {
                return null;
            }

            return [$name, $userId];
        }

        if (!$canReadName && !$canReadUserName) {
            return null;
        }

        if ($canReadName) {
            $name = $this->extractReadablePersonName($targetUser, $canReadUserName);

            if ($name !== null && $name !== '') {
                $fallback = $canReadUserName ? ($targetUser->getUserName() ?? $userId) : $userId;

                if ($fallback === '') {
                    $fallback = $userId;
                }

                return [$name, $fallback];
            }
        }

        if ($canReadUserName) {
            $userName = $targetUser->getUserName();

            if ($userName === null || $userName === '') {
                return null;
            }

            return [$userName, $userId];
        }

        return null;
    }

    private function extractReadablePersonName(User $targetUser, bool $canReadUserName): ?string
    {
        $name = $targetUser->getName();

        if ($name === null || $name === '') {
            return null;
        }

        if (!$canReadUserName) {
            $userName = $targetUser->getUserName();

            if (
                $userName !== null &&
                $userName !== '' &&
                $name === $userName &&
                !$targetUser->getFirstName() &&
                !$targetUser->getLastName() &&
                !$targetUser->getMiddleName()
            ) {
                return null;
            }
        }

        if ($canReadUserName && $targetUser->getUserName() === SystemUser::NAME) {
            return SystemUser::NAME;
        }

        return $name;
    }

    private function composeEtag(string $kind, string $subject, string $size): string
    {
        $viewerId = $this->user->hasId() ? $this->user->getId() : '';
        $viewerType = $this->user->getType() ?? '';
        $portalId = $this->user->getPortalId() ?? '';
        $context = implode(':', [$viewerId, $viewerType, $portalId]);

        $payload = implode('|', ['avatar', $kind, $size, $context, $subject]);
        $secretKey = $this->getEtagSecretKey();

        $digest = $secretKey !== null ?
            hash_hmac('sha256', $payload, $secretKey) :
            hash('sha256', $payload);

        return substr($digest, 0, 32);
    }

    private function getEtagSecretKey(): ?string
    {
        $parts = [];

        foreach (['cryptKey', 'passwordSalt'] as $param) {
            $value = $this->config->get($param);

            if (is_string($value) && $value !== '') {
                $parts[] = $value;
            }
        }

        if ($parts === []) {
            return null;
        }

        return implode('|', $parts);
    }

    private function composeCacheControlHeader(): string
    {
        return "private, max-age=$this->maxAge, stale-while-revalidate=$this->staleWhileRevalidate";
    }

    /**
     * @throws Error
     */
    private function renderBlank(Request $request, Response $response): void
    {
        $etag = 'blank';

        if ($this->processEtagMatch($request, $response, $etag)) {
            return;
        }

        ob_start();

        $img  = imagecreatetruecolor(14, 14);

        if ($img === false) {
            throw new Error();
        }

        imagesavealpha($img, true);

        $color = imagecolorallocatealpha($img, 127, 127, 127, 127);

        if ($color === false) {
            throw new Error();
        }

        imagefill($img, 0, 0, $color);
        imagepng($img);
        imagecolordeallocate($img, $color);

        $contents = ob_get_contents();

        if ($contents === false) {
            throw new Error();
        }

        ob_end_clean();

        imagedestroy($img);

        $response
            ->setHeader('Content-Type', 'image/png')
            ->setHeader('Cache-Control', $this->composeCacheControlHeader())
            ->setHeader('Etag', $etag)
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->writeBody($contents);
    }

    private static function isAllowedLanguage(InitialAvatar $avatar): bool
    {
        $initials = $avatar->getInitials();

        if (StringScript::isArabic($initials)) {
            return false;
        }

        if (StringScript::isArmenian($initials)) {
            return false;
        }

        if (StringScript::isBengali($initials)) {
            return false;
        }

        if (StringScript::isGeorgian($initials)) {
            return false;
        }

        if (StringScript::isHebrew($initials)) {
            return false;
        }

        if (StringScript::isMongolian($initials)) {
            return false;
        }

        if (StringScript::isThai($initials)) {
            return false;
        }

        if (StringScript::isTibetan($initials)) {
            return false;
        }

        if (StringScript::isJapanese($initials) || StringScript::isChinese($initials)) {
            return false;
        }

        return true;
    }

    private function isDark(string $color): bool
    {
        $hex = substr($color, 1);

        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        $value = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;

        return $value < $this->darkThreshold;
    }

    /**
     * @return array{string, string}
     */
    private function getTextColors(): array
    {
        $light = $this->metadata->get("app.avatars.lightTextColor") ?? $this->lightTextColor;
        $dark = $this->metadata->get("app.avatars.darkTextColor") ?? $this->darkTextColor;

        return [$light, $dark];
    }

    private function processEtagMatch(
        Request $request,
        Response $response,
        string $etag,
        ?string $vary = null,
    ): bool {
        $matchEtag = $request->getHeader('If-None-Match');

        if (!$matchEtag) {
            return false;
        }

        if ($matchEtag === $etag) {
            $response
                ->setStatus(304)
                ->setHeader('Cache-Control', $this->composeCacheControlHeader())
                ->setHeader('Etag', $etag);

            if ($vary !== null) {
                $response->setHeader('Vary', $vary);
            }

            return true;
        }

        return false;
    }
}
