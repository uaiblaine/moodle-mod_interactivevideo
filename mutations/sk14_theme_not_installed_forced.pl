# SK14_theme_not_installed_forced: A stored theme is forced whether or not it is installed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return array_key_exists($activitytheme, \\core_component::get_plugin_list('theme')) ? $activitytheme : '';
~;
    $to = q~        return $activitytheme;
~;
}
s/\Q$from\E/$to/;
