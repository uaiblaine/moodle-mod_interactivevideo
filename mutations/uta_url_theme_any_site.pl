# uta_url_theme_any_site: The URL forces another installed theme without allowthemechangeonurl.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && (!empty($CFG->allowthemechangeonurl) || $requested === $activitytheme~;
    $to = q~            && (true || $requested === $activitytheme~;
}
s/\Q$from\E/$to/;
