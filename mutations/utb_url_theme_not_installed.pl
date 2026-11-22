# utb_url_theme_not_installed: The URL forces a theme that is not installed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && array_key_exists($requested, \core_component::get_plugin_list('theme'))~;
    $to = q~~;
}
s/\Q$from\E/$to/;
