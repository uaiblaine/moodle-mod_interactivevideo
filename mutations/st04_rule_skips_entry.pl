# ST04_rule_skips_entry: require_staff asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($coursecontext && !self::enters(get_course((int) $coursecontext->instanceid))) {
            throw new \\require_login_exception('Course is not available to this user');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
