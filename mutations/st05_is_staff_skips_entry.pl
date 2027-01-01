# ST05_is_staff_skips_entry: is_staff answers the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return !$coursecontext || self::enters(get_course((int) $coursecontext->instanceid));
~;
    $to = q~        return true;
~;
}
s/\Q$from\E/$to/;
