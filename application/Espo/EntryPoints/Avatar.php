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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\Name\Field;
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

    private function getColor(
        User $user,
        bool $canReadAvatarColor = true,
        bool $canReadUserName = true,
    ): string {
        if ($user->isSystem() || ($canReadUserName && $user->getUserName() === SystemUser::NAME)) {
            return $this->metadata->get(['app', 'avatars', 'systemColor']) ?? $this->systemColor;
        }

        if ($user->isPortal()) {
            return $this->metadata->get(['app', 'avatars', 'portalColor']) ?? $this->portalColor;
        }

        if ($canReadAvatarColor && $user->getAvatarColor()) {
            return $user->getAvatarColor();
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

        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user || (!$user->isSystem() && !$this->acl->checkEntityRead($user))) {
            $this->renderBlank($request, $response);

            return;
        }

        if (!$user->isSystem() && !$this->acl->checkField(User::ENTITY_TYPE, 'avatar')) {
            $this->renderBlank($request, $response);

            return;
        }

        $sizes = $this->getSizes()[$size] ?? null;

        if (empty($sizes)) {
            $this->renderBlank($request, $response);

            return;
        }

        $avatarId = !$user->isSystem() ? $user->getAvatarId() : null;

        if ($avatarId) {
            $attachment = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->getById($avatarId);

            if (!$attachment) {
                $this->renderBlank($request, $response);

                return;
            }

            $isOwnedUserAvatar =
                $attachment->getParentType() === null &&
                $attachment->getParentId() === null &&
                $attachment->getRelatedType() === User::ENTITY_TYPE &&
                $attachment->getRelatedId() === $user->getId() &&
                ($attachment->getTargetField() === null || $attachment->getTargetField() === 'avatar');

            if (!$isOwnedUserAvatar && !$this->acl->checkEntity($attachment)) {
                $this->renderBlank($request, $response);

                return;
            }

            if ($attachment->isBeingUploaded()) {
                throw new ForbiddenSilent("Attachment is being uploaded.");
            }

            if ($this->processEtagMatch($request, $response, $avatarId)) {
                return;
            }

            $this->show(
                request: $request,
                response: $response,
                id: $avatarId,
                size: $size,
                disableAccessCheck: $isOwnedUserAvatar,
                noCacheHeaders: true,
            );

            $response->setHeader('Cache-Control', $this->composeCacheControlHeader());
            $response->setHeader('Etag', $avatarId);

            return;
        }

        $canReadUserName = true;
        $canReadAvatarColor = true;

        if ($user->isSystem()) {
            $name = $this->getName($user, $userId);
        } else {
            $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE);
            $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);

            $canReadUserName = $this->isUserFieldReadable(
                User::FIELD_USER_NAME,
                $forbiddenFields,
                $forbiddenAttributes,
            );
            $canReadAvatarColor = $this->isUserFieldReadable(
                'avatarColor',
                $forbiddenFields,
                $forbiddenAttributes,
            );

            $name = $this->resolveInitialsName($user, $userId, $forbiddenFields, $forbiddenAttributes);

            if ($name === null) {
                $this->renderBlank($request, $response);

                return;
            }
        }

        $textColors = $this->getTextColors();

        $width = $sizes[0];
        $color = $this->getColor($user, $canReadAvatarColor, $canReadUserName);
        $textColor = $this->isDark($color) ? $textColors[0] : $textColors[1];

        $effectiveName = $name;
        $avatar = (new InitialAvatar())->name($effectiveName);

        if (!self::isAllowedLanguage($avatar)) {
            $fallbackName = $canReadUserName ? ($user->getUserName() ?? $userId) : $userId;

            if ($fallbackName === '' || $fallbackName === $name) {
                $fallbackName = $userId;
            }

            $effectiveName = $fallbackName;
            $avatar = $avatar->name($effectiveName);

            if ($effectiveName !== $userId && !self::isAllowedLanguage($avatar)) {
                $effectiveName = $userId;
                $avatar = $avatar->name($effectiveName);
            }
        }

        $etag = md5($color . $effectiveName);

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

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     */
    private function isUserFieldReadable(
        string $field,
        array $forbiddenFields,
        array $forbiddenAttributes,
    ): bool {
        return !in_array($field, $forbiddenFields, true) &&
            !in_array($field, $forbiddenAttributes, true);
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     */
    private function resolveInitialsName(
        User $user,
        string $userId,
        array $forbiddenFields,
        array $forbiddenAttributes,
    ): ?string {
        $canReadName = $this->isUserFieldReadable(Field::NAME, $forbiddenFields, $forbiddenAttributes);
        $canReadFirstName = $this->isUserFieldReadable('firstName', $forbiddenFields, $forbiddenAttributes);
        $canReadLastName = $this->isUserFieldReadable('lastName', $forbiddenFields, $forbiddenAttributes);
        $canReadMiddleName = $this->isUserFieldReadable('middleName', $forbiddenFields, $forbiddenAttributes);
        $canReadUserName = $this->isUserFieldReadable(User::FIELD_USER_NAME, $forbiddenFields, $forbiddenAttributes);

        if ($canReadName) {
            if ($canReadFirstName && $canReadLastName && $canReadMiddleName) {
                $rawName = $user->getName();

                if ($rawName !== null && $rawName !== '') {
                    if (!$canReadUserName) {
                        $userName = $user->getUserName();

                        if (
                            $userName !== null &&
                            $userName !== '' &&
                            $rawName === $userName &&
                            !$user->getFirstName() &&
                            !$user->getLastName() &&
                            !$user->getMiddleName()
                        ) {
                            $rawName = null;
                        }
                    }

                    if ($rawName !== null) {
                        if ($canReadUserName && $user->getUserName() === SystemUser::NAME) {
                            return SystemUser::NAME;
                        }

                        return $rawName;
                    }
                }
            } else {
                $parts = [];

                if ($canReadFirstName && $user->getFirstName()) {
                    $parts[] = $user->getFirstName();
                }

                if ($canReadMiddleName && $user->getMiddleName()) {
                    $parts[] = $user->getMiddleName();
                }

                if ($canReadLastName && $user->getLastName()) {
                    $parts[] = $user->getLastName();
                }

                if ($parts !== []) {
                    return implode(' ', $parts);
                }
            }
        }

        if ($canReadUserName) {
            $userName = $user->getUserName();

            if ($userName !== null && $userName !== '') {
                return $userName;
            }

            if ($canReadName && $canReadFirstName && $canReadLastName && $canReadMiddleName) {
                return $userId;
            }
        }

        return null;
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

        $img = imagecreatetruecolor(14, 14);

        if ($img === false) {
            throw new Error();
        }

        try {
            imagesavealpha($img, true);

            $color = imagecolorallocatealpha($img, 127, 127, 127, 127);

            if ($color === false) {
                throw new Error();
            }

            imagefill($img, 0, 0, $color);

            ob_start();

            try {
                if (!imagepng($img)) {
                    throw new Error();
                }

                $contents = ob_get_contents();

                if ($contents === false) {
                    throw new Error();
                }
            } finally {
                ob_end_clean();
            }

            imagecolordeallocate($img, $color);
        } finally {
            imagedestroy($img);
        }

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

    private function getName(User $user, string $userId): string
    {
        $name = $user->getName() ?? $user->getUserName() ?? $userId;

        if ($user->getUserName() === SystemUser::NAME) {
            $name = SystemUser::NAME;
        }

        return $name;
    }

    private function processEtagMatch(Request $request, Response $response, string $etag): bool
    {
        $matchEtag = $request->getHeader('If-None-Match');

        if (!$matchEtag) {
            return false;
        }

        if ($matchEtag === $etag) {
            $response->setStatus(304);

            return true;
        }

        return false;
    }
}
