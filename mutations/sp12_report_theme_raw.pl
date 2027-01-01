# SP12_report_theme_raw: the report forces the stored theme name whether or not it is installed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\url_theme::page_theme('', (string) ($displayoptions['theme'] ?? ''))~;
    $to = q~(string) ($displayoptions['theme'] ?? '')~;
}
s/\Q$from\E/$to/;
