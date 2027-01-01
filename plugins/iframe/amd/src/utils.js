// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Utility module for the iframe plugin
 *
 * @module     ivplugin_iframe/utils
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import $ from 'jquery';

/**
 * A provider's width or height as a finite non-negative number.
 *
 * The value becomes the padding the content type prints inside a style attribute, so only a number may reach it; the
 * server keeps the same rule in oembed_html::clean_response() and checks the padding again on save.
 *
 * @param {*} value The member of the answer
 * @return {number|null} The number, or null when it is anything else
 */
const measure = (value) => {
    if (typeof value !== 'number' && (typeof value !== 'string' || value.trim() === '')) {
        return null;
    }
    const number = Number(value);
    return Number.isFinite(number) && number >= 0 ? number : null;
};

/**
 * A number as a CSS length the server accepts, never in exponent notation.
 *
 * The server keeps a padding only when it matches ^\d+(\.\d+)?(%|px)$ and replaces anything else with its default, so
 * "1e-7%" or "1e+21px" would be lost silently; a fixed number of decimals always matches.
 *
 * @param {number} number A finite number
 * @param {string} unit "%" or "px"
 * @return {string|null} The length, or null when the number is too large for a fixed notation
 */
const toLength = (number, unit) => {
    const text = number.toFixed(4);
    return /^\d+\.\d+$/.test(text) ? text + unit : null;
};

/**
 * Sets up the edit form for the iframe plugin.
 *
 * @return {void}
 */
export const setupEditForm = () => {
    const preview = (embed, ratio) => {
        $('.preview-iframe').html(embed);
        $('.preview-iframe').css('padding-bottom', ratio);
    };

    $(document).off('input', '[name="iframeurl"]').on('input', '[name="iframeurl"]', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $('.preview-iframe').html('').css('padding-bottom', '0');
        $('[name="char1"], [name="content"]').val('');
        if ($('[name="iframeurl"]').val() === '') {
            return;
        }
        const fallback = (url) => {
            $('[name="char1"]').val('56.25%');
            $('[name="content"]').val(`<iframe src="${url}" frameborder="0" allowfullscreen></iframe>`);
            preview(`<iframe src="${url}" frameborder="0" allowfullscreen></iframe>`, '56.25%');
        };
        $.ajax({
            url: M.cfg.wwwroot + '/mod/interactivevideo/plugins/iframe/ajax.php',
            type: 'GET',
            data: {
                action: 'getproviders',
                sesskey: M.cfg.sesskey,
                contextid: M.cfg.contextid,
            },
            success: function(data) {
                const providers = data;
                let url = $('[name="iframeurl"]').val();

                // Add support for Google Drive: https://{app}.google.com/{type}/d/{file_id}/{action}, if so, turn to embed url.
                let regex = /https:\/\/(.*).google.com\/(.*)\/d\/(.*)\/(.*)/;
                let match = regex.exec(url);
                if (match) {
                    let action = match[4];
                    if (!action.includes('viewform')) {
                        url = url.replace(action, 'preview');
                    }
                    fallback(url);
                    return;
                }

                // Format the url to match the provider_url.
                let providerUrl = url.split('/')[2];
                const domain = providerUrl.split('.');
                if (domain.length > 2) {
                    providerUrl = domain[1] + '.' + domain[2];
                } else {
                    providerUrl = domain[0] + '.' + domain[1];
                }
                const provider = providers.find(function(provider) {
                    return provider.provider_url.includes(providerUrl);
                });
                if (!provider) {
                    fallback(url);
                    return;
                }
                if (provider) {
                    // Reformat the url to match the endpoints scheme.
                    let urlendpoint = provider.endpoints[0].url.replace('{format}', 'json');
                    if (urlendpoint.includes('?')) {
                        urlendpoint = urlendpoint + '&url=' + url;
                    } else {
                        urlendpoint = urlendpoint + '?url=' + url;
                    }
                    if (!urlendpoint.includes('format=json')) {
                        urlendpoint = urlendpoint + '&format=json';
                    }
                    $.ajax({
                        url: M.cfg.wwwroot + '/mod/interactivevideo/plugins/iframe/ajax.php',
                        data: {
                            url: urlendpoint,
                            sesskey: M.cfg.sesskey,
                            action: 'getoembedinfo',
                            contextid: M.cfg.contextid,
                        },
                        method: "POST",
                        dataType: "text",
                        success: function(res) {
                            let data;
                            try {
                                data = JSON.parse(res);
                            } catch (e) {
                                fallback(url);
                                return;
                            }

                            if (!data.html) {
                                fallback(url);
                                return;
                            }

                            let ratio = '56.25%';
                            const width = data.width === '100%' ? null : measure(data.width);
                            const height = measure(data.height);

                            if (!width) {
                                if (height) {
                                    ratio = toLength(height, 'px') || ratio;
                                }
                            } else if (height !== null) {
                                ratio = toLength(height / width * 100, '%') || ratio;
                            }

                            $('[name="char1"]').val(ratio);
                            // Remove any script tags from the html to avoid errors with requirejs from data.html using regex.
                            data.html = data.html.replace(/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/gi, '');
                            // Parsed as markup, scripts dropped: given to $() a string with no tag would be a selector.
                            let embed = $.parseHTML(data.html);
                            $('[name="content"]').val(data.html);
                            preview(embed, ratio);
                        },
                        error: function() {
                            fallback(url);
                        }
                    });
                }
            }
        });
    });

    $(document).off('input', '[name=content]').on('input', '[name=content]', function(e) {
        e.preventDefault();
        if ($(this).val() === '') {
            $('.preview-iframe').html('').css('padding-bottom', '0');
            return;
        }
        preview($(this).val(), '100%');
    });
};

/**
 * Handles the post-render cleanup for the iframe.
 *
 * @param {Object} annotation The annotation object
 * @param {jQuery} $container The container element
 * @return {void}
 */
export const initIframeCleanup = (annotation, $container) => {
    $container.addClass('hasiframe');
    const checkIframe = () => {
        const $iframe = $container.find('iframe');
        if ($iframe.length > 0) {
            // Remove the loading background because some iframe has transparent content
            setTimeout(() => {
                $iframe.css('background', 'none');
            }, 1000);
        } else {
            requestAnimationFrame(checkIframe);
        }
    };
    requestAnimationFrame(checkIframe);
};
