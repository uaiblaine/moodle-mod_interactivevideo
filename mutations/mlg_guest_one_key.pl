# MLG_GUEST_ONE_KEY: every guest is counted under the guest account's id.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (isguestuser() || empty($USER->id)) {~;
    $to = q~        if (empty($USER->id)) {~;
}
s/\Q$from\E/$to/;
