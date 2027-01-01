# SP11_editor_theme_raw: the editor forces the stored theme name whether or not it is installed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$theme = \mod_interactivevideo\local\url_theme::page_theme('', (string) ($moduleinstance->displayoptions['theme'] ?? ''));~;
    $to = q~$theme = (string) ($moduleinstance->displayoptions['theme'] ?? '');~;
}
s/\Q$from\E/$to/;
