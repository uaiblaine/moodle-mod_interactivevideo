# MLB_EVERYONE_AUTHORS: every viewer of a module counts as authoring there.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            return has_capability('mod/interactivevideo:edit', $context);~;
    $to = q~            return true;~;
}
s/\Q$from\E/$to/;
