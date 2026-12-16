# be07_notice_never_shown: Never tell the teacher the restored video is unavailable.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            return get_string('bunnylibrary_unavailable', 'mod_interactivevideo');~;
    $to = q~            return null;~;
}
s/\Q$from\E/$to/;
