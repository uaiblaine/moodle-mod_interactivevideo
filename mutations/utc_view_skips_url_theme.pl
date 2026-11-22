# utc_view_skips_url_theme: view.php forces the theme the URL names without asking url_theme.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$theme = \mod_interactivevideo\local\url_theme::page_theme($ft, ~;
    $to = q~$theme = $ft !== '' ? $ft : (~;
}
s/\Q$from\E/$to/;
