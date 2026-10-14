# R_use_ignores_visibility: Let an author use somebody else's unlisted item.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return has_capability('moodle/contentbank:access', $context, $userid) && $content->is_view_allowed();~;
    $to = q~        return has_capability('moodle/contentbank:access', $context, $userid);~;
}
s/\Q$from\E/$to/;
