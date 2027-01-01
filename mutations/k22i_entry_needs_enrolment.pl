# K22I_entry_needs_enrolment: the rule asks for an active enrolment instead of course entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_login($course, false, null, false, true);
~;
    $to = q~        if (!is_enrolled($context, null, '', true)) {
            throw new \\require_login_exception('Not enrolled');
        }
~;
}
s/\Q$from\E/$to/;
