# WA19_rule_for_any_video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                && !\mod_interactivevideo\local\videosource\registry::claimed((string) ($data['videourl'] ?? ''))~;
    $to = q~                && false~;
}
s/\Q$from\E/$to/;
