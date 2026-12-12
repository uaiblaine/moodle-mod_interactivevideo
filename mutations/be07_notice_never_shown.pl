# be07_notice_never_shown: Never tell the teacher the restored video is unavailable.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($guid === null || self::is_granted($guid, $courseid)) {~;
    $to = q~        if (true) {~;
}
s/\Q$from\E/$to/;
