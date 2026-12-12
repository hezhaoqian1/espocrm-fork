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

import ArrayFieldView, {ArrayOptions, ArrayParams} from 'views/fields/array';
import {BaseViewSchema} from 'views/fields/base';

export interface UrlMultipleParams extends ArrayParams {
    /**
     * Strip.
     */
    strip?: boolean
    /**
     * Require protocol.
     */
    protocolRequired?: boolean
}

export interface UrlMultipleOptions extends ArrayOptions {}

/**
 * A Url-Multiple field.
 */
class UrlMultipleFieldView<
    S extends BaseViewSchema = BaseViewSchema,
    O extends UrlMultipleOptions = UrlMultipleOptions,
    P extends UrlMultipleParams = UrlMultipleParams,
> extends ArrayFieldView<S, O, P> {

    readonly type: string = 'urlMultiple'

    protected maxItemLength = 255
    protected displayAsList = true
    protected defaultProtocol = 'https:'

    protected optionalProtocol: boolean = true

    protected setup() {
        super.setup();

        this.noEmptyString = true;

        if (this.params.protocolRequired) {
            this.optionalProtocol = false;
        }
    }

    private hasAllowedProtocol(value: string): boolean {
        if (!value || value !== value.trim() || /[\x00-\x1F\x7F]/.test(value)) {
            return false;
        }

        if (value.startsWith('//')) {
            return false;
        }

        const schemeMatch = value.match(/^([a-zA-Z][a-zA-Z0-9+\-.]*):\/\//);

        if (schemeMatch) {
            return /^https?$/i.test(schemeMatch[1]);
        }

        if (/^[a-zA-Z][a-zA-Z0-9+\-.]*:/.test(value)) {
            return /^[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+:\d+(?:[/?#].*)?$/.test(value);
        }

        return true;
    }

    private isValidUrl(value: string): boolean {
        if (!this.hasAllowedProtocol(value)) {
            return false;
        }

        if (!this.optionalProtocol) {
            if (!/^https?:\/\//i.test(value)) {
                return false;
            }

            try {
                new URL(value);

                return true;
            } catch (e) {
                return false;
            }
        }

        if (/^https?:\/\//i.test(value)) {
            try {
                new URL(value);

                return true;
            } catch (e) {
                return false;
            }
        }

        const pattern = this.getMetadata().get(['app', 'regExpPatterns', 'uriOptionalProtocol', 'pattern']) as string;

        const regExp = new RegExp('^' + pattern + '$');

        if (!regExp.test(value)) {
            return false;
        }

        if (/^[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+:\d+(?:[/?#].*)?$/.test(value)) {
            try {
                new URL(this.defaultProtocol + '//' + value);
            } catch (e) {
                return false;
            }
        }

        return true;
    }

    protected addValueFromUi(value: string) {
        value = value.trim();

        if (/[\x00-\x1F\x7F]/.test(value)) {
            const message = this.translate('fieldNotMatchingPattern$uriOptionalProtocol', 'messages')
                .replace('{field}', this.getLabelText());

            setTimeout(() => this.showValidationMessage(message, 'input.select'), 10);

            return;
        }

        if (this.params.strip && !this.params.protocolRequired) {
            value = this.strip(value);
        }

        try {
            if (decodeURIComponent(value) === value) {
                value = encodeURI(value)
                    .replace(/^(https?:\/\/(?:[^/?#]*@)?)%5B([0-9a-fA-F:.]+)%5D/i, '$1[$2]');
            }
        } catch (e) {
            console.warn(`Malformed URI ${value}.`);
        }

        if (!this.isValidUrl(value)) {
            const message = this.translate('fieldNotMatchingPattern$uriOptionalProtocol', 'messages')
                .replace('{field}', this.getLabelText());

            setTimeout(() => this.showValidationMessage(message, 'input.select'), 10);

            return;
        }

        super.addValueFromUi(value);
    }

    private decodeURI(value: string): string {
        try {
            return decodeURI(value);
        } catch (e) {
            console.warn(`Malformed URI ${value}.`);

            return value;
        }
    }

    private strip(value: string): string {
        if (value.indexOf('//') !== -1) {
            value = value.substring(value.indexOf('//') + 2);
        }

        value = value.replace(/\/+$/, '');

        return value;
    }

    private prepareUrl(url: string): string {
        if (!this.hasAllowedProtocol(url)) {
            return '';
        }

        if (!/^https?:\/\//i.test(url)) {
            url = this.defaultProtocol + '//' + url;
        }

        return url;
    }

    protected getValueForDisplay(): string {
        const $list = this.selected.map(value => {
            const href = this.prepareUrl(value);
            const displayText = this.decodeURI(value);

            if (!href) {
                return $('<span>').text(displayText);
            }

            return $('<a>')
                .attr('href', href)
                .attr('target', '_blank')
                .attr('rel', 'noopener noreferrer')
                .text(displayText);
        });

        return $list
            .map($item =>
                $('<div>')
                    .addClass('multi-enum-item-container')
                    .append($item)
                    .get(0)?.outerHTML as any
            )
            .join('');
    }

    protected getItemHtml(value: string): string {
        const html = super.getItemHtml(value);

        const $item = $(html);
        const href = this.prepareUrl(value);
        const displayText = this.decodeURI(value);

        if (!href) {
            $item.find('span.text').text(displayText);

            return $item.get(0)?.outerHTML as string;
        }

        $item.find('span.text').html(
            $('<a>')
                .attr('href', href)
                .css('user-drag', 'none')
                .attr('target', '_blank')
                .attr('rel', 'noopener noreferrer')
                .text(displayText) as any
        );

        return $item.get(0)?.outerHTML as string;
    }
}

export default UrlMultipleFieldView;
