<?php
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

namespace mod_interactivevideo\local;

/**
 * Helpers for installed Interactive Video content type plugins.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class installed_contenttypes {
    /**
     * Return metadata for all installed content type plugins.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_all(): array {
        $enabledlist = self::get_enabled();

        $types = [];

        foreach (array_keys(\core_component::get_plugin_list('ivplugin')) as $subplugin) {
            $types[] = self::build_row('ivplugin_' . $subplugin, false, $enabledlist);
        }

        $customs = get_plugins_with_function('ivplugin');
        foreach ($customs as $custom) {
            foreach ($custom as $function) {
                $component = str_replace('_ivplugin', '', $function);
                $types[] = self::build_row($component, true, $enabledlist);
            }
        }

        usort($types, static function (array $a, array $b): int {
            return strcasecmp($a['title'], $b['title']);
        });

        return $types;
    }

    /**
     * Comma-separated list of all installed components (default when setting is empty).
     *
     * @return string
     */
    public static function get_default_enabled(): string {
        return implode(',', self::installed_components());
    }

    /**
     * Every installed content type, as component names: the bundled subplugins, then the plugins
     * declaring an `ivplugin` callback.
     *
     * The same set get_all() builds rows for, without building them: no content type is
     * instantiated and no string is loaded, because get_enabled() falls back to this on paths a
     * learner's save and the course page take.
     *
     * @return string[] Component names, e.g. ['ivplugin_richtext', 'local_ivquiz'].
     */
    public static function installed_components(): array {
        $components = [];
        foreach (array_keys(\core_component::get_plugin_list('ivplugin')) as $subplugin) {
            $components[] = 'ivplugin_' . $subplugin;
        }
        foreach (get_plugins_with_function('ivplugin') as $plugins) {
            foreach ($plugins as $function) {
                $components[] = str_replace('_ivplugin', '', $function);
            }
        }
        return $components;
    }

    /**
     * The content types enabled on this site, as component names.
     *
     * The one place `mod_interactivevideo/enablecontenttypes` is read for a decision (settings.php
     * also reads it, to show the stored value as the field's default). An unset or empty value means
     * every installed type: the settings page has always said so ("25 of 25 enabled"), while the
     * editor, grading, the module form, completion and the player read the raw value and found no
     * type at all. So switching every content type off is not expressible, as in mod_flexbook's
     * installed_contenttypes::get_enabled(), which settled the same split the same way.
     *
     * @return string[] Component names, as stored, without blank entries.
     */
    public static function get_enabled(): array {
        $raw = get_config('mod_interactivevideo', 'enablecontenttypes');
        if ($raw === false || $raw === '') {
            return self::installed_components();
        }
        return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
    }

    /**
     * Write the list of every installed content type when nothing was chosen; a written list stays as it is.
     *
     * For the install step only: an add-on installed in the same run adds itself to the stored list, and Moodle
     * applies the settings' defaults after every plugin is in, so an empty list would become that add-on alone.
     *
     * @return void
     */
    public static function write_default_when_unset(): void {
        if ((string) get_config('mod_interactivevideo', 'enablecontenttypes') === '') {
            set_config('enablecontenttypes', self::get_default_enabled(), 'mod_interactivevideo');
        }
    }

    /**
     * The classes named `<component>\<classname>` that the enabled content types declare.
     *
     * How the module finds a content type's extensions: its form section (`ivmform`), its completion
     * rules (`ivcompletion`) and the rest.
     *
     * @param string $classname The class name inside each component's namespace.
     * @return string[] Fully qualified class names, in the order of the enabled list.
     */
    public static function get_enabled_classes(string $classname): array {
        $classes = [];
        foreach (self::get_enabled() as $component) {
            $class = $component . '\\' . $classname;
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }
        return $classes;
    }

    /**
     * Build a single installed plugin row.
     *
     * @param string $component
     * @param bool $external
     * @param string[] $enabledlist The enabled components, from get_enabled().
     * @return array<string, mixed>
     */
    private static function build_row(
        string $component,
        bool $external,
        array $enabledlist
    ): array {
        $versionconfig = get_config($component);
        $version = !empty($versionconfig->version) ? (string) $versionconfig->version : '';

        $title = get_string('pluginname', $component);
        $icon = 'bi bi-cursor';
        $description = '';
        $props = null;

        $class = $component . '\\main';
        if (class_exists($class)) {
            try {
                $instance = new $class();
                if (method_exists($instance, 'get_property')) {
                    $props = $instance->get_property();
                    if (!empty($props['title'])) {
                        $title = $props['title'];
                    }
                    if (!empty($props['icon'])) {
                        $icon = $props['icon'];
                    }
                    if (!empty($props['description'])) {
                        $description = $props['description'];
                    }
                }
            } catch (\Throwable $e) {
                debugging(
                    'Failed to load content type properties for ' . $component . ': ' . $e->getMessage(),
                    DEBUG_DEVELOPER,
                );
            }
        }

        $enabled = in_array($component, $enabledlist, true);
        $activation = self::resolve_activation_fields($component);

        return [
            'component' => $component,
            'title' => $title,
            'icon' => $icon,
            'description' => $description,
            'version' => $version,
            'external' => $external,
            'enabled' => $enabled,
            'paid' => $activation['paid'],
            'activated' => $activation['activated'],
            'development' => $activation['development'],
        ];
    }

    /**
     * Resolve paid flag and activation status for an installed plugin row.
     *
     * @param string $component Plugin component.
     * @return array Paid, activated and development flags for the installed row.
     */
    private static function resolve_activation_fields(string $component): array {
        // Deliberately the local paid lookup, not plugins_catalog::is_paid_component(): that one
        // goes through ensure_catalog(), which fetches the remote catalog on a cold cache with a
        // 10s connect / 15s total timeout. This list is rendered on the settings page and on the
        // admin notifications page, neither of which may wait on the network.
        if (!contenttype_activation::is_paid($component)) {
            return ['paid' => false, 'activated' => false, 'development' => false];
        }

        $status = contenttype_activation::ensure_activation($component, false);

        return [
            'paid' => true,
            // Strict: whether the license server's answer is currently held. This is what the
            // badge reports, unless the site is a development one and needs no activation.
            'activated' => !empty($status['active']),
            'development' => development_site::is_development_site(),
        ];
    }
}
